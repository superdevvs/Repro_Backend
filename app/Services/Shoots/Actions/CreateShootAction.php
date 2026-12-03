<?php

namespace App\Services\Shoots\Actions;

use App\Jobs\CreateCubiCasaOrderJob;
use App\Jobs\ProcessCreatedShootSideEffectsJob;
use App\Jobs\SyncShootIguideJob;
use App\Http\Requests\StoreShootRequest;
use App\Models\Shoot;
use App\Models\User;
use App\Services\ShootMediaStorageService;
use App\Services\GoogleCalendar\GoogleCalendarSyncDispatcher;
use App\Services\InvoiceService;
use App\Services\MailService;
use App\Services\Messaging\AutomationService;
use App\Services\Schedule\ScheduleDateScopeService;
use App\Services\Messaging\ClientConfirmationRecoveryService;
use App\Services\ShootActivityLogger;
use App\Services\ShootWorkflowService;
use App\Services\Shoots\CreateShootResult;
use App\Services\Shoots\ShootMutationSupportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CreateShootAction
{
    public function __construct(
        protected ShootMutationSupportService $support,
        protected ShootWorkflowService $workflowService,
        protected ShootActivityLogger $activityLogger,
        protected InvoiceService $invoiceService,
        protected AutomationService $automationService,
        protected ClientConfirmationRecoveryService $clientConfirmationRecoveryService,
        protected ShootMediaStorageService $mediaStorageService,
        protected MailService $mailService,
        protected GoogleCalendarSyncDispatcher $googleCalendarSyncDispatcher
    ) {
    }

    public function execute(StoreShootRequest $request, User $user): CreateShootResult
    {
        $validated = $request->validated();
        $management = app(\App\Services\Shoots\ShootManagementAccess::class);
        if ($management->isRestrictedSalesRep($user)) {
            foreach (['services', 'service_items', 'service_lines'] as $field) {
                foreach ($validated[$field] ?? [] as $index => $line) {
                    foreach (['editor_id', 'video_editor_id', 'force_unlock_delivery'] as $key) {
                        abort_if(!empty($line[$key]), 403, 'Production assignment is managed outside booking.');
                    }
                    foreach (['price', 'photographer_pay', 'editor_id', 'video_editor_id', 'is_deliverable', 'workflow_status', 'delivery_status', 'force_unlock_delivery', 'unlock_reason'] as $key) unset($validated[$field][$index][$key]);
                }
            }
        }
        // The legacy merger stores SQL clocks without offsets. Merge zoned input
        // in UTC so the two occurrences of a repeated DST hour remain distinct.
        if (! empty($validated['timezone'])) {
            foreach (['services', 'service_items'] as $field) {
                foreach ($validated[$field] ?? [] as $index => $row) {
                    if (! empty($row['scheduled_at'])) {
                        $validated[$field][$index]['scheduled_at'] = \Carbon\Carbon::parse($row['scheduled_at'], $validated['timezone'])
                            ->utc()->format('Y-m-d H:i:s');
                    }
                }
            }
        }
        $multiUnit = app(\App\Services\Shoots\MultiUnitBookingService::class);
        $unitBooking = $multiUnit->handles(null, $validated) ? $multiUnit->prepare(null, $validated, $user) : null;
        if (! $unitBooking) $validated['services'] = $validated['services'] ?? [];
        $this->support->ensureClientCanBookServices((int) $validated['client_id'], $unitBooking['services'] ?? $validated['services'], actor: $user);
        $client = $this->support->ensureClientHasDeliverableEmail((int) $validated['client_id']);

        $userRole = $management->isRestrictedSalesRep($user) ? 'salesrep' : strtolower($user->role ?? '');
        $scheduledAt = !empty($validated['scheduled_at'])
            ? ($this->support->parseScheduleInstant(
                $validated['scheduled_at'],
                $validated['timezone'] ?? null
              ) ?? new \DateTime($validated['scheduled_at']))
            : null;
        $servicesPayload = $unitBooking['services'] ?? $this->support->mergeServiceItemPayload(
            $validated['services'],
            $validated['service_items'] ?? null,
            $request->input('service_photographers'),
            $scheduledAt && ! empty($validated['timezone'])
                ? \Carbon\Carbon::instance($scheduledAt)->utc()
                : $scheduledAt
        );
        if (! $unitBooking) {
            if (! empty($validated['timezone'])) {
                foreach ($servicesPayload as &$service) {
                    if (! empty($service['scheduled_at'])) {
                        // Availability and persistence consume an absolute instant,
                        // rather than reinterpreting the merged SQL clock as local.
                        $service['scheduled_at'] = \Carbon\Carbon::parse($service['scheduled_at'], 'UTC')->toIso8601String();
                    }
                }
                unset($service);
            }
            $propertyDetails = $validated['property_details'] ?? [];
            $sqft = $propertyDetails['sqft'] ?? $propertyDetails['squareFeet'] ?? $propertyDetails['square_feet'] ?? null;
            $catalog = \App\Models\Service::whereIn('id', collect($servicesPayload)->pluck('id'))->get()->keyBy('id');
            $restrictedRep = $management->isRestrictedSalesRep($user);
            foreach ($servicesPayload as $index => &$line) {
                $service = $catalog->get($line['id']);
                if ($service) {
                    $this->support->assertServiceQuantityAllowed($service, (int) ($line['quantity'] ?? 1), null, "services.$index.quantity");
                }
                if ($service?->usesAreaPricing()) {
                    $line['price'] = $service->getPriceForSqft($sqft);
                } elseif ($restrictedRep) {
                    $line['price'] = $service?->getPriceForSqft(is_numeric($sqft) ? (int) $sqft : null) ?? 0;
                }
            }
            unset($line);
            $servicesPayload = app(\App\Services\Shoots\ShootDurationResolver::class)->withDurations(
                $servicesPayload, is_numeric($sqft) ? (int) $sqft : null
            );
        }
        if ($this->support->hasOnlyDigitalServices($servicesPayload)) {
            $validated['photographer_id'] = null;
        }
        app(\App\Services\Photographers\PhotographerServiceEligibility::class)->assertServices($servicesPayload,
            isset($validated['photographer_id']) ? (int) $validated['photographer_id'] : null);
        $travelGuard = app(\App\Services\Scheduling\ScheduleCommitGuard::class);
        $requestOnly = $userRole === 'client' || $validated['client_id'] == $user->id || $request->boolean('is_client_request');
        if ($requestOnly && ! empty($validated['schedule_adjustments'])) {
            throw ValidationException::withMessages(['schedule_adjustments' => 'Existing bookings can only move with a confirmed staff booking.']);
        }
        $travelPayload = app(\App\Services\Scheduling\WriteSchedulePlan::class)->services(
            $validated, $servicesPayload, $scheduledAt, $validated['photographer_id'] ?? null,
            $validated['timezone'] ?? null, 'create'
        );
        $overrideWorkingHours = filter_var($validated['working_hours_override'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($overrideWorkingHours) {
            abort_unless(! $requestOnly && $travelGuard->enabled()
                && app(\App\Services\Scheduling\WorkingHoursOverride::class)->eligible($travelPayload, null, $user),
                403, 'An authorized superadmin or sales rep must confirm this new booking outside working hours with scheduling checks enabled.');
        }
        $travelPrepared = $requestOnly ? ['enabled' => false] : $travelGuard->prepare($travelPayload, null, $user);
        $result = $travelGuard->commit($travelPrepared, fn () => DB::transaction(function () use ($validated, $user, $request, $client, $unitBooking, $multiUnit, $userRole, $scheduledAt, $servicesPayload, $overrideWorkingHours) {
            $pricingCalculation = $this->support->buildPricingCalculation(
                $servicesPayload,
                $client,
                $validated['state'] ?? null,
                $validated['tax_region'] ?? null,
                $validated['coupon_code'] ?? null
            );

            if (
                in_array($userRole, ['admin', 'superadmin', 'editing_manager', 'salesrep', 'sales_rep'], true)
                && array_key_exists('admin_adjusted_total_quote', $validated)
                && $validated['admin_adjusted_total_quote'] !== null
            ) {
                $pricingCalculation = $this->applyAdminAdjustedTotal(
                    $pricingCalculation,
                    (float) $validated['admin_adjusted_total_quote']
                );
            }

            $repId = $validated['rep_id'] ?? $this->support->getClientRep($validated['client_id']);

            $isClient = $userRole === 'client';
            $isClientSelfBooking = $validated['client_id'] == $user->id;
            $isClientRequestFlag = $request->input('is_client_request', false);

            Log::info('Shoot creation role check', [
                'user_id' => $user->id,
                'client_id' => $validated['client_id'],
                'user_role_raw' => $user->role,
                'user_role_normalized' => $userRole,
                'is_client' => $isClient,
                'is_admin_or_rep' => in_array($userRole, ['admin', 'superadmin', 'editing_manager', 'rep', 'salesrep']),
                'is_client_self_booking' => $isClientSelfBooking,
                'is_client_request_flag' => $isClientRequestFlag,
            ]);

            $treatAsClientRequest = $isClient || $isClientSelfBooking || $isClientRequestFlag;

            if ($treatAsClientRequest) {
                $initialStatus = Shoot::STATUS_REQUESTED;
                $workflowStatus = Shoot::STATUS_REQUESTED;
                $photographerId = $validated['photographer_id'] ?? null;
                Log::info('Client shoot - setting requested status', [
                    'status' => $initialStatus,
                    'photographer_id' => $photographerId,
                ]);
            } else {
                $initialStatus = 'hold_on';
                $workflowStatus = Shoot::STATUS_SCHEDULED;
                $photographerId = $validated['photographer_id'] ?? null;
            }

            // Only reinterpret naive wall-clocks when the request explicitly sends timezone.
            // Do NOT auto-apply the photographer profile timezone (keeps legacy UTC-naive
            // create payloads working). Z/offset timestamps stay absolute.
            $scheduleTimezone = trim((string) ($validated['timezone'] ?? ''));
            if ($scheduleTimezone !== '' && !empty($validated['scheduled_at'])) {
                $scheduledAt = $this->support->parseScheduleInstant($validated['scheduled_at'], $scheduleTimezone) ?? $scheduledAt;
            }

            // Admins/superadmins may pass skip_availability_check to suppress booking-CONFLICT
            // checks only; configured-hours bounds remain enforced (same contract as update).
            $isPrivilegedScheduler = in_array($userRole, ['admin', 'superadmin', 'editing_manager'], true);
            $skipConflictCheck = ! $overrideWorkingHours && (bool) ($validated['skip_availability_check'] ?? false);
            if ($skipConflictCheck && ! $isPrivilegedScheduler) {
                $skipConflictCheck = false;
            }

            if (!$unitBooking && !$treatAsClientRequest && $photographerId && $scheduledAt) {
                $carbonDate = \Carbon\Carbon::parse($scheduledAt);
                DB::table('shoots')
                    ->where('photographer_id', $photographerId)
                    ->whereDate('scheduled_at', $carbonDate->toDateString())
                    ->lockForUpdate()
                    ->get();

                $windows = app(\App\Services\Shoots\ShootDurationResolver::class)->windowsForServices(
                    $servicesPayload, null, $scheduledAt, $scheduleTimezone ?: null, (int) $photographerId
                );
                if ($servicesPayload === []) {
                    $windows[] = ['start' => \Carbon\Carbon::parse($scheduledAt),
                        'minutes' => app(\App\Services\Shoots\ShootDurationResolver::class)->defaultMinutes()];
                }
                foreach ($windows as $window) {
                    $this->support->assertWithinAvailabilityBounds(
                        $photographerId, $window['start'] ?? $scheduledAt, $window['minutes'],
                        null, $skipConflictCheck, $scheduleTimezone ?: null, $overrideWorkingHours
                    );
                }

            }

            if (!$treatAsClientRequest) {
                if ($unitBooking) {
                    foreach ($servicesPayload as $line) {
                        if (! empty($line['photographer_id']) && ! empty($line['scheduled_at'])) {
                            $lineTz = $scheduleTimezone !== '' ? $scheduleTimezone : null;
                            $lineAt = $lineTz
                                ? ($this->support->parseScheduleInstant($line['scheduled_at'], $lineTz) ?? new \DateTime($line['scheduled_at']))
                                : new \DateTime($line['scheduled_at']);
                            $this->support->assertWithinAvailabilityBounds(
                                (int) $line['photographer_id'],
                                $lineAt,
                                (int) $line['duration_minutes'],
                                null,
                                $skipConflictCheck,
                                $lineTz,
                                $overrideWorkingHours
                            );
                        }
                    }
                }
                $this->support->checkServiceItemPhotographerAvailability(
                    $servicesPayload, $photographerId, null,
                    $scheduleTimezone !== '' ? $scheduleTimezone : null,
                    $skipConflictCheck, $scheduledAt, $overrideWorkingHours
                );
            }

            // Zoned bookings store absolute UTC on service lines (parity with update/PATCH).
            // Flat rows were already converted to UTC/ISO above (early pass + ISO pass).
            // Do not re-parse those absolute instants as booking-local wall clocks.
            // Unit lines may still carry naive local input and still need local→UTC here.
            // Shoot scheduled_at is converted after deriving local date/time.
            if ($scheduleTimezone !== '') {
                $servicesPayload = array_map(function (array $service) use ($scheduleTimezone) {
                    if (! empty($service['scheduled_at'])) {
                        $raw = trim((string) $service['scheduled_at']);
                        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $raw)) {
                            // Already an absolute instant — persist UTC SQL only.
                            $service['scheduled_at'] = \Carbon\Carbon::parse($raw)->utc()->format('Y-m-d H:i:s');
                        } else {
                            $instant = $this->support->parseScheduleInstant($service['scheduled_at'], $scheduleTimezone);
                            if ($instant) {
                                $service['scheduled_at'] = \Carbon\Carbon::instance($instant)->utc()->format('Y-m-d H:i:s');
                            }
                        }
                    }

                    return $service;
                }, $servicesPayload);
            }

            $propertyDetailsPayload = is_array($validated['property_details'] ?? null)
                ? $validated['property_details']
                : [];
            $listingType = $validated['listing_type']
                ?? data_get($propertyDetailsPayload, 'listing_type')
                ?? data_get($propertyDetailsPayload, 'listingType')
                ?? 'for_sale';
            $propertyStatus = $validated['property_status']
                ?? data_get($propertyDetailsPayload, 'property_status')
                ?? data_get($propertyDetailsPayload, 'propertyStatus')
                ?? data_get($propertyDetailsPayload, 'status')
                ?? 'available';
            if (!in_array($listingType, ['for_sale', 'for_rent'], true)) {
                $listingType = 'for_sale';
            }
            if (!in_array($propertyStatus, ['available', 'coming_soon', 'pending', 'sold', 'rented'], true)) {
                $propertyStatus = 'available';
            }
            $autoPropertyTourLinks = array_filter([
                'property_mls' => $validated['mls_id']
                    ?? data_get($propertyDetailsPayload, 'mls_id')
                    ?? data_get($propertyDetailsPayload, 'mlsId'),
                'property_price' => data_get($propertyDetailsPayload, 'price'),
                'property_lot_size' => data_get($propertyDetailsPayload, 'lot_size')
                    ?? data_get($propertyDetailsPayload, 'lotSize'),
            ], static fn ($value) => $value !== null && $value !== '');
            $initialTourLinks = [];
            if (array_key_exists('tour_links', $validated) && is_array($validated['tour_links'])) {
                $initialTourLinks = $validated['tour_links'];
                unset($initialTourLinks['iguide_mls_source']);
                if (array_key_exists('iguide_mls', $initialTourLinks)) {
                    $initialTourLinks['iguide_mls_source'] = filled($initialTourLinks['iguide_mls'])
                        ? 'manual'
                        : null;
                }
            }
            if (!empty($autoPropertyTourLinks)) {
                $initialTourLinks = array_merge($autoPropertyTourLinks, $initialTourLinks);
            }

            $additionalWorkLineage = $this->resolveAdditionalWorkLineage($validated, $userRole);
            $shootType = $additionalWorkLineage
                ? Shoot::SHOOT_TYPE_STANDARD
                : $this->normalizeShootType($validated['shoot_type'] ?? null, $servicesPayload);
            $productStatus = $this->resolveProductStatus($servicesPayload, (float) $pricingCalculation['total_quote'], $validated['product_status'] ?? null);
            $isNoCharge = (float) $pricingCalculation['total_quote'] <= 0.01;
            $scheduleScope = app(ScheduleDateScopeService::class);
            $scheduledDate = $scheduledAt
                ? ($scheduleScope->localDateForScheduledAt($scheduledAt, $validated['timezone'] ?? null) ?? $scheduledAt->format('Y-m-d'))
                : null;
            $scheduledTime = $scheduledAt
                ? ($scheduleScope->localTimeForScheduledAt($scheduledAt, $validated['timezone'] ?? null) ?? $scheduledAt->format('H:i'))
                : ($validated['time'] ?? null);

            // Persist absolute UTC once local civil date/time are derived from the booking zone.
            if ($scheduleTimezone !== '' && $scheduledAt) {
                $scheduledAt = \Carbon\Carbon::instance($scheduledAt)->utc()->toDateTime();
            }

            $shoot = Shoot::create([
                'client_id' => $validated['client_id'],
                'rep_id' => $repId,
                'photographer_id' => $photographerId,
                'service_id' => $servicesPayload[0]['id'] ?? null,
                'address' => $additionalWorkLineage['property']['address'] ?? $validated['address'],
                'city' => $additionalWorkLineage['property']['city'] ?? $validated['city'],
                'state' => $additionalWorkLineage['property']['state'] ?? $validated['state'],
                'zip' => $additionalWorkLineage['property']['zip'] ?? $validated['zip'],
                'mls_id' => $validated['mls_id']
                    ?? data_get($propertyDetailsPayload, 'mls_id')
                    ?? data_get($propertyDetailsPayload, 'mlsId'),
                'listing_source' => $validated['listing_source'] ?? null,
                'property_details' => $validated['property_details'] ?? null,
                'listing_type' => $listingType,
                'property_status' => $propertyStatus,
                'tour_links' => !empty($initialTourLinks) ? $initialTourLinks : null,
                'scheduled_at' => $scheduledAt,
                'scheduled_date' => $scheduledDate,
                'time' => $scheduledTime,
                'timezone' => $scheduleTimezone !== '' ? $scheduleTimezone : null,
                'status' => $initialStatus,
                'workflow_status' => $workflowStatus,
                'base_quote' => $pricingCalculation['base_quote'],
                'discount_type' => $pricingCalculation['discount_type'],
                'discount_value' => $pricingCalculation['discount_value'],
                'discount_amount' => $pricingCalculation['discount_amount'],
                'tax_region' => $pricingCalculation['tax_region'],
                'tax_percent' => $pricingCalculation['tax_percent'],
                'tax_amount' => $pricingCalculation['tax_amount'],
                'total_quote' => $pricingCalculation['total_quote'],
                'bypass_paywall' => $isNoCharge || (bool) ($validated['bypass_paywall'] ?? false),
                'payment_status' => $isNoCharge ? 'paid' : 'unpaid',
                'shoot_type' => $shootType,
                'reshoot_of_shoot_id' => $additionalWorkLineage['parent_id'] ?? null,
                'root_shoot_id' => $additionalWorkLineage['root_id'] ?? null,
                'product_status' => $productStatus,
                'created_by' => $user->name,
                'updated_by' => $user->name,
                'package_name' => $validated['package_name'] ?? null,
                'expected_final_count' => $validated['expected_final_count'] ?? null,
                // Legacy shoot-wide bracket value. Still accepted so existing API
                // clients keep working, and read as the last fallback when a service
                // item has no bracket size of its own, but it is no longer the
                // source of truth: `attachServices` below snapshots the real value
                // onto each bracketed service item.
                'bracket_mode' => $validated['bracket_mode'] ?? null,
                // `expected_raw_count` is not stored. It is the sum over service
                // items of photo_count x that item's own bracket size, which one
                // shoot-wide multiplication cannot express once two services are
                // shot at different sizes, and a stored copy silently went stale
                // (it was 0 on every shoot in production because it was derived
                // from an expected_final_count that is never populated).
                'shoot_notes' => $validated['shoot_notes'] ?? null,
                'company_notes' => $validated['company_notes'] ?? null,
                'photographer_notes' => $validated['photographer_notes'] ?? null,
                'editor_notes' => $validated['editor_notes'] ?? null,
            ]);

            // Staff can switch off the client's standing editor notes for this one
            // shoot. Not mass-assignable, so no other write path can set it.
            if (($validated['standing_editor_notes_hidden'] ?? false)
                && app(\App\Services\Shoots\StandingEditorNoteService::class)->canManage($user)) {
                $shoot->forceFill(['standing_editor_notes_hidden' => true])->saveQuietly();
            }

            if ($operationId = $request->attributes->get('copilot_operation_id')) {
                // Server-owned operation ID: persisted in the booking transaction for crash reconciliation.
                $shoot->forceFill(['copilot_operation_id' => $operationId])->save();
            }

            if ($unitBooking) {
                $unitBooking['services'] = $servicesPayload;
                $multiUnit->persist($shoot, $unitBooking);
            } else {
                $this->support->attachServices($shoot, $servicesPayload);
            }
            if (collect($servicesPayload)->contains(fn (array $line) => ! empty($line['editor_id']))) {
                app(\App\Services\Shoots\ShootEditingAssignmentService::class)->syncLegacyShootEditor($shoot->fresh(['services.category']));
                $shoot->refresh();
            }

            // Services are authoritative once persisted, including requests.
            $derivedSchedule = app(\App\Services\Schedule\ShootScheduleFromServices::class)
                ->applyEarliestToShoot($shoot, $shoot->serviceItems()->get());
            if ($derivedSchedule) {
                $scheduledAt = $derivedSchedule;
                $shoot->save();
            }

            if (!empty($pricingCalculation['coupon_code']) && $pricingCalculation['coupon_discount_amount'] > 0) {
                $coupon = $this->support->resolveCoupon($pricingCalculation['coupon_code']);
                if ($coupon) {
                    $coupon->increment('current_uses');
                }
            }

            if ($scheduledAt && !$treatAsClientRequest) {
                try {
                    $this->invoiceService->generateForShoot($shoot);
                } catch (\Exception $e) {
                    Log::warning('Failed to auto-create invoice for shoot', [
                        'shoot_id' => $shoot->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->support->createNotes($shoot, $validated, $user);

            if (!$treatAsClientRequest && $scheduledAt) {
                $this->workflowService->schedule($shoot, $scheduledAt, $user);
            }

            $this->activityLogger->log(
                $shoot,
                $treatAsClientRequest ? 'shoot_requested' : 'shoot_created',
                [
                    'by' => $user->name,
                    'status' => $initialStatus,
                    'scheduled_at' => $scheduledAt ? \Carbon\Carbon::instance($scheduledAt)->toIso8601String() : null,
                ],
                $user
            );

            return new CreateShootResult($shoot, $treatAsClientRequest, $scheduledAt);
        }));

        $this->registerDeferredSideEffects($result, $validated['notify_client'] ?? null, $validated['notify_photographer'] ?? null);

        if (
            !$result->treatAsClientRequest
            && $result->scheduledAt !== null
            && $result->shoot->hasCubiCasaAutoOrderService()
        ) {
            // CubiCasa order creation is a post-booking side effect: it must run when the
            // booking is complete, but must NEVER block or fail the booking itself. On a
            // synchronous queue the dispatched job executes at destruct time, so a transient
            // CubiCasa failure (which the job throws to enable retries on a real queue) would
            // otherwise bubble up and 500 the booking after the shoot was already created.
            // Contain it here so the client always reaches the success page; on an async queue
            // the job is simply queued (no inline throw) and retries normally.
            try {
                $pending = CreateCubiCasaOrderJob::dispatch($result->shoot->id, 'booking')->afterCommit();
                // Force the PendingDispatch to resolve here (inside the try) so any synchronous
                // execution throw is caught rather than surfacing at end-of-scope destruct.
                unset($pending);
            } catch (\Throwable $e) {
                Log::warning('CubiCasa auto-create failed during booking; booking completed regardless.', [
                    'shoot_id' => $result->shoot->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // iGUIDE discovery is dispatched at booking time so a floor-plan shoot
        // does not sit idle until the next half-hourly reconciliation run. It
        // normally finds nothing on a brand-new address (the photographer has
        // not produced the iGuide yet) and the webhook delivers later; the value
        // here is the repeat-property case, where an iGuide for this address
        // already exists and can be attached immediately.
        //
        // This does NOT gate CubiCasa: we cannot prove at booking time that no
        // iGuide exists (the provider API cannot be searched by address), so
        // suppressing the CubiCasa order on a negative result could leave the
        // booking with no floor plan at all.
        if (!$result->treatAsClientRequest && $result->shoot->hasIguideEligibleService()) {
            try {
                $pending = SyncShootIguideJob::dispatch($result->shoot->id)->afterCommit();
                unset($pending);
            } catch (\Throwable $e) {
                Log::warning('iGUIDE discovery dispatch failed during booking; booking completed regardless.', [
                    'shoot_id' => $result->shoot->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->googleCalendarSyncDispatcher->dispatchShootSync($result->shoot->id);

        return $result;
    }

    protected function applyAdminAdjustedTotal(array $pricingCalculation, float $adjustedTotalQuote): array
    {
        $totalQuote = round(max($adjustedTotalQuote, 0), 2);
        $taxPercent = (float) ($pricingCalculation['tax_percent'] ?? 0);
        $baseQuote = $taxPercent > 0
            ? round($totalQuote / (1 + ($taxPercent / 100)), 2)
            : $totalQuote;
        $taxAmount = round($totalQuote - $baseQuote, 2);

        return array_merge($pricingCalculation, [
            'service_subtotal' => $baseQuote,
            'base_quote' => $baseQuote,
            'discount_type' => null,
            'discount_value' => null,
            'discount_amount' => 0.0,
            'discounted_subtotal' => $baseQuote,
            'tax_amount' => $taxAmount,
            'total_quote' => $totalQuote,
        ]);
    }

    /**
     * @return array{parent_id: int, root_id: int, property: array{address: ?string, city: ?string, state: ?string, zip: ?string}}|null
     */
    protected function resolveAdditionalWorkLineage(array $validated, string $userRole): ?array
    {
        $parentId = (int) ($validated['reshoot_parent_shoot_id'] ?? 0);
        if (! $parentId) {
            return null;
        }

        if (! in_array($userRole, ['admin', 'superadmin'], true)
            || ($validated['reshoot_classification'] ?? null) !== 'additional_work') {
            throw ValidationException::withMessages([
                'reshoot_parent_shoot_id' => ['Only an administrator can create billable additional work.'],
            ]);
        }

        $seen = [];
        $currentId = $parentId;
        $rootId = $parentId;
        $parent = null;
        while ($currentId) {
            if (isset($seen[$currentId])) {
                throw ValidationException::withMessages([
                    'reshoot_parent_shoot_id' => ['The selected reshoot lineage contains a cycle.'],
                ]);
            }

            $seen[$currentId] = true;
            $current = Shoot::query()->lockForUpdate()->find($currentId);
            if (! $current) {
                throw ValidationException::withMessages([
                    'reshoot_parent_shoot_id' => ['The selected parent shoot no longer exists.'],
                ]);
            }

            $parent ??= $current;

            $rootId = (int) $current->id;
            $currentId = (int) ($current->reshoot_of_shoot_id ?? 0);
        }

        if ((int) $parent->client_id !== (int) $validated['client_id']) {
            throw ValidationException::withMessages([
                'client_id' => ['Additional work must use the same client as its parent shoot.'],
            ]);
        }

        foreach (['address', 'city', 'state', 'zip'] as $field) {
            if ($this->normalizePropertyIdentity($validated[$field] ?? null)
                !== $this->normalizePropertyIdentity($parent->{$field})) {
                throw ValidationException::withMessages([
                    $field => ['Additional work must use the same property as its parent shoot.'],
                ]);
            }
        }

        return [
            'parent_id' => $parentId,
            'root_id' => $rootId,
            'property' => [
                'address' => $parent->address,
                'city' => $parent->city,
                'state' => $parent->state,
                'zip' => $parent->zip,
            ],
        ];
    }

    protected function normalizePropertyIdentity(mixed $value): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', trim((string) $value)));
    }

    protected function normalizeShootType(?string $shootType, array $servicesPayload): string
    {
        $shootType = $shootType ?: Shoot::SHOOT_TYPE_STANDARD;

        if (in_array($shootType, Shoot::INTERNAL_NO_CHARGE_SHOOT_TYPES, true)) {
            return $shootType;
        }

        return empty($servicesPayload) ? Shoot::SHOOT_TYPE_COMPLIMENTARY : Shoot::SHOOT_TYPE_STANDARD;
    }

    protected function resolveProductStatus(array $servicesPayload, float $totalQuote, ?string $requestedStatus): string
    {
        if (empty($servicesPayload)) {
            return Shoot::PRODUCT_STATUS_NO_PRODUCT;
        }

        if ($requestedStatus && in_array($requestedStatus, [
            Shoot::PRODUCT_STATUS_HAS_PRODUCT,
            Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT,
        ], true)) {
            return $requestedStatus;
        }

        return $totalQuote <= 0.01
            ? Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT
            : Shoot::PRODUCT_STATUS_HAS_PRODUCT;
    }

    protected function registerDeferredSideEffects(CreateShootResult $result, ?bool $notifyClient = null, ?bool $notifyPhotographer = null): void
    {
        ProcessCreatedShootSideEffectsJob::dispatch(
            $result->shoot->id,
            $result->treatAsClientRequest,
            $result->scheduledAt !== null,
            $notifyClient,
            $notifyPhotographer
        )->afterCommit();
    }
}
