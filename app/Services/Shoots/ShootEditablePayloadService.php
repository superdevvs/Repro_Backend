<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\Invoices\InvoiceAdjustmentService;
use App\Services\InvoiceService;
use App\Services\ShootActivityLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShootEditablePayloadService
{
    public function __construct(
        protected ShootMutationSupportService $support,
        protected InvoiceService $invoiceService,
        protected InvoiceAdjustmentService $invoiceAdjustments,
        protected ShootNotesCompatibilityService $notesCompatibility,
        protected ShootServiceChangeGuard $serviceChangeGuard,
        protected ShootServiceItemSupport $serviceItemSupport,
        protected ShootActivityLogger $activityLogger
    ) {}

    public function validationRules(): array
    {
        return array_merge(MultiUnitBookingService::rules(), \App\Services\Scheduling\DaySchedulePlan::rules(), [
            // Update-only: the removal guard checks actor and payment state for an empty selection.
            'service_lines' => 'sometimes|array|min:0|max:3000',
            'scheduled_date' => 'nullable|date',
            'expected_edit_version' => 'nullable|string|size:64',
            'scheduled_at' => 'nullable|date',
            'time' => 'nullable|string',
            'alternate_scheduled_date' => 'nullable|date',
            'alternate_time' => 'nullable|string',
            'alternate_scheduled_at' => 'nullable|date',
            'timezone' => 'nullable|string|timezone:all_with_bc',
            'services' => 'nullable|array',
            'service_change_intent' => ['nullable', Rule::in(['new_work', 'billing_correction'])],
            'services.*.id' => 'required_with:services|integer|distinct|exists:services,id',
            'services.*.price' => 'nullable|numeric|min:0',
            'services.*.quantity' => 'nullable|integer|min:1',
            'services.*.photographer_id' => 'nullable|integer|exists:users,id',
            'services.*.editor_id' => 'nullable|integer|exists:users,id',
            'services.*.scheduled_at' => 'nullable|date',
            'services.*.duration_minutes' => ['nullable', 'integer', 'min:0', 'max:300', new \App\Rules\ServiceDuration],
            'services.*.is_deliverable' => 'nullable|boolean',
            'service_items' => 'nullable|array',
            'service_items.*.service_id' => 'required_with:service_items|integer|distinct|exists:services,id',
            'service_items.*.price' => 'nullable|numeric|min:0',
            'service_items.*.quantity' => 'nullable|integer|min:1',
            'service_items.*.photographer_id' => 'nullable|integer|exists:users,id',
            'service_items.*.editor_id' => 'nullable|integer|exists:users,id',
            'service_items.*.scheduled_at' => 'nullable|date',
            'service_items.*.duration_minutes' => ['nullable', 'integer', 'min:0', 'max:300', new \App\Rules\ServiceDuration],
            'service_items.*.is_deliverable' => 'nullable|boolean',
            'service_items.*.workflow_status' => ['nullable', Rule::in(['pending', 'scheduled', 'in_progress', 'ready', 'delivered', 'cancelled'])],
            'service_items.*.delivery_status' => ['nullable', Rule::in(['not_started', 'ready', 'delivered', 'cancelled'])],
            'service_items.*.force_unlock_delivery' => 'nullable|boolean',
            'service_items.*.unlock_reason' => 'nullable|string|max:2000',
            'complimentary_service_options' => 'nullable|array',
            'complimentary_service_options.idempotency_key' => 'required_with:complimentary_service_options|uuid',
            'complimentary_service_options.reason_code' => [
                'required_with:complimentary_service_options',
                Rule::in(ComplimentaryReshootReasonPolicy::REASONS),
            ],
            'complimentary_service_options.reason_note' => [
                'nullable',
                'string',
                'max:2000',
                'required_if:complimentary_service_options.reason_code,'.ComplimentaryReshootReasonPolicy::OTHER,
            ],
            'complimentary_service_options.pay_photographer' => 'required_with:complimentary_service_options|boolean',
            'complimentary_service_options.pay_sales_rep' => 'required_with:complimentary_service_options|boolean',
            'complimentary_service_options.client_pays' => 'nullable|boolean',
            'complimentary_service_options.scheduled_at' => 'nullable|date',
            'complimentary_service_options.scheduled_date' => 'nullable|date',
            'complimentary_service_options.time' => 'nullable|string|max:40',
            'complimentary_service_options.timezone' => 'nullable|timezone:all_with_bc',
            'complimentary_service_options.photographer_id' => 'nullable|integer|exists:users,id',
            'complimentary_service_options.service_items' => 'required_with:complimentary_service_options|array|min:1',
            'complimentary_service_options.service_items.*.source_shoot_service_id' => 'required|integer|distinct|exists:shoot_service,id',
            'complimentary_service_options.service_items.*.service_id' => 'required|integer|distinct|exists:services,id',
            'complimentary_service_options.service_items.*.quantity' => 'nullable|integer|min:1|max:100',
            'complimentary_service_options.service_items.*.photographer_id' => 'nullable|integer|exists:users,id',
            'complimentary_service_options.service_items.*.scheduled_at' => 'nullable|date',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:2',
            'zip' => 'nullable|string|max:10',
            'travel_location_confirmed' => 'nullable|boolean',
            'force_save' => 'nullable|boolean',
            'working_hours_override' => 'nullable|boolean',
            'working_hours_override_confirmed' => 'nullable|boolean',
            'working_hours_override_confirmation_version' => 'nullable|string|size:64',
            'working_hours_override_reason' => 'nullable|string|max:500',
            'force_save_confirmed' => 'nullable|boolean',
            'force_save_confirmation_version' => 'nullable|string|size:64',
            'force_save_reason' => 'nullable|string|max:500',
            'travel_override' => 'nullable|boolean',
            'travel_override_confirmed' => 'nullable|boolean',
            'travel_override_confirmation_version' => 'nullable|string|size:64',
            'travel_override_reason' => 'nullable|string|max:500',
            'client_id' => 'nullable|exists:users,id',
            'photographer_id' => 'nullable|exists:users,id',
            'base_quote' => 'nullable|numeric|min:0',
            'discount_type' => 'nullable|string|in:fixed,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'total_quote' => 'nullable|numeric|min:0',
            'admin_adjusted_total_quote' => 'nullable|numeric|min:0',
            'confirm_service_detach' => 'nullable|boolean',
            'service_detach_confirmation_token' => 'nullable|string|size:64',
            'property_details' => 'nullable|array',
            'property_details.*' => 'nullable', // Keep existing lookup and access fields in validated partial updates.
            'property_details.property_type' => ['nullable', 'string', 'max:120', 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u'],
            'mls_image_width' => 'nullable|integer|min:1|max:10000',
            'bedrooms' => 'nullable|integer|min:0',
            'bathrooms' => 'nullable|numeric|min:0',
            'sqft' => 'nullable|integer|min:0',
            'tour_links' => 'nullable|array',
            'tour_links.*' => 'nullable',
            'iguide_property_id' => 'nullable|string|max:128',
            'iguide_work_order_id' => 'nullable|string|max:128',
            'listing_type' => 'nullable|string|in:for_sale,for_rent',
            'property_status' => 'nullable|string|in:available,coming_soon,pending,sold,rented',
            'is_featured' => 'nullable|boolean',
            'featured_homepage_title' => 'nullable|string|max:255',
            'featured_homepage_location' => 'nullable|string|max:255',
            'featured_homepage_subtitle' => 'nullable|string|max:255',
            'featured_homepage_cta_label' => 'nullable|string|max:80',
            'featured_homepage_cta_href' => 'nullable|string|max:255',
            'featured_homepage_images' => 'nullable|array|min:0|max:10',
            'featured_homepage_images.*.shoot_file_id' => 'required_with:featured_homepage_images|integer|exists:shoot_files,id',
            'featured_homepage_images.*.sort' => 'nullable|integer|min:1|max:999',
            'featured_homepage_images.*.sort_order' => 'nullable|integer|min:1|max:999',
            'featured_homepage_images.*.alt' => 'nullable|string|max:255',
            'featured_homepage_images.*.alt_text' => 'nullable|string|max:255',
            'featured_homepage_images.*.focal' => ['nullable', 'string', 'max:32', 'regex:/^\d{1,3}%\s+\d{1,3}%$/'],
            'featured_homepage_images.*.focal_point' => ['nullable', 'string', 'max:32', 'regex:/^\d{1,3}%\s+\d{1,3}%$/'],
            'shoot_notes' => 'nullable|string',
            'company_notes' => 'nullable|string',
            'photographer_notes' => 'nullable|string',
            'editor_notes' => 'nullable|string',
            'notify_client' => 'nullable|boolean',
            'notify_photographer' => 'nullable|boolean',
            'service_photographers' => 'nullable|array',
            'service_photographers.*.service_id' => 'required_with:service_photographers|integer',
            'service_photographers.*.photographer_id' => 'nullable|integer|exists:users,id',
            'shoot_type' => [
                'nullable',
                Rule::in([
                    Shoot::SHOOT_TYPE_STANDARD,
                    Shoot::SHOOT_TYPE_COMPLIMENTARY,
                    Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT,
                    Shoot::SHOOT_TYPE_SAMPLE_UPLOAD,
                    Shoot::SHOOT_TYPE_INTERNAL_TEST,
                    Shoot::SHOOT_TYPE_PRICING_PENDING,
                ]),
            ],
            'product_status' => [
                'nullable',
                Rule::in([
                    Shoot::PRODUCT_STATUS_HAS_PRODUCT,
                    Shoot::PRODUCT_STATUS_NO_PRODUCT,
                    Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT,
                ]),
            ],
        ]);
    }

    public function apply(Shoot $shoot, array $validated, ?User $actor = null): void
    {
        $validated = app(ActiveServiceEditGuard::class)->normalize($shoot, $validated);
        // UpdateShootAction stages a small set of workflow/listing attributes on
        // the caller model before handing off here. Carry those values onto the
        // locked row so a mixed details + service save is one atomic write and a
        // refresh cannot silently discard them.
        $pendingAttributes = $shoot->getDirty();

        $write = fn () => DB::transaction(function () use ($shoot, $validated, $actor, $pendingAttributes) {
            // SQLite ignores SELECT FOR UPDATE. Reserve the writer before any
            // snapshot reads so other writers wait instead of invalidating a
            // large unit edit between validation and its first real update.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('shoots')->where('id', $shoot->id)->update(['units_revision' => DB::raw('units_revision')]);
            }
            $lockedShoot = Shoot::query()
                ->with(['client', 'serviceItems.service'])
                ->lockForUpdate()
                ->findOrFail($shoot->id);

            $multiUnit = app(MultiUnitBookingService::class);
            $isMultiUnit = $multiUnit->handles($lockedShoot, $validated);
            $serviceChangeRequested = array_key_exists('services', $validated)
                || array_key_exists('service_items', $validated) || array_key_exists('service_lines', $validated);
            $hasAdjustedTotal = array_key_exists('admin_adjusted_total_quote', $validated)
                && $validated['admin_adjusted_total_quote'] !== null;
            $serviceDetachImpact = null;

            $this->assertComplimentaryReshootMutationAllowed($lockedShoot, $validated);

            if ($serviceChangeRequested) {
                $conflictingPricingFields = array_intersect(
                    ['base_quote', 'tax_amount', 'total_quote'],
                    array_keys($validated)
                );
                if (! empty($conflictingPricingFields)) {
                    throw ValidationException::withMessages([
                        'pricing' => [
                            'Service changes are priced by the server. Use admin_adjusted_total_quote for an intentional Admin override.',
                        ],
                    ]);
                }
            }

            if ($serviceChangeRequested && ! $actor) {
                throw ValidationException::withMessages([
                    'services' => ['An authenticated actor is required to change booked services.'],
                ]);
            }

            $deliveredCorrection = app(DeliveredSalesServicePlan::class)->applies($lockedShoot, $actor, $validated);
            $targetServices = $serviceChangeRequested ? $this->targetServicesFor($lockedShoot, $validated, $actor) : [];
            if ($serviceChangeRequested && (! $isMultiUnit || $deliveredCorrection
                || $this->serviceChangeGuard->removesAllocatedLine($lockedShoot, $targetServices))) {
                $serviceDetachImpact = $this->serviceChangeGuard->assertChangeAllowed(
                    $lockedShoot,
                    $targetServices,
                    $actor,
                    (bool) ($validated['confirm_service_detach'] ?? false),
                    $validated['service_detach_confirmation_token'] ?? null,
                    $hasAdjustedTotal
                        ? (float) $validated['admin_adjusted_total_quote']
                        : null,
                    $validated['state'] ?? $lockedShoot->state,
                    array_key_exists('state', $validated) ? null : ($lockedShoot->tax_region ?: null),
                    array_intersect_key($validated, array_flip(['discount_type', 'discount_value']))
                );
            }

            if (! empty($pendingAttributes)) {
                $lockedShoot->forceFill($pendingAttributes);
            }

            $removalAccounting = app(\App\Services\Invoices\UnpaidServiceRemovalAccounting::class);
            $accountingBefore = $serviceChangeRequested ? $removalAccounting->snapshot($lockedShoot) : null;
            if ($accountingBefore !== null) {
                $removalAccounting->preserveEditorPayouts($lockedShoot, $accountingBefore,
                    $this->targetServicesFor($lockedShoot, $validated, $actor));
            }
            $this->applyWithinTransaction($lockedShoot, $validated, $actor,
                array_column($serviceDetachImpact['removed_services'] ?? [], 'shoot_service_id'));
            if ($accountingBefore !== null) {
                $removalAccounting->reconcile($lockedShoot->fresh(), $accountingBefore, $actor);
            }

            if ($serviceDetachImpact !== null) {
                $this->activityLogger->log($lockedShoot, 'shoot_services_detached', [
                    'by' => $actor->name,
                    'service_detach_impact' => $serviceDetachImpact,
                    'suppress_notifications' => true,
                ], $actor);
            }
        });
        // A savepoint rollback cannot discard SQLite's outer read snapshot.
        // Let the owner of an existing transaction retry the entire write.
        if (DB::transactionLevel() > 0) {
            $write();
        } else {
            \App\Support\LockedWrite::run($write, 'multi-unit-shoot-update');
        }

        // Keep the caller's model instance aligned with the row that was
        // mutated under lock (approval and update actions continue using it).
        $shoot->refresh();
    }

    protected function applyWithinTransaction(Shoot $shoot, array $validated, ?User $actor = null, array $confirmedRemovalIds = []): void
    {
        app(ActiveVideoLinkOutput::class)->ensureBaseline($shoot);
        $shoot->loadMissing('services');

        if (($validated['shoot_type'] ?? null) === Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT
            && ! $shoot->isComplimentaryReshoot()) {
            throw ValidationException::withMessages([
                'shoot_type' => ['Create complimentary reshoots from the dedicated reshoot action so lineage and compensation decisions are recorded.'],
            ]);
        }

        if ($shoot->isInternalTestShoot() && array_key_exists('shoot_type', $validated)
            && $validated['shoot_type'] !== Shoot::SHOOT_TYPE_INTERNAL_TEST) {
            throw ValidationException::withMessages([
                'shoot_type' => ['Internal test shoots cannot be converted into customer bookings.'],
            ]);
        }

        $this->assertComplimentaryReshootMutationAllowed($shoot, $validated);

        $noteFields = ['shoot_notes', 'company_notes', 'photographer_notes', 'editor_notes'];
        $previousNotes = [];
        foreach ($noteFields as $field) {
            if (array_key_exists($field, $validated)) {
                $previousNotes[$field] = $shoot->{$field};
            }
        }

        $invoiceNeedsRefresh = false;
        $isMultiUnit = app(MultiUnitBookingService::class)->handles($shoot, $validated);
        $serviceChangeRequested = array_key_exists('services', $validated)
            || array_key_exists('service_items', $validated) || array_key_exists('service_lines', $validated);
        $deliveredCorrection = app(DeliveredSalesServicePlan::class)->applies($shoot, $actor, $validated);
        $discountChangeRequested = array_key_exists('discount_type', $validated)
            || array_key_exists('discount_value', $validated);
        $hasAdjustedTotal = array_key_exists('admin_adjusted_total_quote', $validated)
            && $validated['admin_adjusted_total_quote'] !== null;
        $previousProductStatus = (string) ($shoot->product_status ?? Shoot::PRODUCT_STATUS_HAS_PRODUCT);
        $previousBypassPaywall = (bool) $shoot->bypass_paywall;
        $paymentFieldsProvided = ! $serviceChangeRequested && (array_key_exists('base_quote', $validated)
            || array_key_exists('discount_type', $validated)
            || array_key_exists('discount_value', $validated)
            || array_key_exists('discount_amount', $validated)
            || array_key_exists('tax_amount', $validated)
            || array_key_exists('total_quote', $validated));
        $targetClientId = (int) ($validated['client_id'] ?? $shoot->client_id);
        $targetServices = $this->targetServicesFor($shoot, $validated, $actor);

        if (! $deliveredCorrection && ($serviceChangeRequested || array_key_exists('photographer_id', $validated))
            && $this->support->hasOnlyDigitalServices($targetServices)) {
            $validated['photographer_id'] = null;
        }
        $mainPhotographerChanged = array_key_exists('photographer_id', $validated)
            && (int) $validated['photographer_id'] !== (int) $shoot->photographer_id;

        $this->support->ensureClientCanBookServices($targetClientId, $targetServices, $shoot, $actor);

        if (array_key_exists('scheduled_at', $validated) && $validated['scheduled_at']) {
            $shoot->scheduled_at = new \DateTime($validated['scheduled_at']);
        }
        if (array_key_exists('scheduled_date', $validated)) {
            $shoot->scheduled_date = $validated['scheduled_date'];
        }
        if (array_key_exists('time', $validated)) {
            $shoot->time = $validated['time'];
        }
        if (array_key_exists('timezone', $validated)) {
            $shoot->timezone = $validated['timezone'];
        }

        // Persist the shoot-level alternate schedule. Touches no service pivots (Req 3.2).
        $altDateProvided = array_key_exists('alternate_scheduled_date', $validated);
        $altTimeProvided = array_key_exists('alternate_time', $validated);
        $altAtProvided = array_key_exists('alternate_scheduled_at', $validated);

        if ($altDateProvided) {
            $shoot->alternate_scheduled_date = $validated['alternate_scheduled_date'] ?: null;
        }
        if ($altTimeProvided) {
            $shoot->alternate_time = $validated['alternate_time'] ?: null;
        }
        if ($altAtProvided && $validated['alternate_scheduled_at']) {
            $shoot->alternate_scheduled_at = new \DateTime($validated['alternate_scheduled_at']);
        } elseif ($altDateProvided || $altTimeProvided) {
            // Derive from date+time; null time => null scheduled_at (mirrors resolveSchedule).
            $date = $shoot->alternate_scheduled_date
                ? $shoot->alternate_scheduled_date->toDateString()
                : null;
            $time = $shoot->alternate_time;
            $shoot->alternate_scheduled_at = ($date && $time)
                ? Carbon::parse("{$date} {$time}")
                : null;
        }

        if ($deliveredCorrection) {
            app(DeliveredSalesServicePlan::class)->persist($shoot, $targetServices);
            $invoiceNeedsRefresh = true;
        } elseif ($isMultiUnit && (array_key_exists('units', $validated) || array_key_exists('service_lines', $validated))) {
            $prepared = app(MultiUnitBookingService::class)->prepare($shoot, $validated, $actor);
            app(MultiUnitBookingService::class)->persist($shoot, $prepared, $confirmedRemovalIds);
            $shoot->service_id = $targetServices[0]['id'] ?? null;
            $invoiceNeedsRefresh = true;
        } elseif (! $isMultiUnit && (
            array_key_exists('services', $validated)
            || array_key_exists('service_items', $validated)
            || array_key_exists('service_photographers', $validated)
        )) {
            $this->support->attachServices($shoot, $targetServices,
                isset($validated['photographer_id']) ? (int) $validated['photographer_id'] : null);
            $shoot->service_id = collect($targetServices)
                ->map(fn (array $service) => (int) ($service['id'] ?? $service['service_id'] ?? 0))
                ->filter()
                ->first();
            $invoiceNeedsRefresh = array_key_exists('services', $validated) || array_key_exists('service_items', $validated);
        } elseif ($mainPhotographerChanged) {
            $this->support->persistResolvedPhotographerAssignments($shoot, $targetServices, $actor);
        }
        if ($serviceChangeRequested) app(ActiveVideoLinkOutput::class)->ensureBaseline($shoot);

        if (array_key_exists('address', $validated)) {
            $shoot->address = $validated['address'] ?? '';
        }
        if (array_key_exists('city', $validated)) {
            $shoot->city = $validated['city'] ?? '';
        }
        if (array_key_exists('state', $validated)) {
            $shoot->state = $validated['state'] ?? '';
        }
        if (array_key_exists('zip', $validated)) {
            $shoot->zip = $validated['zip'] ?? '';
        }
        if (array_key_exists('client_id', $validated)) {
            $shoot->client_id = $validated['client_id'];
        }
        if (array_key_exists('photographer_id', $validated)) {
            $shoot->photographer_id = $validated['photographer_id'];
        }
        if (array_key_exists('mls_image_width', $validated)) {
            $shoot->mls_image_width = $validated['mls_image_width'];
        }
        if (! $serviceChangeRequested && array_key_exists('base_quote', $validated)) {
            $shoot->base_quote = $validated['base_quote'];
        }
        if (! $serviceChangeRequested && array_key_exists('tax_amount', $validated)) {
            $shoot->tax_amount = $validated['tax_amount'];
        }
        if (! $serviceChangeRequested && array_key_exists('total_quote', $validated)) {
            $shoot->total_quote = $validated['total_quote'];
        }
        if (array_key_exists('shoot_type', $validated)) {
            $shoot->shoot_type = $validated['shoot_type'] ?: Shoot::SHOOT_TYPE_STANDARD;
        }
        if (array_key_exists('product_status', $validated)) {
            $shoot->product_status = $validated['product_status'] ?: Shoot::PRODUCT_STATUS_HAS_PRODUCT;
        }
        if (array_key_exists('discount_type', $validated)) {
            $shoot->discount_type = $validated['discount_type'];
        }
        if (array_key_exists('discount_value', $validated)) {
            $shoot->discount_value = $validated['discount_value'];
        }
        if (! $serviceChangeRequested && array_key_exists('discount_amount', $validated)) {
            $shoot->discount_amount = $validated['discount_amount'];
        }
        if ($paymentFieldsProvided) {
            $invoiceNeedsRefresh = true;
        }

        $shouldRecalculatePricing = $serviceChangeRequested
            || $discountChangeRequested
            || $hasAdjustedTotal
            || (! $paymentFieldsProvided && (
                array_key_exists('client_id', $validated)
                || array_key_exists('state', $validated)
            ));

        $serviceSubtotal = $this->support->calculateBaseQuote($targetServices);

        if ($shouldRecalculatePricing) {
            $taxRegion = array_key_exists('state', $validated)
                ? null
                : ($shoot->tax_region ?: null);
            $pricingCalculation = ($serviceChangeRequested || $discountChangeRequested)
                ? $this->support->buildPricingCalculationForExistingShoot(
                    $targetServices,
                    $shoot,
                    $validated['state'] ?? $shoot->state ?? null,
                    $taxRegion
                )
                : $this->support->buildPricingCalculation(
                    $targetServices,
                    User::find($targetClientId),
                    $validated['state'] ?? $shoot->state ?? null,
                    $taxRegion
                );
            $serviceSubtotal = (float) $pricingCalculation['service_subtotal'];
            $billableAdjustments = (float) $this->invoiceAdjustments
                ->billableItemsForShoot($shoot)
                ->sum(fn ($item) => (float) $item->total_amount);

            if ($hasAdjustedTotal) {
                $normalizedRole = strtolower((string) ($actor?->role ?? ''));
                if (! app(ShootManagementAccess::class)->canAdjustPricing($actor)) {
                    throw ValidationException::withMessages([
                        'admin_adjusted_total_quote' => ['You do not have permission to adjust shoot pricing.'],
                    ]);
                }

                $adjustedTotal = round((float) $validated['admin_adjusted_total_quote'], 2);
                if ($adjustedTotal + 0.001 < $billableAdjustments) {
                    throw ValidationException::withMessages([
                        'admin_adjusted_total_quote' => ['Adjusted total cannot be lower than retained billable invoice adjustments.'],
                    ]);
                }

                $taxInclusiveServiceTotal = round(max($adjustedTotal - $billableAdjustments, 0), 2);
                $taxPercent = (float) ($pricingCalculation['tax_percent'] ?? 0);
                $baseQuote = $taxPercent > 0
                    ? round($taxInclusiveServiceTotal / (1 + ($taxPercent / 100)), 2)
                    : $taxInclusiveServiceTotal;

                $shoot->base_quote = $baseQuote;
                $shoot->discount_type = null;
                $shoot->discount_value = null;
                $shoot->discount_amount = 0;
                $shoot->tax_region = $pricingCalculation['tax_region'];
                $shoot->tax_percent = $taxPercent;
                $shoot->tax_amount = round($taxInclusiveServiceTotal - $baseQuote, 2);
                $shoot->total_quote = $adjustedTotal;
            } else {
                $shoot->base_quote = $pricingCalculation['base_quote'];
                $shoot->discount_type = $pricingCalculation['discount_type'];
                $shoot->discount_value = $pricingCalculation['discount_value'];
                $shoot->discount_amount = $pricingCalculation['discount_amount'];
                $shoot->tax_region = $pricingCalculation['tax_region'];
                $shoot->tax_percent = $pricingCalculation['tax_percent'];
                $shoot->tax_amount = $pricingCalculation['tax_amount'];
                $shoot->total_quote = round($pricingCalculation['total_quote'] + $billableAdjustments, 2);
            }

            // Retained credits must stay reversible. Clipping the payable at
            // zero would lose part of a credit and inflate the total if that
            // adjustment is later removed. Preserve the invoice's pre-tax
            // subtotal as well as its tax-inclusive total.
            if (round((float) $shoot->base_quote + $billableAdjustments, 2) < 0
                || (float) $shoot->total_quote < 0) {
                throw ValidationException::withMessages([
                    'pricing' => ['The retained invoice discount exceeds the recalculated subtotal. Reduce or remove the invoice discount before lowering this shoot price.'],
                ]);
            }

            $invoiceNeedsRefresh = true;
        }

        if ($serviceChangeRequested || $shouldRecalculatePricing || $paymentFieldsProvided) {
            $hasServices = count($targetServices) > 0;
            if (! $hasServices) {
                $shoot->product_status = Shoot::PRODUCT_STATUS_NO_PRODUCT;
            } elseif ($serviceSubtotal <= 0.01) {
                $shoot->product_status = Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT;
            } elseif (! array_key_exists('product_status', $validated)) {
                $shoot->product_status = Shoot::PRODUCT_STATUS_HAS_PRODUCT;
            }

            if ((float) ($shoot->total_quote ?? 0) <= 0.01) {
                // syncPaymentStatusFromRecords below owns the transition and its
                // post-payment notifications after the edited quote is saved.
                $shoot->bypass_paywall = true;
            } elseif ($previousBypassPaywall && in_array($previousProductStatus, [
                Shoot::PRODUCT_STATUS_NO_PRODUCT,
                Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT,
            ], true)) {
                $shoot->bypass_paywall = false;
            }
        }

        $propertyDetails = $shoot->property_details ?? [];
        if (is_string($propertyDetails)) {
            $propertyDetails = json_decode($propertyDetails, true) ?? [];
        }
        $previousPropertyDetails = $propertyDetails;

        $propertyDetailsUpdated = false;
        $metadataOnly = false;
        if (array_key_exists('property_details', $validated) && is_array($validated['property_details'])) {
            $propertyDetails = array_merge($propertyDetails, $validated['property_details']);
            $propertyDetailsUpdated = true;
        }
        if (array_key_exists('bedrooms', $validated)) {
            $propertyDetails['bedrooms'] = $validated['bedrooms'];
            $propertyDetails['beds'] = $validated['bedrooms'];
            $propertyDetailsUpdated = true;
        }
        if (array_key_exists('bathrooms', $validated)) {
            $propertyDetails['bathrooms'] = $validated['bathrooms'];
            $propertyDetails['baths'] = $validated['bathrooms'];
            $propertyDetailsUpdated = true;
        }
        if (array_key_exists('sqft', $validated)) {
            $propertyDetails['sqft'] = $validated['sqft'];
            $propertyDetails['squareFeet'] = $validated['sqft'];
            $propertyDetailsUpdated = true;
        }

        if ($propertyDetailsUpdated) {
            $changedPropertyKeys = array_keys(array_filter(
                $propertyDetails,
                static fn ($value, $key) => ! array_key_exists($key, $previousPropertyDetails)
                    || $previousPropertyDetails[$key] !== $value,
                ARRAY_FILTER_USE_BOTH
            ));
            $metadataOnly = array_diff($changedPropertyKeys, ShootPropertyTypeCorrection::METADATA_KEYS) === [];
            $shoot->property_details = $propertyDetails;
            // Correcting property type or year built must leave paid charges and tour overrides intact.
            if (! $metadataOnly) {
                $shoot->mls_id = $validated['mls_id']
                    ?? data_get($propertyDetails, 'mls_id')
                    ?? data_get($propertyDetails, 'mlsId')
                    ?? $shoot->mls_id;
                $invoiceNeedsRefresh = true;
            }
        }

        if (array_key_exists('listing_type', $validated)) {
            $shoot->listing_type = $validated['listing_type'];
        }
        if (array_key_exists('iguide_property_id', $validated)) {
            $value = $validated['iguide_property_id'];
            $shoot->iguide_property_id = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
        if (array_key_exists('iguide_work_order_id', $validated)) {
            $value = $validated['iguide_work_order_id'];
            $shoot->iguide_work_order_id = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
        if (array_key_exists('property_status', $validated)) {
            $shoot->property_status = $validated['property_status'];
        }
        if (array_key_exists('is_featured', $validated)) {
            $nextFeaturedState = (bool) $validated['is_featured'];
            $shoot->is_featured = $nextFeaturedState;
        }

        foreach ([
            'featured_homepage_title',
            'featured_homepage_location',
            'featured_homepage_subtitle',
            'featured_homepage_cta_label',
            'featured_homepage_cta_href',
        ] as $featuredField) {
            if (array_key_exists($featuredField, $validated)) {
                $value = $validated[$featuredField];
                $shoot->{$featuredField} = is_string($value) && trim($value) !== '' ? trim($value) : null;
            }
        }

        $autoPropertyTourLinks = [];
        if ($propertyDetailsUpdated && ! $metadataOnly) {
            $autoPropertyTourLinks = array_filter([
                'property_mls' => $validated['mls_id']
                    ?? data_get($propertyDetails, 'mls_id')
                    ?? data_get($propertyDetails, 'mlsId'),
                'property_price' => data_get($propertyDetails, 'price'),
                'property_lot_size' => data_get($propertyDetails, 'lot_size')
                    ?? data_get($propertyDetails, 'lotSize'),
            ], static fn ($value) => $value !== null && $value !== '');
        }

        if (! empty($autoPropertyTourLinks)) {
            $currentTourLinks = $shoot->tour_links ?? [];
            if (is_string($currentTourLinks)) {
                $currentTourLinks = json_decode($currentTourLinks, true) ?? [];
            }
            $shoot->tour_links = array_merge($currentTourLinks, $autoPropertyTourLinks);
        }

        if (array_key_exists('tour_links', $validated) && is_array($validated['tour_links'])) {
            $currentTourLinks = $shoot->tour_links ?? [];
            if (is_string($currentTourLinks)) {
                $currentTourLinks = json_decode($currentTourLinks, true) ?? [];
            }
            $submittedTourLinks = Arr::except($validated['tour_links'], PublicTourVisibility::KEYS);
            // Provenance is server-owned. Entering a URL in the dedicated MLS
            // slot is an explicit admin attestation that it is the unbranded
            // destination; callers cannot forge provider provenance separately.
            unset($submittedTourLinks['iguide_mls_source']);
            if (array_key_exists('iguide_mls', $submittedTourLinks)) {
                $submittedTourLinks['iguide_mls_source'] = filled($submittedTourLinks['iguide_mls'])
                    ? 'manual'
                    : null;
            }
            $shoot->tour_links = array_merge($currentTourLinks, $submittedTourLinks);
        }

        if (array_key_exists('shoot_notes', $validated)) {
            $shoot->shoot_notes = $validated['shoot_notes'];
        }
        if (array_key_exists('company_notes', $validated)) {
            $shoot->company_notes = $validated['company_notes'];
        }
        if (array_key_exists('photographer_notes', $validated)) {
            $shoot->photographer_notes = $validated['photographer_notes'];
        }
        if (array_key_exists('editor_notes', $validated)) {
            $shoot->editor_notes = $validated['editor_notes'];
        }

        DB::transaction(function () use ($shoot, $validated, $actor, $previousNotes) {
            if (collect(['photographer_id', 'services', 'service_items', 'service_lines', 'service_photographers'])
                ->contains(fn (string $field) => array_key_exists($field, $validated))) {
                app(ShootPhotographerAssignmentService::class)->reconcileHeader($shoot);
            }
            $shoot->save();

            foreach ($previousNotes as $field => $previousContent) {
                $this->notesCompatibility->syncScalarField(
                    $shoot,
                    $field,
                    $shoot->{$field},
                    $actor,
                    $previousContent
                );
            }

            if (array_key_exists('featured_homepage_images', $validated)) {
                $this->syncFeaturedHomepageImages($shoot, $validated['featured_homepage_images'] ?? []);
            }
        });

        if ($serviceChangeRequested) {
            $this->serviceItemSupport->reconcileAllocationsAfterServiceChange($shoot->fresh(), $deliveredCorrection || $shoot->active_work_started_at !== null
                || collect($targetServices)->contains(fn ($row) => ! empty($row['replaces_shoot_service_id'])));
        }

        if ($shouldRecalculatePricing || $paymentFieldsProvided) {
            $shoot->refresh();
            $shoot->syncPaymentStatusFromRecords(null, ! $deliveredCorrection);
        }

        if ($invoiceNeedsRefresh) {
            $this->invoiceService->refreshClientInvoicesForShoot($shoot->fresh(), $deliveredCorrection || $shoot->active_work_started_at !== null
                || collect($targetServices)->contains(fn ($row) => ! empty($row['replaces_shoot_service_id'])));
        }

        $editorChangeRequested = collect(['services', 'service_items', 'service_lines'])
            ->contains(fn (string $field) => collect($validated[$field] ?? [])->contains(fn (array $line) => array_key_exists('editor_id', $line)));
        if ($editorChangeRequested) {
            app(ShootEditingAssignmentService::class)->syncLegacyShootEditor($shoot->fresh(['services.category']));
        }

        $shoot->refresh();
        app(ActiveVideoLinkOutput::class)->recordChangedLinks($shoot);
        app(ShootActiveWorkLifecycle::class)->reconcile($shoot);
    }

    /** Snapshot the selected Media hero under the approval transaction's shoot lock.
     * Later client curation must not silently change the marketing selection.
     */
    public function saveMissingFeaturedCover(Shoot $shoot): void
    {
        if (! $shoot->is_featured || $shoot->is_private_listing || $shoot->is_listing_hidden
            || ! in_array($shoot->workflow_status ?: $shoot->status, [Shoot::STATUS_READY, Shoot::STATUS_DELIVERED], true)
            || $shoot->featuredHomepageImages()->exists()) {
            return;
        }

        $heroes = $shoot->files()->where('is_cover', true)->limit(2)->lockForUpdate()->get();
        $hero = $heroes->first();
        if ($heroes->count() !== 1 || $hero->isExtra() || data_get($hero->metadata, 'reference_only')
            || in_array(strtolower((string) $hero->media_type), ['reference', 'additional'], true)
            || ! app(ShootAuthorizationSupport::class)->isClientHeroEligibleFile($hero)
            || ! app(\App\Services\FeaturedShootPayloadService::class)->isUsableImage($hero)
            || ! app(ShootClientReleaseAccessService::class)->allowsClientPreview($shoot, $hero)
            || ! app(PublicTourImage::class)->canPublishFile($hero, $shoot)) {
            return;
        }

        // Only expose a browser rendition automatically. Never pick another photo
        // or publish an original merely because the gallery has no saved images.
        $web = $hero->web_path ?: $hero->thumbnail_path;
        if (blank($web)) {
            return;
        }

        $shoot->featuredHomepageImages()->create([
            'shoot_file_id' => $hero->id,
            'sort_order' => 1,
            'alt_text' => $shoot->featured_homepage_title ?: $shoot->address,
            'focal_point' => '50% 50%',
            'variant_640_path' => $hero->thumbnail_path ?: $web,
            'variant_1280_path' => $web,
            'variant_1920_path' => $web,
        ]);
    }

    protected function syncFeaturedHomepageImages(Shoot $shoot, array $images): void
    {
        $normalizedImages = collect($images)
            ->map(function (array $image, int $index) {
                $sort = $image['sort'] ?? $image['sort_order'] ?? ($index + 1);

                return [
                    'shoot_file_id' => (int) $image['shoot_file_id'],
                    'sort_order' => (int) $sort,
                    'alt_text' => isset($image['alt']) && trim((string) $image['alt']) !== ''
                        ? trim((string) $image['alt'])
                        : (isset($image['alt_text']) && trim((string) $image['alt_text']) !== ''
                            ? trim((string) $image['alt_text'])
                            : null),
                    'focal_point' => trim((string) ($image['focal'] ?? $image['focal_point'] ?? '50% 50%')) ?: '50% 50%',
                ];
            })
            ->unique('shoot_file_id')
            ->sortBy('sort_order')
            ->values();

        $fileIds = $normalizedImages->pluck('shoot_file_id')->all();
        $files = $shoot->files()
            ->whereIn('id', $fileIds)
            ->get()
            ->keyBy('id');
        $payloadService = app(\App\Services\FeaturedShootPayloadService::class);

        // Validate the whole selection before replacing anything. Silently
        // dropping an ineligible cover reported success but erased the gallery.
        foreach ($normalizedImages as $index => $image) {
            if (! $payloadService->isUsableImage($files->get($image['shoot_file_id']))) {
                throw ValidationException::withMessages([
                    "featured_homepage_images.{$index}.shoot_file_id" =>
                        'Choose a visible, completed or verified image from this shoot that is cleared for delivery.',
                ]);
            }
        }

        $shoot->featuredHomepageImages()->delete();

        $normalizedImages
            ->values()
            ->each(function (array $image, int $index) use ($shoot, $files) {
                $file = $files->get($image['shoot_file_id']);
                $metadata = is_array($file?->metadata) ? $file->metadata : [];

                $shoot->featuredHomepageImages()->create([
                    'shoot_file_id' => $image['shoot_file_id'],
                    'sort_order' => $index + 1,
                    'alt_text' => $image['alt_text'],
                    'focal_point' => $image['focal_point'],
                    'variant_640_path' => $file?->thumbnail_path ?: $file?->web_path ?: $file?->path ?: $file?->storage_path,
                    'variant_1280_path' => $file?->web_path ?: $file?->thumbnail_path ?: $file?->path ?: $file?->storage_path,
                    'variant_1920_path' => $file?->storage_path ?: $file?->path ?: $file?->web_path ?: $file?->thumbnail_path,
                    'width' => isset($metadata['width']) && is_numeric($metadata['width']) ? (int) $metadata['width'] : null,
                    'height' => isset($metadata['height']) && is_numeric($metadata['height']) ? (int) $metadata['height'] : null,
                ]);
            });
    }

    public function targetServicesFor(Shoot $shoot, array $validated, ?User $actor = null): array
    {
        if (app(DeliveredSalesServicePlan::class)->applies($shoot, $actor, $validated)) {
            return app(DeliveredSalesServicePlan::class)->services($shoot, $validated, $actor);
        }
        $multiUnit = app(MultiUnitBookingService::class);
        if ($multiUnit->handles($shoot, $validated)) {
            return $multiUnit->prepare($shoot, $validated, $actor)['services'];
        }
        $shoot->loadMissing(['services', 'serviceItems']);

        $targetServices = array_key_exists('services', $validated)
            ? $validated['services']
            : $shoot->services->map(fn ($service) => [
                'id' => $service->id,
                'price' => $service->pivot?->price,
                'quantity' => $service->pivot?->quantity ?? 1,
                'photographer_id' => $service->pivot?->photographer_id,
                'editor_id' => $service->pivot?->editor_id,
                'scheduled_at' => $service->pivot?->scheduled_at,
                'duration_minutes' => $service->pivot?->duration_minutes,
                'workflow_status' => $service->pivot?->workflow_status,
                'delivery_status' => $service->pivot?->delivery_status,
                'is_deliverable' => $service->pivot?->is_deliverable,
            ])->values()->all();

        $merged = $this->support->mergeServiceItemPayload(
            $targetServices,
            $validated['service_items'] ?? null,
            $validated['service_photographers'] ?? null,
            $validated['scheduled_at'] ?? $shoot->scheduled_at,
            true
        );

        $canOverrideLinePrice = in_array(
            strtolower(trim((string) ($actor?->role ?? ''))),
            ['admin', 'superadmin', 'super_admin'],
            true
        );
        $currentItems = $shoot->serviceItems->keyBy(fn ($item) => (int) $item->service_id);
        $serviceModels = \App\Models\Service::with('category')
            ->whereIn('id', collect($merged)->pluck('id')->filter()->unique()->all())
            ->get()
            ->keyBy(fn ($service) => (int) $service->id);
        $currentPropertyDetails = is_array($shoot->property_details) ? $shoot->property_details : [];
        $propertyDetails = is_array($validated['property_details'] ?? null)
            ? array_merge($currentPropertyDetails, $validated['property_details'])
            : $currentPropertyDetails;
        $sqftValue = $validated['sqft']
            ?? data_get($propertyDetails, 'sqft')
            ?? data_get($propertyDetails, 'squareFeet')
            ?? data_get($propertyDetails, 'square_feet');
        $sqft = is_numeric($sqftValue) ? (int) $sqftValue : null;

        $rows = collect($merged)->map(function (array $service, int $index) use (
            $canOverrideLinePrice,
            $currentItems,
            $serviceModels,
            $sqftValue,
            $sqft
        ) {
            $serviceId = (int) ($service['id'] ?? 0);
            $currentItem = $currentItems->get($serviceId);
            $serviceModel = $serviceModels->get($serviceId);
            if ($serviceModel?->isDigitalEnhancement()) {
                $service['photographer_id'] = null;
                $service['duration_minutes'] = 0;
            }
            $submittedPrice = $service['price'] ?? null;
            $service['duration_minutes'] = $service['duration_minutes']
                ?? ($currentItem
                    ? app(ShootDurationResolver::class)->forServiceItem($currentItem)
                    : app(ShootDurationResolver::class)->forService($serviceModel, $sqft));
            if ($currentItem) {
                $service['created_at'] = $currentItem->created_at;
                $service['_booked_financial_only'] = app(FinancialServiceClassification::class)->isFinancialOnly($currentItem);
            } else {
                unset($service['_booked_financial_only']);
            }

            if (! $currentItem && $serviceModel?->usesAreaPricing()) {
                $service['price'] = $serviceModel->getPriceForSqft($sqftValue);
            } elseif (! $canOverrideLinePrice || $submittedPrice === null) {
                $service['price'] = $currentItem?->price
                    ?? $serviceModel?->getPriceForSqft($sqft)
                    ?? 0;
            }

            if (($service['quantity'] ?? null) === null) {
                $service['quantity'] = $currentItem?->quantity ?? 1;
            }

            if ($serviceModel) {
                $this->support->assertServiceQuantityAllowed(
                    $serviceModel,
                    (int) $service['quantity'],
                    $currentItem?->quantity,
                    "services.$index.quantity"
                );
            }

            return $service;
        })->values()->all();

        return app(CompletedPhotoPackageReplacement::class)->resolve($shoot,
            $this->support->resolveServicePhotographerAssignments($shoot, $rows, $validated));
    }

    private function assertComplimentaryReshootMutationAllowed(Shoot $shoot, array $validated): void
    {
        if (! $shoot->isComplimentaryReshoot()) {
            return;
        }

        if (array_key_exists('shoot_type', $validated)
            && ($validated['shoot_type'] ?: Shoot::SHOOT_TYPE_STANDARD) !== Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT) {
            throw ValidationException::withMessages([
                'shoot_type' => [
                    'A booked complimentary reshoot cannot be reclassified. Create a separate standard shoot instead.',
                ],
            ]);
        }

        if (array_key_exists('services', $validated) || array_key_exists('service_items', $validated) || array_key_exists('service_lines', $validated)) {
            throw ValidationException::withMessages([
                'services' => [
                    'Service lines on a complimentary reshoot are fixed at booking. Book separate additional work or create a new complimentary reshoot instead.',
                ],
            ]);
        }

        foreach ([
            'base_quote',
            'discount_type',
            'discount_value',
            'discount_amount',
            'tax_amount',
            'total_quote',
            'admin_adjusted_total_quote',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                throw ValidationException::withMessages([
                    $field => [
                        'Client pricing on a complimentary reshoot is fixed at zero. Book separate additional work instead.',
                    ],
                ]);
            }
        }

        if (array_key_exists('product_status', $validated)
            && ($validated['product_status'] ?: Shoot::PRODUCT_STATUS_HAS_PRODUCT) !== Shoot::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT) {
            throw ValidationException::withMessages([
                'product_status' => ['A complimentary reshoot must remain a zero-dollar product.'],
            ]);
        }
    }
}
