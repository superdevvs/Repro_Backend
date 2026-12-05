<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Services\Schedule\ScheduleDateScopeService;
use App\Services\Shoots\ShootListingService;

class Shoot extends Model
{
    use HasFactory;

    public const STATUS_IMPORT_DRAFT = 'import_draft';

    public function toArray(): array
    {
        $attributes = parent::toArray();
        if (is_array($attributes['property_details'] ?? null)) {
            unset($attributes['property_details']['schedule_location']);
        }

        return $attributes;
    }

    public function isImportDraft(): bool
    {
        return $this->status === self::STATUS_IMPORT_DRAFT;
    }

    /** Historical balances already settled elsewhere must not generate new bills or payouts. */
    public function scopeExcludeHistoricalImportsFromNewBilling(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNull('external_booking_payload->legacy_migration->historical_payments_only')
                ->orWhere('external_booking_payload->legacy_migration->historical_payments_only', false);
        });
    }

    public static function canReviewImportDrafts(): bool
    {
        // Public tour routes remain private even in a staff browser session.
        return ! request()->is('api/public/*')
            && in_array(strtolower((string) auth()->user()?->role), ['admin', 'superadmin'], true);
    }


    // Stored upstream diagnostics are not part of the public shoot representation.
    protected $hidden = ['bright_mls_response', 'external_booking_payload', 'standing_editor_notes_hidden', 'standing_editor_notes_snapshot', 'mls_video_selection'];

    protected $fillable = [
        'client_id',
        'rep_id',
        'photographer_id',
        'editor_id',
        'service_id',
        'service_category',
        'address',
        'city',
        'state',
        'zip',
        'latitude',
        'longitude',
        'property_slug',
        'dropbox_raw_folder',
        'dropbox_extra_folder',
        'dropbox_edited_folder',
        'dropbox_archive_folder',
        'scheduled_date',
        'scheduled_at',
        'timezone',
        'completed_at',
        'time',
        'base_quote',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax_amount',
        'total_quote',
        'payment_status',
        'delivery_status',
        'payment_type',
        'bypass_paywall',
        'require_full_payment_before_downloads',
        'tax_region',
        'tax_percent',
        'notes',
        'shoot_notes',
        'company_notes',
        'photographer_notes',
        'editor_notes',
        'admin_issue_notes',
        'status',
        'workflow_status',
        'shoot_type',
        'reshoot_of_shoot_id',
        'root_shoot_id',
        'complimentary_reshoot_idempotency_key',
        'complimentary_reshoot_request_hash',
        'service_area_kind',
        'service_area_value',
        'shoot_ready_notified_at',
        'cubicasa_idempotency_key',
        'product_status',
        'created_by',
        'updated_by',
        'photos_uploaded_at',
        'editing_completed_at',
        'admin_verified_at',
        'verified_by',
        'is_flagged',
        'issues_resolved_at',
        'issues_resolved_by',
        'submitted_for_review_at',
        'package_name',
        'package_services_included',
        'expected_final_count',
        'bracket_mode',
        'expected_raw_count',
        'raw_photo_count',
        'edited_photo_count',
        'extra_photo_count',
        'raw_missing_count',
        'edited_missing_count',
        'missing_raw',
        'missing_final',
        'hero_image',
        'weather_summary',
        'weather_temperature',
        // Integration fields
        'mls_id',
        'mls_image_width',
        'listing_source',
        'property_details',
        'tour_links',
        'integration_flags',
        'bright_mls_publish_status',
        'bright_mls_last_published_at',
        'bright_mls_response',
        'bright_mls_manifest_id',
        'iguide_tour_url',
        'iguide_floorplans',
        'iguide_last_synced_at',
        'iguide_property_id',
        'iguide_work_order_id',
        'iguide_data',
        'cubicasa_order_id',
        'cubicasa_external_id',
        'cubicasa_status',
        'cubicasa_product_type',
        'cubicasa_tour_url',
        'cubicasa_floorplans',
        'cubicasa_data',
        'cubicasa_last_synced_at',
        'cubicasa_last_status_at',
        'cubicasa_sync_status',
        'cubicasa_sync_job_id',
        'cubicasa_sync_started_at',
        'cubicasa_last_sync_error',
        'is_private_listing',
        'is_featured',
        'featured_requested_at',
        'featured_requested_by',
        'featured_approved_at',
        'featured_approved_by',
        'featured_homepage_title',
        'featured_homepage_location',
        'featured_homepage_subtitle',
        'featured_homepage_cta_label',
        'featured_homepage_cta_href',
        'is_listing_hidden',
        'listing_type',
        'property_status',
        // MMM Integration
        'mmm_status',
        'mmm_order_number',
        'mmm_buyer_cookie',
        'mmm_redirect_url',
        'mmm_last_punchout_at',
        'mmm_last_order_at',
        'mmm_last_error',
        // Approval workflow fields
        'approval_notes',
        'approved_at',
        'approved_by',
        'declined_at',
        'declined_by',
        'declined_reason',
        // Cancellation request fields
        'cancellation_requested_at',
        'cancellation_requested_by',
        'cancellation_reason',
        // Hold request fields
        'hold_requested_at',
        'hold_requested_by',
        'hold_reason',
        // Photographer/sales rep payment tracking
        'photographer_paid_at',
        'photographer_paid_invoice_id',
        'sales_rep_paid_at',
        'sales_rep_paid_invoice_id',
        'sales_rep_pay_enabled',
        // External booking sync fields
        'alternate_scheduled_date',
        'alternate_time',
        'alternate_scheduled_at',
        'requested_photographers',
        'external_booking_payload',
        'external_booking_warnings',
        'external_booking_mapping_status',
        // Delivery media order (see DeliveryMediaOrderService)
        'media_order_version',
        'delivery_media_order',
        'delivery_media_order_version',
        'delivery_media_order_at',
    ];

    protected $casts = [
        'auto_delivery_enabled' => 'boolean',
        'active_work_started_at' => 'datetime',
        'active_work_is_reopened' => 'boolean',
        'active_work_completed_at' => 'datetime',
        'active_work_at' => 'datetime',
        'scheduled_date' => 'date',
        'scheduled_at' => 'datetime',
        'timezone' => 'string',
        'latitude' => 'float',
        'longitude' => 'float',
        'completed_at' => 'datetime',
        'shoot_ready_notified_at' => 'datetime',
        'bypass_paywall' => 'boolean',
        'require_full_payment_before_downloads' => 'boolean',
        'photos_uploaded_at' => 'datetime',
        'editing_completed_at' => 'datetime',
        'admin_verified_at' => 'datetime',
        'issues_resolved_at' => 'datetime',
        'submitted_for_review_at' => 'datetime',
        'is_flagged' => 'boolean',
        'base_quote' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_quote' => 'decimal:2',
        'expected_final_count' => 'integer',
        'bracket_mode' => 'integer',
        'expected_raw_count' => 'integer',
        'raw_photo_count' => 'integer',
        'edited_photo_count' => 'integer',
        'extra_photo_count' => 'integer',
        'raw_missing_count' => 'integer',
        'edited_missing_count' => 'integer',
        'missing_raw' => 'boolean',
        'missing_final' => 'boolean',
        'package_services_included' => 'array',
        'property_details' => 'array',
        'integration_flags' => 'array',
        'media_order_version' => 'integer',
        'delivery_media_order' => 'array',
        'delivery_media_order_version' => 'integer',
        'delivery_media_order_at' => 'datetime',
        'mls_image_width' => 'integer',
        'iguide_floorplans' => 'array',
        'iguide_data' => 'array',
        'cubicasa_floorplans' => 'array',
        'cubicasa_data' => 'array',
        'cubicasa_last_synced_at' => 'datetime',
        'cubicasa_last_status_at' => 'datetime',
        'cubicasa_sync_started_at' => 'datetime',
        'bright_mls_last_published_at' => 'datetime',
        'iguide_last_synced_at' => 'datetime',
        'is_private_listing' => 'boolean',
        'is_featured' => 'boolean',
        'featured_requested_at' => 'datetime',
        'featured_approved_at' => 'datetime',
        'is_listing_hidden' => 'boolean',
        'listing_type' => 'string',
        'property_status' => 'string',
        'mmm_last_punchout_at' => 'datetime',
        'mmm_last_order_at' => 'datetime',
        'approved_at' => 'datetime',
        'declined_at' => 'datetime',
        'tour_links' => 'array',
        'mls_video_selection' => 'array',
        'cancellation_requested_at' => 'datetime',
        'hold_requested_at' => 'datetime',
        'photographer_paid_at' => 'datetime',
        'sales_rep_paid_at' => 'datetime',
        'standing_editor_notes_hidden' => 'boolean',
        'standing_editor_notes_snapshot' => 'array',
        'sales_rep_pay_enabled' => 'boolean',
        'reshoot_of_shoot_id' => 'integer',
        'root_shoot_id' => 'integer',
        // External booking sync fields (alternate_time and external_booking_mapping_status
        // remain plain strings — intentionally not cast).
        'alternate_scheduled_date' => 'date',
        'alternate_scheduled_at' => 'datetime',
        'requested_photographers' => 'array',
        'external_booking_payload' => 'array',
        'external_booking_warnings' => 'array',
    ];

    // Unified workflow status constants
    const STATUS_REQUESTED = 'requested'; // client-submitted, awaiting admin/rep approval
    const STATUS_SCHEDULED = 'scheduled'; // shoot is booked/approved
    const STATUS_UPLOADED = 'uploaded';   // photos uploaded by photographer/admin
    const STATUS_EDITING = 'editing';     // sent to editor, in progress
    const STATUS_REVIEW = 'review';       // editor submitted edits, awaiting editing manager review
    const STATUS_READY = 'ready';         // edited files uploaded, awaiting admin finalize
    const STATUS_DELIVERED = 'delivered'; // finalized and delivered to client
    const STATUS_ACTIVE = 'active';       // delivered work with outstanding additional services
    const STATUS_ON_HOLD = 'on_hold';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_DECLINED = 'declined';   // admin/rep declined the shoot request

    public const SHOOT_TYPE_STANDARD = 'standard';
    public const SHOOT_TYPE_COMPLIMENTARY = 'complimentary';
    public const SHOOT_TYPE_COMPLIMENTARY_RESHOOT = 'complimentary_reshoot';
    public const SHOOT_TYPE_SAMPLE_UPLOAD = 'sample_upload';
    public const SHOOT_TYPE_INTERNAL_TEST = 'internal_test';
    public const SHOOT_TYPE_PRICING_PENDING = 'pricing_pending';

    public const PRODUCT_STATUS_HAS_PRODUCT = 'has_product';
    public const PRODUCT_STATUS_NO_PRODUCT = 'no_product';
    public const PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT = 'zero_dollar_product';

    public const PAYMENT_STATUS_NO_PAYMENT_REQUIRED = 'no_payment_required';

    // External booking auto-mapping status constants
    public const MAPPING_STATUS_FULLY_MAPPED = 'fully_mapped';
    public const MAPPING_STATUS_PARTIALLY_MAPPED = 'partially_mapped';
    public const MAPPING_STATUS_NEEDS_REVIEW = 'needs_review';

    public const INTERNAL_NO_CHARGE_SHOOT_TYPES = [
        self::SHOOT_TYPE_COMPLIMENTARY,
        self::SHOOT_TYPE_COMPLIMENTARY_RESHOOT,
        self::SHOOT_TYPE_SAMPLE_UPLOAD,
        self::SHOOT_TYPE_INTERNAL_TEST,
        self::SHOOT_TYPE_PRICING_PENDING,
    ];

    // Legacy aliases (all map to the unified statuses above)
    const WORKFLOW_BOOKED = self::STATUS_SCHEDULED;
    const WORKFLOW_RAW_UPLOAD_PENDING = self::STATUS_SCHEDULED;
    const WORKFLOW_RAW_UPLOADED = self::STATUS_UPLOADED;
    const WORKFLOW_RAW_ISSUE = self::STATUS_UPLOADED;
    const WORKFLOW_EDITING = self::STATUS_EDITING;
    const WORKFLOW_READY_FOR_CLIENT = self::STATUS_READY;
    const WORKFLOW_ON_HOLD = self::STATUS_ON_HOLD;
    const WORKFLOW_ADMIN_VERIFIED = self::STATUS_DELIVERED;
    const WORKFLOW_COMPLETED = self::STATUS_DELIVERED;

    // Backwards compatibility - 'completed' maps to 'uploaded'
    const STATUS_COMPLETED = self::STATUS_UPLOADED;

    /**
     * Whether this shoot is an internal/simulator test shoot. Test shoots must never
     * dispatch real client/photographer notifications (test-mode safety, feature #5).
     */
    public function isInternalTestShoot(): bool
    {
        return $this->shoot_type === self::SHOOT_TYPE_INTERNAL_TEST;
    }

    /**
     * Whether external client/photographer notifications must stay quiet.
     *
     * Import drafts and internal test shoots are always muted. Legacy imports may
     * also carry notifications_suppressed from bulk import; that flag is only for
     * import-time quieting and must be released on any post-import meaningful action
     * (finalize, update, delivery, payment, manual message) so new events notify.
     */
    public function suppressesExternalNotifications(): bool
    {
        if ($this->isImportDraft()) {
            return true;
        }

        return $this->isInternalTestShoot()
            || data_get($this->external_booking_payload, 'legacy_migration.notifications_suppressed') === true;
    }

    /** True when the legacy-import mute flag is still set (not drafts/tests alone). */
    public function isLegacyImportNotificationMuted(): bool
    {
        return data_get($this->external_booking_payload, 'legacy_migration.notifications_suppressed') === true;
    }

    /**
     * Human-readable reason external notifications are suppressed, or null when they are not.
     */
    public function externalNotificationSuppressionReason(): ?string
    {
        if ($this->isImportDraft()) {
            return 'Import draft: external notifications suppressed';
        }

        if ($this->isInternalTestShoot()) {
            return 'Internal test: external side effects suppressed';
        }

        if (data_get($this->external_booking_payload, 'legacy_migration.notifications_suppressed') === true) {
            return 'Legacy import: external notifications suppressed until released';
        }

        return null;
    }

    /**
     * Clear the legacy-import notification mute on this shoot and related invoices.
     *
     * Mute exists only to quiet bulk import-time side effects. Post-import ops
     * (finalize, staff update, re-deliver, payment, manual SMS/email, schedule/
     * approve automations) must call this (or releaseLegacyImportMuteForPostImportOperation)
     * before notification gates so new events are not permanently silenced.
     *
     * @return bool true when a shoot or related invoice mute flag was cleared
     */
    public function releaseExternalNotifications(string $reason = 'manual'): bool
    {
        $released = false;

        if (data_get($this->external_booking_payload, 'legacy_migration.notifications_suppressed') === true) {
            $payload = $this->external_booking_payload ?? [];
            data_set($payload, 'legacy_migration.notifications_suppressed', false);
            data_set($payload, 'legacy_migration.notifications_released_at', now()->toIso8601String());
            data_set($payload, 'legacy_migration.notifications_released_reason', $reason);

            $this->forceFill(['external_booking_payload' => $payload])->save();
            $released = true;
        }

        if (! $this->exists) {
            return $released;
        }

        $invoiceIds = collect();
        $invoiceIds = $invoiceIds->merge(
            Invoice::query()->where('shoot_id', $this->id)->pluck('id')
        );
        $invoiceIds = $invoiceIds->merge($this->invoices()->pluck('invoices.id'));
        $invoiceIds = $invoiceIds->merge(
            Invoice::query()
                ->whereHas('items', fn ($query) => $query->where('shoot_id', $this->id))
                ->pluck('id')
        );

        foreach ($invoiceIds->unique()->filter() as $invoiceId) {
            $invoice = Invoice::query()->find($invoiceId);
            if ($invoice && $invoice->releaseExternalNotifications($reason)) {
                $released = true;
            }
        }

        return $released;
    }

    /**
     * Release legacy-import mute for a post-import notification path.
     * Never clears import-draft or internal-test suppression.
     * No-ops quickly when the legacy mute flag is already clear.
     */
    public function releaseLegacyImportMuteForPostImportOperation(string $reason): bool
    {
        if ($this->isImportDraft() || $this->isInternalTestShoot()) {
            return false;
        }

        if (! $this->isLegacyImportNotificationMuted()) {
            return false;
        }

        return $this->releaseExternalNotifications($reason);
    }

    public function isComplimentaryReshoot(): bool
    {
        return $this->shoot_type === self::SHOOT_TYPE_COMPLIMENTARY_RESHOOT;
    }

    public function forceComplimentaryReshootClientTotals(): static
    {
        if (! $this->isComplimentaryReshoot()) {
            return $this;
        }

        $this->forceFill([
            'base_quote' => 0,
            'discount_type' => null,
            'discount_value' => null,
            'discount_amount' => 0,
            'tax_percent' => 0,
            'tax_amount' => 0,
            'total_quote' => 0,
            'payment_status' => self::PAYMENT_STATUS_NO_PAYMENT_REQUIRED,
            'bypass_paywall' => true,
            'product_status' => self::PRODUCT_STATUS_ZERO_DOLLAR_PRODUCT,
        ]);

        return $this;
    }

    /**
     * Compact internal-only accounting overview for a complimentary reshoot.
     * Callers are responsible for role-gating this payload.
     *
     * @return array<string, mixed>|null
     */
    public function complimentaryReshootOverview(): ?array
    {
        if (! $this->isComplimentaryReshoot()) {
            return null;
        }

        // Presenter code decorates the live model with array attributes such as
        // `serviceItems`; resolve a clean model so those aliases cannot collide
        // with Eloquent relation loading.
        $overviewShoot = static::query()->with([
            'serviceItems.service',
            'compReshootItems',
            'compensations',
            'editorPayouts',
        ])->find($this->id);
        if (! $overviewShoot) {
            return null;
        }

        $activeCompensations = $overviewShoot->compensations->whereNull('voided_at');
        $photographerTotal = round((float) $activeCompensations
            ->where('recipient_type', ShootCompensation::RECIPIENT_PHOTOGRAPHER)
            ->sum('amount'), 2);
        $salesRepTotal = round((float) $activeCompensations
            ->where('recipient_type', ShootCompensation::RECIPIENT_SALES_REP)
            ->sum('amount'), 2);
        $staffCompensationTotal = round($photographerTotal + $salesRepTotal, 2);
        $editorActualTotal = round((float) $overviewShoot->editorPayouts->sum('payout_amount'), 2);
        $editingServiceCount = $overviewShoot->serviceItems
            ->filter(fn (ShootService $item) => $item->service?->requiresEditing())
            ->count();
        $editorPayoutCount = $overviewShoot->editorPayouts->count();
        $editorCostStatus = match (true) {
            $editingServiceCount === 0 => 'not_applicable',
            $editorPayoutCount === 0 => 'pending',
            $editorPayoutCount < $editingServiceCount => 'partial',
            default => 'final',
        };
        $companyCostActualToDate = round($staffCompensationTotal + $editorActualTotal, 2);
        $reasonCodes = $overviewShoot->compReshootItems->pluck('reason_code')->filter()->unique()->values();

        return [
            'reason_code' => $reasonCodes->count() === 1 ? $reasonCodes->first() : null,
            'reason_codes' => $reasonCodes->all(),
            'client_charge_total' => 0.0,
            'nominal_value_total' => round((float) $overviewShoot->serviceItems->sum('nominal_value_snapshot'), 2),
            'photographer_compensation_total' => $photographerTotal,
            'sales_rep_compensation_total' => $salesRepTotal,
            'staff_compensation_total' => $staffCompensationTotal,
            'editor_payout_actual_total' => $editorActualTotal,
            'editor_cost_status' => $editorCostStatus,
            'company_cost_actual_to_date' => $companyCostActualToDate,
            'company_cost_total' => in_array($editorCostStatus, ['not_applicable', 'final'], true)
                ? $companyCostActualToDate
                : null,
            'company_cost_is_final' => in_array($editorCostStatus, ['not_applicable', 'final'], true),
        ];
    }

    /**
     * Admin-only affected-source mappings for the shoot overview modal.
     * Callers must role-gate this payload.
     *
     * @return list<array<string, mixed>>
     */
    public function complimentaryReshootServiceLinks(): array
    {
        if (! $this->isComplimentaryReshoot()) {
            return [];
        }

        return CompReshootItem::query()
            ->with([
                'responsibleStaff:id,name',
                'sourceServiceItem:id,shoot_id,service_id',
                'sourceServiceItem.service:id,name',
            ])
            ->where('shoot_id', $this->id)
            ->orderBy('id')
            ->get()
            ->map(function (CompReshootItem $item) {
                $sourceServiceId = $item->source_service_id_snapshot
                    ?? $item->sourceServiceItem?->service_id;
                $sourceServiceName = $item->source_service_name_snapshot
                    ?? $item->sourceServiceItem?->service?->name;
                $responsibleStaffName = $item->responsibleStaff?->name;

                return [
                    'id' => $item->id,
                    'reshoot_shoot_id' => $this->id,
                    'reshootShootId' => $this->id,
                    'reshoot_shoot_service_id' => $item->shoot_service_id,
                    'reshootShootServiceId' => $item->shoot_service_id,
                    'shoot_service_id' => $item->shoot_service_id,
                    'shootServiceId' => $item->shoot_service_id,
                    'source_shoot_id' => $item->sourceServiceItem?->shoot_id,
                    'sourceShootId' => $item->sourceServiceItem?->shoot_id,
                    'source_shoot_service_id' => $item->source_shoot_service_id,
                    'sourceShootServiceId' => $item->source_shoot_service_id,
                    'source_service_id' => $sourceServiceId,
                    'sourceServiceId' => $sourceServiceId,
                    'source_service_name' => $sourceServiceName,
                    'sourceServiceName' => $sourceServiceName,
                    'source_service' => [
                        'id' => $sourceServiceId,
                        'name' => $sourceServiceName,
                    ],
                    'reason_code' => $item->reason_code,
                    'reasonCode' => $item->reason_code,
                    'reason_note' => $item->reason_note,
                    'reasonNote' => $item->reason_note,
                    'responsibility' => $item->responsibility,
                    'responsible_staff_id' => $item->responsible_staff_id,
                    'responsibleStaffId' => $item->responsible_staff_id,
                    'responsible_staff_name' => $responsibleStaffName,
                    'responsibleStaffName' => $responsibleStaffName,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Compact admin-only child/root-chain summaries for the original-shoot modal.
     *
     * @return list<array<string, mixed>>
     */
    public function relatedReshootSummaries(): array
    {
        $rootId = (int) ($this->root_shoot_id ?: $this->id);

        return static::query()
            ->with(['compReshootItems', 'serviceItems.service:id,name'])
            ->where('id', '!=', $this->id)
            ->where(function ($query) use ($rootId) {
                $query->where('reshoot_of_shoot_id', $this->id)
                    ->orWhere('root_shoot_id', $rootId);
            })
            ->orderBy('created_at')
            ->get([
                'id',
                'shoot_type',
                'status',
                'scheduled_at',
                'scheduled_date',
                'time',
                'address',
                'city',
                'state',
                'zip',
                'reshoot_of_shoot_id',
                'root_shoot_id',
            ])
            ->map(function (Shoot $reshoot) {
                $reasonCodes = $reshoot->compReshootItems
                    ->pluck('reason_code')
                    ->filter()
                    ->unique()
                    ->values();
                $reasonNotes = $reshoot->compReshootItems
                    ->pluck('reason_note')
                    ->filter(fn ($note) => trim((string) $note) !== '')
                    ->unique()
                    ->values();
                $affectedServiceNames = $reshoot->compReshootItems
                    ->pluck('service_name_snapshot')
                    ->filter()
                    ->merge($reshoot->serviceItems->pluck('service.name')->filter())
                    ->unique()
                    ->values();
                $scheduledAt = $reshoot->scheduled_at?->toIso8601String();
                $scheduledDate = $reshoot->scheduled_date?->toDateString();
                $fullAddress = collect([
                    $reshoot->address,
                    $reshoot->city,
                    trim(implode(' ', array_filter([$reshoot->state, $reshoot->zip]))),
                ])->filter(fn ($part) => trim((string) $part) !== '')->implode(', ');
                $classification = $reshoot->isComplimentaryReshoot()
                    ? 'complimentary_reshoot'
                    : 'additional_work';

                return [
                    'id' => $reshoot->id,
                    'shoot_type' => $reshoot->shoot_type,
                    'shootType' => $reshoot->shoot_type,
                    'classification' => $classification,
                    'status' => $reshoot->status,
                    'scheduled_at' => $scheduledAt,
                    'scheduledAt' => $scheduledAt,
                    'scheduled_date' => $scheduledDate,
                    'scheduledDate' => $scheduledDate,
                    'address' => $reshoot->address,
                    'full_address' => $fullAddress,
                    'fullAddress' => $fullAddress,
                    'reason_code' => $reasonCodes->count() === 1 ? $reasonCodes->first() : null,
                    'reasonCode' => $reasonCodes->count() === 1 ? $reasonCodes->first() : null,
                    'reason_codes' => $reasonCodes->all(),
                    'reason_note' => $reasonNotes->count() === 1 ? $reasonNotes->first() : null,
                    'reasonNote' => $reasonNotes->count() === 1 ? $reasonNotes->first() : null,
                    'affected_service_names' => $affectedServiceNames->all(),
                    'affectedServiceNames' => $affectedServiceNames->all(),
                    'reshoot_of_shoot_id' => $reshoot->reshoot_of_shoot_id,
                    'root_shoot_id' => $reshoot->root_shoot_id,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Client-safe related shoots: intentionally excludes reason, responsibility,
     * nominal value and every staff-cost field.
     *
     * @return list<array<string, mixed>>
     */
    public function safeRelatedReshootSummaries(): array
    {
        $rootId = (int) ($this->root_shoot_id ?: $this->id);
        $allowedShootIds = static::query()
            ->where('client_id', $this->client_id)
            ->where('id', '!=', $this->id)
            ->where(function ($query) use ($rootId) {
                $query->where('reshoot_of_shoot_id', $this->id)
                    ->orWhere('root_shoot_id', $rootId);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return collect($this->relatedReshootSummaries())
            ->whereIn('id', $allowedShootIds)
            ->map(fn (array $summary) => collect($summary)->only([
                'id',
                'shoot_type',
                'shootType',
                'classification',
                'status',
                'scheduled_at',
                'scheduledAt',
                'scheduled_date',
                'scheduledDate',
                'address',
                'full_address',
                'fullAddress',
                'affected_service_names',
                'affectedServiceNames',
                'reshoot_of_shoot_id',
                'root_shoot_id',
            ])->all())
            ->values()
            ->all();
    }

    /**
     * Safe parent/root context shared with the shoot owner and operations staff.
     *
     * @return array{parent: ?array, root: ?array}
     */
    public function safeReshootLineageContext(): array
    {
        $ids = collect([$this->reshoot_of_shoot_id, $this->root_shoot_id])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $shoots = $ids->isEmpty()
            ? collect()
            : static::query()
                ->with('serviceItems.service:id,name')
                ->where('client_id', $this->client_id)
                ->whereIn('id', $ids->all())
                ->get()
                ->keyBy('id');

        return [
            'parent' => $this->safeLineageShootSummary(
                $shoots->get((int) $this->reshoot_of_shoot_id)
            ),
            'root' => $this->safeLineageShootSummary(
                $shoots->get((int) $this->root_shoot_id)
            ),
        ];
    }

    private function safeLineageShootSummary(?Shoot $shoot): ?array
    {
        if (! $shoot) {
            return null;
        }

        $scheduledAt = $shoot->scheduled_at?->toIso8601String();
        $scheduledDate = $shoot->scheduled_date?->toDateString();
        $serviceNames = $shoot->serviceItems
            ->pluck('service.name')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $fullAddress = collect([
            $shoot->address,
            $shoot->city,
            trim(implode(' ', array_filter([$shoot->state, $shoot->zip]))),
        ])->filter(fn ($part) => trim((string) $part) !== '')->implode(', ');

        return [
            'id' => $shoot->id,
            'shoot_type' => $shoot->shoot_type,
            'shootType' => $shoot->shoot_type,
            'status' => $shoot->status,
            'scheduled_at' => $scheduledAt,
            'scheduledAt' => $scheduledAt,
            'scheduled_date' => $scheduledDate,
            'scheduledDate' => $scheduledDate,
            'address' => $shoot->address,
            'full_address' => $fullAddress,
            'fullAddress' => $fullAddress,
            'service_names' => $serviceNames,
            'serviceNames' => $serviceNames,
        ];
    }

    public function client()
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function reshootOf()
    {
        return $this->belongsTo(self::class, 'reshoot_of_shoot_id');
    }

    public function rootShoot()
    {
        return $this->belongsTo(self::class, 'root_shoot_id');
    }

    public function complimentaryReshoots()
    {
        return $this->hasMany(self::class, 'reshoot_of_shoot_id');
    }

    public function reshootChildren()
    {
        return $this->hasMany(self::class, 'reshoot_of_shoot_id');
    }

    public function rootReshootDescendants()
    {
        return $this->hasMany(self::class, 'root_shoot_id');
    }

    public function compReshootItems()
    {
        return $this->hasMany(CompReshootItem::class);
    }

    public function compensations()
    {
        return $this->hasMany(ShootCompensation::class);
    }

    public function editorPayouts()
    {
        return $this->hasMany(EditorPayout::class);
    }

    public function photographer()
    {
        return $this->belongsTo(User::class, 'photographer_id');
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'editor_id');
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * Whether this shoot has at least one booked service that produces iGUIDE
     * deliverables (floor plans / iGuide tours). Used to gate auto sync &
     * ingestion so we don't pull iGuide data for shoots that didn't book
     * floorplan / 2D floorplan / 3D floorplan / iGuide services.
     */
    public function hasIguideEligibleService(): bool
    {
        if ($this->isInternalTestShoot()) {
            return false;
        }

        $needles = ['iguide', 'floorplan', 'floor plan'];

        $matches = static function (?string $value) use ($needles): bool {
            if (!is_string($value) || $value === '') {
                return false;
            }
            $haystack = strtolower($value);
            foreach ($needles as $needle) {
                if (str_contains($haystack, $needle)) {
                    return true;
                }
            }
            return false;
        };

        // Fast check on the legacy single-service columns.
        if ($matches($this->service_category)) {
            return true;
        }
        if ($this->service && $matches($this->service->name)) {
            return true;
        }

        // Per-service rows in the shoot_service pivot.
        $services = $this->relationLoaded('services')
            ? $this->services
            : $this->services()->with('category')->get();

        foreach ($services as $service) {
            if ($matches($service->name)) {
                return true;
            }
            $categoryName = $service->category?->name;
            if ($matches($categoryName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Service name fragments that mean a shoot should get a CubiCasa order.
     * Shared by the model check and the Property Scan query.
     */
    public const CUBICASA_ELIGIBLE_NEEDLES = [
        'cubicasa',
        'cubi casa',
        'cubi-casa',
        'scan',
        'floorplan',
        'floor plan',
        'gla',
        '2d floor',
        '3d floor',
    ];

    // Automatic provider orders use the catalog's standalone floor-plan
    // categories. A name containing "floor plan" may instead belong to iGuide
    // or Matterport; broad discovery matching must never authorize an order.
    public const CUBICASA_AUTO_ORDER_CATEGORIES = ['floor plans', 'photos & floor plans'];

    public function hasCubiCasaAutoOrderService(): bool
    {
        return !$this->isInternalTestShoot()
            && self::query()->whereKey($this->getKey())->cubicasaAutoOrderEligible()->exists();
    }

    public function scopeCubicasaAutoOrderEligible(Builder $query): Builder
    {
        $category = fn ($q) => $q->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(name))'), self::CUBICASA_AUTO_ORDER_CATEGORIES);
        return $query->where(function ($q) use ($category) {
            $q->whereHas('services.category', $category)
                ->orWhere(function ($legacy) use ($category) {
                    $legacy->whereDoesntHave('services')->whereHas('service.category', $category);
                });
        });
    }

    public static function textMatchesCubicasaService(?string $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        $haystack = strtolower($value);
        foreach (self::CUBICASA_ELIGIBLE_NEEDLES as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this shoot has at least one booked service that produces CubiCasa
     * deliverables (CubiCasa scans, GLA, 2D/3D floor plans). Used to gate auto
     * sync & ingestion so we don't pull CubiCasa data for shoots that didn't
     * book a relevant service.
     */
    public function hasCubiCasaEligibleService(): bool
    {
        if ($this->isInternalTestShoot()) {
            return false;
        }

        if (self::textMatchesCubicasaService($this->service_category)) {
            return true;
        }
        if ($this->service && self::textMatchesCubicasaService($this->service->name)) {
            return true;
        }

        $services = $this->relationLoaded('services')
            ? $this->services
            : $this->services()->with('category')->get();

        foreach ($services as $service) {
            if (self::textMatchesCubicasaService($service->name)) {
                return true;
            }
            if (self::textMatchesCubicasaService($service->category?->name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * SQL form of {@see hasCubiCasaEligibleService()} service matching.
     * Internal-test and lifecycle exclusions stay with the caller.
     */
    public function scopeCubicasaEligible(Builder $query): Builder
    {
        $needles = self::CUBICASA_ELIGIBLE_NEEDLES;
        $matchColumn = function ($inner, string $column) use ($needles): void {
            $inner->where(function ($match) use ($needles, $column) {
                foreach ($needles as $needle) {
                    $match->orWhereRaw('LOWER('.$column.') LIKE ?', ['%'.$needle.'%']);
                }
            });
        };

        return $query->where(function ($outer) use ($matchColumn) {
            $outer->where(function ($category) use ($matchColumn) {
                $matchColumn($category, 'shoots.service_category');
            })->orWhereHas('service', function ($service) use ($matchColumn) {
                $matchColumn($service, 'name');
            })->orWhereHas('services', function ($services) use ($matchColumn) {
                $services->where(function ($named) use ($matchColumn) {
                    $matchColumn($named, 'name');
                    $named->orWhereHas('category', function ($category) use ($matchColumn) {
                        $matchColumn($category, 'name');
                    });
                });
            });
        });
    }

    public function services()
    {
        return $this->belongsToMany(Service::class, 'shoot_service')
            ->using(ShootServicePivot::class)
            ->withPivot([
                'id',
                'shoot_unit_id',
                'client_key',
                'duration_minutes',
                'contracted_photo_count',
                'price',
                'nominal_value_snapshot',
                'quantity',
                'photographer_pay',
                'payout_snapshot',
                'photographer_id',
                'editor_id',
                'editing_completed_at',
                'video_editor_id',
                'video_editing_completed_at',
                'scheduled_at',
                'workflow_status',
                'delivery_status',
                'ready_at',
                'delivered_at',
                'cancelled_at',
                'is_deliverable',
                'force_unlock_delivery',
                'unlock_reason',
                'unlocked_by',
            ])
            ->withTimestamps();
    }

    public function serviceItems()
    {
        return $this->hasMany(ShootService::class);
    }

    public function deliveryAttachments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ShootDeliveryAttachment::class);
    }

    public function units()
    {
        return $this->hasMany(ShootUnit::class, 'shoot_id')->orderBy('sort_order')->orderBy('id');
    }

    public function ghostUsers()
    {
        return $this->belongsToMany(User::class, 'shoot_ghost_users')
            ->withTimestamps();
    }

    /**
     * BelongsToMany relationship to photographers via shoot_service pivot
     * This enables easy payout grouping by photographer
     */
    public function servicePhotographers()
    {
        return $this->belongsToMany(User::class, 'shoot_service', 'shoot_id', 'photographer_id')
            ->withPivot(['service_id', 'price', 'quantity', 'photographer_pay'])
            ->withTimestamps();
    }

    /**
     * Get all unique photographers assigned to services in this shoot
     * Returns a collection of User models
     */
    public function getUniqueServicePhotographers(): \Illuminate\Support\Collection
    {
        return User::whereIn('id', function ($query) {
            $query->select('photographer_id')
                ->from('shoot_service')
                ->where('shoot_id', $this->id)
                ->whereNotNull('photographer_id');
        })->get();
    }

    /**
     * Get photographer pay grouped by photographer ID
     * Uses fallback: service.photographer_id ?? shoot.photographer_id
     * 
     * Returns: Collection [photographer_id => total_pay]
     * 
     * THIS IS THE CORRECT METHOD FOR PAYOUT CALCULATIONS
     */
    public function getPhotographerPayByPhotographer(): \Illuminate\Support\Collection
    {
        if (!$this->relationLoaded('services')) {
            $this->load('services');
        }

        if (is_array($this->services)) {
            return collect($this->services)
                ->groupBy(function ($service) {
                    return $service['resolved_photographer_id'] ?? $service['photographer_id'] ?? null;
                })
                ->map(function ($services) {
                    return $services->sum(function ($service) {
                        $pay = $service['photographer_pay'] ?? 0;
                        $quantity = $service['quantity'] ?? 1;
                        return (float) $pay * (int) $quantity;
                    });
                })->filter(function ($pay, $photographerId) {
                    return $photographerId !== null;
                });
        }

        $fallbackPhotographerId = $this->photographer_id;

        return $this->services->groupBy(function ($service) use ($fallbackPhotographerId) {
            // FALLBACK RULE: service photographer_id ?? shoot photographer_id
            return $service->pivot->photographer_id ?? $fallbackPhotographerId;
        })->map(function ($services) {
            return $services->sum(function ($service) {
                $pay = $service->pivot->photographer_pay ?? 0;
                $quantity = $service->pivot->quantity ?? 1;
                return (float) $pay * $quantity;
            });
        })->filter(function ($pay, $photographerId) {
            // Filter out null photographer entries
            return $photographerId !== null;
        });
    }

    /**
     * Get resolved photographer for a service (with fallback)
     * Returns photographer_id from pivot, or falls back to shoot.photographer_id
     */
    public function getResolvedPhotographerForService(int $serviceId): ?int
    {
        $service = $this->services->firstWhere('id', $serviceId);
        if (!$service) {
            return $this->photographer_id;
        }
        
        return $service->pivot->photographer_id ?? $this->photographer_id;
    }

    /**
     * Get the photographer assigned to a specific service
     */
    public function getPhotographerForService(int $serviceId): ?User
    {
        $pivot = DB::table('shoot_service')
            ->where('shoot_id', $this->id)
            ->where('service_id', $serviceId)
            ->first();

        if (!$pivot || !$pivot->photographer_id) {
            return null;
        }

        return User::find($pivot->photographer_id);
    }

    /**
     * Get service-photographer mapping for this shoot
     * Returns array of [service_id => photographer_id]
     */
    public function getServicePhotographerMap(): array
    {
        return DB::table('shoot_service')
            ->where('shoot_id', $this->id)
            ->whereNotNull('photographer_id')
            ->pluck('photographer_id', 'service_id')
            ->toArray();
    }

    /**
     * Assign a photographer to a specific service in this shoot
     */
    public function assignPhotographerToService(int $serviceId, ?int $photographerId): bool
    {
        $updated = DB::table('shoot_service')
            ->where('shoot_id', $this->id)
            ->where('service_id', $serviceId)
            ->update(['photographer_id' => $photographerId]) > 0;

        if ($updated) {
            // Bracket size is an execution property of this assignment, so it is
            // snapshotted from the incoming photographer's preference here rather
            // than resolved live later: if that photographer later changes their
            // preference, shoots already assigned to them must not silently
            // re-divide. The resolver refuses to move the value once raw files
            // exist, which keeps an existing stack's divisor intact — changing it
            // then is a deliberate Change & Restack, not a side effect of
            // reassignment.
            $item = $this->serviceItems()->where('service_id', $serviceId)->first();
            if ($item) {
                app(\App\Services\Shoots\BracketModeResolver::class)
                    ->snapshotOnAssignment($item, $photographerId);
            }
        }

        return $updated;
    }

    public function assignEditorToService(int $serviceId, ?int $editorId, ?string $editingCompletedAt = null): bool
    {
        return DB::table('shoot_service')
            ->where('shoot_id', $this->id)
            ->where('service_id', $serviceId)
            ->update([
                'editor_id' => $editorId,
                'editing_completed_at' => $editingCompletedAt,
            ]) > 0;
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function issuesResolvedBy()
    {
        return $this->belongsTo(User::class, 'issues_resolved_by');
    }

    public function files()
    {
        return $this->hasMany(ShootFile::class);
    }

    public function projects()
    {
        return $this->hasMany(Project::class);
    }

    public function featuredHomepageImages()
    {
        return $this->hasMany(FeaturedShootImage::class)->orderBy('sort_order');
    }

    public function shareLinks()
    {
        return $this->hasMany(ShootShareLink::class);
    }

    public function publicPaymentAccessTokens()
    {
        return $this->hasMany(PublicPaymentAccessToken::class);
    }

    public function activeShareLinks()
    {
        return $this->shareLinks()
            ->where('is_revoked', false)
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function getCanonicalCompletedPayments()
    {
        $payments = $this->relationLoaded('payments')
            ? $this->payments
            : $this->payments()->get();

        return $payments
            ->filter(fn (Payment $payment) => $payment->status === Payment::STATUS_COMPLETED)
            ->unique(fn (Payment $payment) => $this->resolvePaymentDeduplicationKey($payment))
            ->values();
    }

    /**
     * The authoritative amount paid on this shoot: completed payments less refunds.
     *
     * Refunds are subtracted per payment rather than excluding the payment
     * outright. Previously a refunded payment was dropped from the total (its
     * status stopped being `completed`), so refunding $50 of a $500 payment
     * removed the whole $500 and the shoot looked unpaid. Every surface —
     * accounting, client billing, the shoot overview, payment status — reads this
     * one method, so the correction propagates from here.
     */
    public function calculateCanonicalTotalPaid(): float
    {
        $completed = $this->getCanonicalCompletedPayments();

        $gross = (float) $completed->sum(fn (Payment $payment) => (float) $payment->amount);
        $refunded = (float) $completed->sum(fn (Payment $payment) => $payment->refundedAmount());

        return round(max($gross - $refunded, 0), 2);
    }

    /**
     * Total refunded across this shoot's payments.
     *
     * Deliberately wider than {@see getCanonicalCompletedPayments()}: a payment
     * flips to `refunded` once it has been returned in full, so scoping this to
     * completed payments would report 0 refunded for exactly the case where the
     * most money went back. Duplicate provider rows are still collapsed so a
     * refund is never counted twice.
     */
    public function calculateTotalRefunded(): float
    {
        $payments = $this->relationLoaded('payments')
            ? $this->payments
            : $this->payments()->get();

        return round(
            (float) $payments
                ->filter(fn (Payment $payment) => in_array(
                    $payment->status,
                    [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED],
                    true
                ))
                ->unique(fn (Payment $payment) => $this->resolvePaymentDeduplicationKey($payment))
                ->sum(fn (Payment $payment) => $payment->refundedAmount()),
            2
        );
    }

    public function syncPaymentStatusFromRecords(?string $paymentType = null, bool $sendSettlementSummary = true): array
    {
        $previousStatus = $this->payment_status;
        $totalPaid = $this->calculateCanonicalTotalPaid();
        $totalQuote = (float) ($this->total_quote ?? 0);
        $newStatus = $this->isComplimentaryReshoot()
            ? self::PAYMENT_STATUS_NO_PAYMENT_REQUIRED
            : ($totalQuote <= 0.01
                ? 'paid'
                : ($totalPaid <= 0 ? 'unpaid' : ($totalPaid >= $totalQuote ? 'paid' : 'partial')));

        $dirty = false;

        if ($this->payment_status !== $newStatus) {
            $this->payment_status = $newStatus;
            $dirty = true;
        }

        if ($paymentType !== null && $paymentType !== '' && $this->payment_type !== $paymentType) {
            $this->payment_type = $paymentType;
            $dirty = true;
        }

        if ($dirty) {
            $this->save();
        }

        // Stop-on-paid seam (Requirements 5.3, 5.4): when a payment is recorded that flips this
        // shoot to fully paid, proactively cancel any pending payment reminders rather than waiting
        // for the dispatch-time race guard to catch them. Guarded to fire only on the transition to
        // paid so repeated syncs on an already-paid shoot do not re-run cancellation. The dispatch
        // re-check in DispatchScheduledMessages remains the safety net. AutomationService is
        // resolved via the container to avoid coupling the model to the messaging service graph.
        $paymentIsComplete = in_array($newStatus, ['paid', self::PAYMENT_STATUS_NO_PAYMENT_REQUIRED], true);
        $paymentWasComplete = in_array(
            strtolower((string) $previousStatus),
            ['paid', self::PAYMENT_STATUS_NO_PAYMENT_REQUIRED],
            true
        );
        $becamePaid = ! $paymentWasComplete && $paymentIsComplete;
        if ($becamePaid) {
            try {
                app(\App\Services\Messaging\AutomationService::class)->cancelPaymentReminders($this);
            } catch (\Throwable $exception) {
                Log::warning('Failed to cancel payment reminders after shoot became paid', [
                    'shoot_id' => $this->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            // Status sync also reconciles older records. Only a recently
            // completed payment (or an explicit zero-charge edit) should send
            // a summary. An offline intent may have been created days before
            // an admin confirms it, so use its completion update time.
            $newSettlement = ($this->total_quote !== null && $totalQuote <= 0.01)
                || $this->payments()->where('status', Payment::STATUS_COMPLETED)
                    ->where('updated_at', '>=', now()->subHour())->exists();
            if ($sendSettlementSummary && $newSettlement && $this->workflow_status === self::STATUS_DELIVERED && $this->delivery_status === 'delivered') {
                \App\Jobs\MaybeSendShootSummary::dispatch($this->id)->afterCommit();
            }
        }

        $overpaymentAmount = $totalPaid - $totalQuote;
        if ($totalQuote > 0 && $overpaymentAmount > 0.01) {
            Log::warning('Shoot payment overage detected', [
                'shoot_id' => $this->id,
                'total_quote' => $totalQuote,
                'total_paid' => $totalPaid,
                'overpayment_amount' => round($overpaymentAmount, 2),
                'payment_ids' => $this->getCanonicalCompletedPayments()->pluck('id')->all(),
            ]);
        }

        return [
            'total_paid' => $totalPaid,
            'payment_status' => $newStatus,
            'remaining_balance' => max($totalQuote - $totalPaid, 0),
        ];
    }

    public function isNoChargeShoot(): bool
    {
        return (float) ($this->total_quote ?? 0) <= 0.01;
    }

    public function isInternalNoProductShoot(): bool
    {
        return in_array((string) ($this->shoot_type ?? self::SHOOT_TYPE_STANDARD), self::INTERNAL_NO_CHARGE_SHOOT_TYPES, true);
    }

    public function allowsNoMediaDelivery(): bool
    {
        return $this->isInternalNoProductShoot() || $this->isNoChargeShoot();
    }

    public function syncServiceItemRollups(): array
    {
        $items = $this->serviceItems()->get();

        if ($items->isEmpty()) {
            return [
                'delivery_status' => $this->delivery_status ?? 'not_started',
                'workflow_status' => $this->workflow_status,
            ];
        }

        $deliverableItems = $items->filter(function (ShootService $item) {
            return $item->is_deliverable
                && ! $item->cancelled_at
                && $item->workflow_status !== ShootService::WORKFLOW_CANCELLED
                && $item->delivery_status !== ShootService::DELIVERY_CANCELLED
                && ! data_get($item->payout_snapshot, 'billing_correction_only', false);
        });

        $isDelivered = fn (ShootService $item) => app(\App\Services\Shoots\DeliveryPlanService::class)->itemResolved($this, $item);
        if ($deliverableItems->isEmpty()) {
            $deliveryStatus = 'delivered';
        } elseif ($deliverableItems->every($isDelivered)) {
            $deliveryStatus = 'delivered';
        } elseif ($deliverableItems->contains($isDelivered) || app(\App\Services\Shoots\DeliveryPlanService::class)->hasReleasedComponents($this)) {
            $deliveryStatus = 'partially_delivered';
        } else {
            $deliveryStatus = 'not_started';
        }

        if ($this->delivery_status !== $deliveryStatus) {
            $this->delivery_status = $deliveryStatus;
            $this->save();
        }

        return [
            'delivery_status' => $deliveryStatus,
            'workflow_status' => $this->workflow_status,
        ];
    }

    public function invoices()
    {
        return $this->belongsToMany(Invoice::class, 'invoice_shoot')->withTimestamps();
    }

    public function dropboxFolders()
    {
        return $this->hasMany(DropboxFolder::class);
    }

    public function workflowLogs()
    {
        return $this->hasMany(WorkflowLog::class);
    }

    public function rescheduleRequests()
    {
        return $this->hasMany(ShootRescheduleRequest::class);
    }

    public function mmmPunchoutSessions()
    {
        return $this->hasMany(
            \App\Models\MmmPunchoutSession::class
        );
    }

    public function messages()
    {
        return $this->hasMany(ShootMessage::class);
    }

    public function rep()
    {
        return $this->belongsTo(User::class, 'rep_id');
    }

    public function createdByUser()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function notes()
    {
        return $this->hasMany(ShootNote::class);
    }

    public function mediaAlbums()
    {
        return $this->hasMany(ShootMediaAlbum::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(ShootActivityLog::class);
    }

    /**
     * Scheduled payment reminders for this shoot (Req 12).
     */
    public function paymentReminders()
    {
        return $this->hasMany(PaymentReminder::class);
    }

    // Helper methods
    public function getTotalPaidAttribute()
    {
        return $this->calculateCanonicalTotalPaid();
    }

    public function getRemainingBalanceAttribute()
    {
        return max((float) ($this->total_quote ?? 0) - (float) ($this->total_paid ?? 0), 0);
    }

    /**
     * Calculate total photographer pay from services
     * Sums up photographer_pay from all services in the shoot
     */
    public function getTotalPhotographerPayAttribute(): float
    {
        if (!$this->relationLoaded('services')) {
            $this->load('services');
        }
        
        if (is_array($this->services)) {
            return (float) collect($this->services)->sum(function ($service) {
                $pay = $service['photographer_pay'] ?? 0;
                $quantity = $service['quantity'] ?? 1;
                
                return (float) $pay * (int) $quantity;
            });
        }
        
        return (float) $this->services->sum(function ($service) {
            $pivotPay = $service->pivot->photographer_pay ?? null;
            $quantity = $service->pivot->quantity ?? 1;
            
            // Fallback through the catalog resolver so percent pay matches invoices.
            $pay = ($pivotPay !== null && $pivotPay !== '')
                ? (float) $pivotPay
                : (float) ($service->getPhotographerPayForSqft($this->propertySqft()) ?? 0);
            
            return $pay * $quantity;
        });
    }

    public function propertySqft(): ?int
    {
        $propertyDetails = $this->property_details;

        if (is_string($propertyDetails)) {
            $propertyDetails = json_decode($propertyDetails, true);
        }

        if (! is_array($propertyDetails)) {
            return null;
        }

        $sqft = $propertyDetails['sqft'] ?? $propertyDetails['squareFeet'] ?? $propertyDetails['square_feet'] ?? null;

        return is_numeric($sqft) ? (int) $sqft : null;
    }

    /**
     * Get photographer pay for a specific service
     */
    public function getPhotographerPayForService(int $serviceId): ?float
    {
        $service = $this->services->firstWhere('id', $serviceId);
        if (!$service || !$service->pivot) {
            return null;
        }
        
        return $service->pivot->photographer_pay ? (float) $service->pivot->photographer_pay : null;
    }

    /**
     * Get company logo for watermarking from photographer's or rep's branding
     * Returns the logo URL from user_branding table
     */
    public function getCompanyLogoForWatermark(): ?string
    {
        // Try photographer first
        if ($this->photographer_id) {
            $branding = DB::table('user_branding')
                ->where('user_id', $this->photographer_id)
                ->whereNotNull('logo')
                ->first();
            
            if ($branding && $branding->logo) {
                return $branding->logo;
            }
        }

        // Fallback to rep's logo
        if ($this->rep_id) {
            $branding = DB::table('user_branding')
                ->where('user_id', $this->rep_id)
                ->whereNotNull('logo')
                ->first();
            
            if ($branding && $branding->logo) {
                return $branding->logo;
            }
        }

        // Fallback to default REPRO logo (return local path prefixed with 'local:')
        $defaultLogo = public_path('images/repro-logo.png');
        if (file_exists($defaultLogo)) {
            return 'local:' . $defaultLogo;
        }

        // Return null if no logo found (will fallback to text watermark)
        return null;
    }

    private function resolvePaymentDeduplicationKey(Payment $payment): string
    {
        if (!empty($payment->stripe_session_id)) {
            return 'stripe_session:' . $payment->stripe_session_id;
        }

        if (!empty($payment->stripe_payment_id)) {
            return 'stripe_payment:' . $payment->stripe_payment_id;
        }

        if (!empty($payment->square_payment_id)) {
            return 'square_payment:' . $payment->square_payment_id;
        }

        return 'payment_id:' . $payment->id;
    }

    public function canUploadPhotos()
    {
        // Allow raw uploads until admin moves the shoot past raw review
        return in_array($this->workflow_status, [
            self::STATUS_ACTIVE,
            self::STATUS_SCHEDULED,
            self::STATUS_COMPLETED,
            self::STATUS_UPLOADED,
        ]);
    }

    public function canMoveToCompleted()
    {
        return in_array($this->workflow_status, [
            self::STATUS_UPLOADED,
            self::STATUS_EDITING,
        ]);
    }

    public function updateWorkflowStatus($status, $userId = null, bool $systemActor = false)
    {
        $oldStatus = $this->workflow_status;
        $this->workflow_status = $status;
        $this->status = $status;

        // Set timestamps based on status
        switch ($status) {
            case self::STATUS_COMPLETED:
            case self::STATUS_UPLOADED:
                $this->photos_uploaded_at = now();
                break;
            case self::STATUS_REVIEW:
                if (!$this->submitted_for_review_at) {
                    $this->submitted_for_review_at = now();
                }
                break;
            case self::STATUS_READY:
                $this->editing_completed_at = now();
                break;
            case self::STATUS_DELIVERED:
                $additionalCycle = $this->active_work_started_at !== null;
                $this->admin_verified_at = $this->admin_verified_at ?? now();
                if (! $systemActor) $this->verified_by = $userId;
                $this->completed_at = $this->completed_at ?? now();
                $this->delivery_status = 'delivered';
                if (!$this->editing_completed_at) {
                    $this->editing_completed_at = now();
                }
                break;
        }

        $this->save();

        app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->reconcile($this);

        // Log the workflow change
        $this->workflowLogs()->create([
            'user_id' => $systemActor ? null : ($userId ?? auth()->id()),
            'action' => "status_changed_to_{$status}",
            'details' => "Workflow status changed from {$oldStatus} to {$status}",
            'metadata' => [
                'old_status' => $oldStatus,
                'new_status' => $status,
                'source' => $systemActor ? 'provider_auto_delivery' : 'staff_workflow',
                'timestamp' => now()->toISOString()
            ]
        ]);
    }

    /**
     * Boot the model and set up cache invalidation
     */
    protected static function boot()
    {
        parent::boot();

        static::addGlobalScope('private_import_drafts', function (Builder $query) {
            if (! static::canReviewImportDrafts()) {
                $query->where($query->getModel()->qualifyColumn('status'), '!=', self::STATUS_IMPORT_DRAFT);
            }
        });
        static::saving(function (self $shoot) {
            if (app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->hasActiveWork($shoot)) {
                if ($shoot->isDirty('status') && ! $shoot->isDirty('workflow_status')
                    && in_array($shoot->status, ['on_hold', 'hold_on', 'cancelled', 'canceled', 'declined'], true)) {
                    $shoot->workflow_status = $shoot->status;
                }
                if (in_array($shoot->workflow_status, ['on_hold', 'hold_on', 'cancelled', 'canceled', 'declined'], true)) {
                    $shoot->status = $shoot->workflow_status;
                }
                foreach (['admin_verified_at', 'completed_at'] as $historyField) {
                    if ($shoot->getRawOriginal($historyField)) $shoot->{$historyField} = $shoot->getRawOriginal($historyField);
                }
                if (($shoot->status === self::STATUS_DELIVERED || $shoot->workflow_status === self::STATUS_DELIVERED)
                    && app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->outstandingItems($shoot)->isNotEmpty()) {
                    $shoot->status = self::STATUS_ACTIVE;
                    $shoot->workflow_status = self::STATUS_ACTIVE;
                }
            }
            if ($shoot->exists && $shoot->getRawOriginal('status') === self::STATUS_IMPORT_DRAFT
                && $shoot->isDirty()) {
                throw ValidationException::withMessages(['status' => 'This historical import is a private review draft. Release requires the reviewed import workflow.']);
            }
        });

        static::saving(function (Shoot $shoot) {
            $persistedShootType = $shoot->exists && $shoot->isDirty('shoot_type')
                ? static::query()->whereKey($shoot->getKey())->value('shoot_type')
                : null;
            if ($persistedShootType === self::SHOOT_TYPE_COMPLIMENTARY_RESHOOT
                && $shoot->shoot_type !== self::SHOOT_TYPE_COMPLIMENTARY_RESHOOT) {
                throw ValidationException::withMessages([
                    'shoot_type' => [
                        'A booked complimentary reshoot cannot be reclassified. Create a separate standard shoot instead.',
                    ],
                ]);
            }

            $shoot->forceComplimentaryReshootClientTotals();
        });

        // Invalidate caches when shoot is updated
        static::saved(function ($shoot) {
            static::invalidateCachesAfterCommit($shoot);
        });

        static::deleted(function ($shoot) {
            static::invalidateCachesAfterCommit($shoot);
        });
    }

    protected static function invalidateCachesAfterCommit(Shoot $shoot): void
    {
        // A cache write must not extend a database transaction or invalidate a
        // rolled-back snapshot. Cache outages also must not mask a committed save.
        $invalidate = static function () use ($shoot) {
            try {
                static::invalidateCaches($shoot);
            } catch (\Throwable $exception) {
                Log::error('Shoot cache invalidation failed after save', ['shoot_id' => $shoot->id, 'exception' => $exception]);
            }
        };
        if ($shoot->getConnection()->transactionLevel() > 0) {
            $shoot->getConnection()->afterCommit($invalidate);
        } else {
            $invalidate();
        }
    }

    /**
     * Invalidate all caches related to this shoot
     */
    protected static function invalidateCaches(Shoot $shoot)
    {
        $shootId = $shoot->id;
        
        // Invalidate shoot-specific caches
        Cache::forget("shoot_files_{$shootId}_raw");
        Cache::forget("shoot_files_{$shootId}_edited");
        Cache::forget("shoot_files_{$shootId}_all");
        ShootListingService::flushCachedListings();

        try {
            app(ScheduleDateScopeService::class)->invalidateShootBuckets($shoot);
        } catch (\Throwable $exception) {
            Log::warning('Could not invalidate schedule date caches', [
                'shoot_id' => $shootId,
                'error' => $exception->getMessage(),
            ]);
        }
        
        // Invalidate dashboard caches - clear all dashboard overview caches
        // Since we can't easily get all keys, we'll let them expire naturally
        // or use a more targeted approach if cache tags are available
        
        // Invalidate shoots list caches - pattern-based clearing
        // Note: This is a simple approach. For production, consider using cache tags
        try {
            $store = Cache::getStore();
            if (method_exists($store, 'getRedis')) {
                $redis = $store->getRedis();
                if (method_exists($redis, 'keys')) {
                    // Invalidate dashboard caches
                    $dashboardKeys = $redis->keys('dashboard_overview_*');
                    foreach ($dashboardKeys as $key) {
                        Cache::forget(str_replace(config('cache.prefix', '') . ':', '', $key));
                    }
                    
                    // Invalidate shoots list caches
                    $shootsKeys = $redis->keys('shoots_index_*');
                    foreach ($shootsKeys as $key) {
                        Cache::forget(str_replace(config('cache.prefix', '') . ':', '', $key));
                    }
                    
                    // Invalidate notifications caches
                    $notificationsKeys = $redis->keys('notifications_*');
                    foreach ($notificationsKeys as $key) {
                        Cache::forget(str_replace(config('cache.prefix', '') . ':', '', $key));
                    }
                }
            }
        } catch (\Exception $e) {
            // If cache store doesn't support key scanning, just log and continue
            \Log::warning('Could not invalidate cache keys', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Generate property slug from address components
     */
    public function generatePropertySlug()
    {
        $parts = [
            $this->address,
            $this->city,
            $this->state,
            $this->zip
        ];

        // Clean and join parts
        $slug = collect($parts)
            ->filter()
            ->map(function ($part) {
                // Remove special characters and replace spaces with hyphens
                $clean = preg_replace('/[^a-zA-Z0-9\s\-]/', '', $part);
                return preg_replace('/\s+/', '-', trim($clean));
            })
            ->filter()
            ->implode('-');

        // Clean up multiple hyphens and convert to lowercase
        $slug = preg_replace('/-+/', '-', $slug);
        $slug = strtolower(trim($slug, '-'));

        // Limit length
        return substr($slug, 0, 150);
    }

    /**
     * Get Dropbox folder path for a specific type
     */
    public function getDropboxFolderForType(string $type): ?string
    {
        switch ($type) {
            case 'raw':
                return $this->dropbox_raw_folder;
            case 'extra':
                return $this->dropbox_extra_folder;
            case 'edited':
                // Use archive folder if available, otherwise use edited folder
                return $this->dropbox_archive_folder ?: $this->dropbox_edited_folder;
            case 'archive':
                return $this->dropbox_archive_folder;
            default:
                return null;
        }
    }

    /**
     * Update photo counts based on files
     */
    public function updatePhotoCounts()
    {
        $this->raw_photo_count = $this->files()
            ->where('workflow_stage', 'todo')
            ->where(function ($query) {
                $query->whereNull('flag_reason')
                    ->orWhere('flag_reason', '');
            })
            ->when(
                Schema::hasColumn('shoot_files', 'is_extra') && Schema::hasColumn('shoot_files', 'required_for_editing'),
                fn ($query) => $query->where(function ($scope) {
                    $scope->where(function ($nested) {
                        $nested->where('is_extra', false)->orWhereNull('is_extra');
                    })->orWhere('required_for_editing', true);
                }),
                fn ($query) => $query->where(function ($scope) {
                    $scope->whereNull('media_type')->orWhere('media_type', '!=', 'extra');
                })
            )
            ->count();

        $this->edited_photo_count = $this->files()
            ->whereIn('workflow_stage', ['completed', 'verified'])
            ->where(function ($query) {
                $query->whereNull('flag_reason')
                    ->orWhere('flag_reason', '');
            })
            ->count();

        $this->extra_photo_count = $this->files()
            ->where('workflow_stage', 'todo')
            ->where(function ($query) {
                $query->whereNull('flag_reason')
                    ->orWhere('flag_reason', '');
            })
            ->when(
                Schema::hasColumn('shoot_files', 'is_extra'),
                fn ($query) => $query->where('is_extra', true),
                fn ($query) => $query->where(function ($scope) {
                    $scope->where('media_type', 'extra')
                        ->orWhere('path', 'like', '%/extra/%');
                })
            )
            ->count();

        // Calculate missing counts.
        //
        // The raw expectation is derived from the service items rather than read
        // from `expected_raw_count`. That column was computed as
        // expected_final_count x bracket_mode, and since expected_final_count is
        // never populated it was 0 on every shoot, which meant this block never ran
        // and raw_missing_count was permanently 0. Summing the service items also
        // handles services captured at different bracket sizes, which no single
        // shoot-wide multiplication can.
        $expectedRaw = app(\App\Services\Shoots\BracketModeResolver::class)->expectedRawForShoot($this);
        if ($expectedRaw > 0) {
            $this->raw_missing_count = max(0, $expectedRaw - $this->raw_photo_count);
            $this->missing_raw = $this->raw_missing_count > 0;
        }

        if ($this->expected_final_count > 0) {
            $this->edited_missing_count = max(0, $this->expected_final_count - $this->edited_photo_count);
            $this->missing_final = $this->edited_missing_count > 0;
        }

        $this->save();
    }
}
