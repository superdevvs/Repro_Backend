<?php

namespace App\Http\Resources;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\IguideDataVisibilityService;
use App\Services\Schedule\ScheduleInstantResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShootResource extends JsonResource
{
    protected function normalizeCoordinate(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Calculate total photographer pay from services.
     *
     * Mirrors {@see \App\Models\Shoot::getTotalPhotographerPayAttribute()} so the
     * API-serialized totalPhotographerPay matches the model accessor: when the
     * shoot_service pivot row has no override, fall back to the catalog
     * service's default photographer_pay before treating it as $0.
     */
    /**
     * Pending offline (cash/cheque) payment intents that are awaiting admin
     * confirmation. Excluded from totalPaid/balance calculations.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function serializePendingPayments(): array
    {
        return app(\App\Services\Shoots\PendingOfflinePaymentSummary::class)
            ->forShoot($this->resource)['pendingPayments'];
    }

    protected function calculatePendingPaymentTotal(): float
    {
        return app(\App\Services\Shoots\PendingOfflinePaymentSummary::class)
            ->forShoot($this->resource)['pendingTotal'];
    }

    protected function calculatePhotographerPay(): float
    {
        // Ensure services (with category) are loaded
        if (! $this->relationLoaded('services')) {
            $this->load('services.category');
        } elseif ($this->services->isNotEmpty() && ! $this->services->first()->relationLoaded('category')) {
            $this->services->load('category');
        }

        return (float) $this->resource->total_photographer_pay;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Ensure services.category is loaded for per-category grouping
        if (! $this->relationLoaded('services')) {
            $this->load('services.category');
        } elseif ($this->services->isNotEmpty() && ! $this->services->first()->relationLoaded('category')) {
            $this->services->load('category');
        }

        $this->services->loadMissing('sqftRanges');
        $requestingUser = $request->user();
        // Client-side viewers do not count media staff marked Hidden.
        $clientEditedPhotoCount = (int) (app(\App\Services\Shoots\ShootAuthorizationSupport::class)
            ->clientVisibleEditedPhotoCount($this->resource, $requestingUser) ?? $this->edited_photo_count ?? 0);
        $schedulingCapabilities = app(\App\Services\Shoots\ShootAuthorizationSupport::class)->schedulingCapabilities($this->resource, $requestingUser);
        $canReviewRequests = $schedulingCapabilities['canReviewRequests'];
        $requestingRole = strtolower((string) ($requestingUser?->role ?? ''));
        $canManageReshoots = in_array($requestingRole, ['admin', 'superadmin'], true);
        $iguideVisibility = app(IguideDataVisibilityService::class);
        $canManageIguide = $iguideVisibility->canManage($requestingUser);
        $visibleIguideData = $iguideVisibility->forUser($this->iguide_data, $requestingUser, $this->resource);
        $rawOfflinePackage = data_get($this->iguide_data, 'manual_offline_package');
        $visibleOfflinePackage = $canManageIguide && is_array($rawOfflinePackage)
            ? $iguideVisibility->operatorPackage($rawOfflinePackage)
            : ($visibleIguideData['manual_offline_package'] ?? $iguideVisibility->safePackage($rawOfflinePackage));
        $isOwningClient = $requestingRole === 'client'
            && $requestingUser
            && (int) $requestingUser->id === (int) $this->client_id;
        $canViewSafeReshootContext = $canManageReshoots || $isOwningClient;
        $canViewInvoice = app(\App\Services\Invoices\InvoiceAuthorizationService::class)
            ->canViewShootInvoice($this->resource, $requestingUser);
        $isBookingRep = app(\App\Services\Shoots\ShootManagementAccess::class)->isSalesRep($requestingUser)
            && app(\App\Services\Shoots\ShootManagementAccess::class)->can($requestingUser);
        $isEditor = strtolower((string) ($requestingUser?->role ?? '')) === 'editor' && ! $isBookingRep;
        $canViewVideoEditorContext = $isEditor
            && app(\App\Services\Shoots\ShootAuthorizationSupport::class)->canVideoEditorReadClientContext($this->resource, $requestingUser);
        $isPhotographer = strtolower((string) ($requestingUser?->role ?? '')) === 'photographer' && ! $isBookingRep;
        $assignmentService = app(\App\Services\Shoots\ShootEditingAssignmentService::class);
        $serviceCollection = $this->services;
        $propertyDetails = is_array($this->property_details) ? $this->property_details : [];
        $listingLatitude = $this->normalizeCoordinate($propertyDetails['latitude'] ?? $propertyDetails['lat'] ?? null);
        $listingLongitude = $this->normalizeCoordinate($propertyDetails['longitude'] ?? $propertyDetails['lng'] ?? null);
        $displayStreetAddress = \App\Support\ShootAddress::streetWithAptSuite($this->address, $propertyDetails);
        $displayFullAddress = \App\Support\ShootAddress::formatFullAddress($this->resource);
        if ($isEditor && $requestingUser) {
            $serviceCollection = $assignmentService->filterServicesForEditor($this->resource, $requestingUser);
        }
        if ($isPhotographer && $requestingUser) {
            $photographerUserId = (string) $requestingUser->id;
            $isTopLevelPhotographer = (string) $this->photographer_id === $photographerUserId;
            $serviceCollection = $serviceCollection
                ->filter(function ($service) use ($photographerUserId, $isTopLevelPhotographer) {
                    $servicePhotographerId = $service->pivot?->photographer_id;

                    return $servicePhotographerId
                        ? (string) $servicePhotographerId === $photographerUserId
                        : $isTopLevelPhotographer;
                })
                ->values();
        }
        $editorAssignments = $assignmentService->buildEditorAssignmentsPayload(
            $this->resource,
            $isEditor ? $requestingUser : null
        );
        $resolvedTopLevelEditor = null;
        if ($isEditor && ! empty($editorAssignments)) {
            $resolvedTopLevelEditor = $editorAssignments[0]['editor'] ?? null;
        } elseif (count($editorAssignments) === 1) {
            $resolvedTopLevelEditor = $editorAssignments[0]['editor'] ?? null;
        }
        $serviceItemSummaries = app(\App\Services\Shoots\ShootServiceItemSupport::class)->summaries($this->resource);
        $canFinalizeNoMedia = app(\App\Services\Shoots\NoMediaDeliveryEligibility::class)
            ->allows($this->resource, $requestingUser, $serviceItemSummaries);
        $canRemoveAllServices = app(\App\Services\Shoots\ShootServiceChangeGuard::class)
            ->canRemoveAllServices($this->resource, $requestingUser);
        $servicePresentation = app(\App\Services\Shoots\ShootServiceItemSupport::class)->presentation($this->resource);
        if ($isEditor && $requestingUser) {
            $visibleServiceIds = $serviceCollection->pluck('pivot.id')->map(fn ($id) => (int) $id)->all();
            $serviceItemSummaries = collect($serviceItemSummaries)
                ->filter(fn ($item) => in_array((int) ($item['shoot_service_id'] ?? 0), $visibleServiceIds, true))
                ->values()
                ->all();
        }
        if ($isPhotographer && $requestingUser) {
            $visibleServiceIds = $serviceCollection->pluck('pivot.id')->map(fn ($id) => (int) $id)->all();
            $serviceItemSummaries = collect($serviceItemSummaries)
                ->filter(fn ($item) => in_array((int) ($item['shoot_service_id'] ?? 0), $visibleServiceIds, true))
                ->values()
                ->all();
        }
        $serviceItemByServiceId = collect($serviceItemSummaries)->keyBy('shoot_service_id');
        $invoiceAdjustmentTotal = collect($serviceItemSummaries)
            ->filter(fn ($item) => (bool) ($item['is_invoice_adjustment'] ?? false))
            ->sum(fn ($item) => (float) ($item['total_amount'] ?? $item['subtotal'] ?? 0));
        $servicesList = $serviceCollection
            ->pluck('name')
            ->filter()
            ->merge(
                collect($serviceItemSummaries)
                    ->filter(fn ($item) => (bool) ($item['is_invoice_adjustment'] ?? false))
                    ->pluck('name')
            )
            ->filter()
            ->values()
            ->all();
        $originalServiceSubtotal = (float) $this->services->sum(function ($service) {
            $servicePrice = (float) ($service->pivot->price ?? $service->price ?? 0);
            $quantity = (int) ($service->pivot->quantity ?? 1);

            return $servicePrice * $quantity;
        });
        $isCancelled = strtolower((string) ($this->workflow_status ?? $this->status)) === strtolower(\App\Models\Shoot::STATUS_CANCELLED);
        $cancellationBaseTotal = max(
            (float) ($this->total_quote ?? 0) - $invoiceAdjustmentTotal,
            0
        );
        $cancellationFee = (
            $isCancelled
            && $cancellationBaseTotal > 0
            && $originalServiceSubtotal > $cancellationBaseTotal + 0.01
        ) ? $cancellationBaseTotal : 0.0;
        $overpaymentAmount = round(max(
            (float) ($this->total_paid ?? 0) - (float) ($this->total_quote ?? 0),
            0
        ), 2);
        $reshootSummaries = collect(match (true) {
            $canManageReshoots => $this->relatedReshootSummaries(),
            $isOwningClient => $this->safeRelatedReshootSummaries(),
            default => [],
        });
        $reshootServiceLinks = $canManageReshoots && $this->isComplimentaryReshoot()
            ? $this->complimentaryReshootServiceLinks()
            : [];
        $primaryReshootLink = collect($reshootServiceLinks)->first();
        $lineageContext = $canViewSafeReshootContext
            ? $this->safeReshootLineageContext()
            : ['parent' => null, 'root' => null];

        $tourLinks = is_array($this->tour_links) ? $this->tour_links : [];
        $realtorClient = $this->resolveRealtorClient($tourLinks);
        if ($realtorClient) {
            $tourLinks['realtor_client'] = $realtorClient;
        }

        $scheduleResolver = app(ScheduleInstantResolver::class);
        $scheduledInstant = $scheduleResolver->forShoot($this->resource)?->utc()->toIso8601String();
        $scheduleTimezone = $scheduleResolver->timezoneForShoot($this->resource);
        $cancellationFeeWindow = $scheduleResolver->isWithinCancellationFeeWindow($this->resource);

        return [
            ...app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->presentation($this->resource),
            'id' => (string) $this->id,
            'client' => $isEditor ? ($canViewVideoEditorContext ? [
                'id' => (string) $this->client_id,
                'name' => $this->client?->name ?? 'Unknown',
            ] : null) : [
                'id' => (string) $this->client_id,
                'name' => $this->client?->name ?? 'Unknown',
                'email' => $this->client?->email ?? '',
                'email_verified' => $this->client ? $this->client->email_verified_at !== null : false,
                // Gated: photographers only receive the number inside the
                // shoot-time window (see ShootClientContactVisibility).
                'phone' => app(\App\Services\Shoots\ShootClientContactVisibility::class)
                    ->phoneFor($this->resource, $requestingUser),
            ],
            'can_view_video_editor_context' => $canViewVideoEditorContext,
            'canViewVideoEditorContext' => $canViewVideoEditorContext,
            'company_notes' => $this->when($canViewVideoEditorContext, $this->company_notes),
            'rep' => $this->when($this->rep_id, function () {
                return [
                    'id' => (string) $this->rep_id,
                    'name' => $this->rep?->name ?? 'Unknown',
                ];
            }),
            'photographer' => $this->when($this->photographer_id && ! $isEditor, function () use ($canReviewRequests) {
                return [
                    'id' => (string) $this->photographer_id,
                    'name' => $this->photographer?->name ?? 'Unassigned',
                    ...($canReviewRequests ? [
                        'email' => $this->photographer?->email,
                        'phone' => $this->photographer?->phonenumber ?: $this->photographer?->phone,
                    ] : []),
                ];
            }),
            'editor' => $resolvedTopLevelEditor,
            // Editing must use the saved street, not the display line with a unit appended.
            'address' => $this->address,
            'location' => [
                'address' => $displayStreetAddress,
                'city' => $this->city,
                'state' => $this->state,
                'zip' => $this->zip,
                'fullAddress' => $displayFullAddress,
                'latitude' => $listingLatitude,
                'longitude' => $listingLongitude,
            ],
            'latitude' => $listingLatitude,
            'longitude' => $listingLongitude,
            // Batch-load unique per-service photographer IDs to avoid N+1 queries
            'services' => (function () use ($serviceCollection, $isEditor, $assignmentService, $serviceItemByServiceId, $canReviewRequests) {
                $servicePhotographerIds = $serviceCollection
                    ->pluck('pivot.photographer_id')
                    ->filter()
                    ->unique()
                    ->values();
                $servicePhotographers = $servicePhotographerIds->isNotEmpty()
                    ? \App\Models\User::whereIn('id', $servicePhotographerIds)->get()->keyBy('id')
                    : collect();
                $serviceEditorIds = $serviceCollection
                    ->flatMap(fn ($service) => [$service->pivot->editor_id, $service->pivot->video_editor_id])
                    ->filter()
                    ->unique()
                    ->values();
                $serviceEditors = $serviceEditorIds->isNotEmpty()
                    ? \App\Models\User::whereIn('id', $serviceEditorIds)->get()->keyBy('id')
                    : collect();

                return $serviceCollection->map(function ($service) use ($servicePhotographers, $serviceEditors, $isEditor, $assignmentService, $serviceItemByServiceId, $canReviewRequests) {
                    // FALLBACK RULE: service.photographer_id ?? shoot.photographer_id
                    $resolvedPhotographerId = $service->pivot->photographer_id ?? $this->photographer_id;
                    $sqftRanges = $service->relationLoaded('sqftRanges')
                        ? $service->getRelation('sqftRanges')
                        : $service->sqftRanges()->get();

                    // Resolve photographer details
                    $resolvedPhotographer = null;
                    if (! $isEditor && $resolvedPhotographerId) {
                        // Try service-level photographer first (from batch-loaded collection)
                        if ($service->pivot->photographer_id) {
                            $photographer = $servicePhotographers->get($service->pivot->photographer_id);
                        } else {
                            // Fallback to shoot-level photographer
                            $photographer = $this->photographer;
                        }

                        if ($photographer) {
                            $resolvedPhotographer = [
                                'id' => (string) $photographer->id,
                                'name' => $photographer->name,
                                'avatar' => $photographer->avatar ?? null,
                                ...($canReviewRequests ? [
                                    'email' => $photographer->email,
                                    'phone' => $photographer->phonenumber ?: $photographer->phone,
                                ] : []),
                            ];
                        }
                    }
                    $pivotEditorId = $isEditor && (string) $service->pivot->video_editor_id === (string) auth()->id()
                        ? $service->pivot->video_editor_id : ($service->pivot->editor_id ?? null);
                    $resolvedEditor = null;
                    if ($pivotEditorId) {
                        $editor = $serviceEditors->get($pivotEditorId);
                        if ($editor) {
                            $resolvedEditor = array_merge([
                                'id' => (string) $editor->id,
                                'name' => $editor->name,
                                'avatar' => $editor->avatar ?? null,
                                'email' => $editor->email,
                                'role' => $editor->role,
                            ], $editor->presentEditingIdentity());
                        }
                    }
                    $categoryName = $service->category?->name ?? $service->category_name ?? $service->name;
                    $editingCompletedAt = $service->pivot->editing_completed_at;
                    $serviceItemSummary = $serviceItemByServiceId->get($service->pivot->id, []);

                    return [
                        'id' => (string) $service->id,
                        'client_key' => $serviceItemSummary['client_key'] ?? $service->pivot->client_key,
                        'shoot_unit_id' => $serviceItemSummary['shoot_unit_id'] ?? $service->pivot->shoot_unit_id,
                        'unit_client_key' => $serviceItemSummary['unit_client_key'] ?? null,
                        'unit_label' => $serviceItemSummary['unit_label'] ?? null,
                        'unit_kind' => $serviceItemSummary['unit_kind'] ?? null,
                        'unit_sqft' => $serviceItemSummary['unit_sqft'] ?? null,
                        'duration_minutes' => $serviceItemSummary['duration_minutes'] ?? $service->pivot->duration_minutes,
                        'shoot_duration_minutes' => $service->shoot_duration_minutes,
                        'shoot_service_id' => isset($serviceItemSummary['shoot_service_id']) ? (string) $serviceItemSummary['shoot_service_id'] : ($service->pivot->id ? (string) $service->pivot->id : null),
                        'shootServiceId' => isset($serviceItemSummary['shootServiceId']) ? (string) $serviceItemSummary['shootServiceId'] : ($service->pivot->id ? (string) $service->pivot->id : null),
                        'name' => $service->name,
                        'price' => (float) ($service->pivot->price ?? $service->price ?? 0),
                        'quantity' => (int) ($service->pivot->quantity ?? 1),
                        'allow_multiple' => (bool) $service->allow_multiple,
                        'pricing_type' => $service->pricing_type,
                        'photo_count' => $serviceItemSummary['photo_count'] ?? null,
                        'sqft_ranges' => $sqftRanges->map(fn ($range) => [
                            'id' => $range->id,
                            'sqft_from' => (int) $range->sqft_from,
                            'sqft_to' => (int) $range->sqft_to,
                            'duration' => $range->duration !== null ? (int) $range->duration : null,
                            'price' => (float) $range->price,
                            'photographer_pay' => $range->photographer_pay !== null ? (float) $range->photographer_pay : null,
                            'photo_count' => $range->photo_count !== null ? (int) $range->photo_count : null,
                        ])->values()->all(),
                        'photographer_pay' => $serviceItemSummary['photographer_pay'] ?? null,
                        // Raw pivot value (may be null)
                        'photographer_id' => $isEditor ? null : ($service->pivot->photographer_id ? (string) $service->pivot->photographer_id : null),
                        // RESOLVED value with fallback (frontend uses this)
                        'resolved_photographer_id' => $isEditor ? null : ($resolvedPhotographerId ? (string) $resolvedPhotographerId : null),
                        // Resolved photographer details (never null if shoot has photographer)
                        'photographer' => $isEditor ? null : $resolvedPhotographer,
                        'editor_id' => $pivotEditorId ? (string) $pivotEditorId : null,
                        'video_editor_id' => $service->pivot->video_editor_id ? (string) $service->pivot->video_editor_id : null,
                        'video_editing_completed_at' => $service->pivot->video_editing_completed_at,
                        'editor' => $resolvedEditor,
                        'scheduled_at' => $serviceItemSummary['scheduled_at'] ?? null,
                        'scheduledAt' => $serviceItemSummary['scheduledAt'] ?? null,
                        'workflow_status' => $serviceItemSummary['workflow_status'] ?? ($service->pivot->workflow_status ?? null),
                        'workflowStatus' => $serviceItemSummary['workflowStatus'] ?? ($service->pivot->workflow_status ?? null),
                        'progress_status' => $serviceItemSummary['progress_status'] ?? null,
                        'progressStatus' => $serviceItemSummary['progressStatus'] ?? null,
                        'delivery_status' => $serviceItemSummary['delivery_status'] ?? ($service->pivot->delivery_status ?? null),
                        'deliveryStatus' => $serviceItemSummary['deliveryStatus'] ?? ($service->pivot->delivery_status ?? null),
                        'ready_at' => $serviceItemSummary['ready_at'] ?? null,
                        'readyAt' => $serviceItemSummary['readyAt'] ?? null,
                        'delivered_at' => $serviceItemSummary['delivered_at'] ?? null,
                        'deliveredAt' => $serviceItemSummary['deliveredAt'] ?? null,
                        'is_deliverable' => $serviceItemSummary['is_deliverable'] ?? true,
                        'isDeliverable' => $serviceItemSummary['isDeliverable'] ?? true,
                        'paid_amount' => $serviceItemSummary['paid_amount'] ?? 0.0,
                        'paidAmount' => $serviceItemSummary['paidAmount'] ?? 0.0,
                        'balance_due' => $serviceItemSummary['balance_due'] ?? (float) ($service->pivot->price ?? $service->price ?? 0),
                        'balanceDue' => $serviceItemSummary['balanceDue'] ?? (float) ($service->pivot->price ?? $service->price ?? 0),
                        'payment_status' => $serviceItemSummary['payment_status'] ?? 'unpaid',
                        'paymentStatus' => $serviceItemSummary['paymentStatus'] ?? 'unpaid',
                        'force_unlock_delivery' => $serviceItemSummary['force_unlock_delivery'] ?? false,
                        'forceUnlockDelivery' => $serviceItemSummary['forceUnlockDelivery'] ?? false,
                        'is_unlocked_for_delivery' => $serviceItemSummary['is_unlocked_for_delivery'] ?? false,
                        'isUnlockedForDelivery' => $serviceItemSummary['isUnlockedForDelivery'] ?? false,
                        'unlock_state' => $serviceItemSummary['unlock_state'] ?? 'locked',
                        'unlockState' => $serviceItemSummary['unlockState'] ?? 'locked',
                        'editing_completed_at' => $editingCompletedAt instanceof \DateTimeInterface
                            ? $editingCompletedAt->format(\DateTimeInterface::ATOM)
                            : ($editingCompletedAt ? (string) $editingCompletedAt : null),
                        'lane' => $assignmentService->normalizeLane($categoryName),
                        'category_key' => $assignmentService->normalizeLane($categoryName),
                        // Category info for per-category grouping
                        'category' => $service->category ? [
                            'id' => (string) $service->category->id,
                            'name' => $service->category->name,
                        ] : null,
                        'category_name' => $service->category?->name,
                    ];
                });
            })(),
            // Explicitly include services_list for frontend compatibility
            'services_list' => $servicesList,
            'serviceItems' => $serviceItemSummaries,
            'service_items' => $serviceItemSummaries,
            'service_lines' => collect($serviceItemSummaries)->filter(fn ($item) => ! ($item['is_invoice_adjustment'] ?? false) && ! empty($item['shoot_service_id']) && ! empty($item['service_id']))->values()->all(),
            'units_revision' => (int) $this->units_revision,
            'units' => app(\App\Services\Shoots\ShootUnitPresenter::class)->forUser($this->resource, $serviceItemSummaries, $requestingUser),
            'orderItems' => $serviceItemSummaries,
            'order_items' => $serviceItemSummaries,
            // Names for every booked service, deliberately not role-filtered.
            // See ShootServiceItemSupport::presentation().
            'servicePresentation' => $servicePresentation,
            'service_presentation' => $servicePresentation,
            'invoiceAdjustmentsTotal' => $isEditor ? 0.0 : round($invoiceAdjustmentTotal, 2),
            'invoice_adjustments_total' => $isEditor ? 0.0 : round($invoiceAdjustmentTotal, 2),
            'orderTotal' => $isEditor ? 0.0 : (float) $this->total_quote,
            'order_total' => $isEditor ? 0.0 : (float) $this->total_quote,
            'editor_assignments' => $editorAssignments,
            'editorAssignments' => $editorAssignments,
            'scheduledAt' => $this->scheduled_at?->toIso8601String(),
            'scheduled_instant' => $scheduledInstant,
            'scheduledInstant' => $scheduledInstant,
            'schedule_timezone' => $scheduleTimezone,
            'scheduleTimezone' => $scheduleTimezone,
            'cancellation_fee_window' => $cancellationFeeWindow,
            'cancellationFeeWindow' => $cancellationFeeWindow,
            'scheduledDate' => $this->scheduled_date?->toDateString(),
            'time' => $this->time,
            // External booking sync fields (so the frontend "External Booking
            // Mapping" popup section can render preferred/alternate schedule,
            // requested photographers, payload, warnings, and mapping status).
            'alternate_scheduled_date' => $this->alternate_scheduled_date?->toDateString(),
            'alternateScheduledDate' => $this->alternate_scheduled_date?->toDateString(),
            'alternate_time' => $this->alternate_time,
            'alternateTime' => $this->alternate_time,
            'alternate_scheduled_at' => $this->alternate_scheduled_at?->toIso8601String(),
            'alternateScheduledAt' => $this->alternate_scheduled_at?->toIso8601String(),
            'requested_photographers' => is_array($this->requested_photographers) ? $this->requested_photographers : [],
            'requestedPhotographers' => is_array($this->requested_photographers) ? $this->requested_photographers : [],
            'external_booking_payload' => is_array($this->external_booking_payload) ? $this->external_booking_payload : null,
            'externalBookingPayload' => is_array($this->external_booking_payload) ? $this->external_booking_payload : null,
            'external_booking_warnings' => is_array($this->external_booking_warnings) ? $this->external_booking_warnings : [],
            'externalBookingWarnings' => is_array($this->external_booking_warnings) ? $this->external_booking_warnings : [],
            'external_booking_mapping_status' => $this->external_booking_mapping_status,
            'externalBookingMappingStatus' => $this->external_booking_mapping_status,
            'completedAt' => $this->completed_at?->toIso8601String(),
            'completed_date' => data_get($this->external_booking_payload, 'source_dates.completed_date'),
            'status' => $this->status,
            'workflowStatus' => $this->workflow_status,
            'shoot_type' => $this->shoot_type ?? Shoot::SHOOT_TYPE_STANDARD,
            'shootType' => $this->shoot_type ?? Shoot::SHOOT_TYPE_STANDARD,
            'reshoot_of_shoot_id' => $this->reshoot_of_shoot_id,
            'reshootOfShootId' => $this->reshoot_of_shoot_id,
            'root_shoot_id' => $this->root_shoot_id,
            'rootShootId' => $this->root_shoot_id,
            'reshoot_classification' => $this->reshoot_of_shoot_id
                ? ($this->isComplimentaryReshoot() ? 'complimentary_reshoot' : 'additional_work')
                : null,
            'reshootClassification' => $this->reshoot_of_shoot_id
                ? ($this->isComplimentaryReshoot() ? 'complimentary_reshoot' : 'additional_work')
                : null,
            'reshoot_parent' => $this->when($canViewSafeReshootContext, $lineageContext['parent']),
            'reshootParent' => $this->when($canViewSafeReshootContext, $lineageContext['parent']),
            'reshoot_root' => $this->when($canViewSafeReshootContext, $lineageContext['root']),
            'reshootRoot' => $this->when($canViewSafeReshootContext, $lineageContext['root']),
            'reshoot_summary' => $this->when($canViewSafeReshootContext, [
                'related_count' => $reshootSummaries->count(),
                'complimentary_count' => $reshootSummaries
                    ->where('classification', 'complimentary_reshoot')
                    ->count(),
                'additional_work_count' => $reshootSummaries
                    ->where('classification', 'additional_work')
                    ->count(),
                'related_reshoots' => $reshootSummaries,
            ]),
            'complimentary_reshoots' => $this->when(
                $canViewSafeReshootContext,
                $reshootSummaries->where('classification', 'complimentary_reshoot')->values()
            ),
            'complimentary_reshoot_overview' => $this->when(
                $canManageReshoots && $this->isComplimentaryReshoot(),
                fn () => $this->complimentaryReshootOverview()
            ),
            'reshoot_reason_code' => $this->when(
                $canManageReshoots && $this->isComplimentaryReshoot(),
                $primaryReshootLink['reason_code'] ?? null
            ),
            'reshootReasonCode' => $this->when(
                $canManageReshoots && $this->isComplimentaryReshoot(),
                $primaryReshootLink['reason_code'] ?? null
            ),
            'reshoot_reason_note' => $this->when(
                $canManageReshoots && $this->isComplimentaryReshoot(),
                $primaryReshootLink['reason_note'] ?? null
            ),
            'reshootReasonNote' => $this->when(
                $canManageReshoots && $this->isComplimentaryReshoot(),
                $primaryReshootLink['reason_note'] ?? null
            ),
            'reshoot_service_links' => $this->when($canManageReshoots, $reshootServiceLinks),
            'reshootServiceLinks' => $this->when($canManageReshoots, $reshootServiceLinks),
            'affected_source_items' => $this->when($canManageReshoots, $reshootServiceLinks),
            'product_status' => $this->product_status ?? Shoot::PRODUCT_STATUS_HAS_PRODUCT,
            'productStatus' => $this->product_status ?? Shoot::PRODUCT_STATUS_HAS_PRODUCT,
            'deliveryStatus' => $this->delivery_status ?? 'not_started',
            'rawPhotoCount' => (int) ($this->raw_photo_count ?? 0),
            'editedPhotoCount' => $clientEditedPhotoCount,
            'raw_photo_count' => (int) ($this->raw_photo_count ?? 0),
            'edited_photo_count' => $clientEditedPhotoCount,
            'canSubmitRaw' => $this->computeCanSubmitRaw($requestingUser),
            'canSubmitEdits' => $this->computeCanSubmitEdits($requestingUser),
            'canApproveEditingReview' => $this->computeCanApproveEditingReview($requestingUser),
            'can_submit_raw' => $this->computeCanSubmitRaw($requestingUser),
            'can_submit_edits' => $this->computeCanSubmitEdits($requestingUser),
            'can_approve_editing_review' => $this->computeCanApproveEditingReview($requestingUser),
            'canViewInvoice' => $canViewInvoice,
            'can_view_invoice' => $canViewInvoice,
            'canFinalizeNoMedia' => $canFinalizeNoMedia,
            'can_finalize_no_media' => $canFinalizeNoMedia,
            'canRemoveAllServices' => $canRemoveAllServices,
            'can_remove_all_services' => $canRemoveAllServices,
            ...$schedulingCapabilities,
            'editVersion' => $this->when($request->route('shoot') !== null || $request->isMethod('PATCH'), fn () => app(\App\Services\Shoots\ShootManagementAccess::class)->editVersion($this->resource)),
            'overpaymentAmount' => $isEditor ? 0.0 : $overpaymentAmount,
            'overpayment_amount' => $isEditor ? 0.0 : $overpaymentAmount,
            'payment' => [
                'serviceSubtotal' => $isEditor ? 0.0 : round($originalServiceSubtotal, 2),
                'baseQuote' => $isEditor ? 0.0 : (float) $this->base_quote,
                'discountType' => $this->discount_type,
                'discountValue' => $this->discount_value !== null ? (float) $this->discount_value : null,
                'discountAmount' => $isEditor ? 0.0 : (float) ($this->discount_amount ?? 0),
                'discountedSubtotal' => $isEditor ? 0.0 : (float) $this->base_quote,
                'taxRegion' => $this->tax_region ?? 'none',
                'taxPercent' => $isEditor ? 0.0 : (float) ($this->tax_percent ?? 0),
                'taxAmount' => $isEditor ? 0.0 : (float) $this->tax_amount,
                'totalQuote' => $isEditor ? 0.0 : (float) $this->total_quote,
                'totalPaid' => $isEditor ? 0.0 : (float) $this->total_paid,
                'remainingBalance' => $isEditor ? 0.0 : (float) $this->remaining_balance,
                'overpaymentAmount' => $isEditor ? 0.0 : $overpaymentAmount,
                'overpayment_amount' => $isEditor ? 0.0 : $overpaymentAmount,
                'paymentStatus' => $isEditor ? null : $this->payment_status,
                'originalServiceSubtotal' => $isEditor ? 0.0 : $originalServiceSubtotal,
                'cancellationFee' => $isEditor ? 0.0 : $cancellationFee,
                'isCancellationFeeOnly' => ! $isEditor && $cancellationFee > 0,
                'pendingPayments' => $isEditor ? [] : $this->serializePendingPayments(),
                'pendingTotal' => $isEditor ? 0.0 : (float) $this->calculatePendingPaymentTotal(),
                'invoiceAdjustmentsTotal' => $isEditor ? 0.0 : round($invoiceAdjustmentTotal, 2),
                'orderTotal' => $isEditor ? 0.0 : (float) $this->total_quote,
            ],
            'photographerPay' => $this->calculatePhotographerPay(),
            'totalPhotographerPay' => $this->calculatePhotographerPay(),
            'photographer_pay' => $this->calculatePhotographerPay(), // Alternative key for compatibility
            'bypassPaywall' => (bool) $this->bypass_paywall,
            'requireFullPaymentBeforeDownloads' => (bool) $this->require_full_payment_before_downloads,
            'fullPaymentDownloadsLocked' => app(\App\Services\Shoots\ShootClientReleaseAccessService::class)->fullPaymentDownloadsLocked($this->resource),
            'createdBy' => $this->created_by_name ?? $this->created_by ?? 'Unknown',
            'createdAt' => $this->created_at->toIso8601String(),
            'cancellationRequestedAt' => $this->cancellation_requested_at?->toIso8601String(),
            'cancellationReason' => $this->cancellation_reason,
            'holdRequestedAt' => $this->hold_requested_at?->toIso8601String(),
            'holdRequestedBy' => $this->hold_requested_by,
            'holdReason' => $this->hold_reason,
            'property_details' => is_array($this->property_details)
                ? \Illuminate\Support\Arr::except($this->property_details, ['schedule_location'])
                : $this->property_details,
            'timezone' => $this->timezone,
            'mls_image_width' => $this->mls_image_width,
            'mlsImageWidth' => $this->mls_image_width,
            'tour_links' => $tourLinks,
            'realtor_client' => $realtorClient,
            'iguide_tour_url' => $this->iguide_tour_url,
            'iguide_floorplans' => $this->iguide_floorplans ?? [],
            'iguide_last_synced_at' => $this->iguide_last_synced_at?->toIso8601String(),
            'iguide_property_id' => $this->when($canManageIguide, $this->iguide_property_id),
            'iguide_work_order_id' => $this->when($canManageIguide, $this->iguide_work_order_id ?? null),
            'iguide_data' => $visibleIguideData,
            'iguide_manual_offline_package' => $visibleOfflinePackage,
            'cubicasa_order_id' => $this->cubicasa_order_id ?? null,
            'cubicasa_external_id' => $this->cubicasa_external_id ?? null,
            'cubicasa_status' => $this->cubicasa_status ?? null,
            'cubicasa_product_type' => $this->cubicasa_product_type ?? null,
            'cubicasa_tour_url' => $this->cubicasa_tour_url ?? null,
            'cubicasa_floorplans' => is_array($this->cubicasa_floorplans) ? $this->cubicasa_floorplans : [],
            'cubicasa_data' => is_array($this->cubicasa_data) ? $this->cubicasa_data : null,
            'cubicasa_last_synced_at' => $this->cubicasa_last_synced_at?->toIso8601String(),
            'cubicasa_last_status_at' => $this->cubicasa_last_status_at?->toIso8601String(),
            'cubicasa_sync_status' => $this->cubicasa_sync_status ?? null,
            'cubicasa_sync_job_id' => $this->cubicasa_sync_job_id ?? null,
            'cubicasa_sync_started_at' => $this->cubicasa_sync_started_at?->toIso8601String(),
            'cubicasa_last_sync_error' => \App\Services\ApiErrorResponder::storedFailure($this->cubicasa_last_sync_error),
            'cubicasa_sync' => [
                'sync_status' => $this->cubicasa_sync_status ?? null,
                'sync_job_id' => $this->cubicasa_sync_job_id ?? null,
                'sync_started_at' => $this->cubicasa_sync_started_at?->toIso8601String(),
                'last_synced_at' => $this->cubicasa_last_synced_at?->toIso8601String(),
                'last_sync_error' => \App\Services\ApiErrorResponder::storedFailure($this->cubicasa_last_sync_error),
            ],
            'is_private_listing' => (bool) ($this->is_private_listing ?? false),
            'isPrivateListing' => (bool) ($this->is_private_listing ?? false),
            'is_featured' => (bool) ($this->is_featured ?? false),
            'isFeatured' => (bool) ($this->is_featured ?? false),
            'featured_pending' => ! ($this->is_featured ?? false) && ! empty($this->featured_requested_at),
            'featuredPending' => ! ($this->is_featured ?? false) && ! empty($this->featured_requested_at),
            'featured_status' => ($this->is_featured ?? false)
                ? 'featured'
                : (! empty($this->featured_requested_at) ? 'pending' : 'none'),
            'featuredStatus' => ($this->is_featured ?? false)
                ? 'featured'
                : (! empty($this->featured_requested_at) ? 'pending' : 'none'),
            'featured_requested_at' => $this->featured_requested_at?->toIso8601String(),
            'featuredRequestedAt' => $this->featured_requested_at?->toIso8601String(),
            'featured_requested_by' => $this->featured_requested_by,
            'featuredRequestedBy' => $this->featured_requested_by,
            'featured_approved_at' => $this->featured_approved_at?->toIso8601String(),
            'featuredApprovedAt' => $this->featured_approved_at?->toIso8601String(),
            'featured_approved_by' => $this->featured_approved_by,
            'featuredApprovedBy' => $this->featured_approved_by,
            'featured_homepage_title' => $this->featured_homepage_title,
            'featuredHomepageTitle' => $this->featured_homepage_title,
            'featured_homepage_location' => $this->featured_homepage_location,
            'featuredHomepageLocation' => $this->featured_homepage_location,
            'featured_homepage_subtitle' => $this->featured_homepage_subtitle,
            'featuredHomepageSubtitle' => $this->featured_homepage_subtitle,
            'featured_homepage_cta_label' => $this->featured_homepage_cta_label,
            'featuredHomepageCtaLabel' => $this->featured_homepage_cta_label,
            'featured_homepage_cta_href' => $this->featured_homepage_cta_href,
            'featuredHomepageCtaHref' => $this->featured_homepage_cta_href,
            'featured_homepage_images' => $this->whenLoaded('featuredHomepageImages', function () {
                return $this->featuredHomepageImages->map(fn ($image) => [
                    'id' => (int) $image->id,
                    'shoot_file_id' => (int) $image->shoot_file_id,
                    'sort' => (int) $image->sort_order,
                    'alt' => $image->alt_text,
                    'focal' => $image->focal_point,
                    'width' => $image->width,
                    'height' => $image->height,
                ])->values()->all();
            }),
            'featuredHomepageImages' => $this->whenLoaded('featuredHomepageImages', function () {
                return $this->featuredHomepageImages->map(fn ($image) => [
                    'id' => (int) $image->id,
                    'shootFileId' => (int) $image->shoot_file_id,
                    'sort' => (int) $image->sort_order,
                    'alt' => $image->alt_text,
                    'focal' => $image->focal_point,
                    'width' => $image->width,
                    'height' => $image->height,
                ])->values()->all();
            }),
            'is_listing_hidden' => (bool) ($this->is_listing_hidden ?? false),
            'isListingHidden' => (bool) ($this->is_listing_hidden ?? false),
            'listing_type' => $this->listing_type,
            'listingType' => $this->listing_type,
            'property_status' => $this->property_status ?? 'available',
            'propertyStatus' => $this->property_status ?? 'available',
            'photographerPaidAt' => $this->photographer_paid_at?->toIso8601String(),
            'photographerPaidInvoiceId' => $this->photographer_paid_invoice_id,
            'salesRepPaidAt' => $this->sales_rep_paid_at?->toIso8601String(),
            'salesRepPaidInvoiceId' => $this->sales_rep_paid_invoice_id,
        ];
    }

    /**
     * Statuses from which a raw-submit is valid. Mirror FinalizeRawUploadAction.
     */
    private const SUBMIT_RAW_ALLOWED_STATUSES = [
        'scheduled',
        'booked',
        'raw_upload_pending',
    ];

    /**
     * Statuses from which an editor's edited-submit is valid. Mirror FinalizeEditedUploadAction.
     */
    private const SUBMIT_EDITED_ALLOWED_STATUSES = [
        'uploaded',
        'editing',
    ];

    /**
     * Roles that can submit edits directly to ready (skipping editing-manager review).
     */
    private const SUBMIT_EDITED_SKIP_REVIEW_ROLES = [
        'admin',
        'superadmin',
        'super_admin',
        'editing_manager',
    ];

    /**
     * Roles that can approve editor-submitted edits and promote shoot to ready.
     */
    private const APPROVE_EDITING_REVIEW_ROLES = [
        'admin',
        'superadmin',
        'super_admin',
        'editing_manager',
    ];

    protected function computeCanSubmitRaw(?User $user): bool
    {
        return app(\App\Services\Shoots\ShootSubmissionCapabilityService::class)
            ->canSubmitRaw($this->resource, $user);
    }

    protected function computeCanSubmitEdits(?User $user): bool
    {
        return app(\App\Services\Shoots\ShootSubmissionCapabilityService::class)->canSubmitEdits($this->resource, $user);
    }
    protected function computeCanApproveEditingReview(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $role = strtolower((string) ($user->role ?? ''));
        if (! in_array($role, self::APPROVE_EDITING_REVIEW_ROLES, true)) {
            return false;
        }

        $status = strtolower((string) ($this->workflow_status ?? $this->status ?? ''));
        if ($status !== 'review') {
            return false;
        }

        $hasEditedFiles = (int) ($this->edited_photo_count ?? 0) > 0
            || $this->files()
                ->whereIn('workflow_stage', [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED])
                ->exists();

        return $hasEditedFiles;
    }

    protected function resolveRealtorClient(array $tourLinks): ?array
    {
        $realtorClientId = $tourLinks['realtor_client_id'] ?? $tourLinks['realtorClientId'] ?? null;
        if (! $realtorClientId) {
            return null;
        }

        $client = User::query()
            ->where('role', 'client')
            ->find($realtorClientId);

        if (! $client) {
            return null;
        }

        return [
            'id' => (string) $client->id,
            'name' => $client->name ?? 'Client',
            'email' => $client->email ?? null,
            'company' => $client->company_name ?? $client->company ?? null,
        ];
    }
}
