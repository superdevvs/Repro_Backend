<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShootService extends Model
{
    protected $hidden = ['payout_snapshot', 'active_work_link_output'];
    use HasFactory;

    protected $table = 'shoot_service';
    protected $attributes = ['is_deliverable' => true];
    public bool $deliveryExecutionReopened = false;

    public const WORKFLOW_PENDING = 'pending';
    public const WORKFLOW_SCHEDULED = 'scheduled';
    public const WORKFLOW_IN_PROGRESS = 'in_progress';
    public const WORKFLOW_READY = 'ready';
    public const WORKFLOW_DELIVERED = 'delivered';
    public const WORKFLOW_CANCELLED = 'cancelled';

    public const DELIVERY_NOT_STARTED = 'not_started';
    public const DELIVERY_READY = 'ready';
    public const DELIVERY_DELIVERED = 'delivered';
    public const DELIVERY_CANCELLED = 'cancelled';

    public const PAYMENT_UNPAID = 'unpaid';
    public const PAYMENT_PARTIALLY_PAID = 'partially_paid';
    public const PAYMENT_PAID = 'paid';

    protected $fillable = [
        'shoot_id',
        'service_id',
        'shoot_unit_id',
        'client_key',
        'duration_minutes',
        'contracted_photo_count',
        'photographer_id',
        'bracket_mode',
        'editor_id',
        'video_editor_id',
        'video_editing_completed_at',
        'price',
        'nominal_value_snapshot',
        'quantity',
        'photographer_pay',
        'editing_completed_at',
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
    ];

    protected $casts = [
        'delivery_requirements' => 'array',
        'active_work_link_output' => 'array',
        'price' => 'decimal:2',
        'nominal_value_snapshot' => 'decimal:2',
        'quantity' => 'integer',
        'shoot_unit_id' => 'integer',
        'duration_minutes' => 'integer',
        'contracted_photo_count' => 'integer',
        'bracket_mode' => 'integer',
        'photographer_pay' => 'decimal:2',
        'payout_snapshot' => 'array',
        'editing_completed_at' => 'datetime',
        'video_editing_completed_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'ready_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'is_deliverable' => 'boolean',
        'force_unlock_delivery' => 'boolean',
    ];

    protected static function booted(): void
    {
        $reconcile = function (ShootService $item) {
            $shoot = $item->shoot()->first();
            if ($shoot) app(\App\Services\Shoots\DeliveryPlanService::class)->forgetReleasedFiles($shoot);
            if ($shoot) app(\App\Services\Shoots\ProviderAutoDeliverySettings::class)->forget($shoot->id);
            if ($shoot && $item->deliveryExecutionReopened) {
                $item->deliveryExecutionReopened = false;
                app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->begin($shoot);
            }
            if ($shoot) {
                app(\App\Services\Shoots\ShootActiveWorkLifecycle::class)->reconcile($shoot);
            }
        };
        static::saved($reconcile);
        static::deleted($reconcile);

        static::saving(function (ShootService $serviceItem) {
            if ($serviceItem->isDirty('service_id')) $serviceItem->unsetRelation('service');
            $shoot = $serviceItem->relationLoaded('shoot')
                ? $serviceItem->shoot
                : $serviceItem->shoot()->first();

            if ($shoot?->isComplimentaryReshoot()) {
                $serviceItem->price = 0;
            } elseif ($shoot && \Illuminate\Support\Facades\Schema::hasColumn('shoot_service', 'payout_snapshot') && (! $serviceItem->payout_snapshot || $serviceItem->isDirty(['service_id', 'price', 'photographer_pay', 'quantity', 'contracted_photo_count']))) {
                $service = $serviceItem->service()->first();
                if ($service) app(\App\Services\Invoices\PhotographerPayoutBasis::class)->capture($serviceItem, $shoot, $service);
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('services', 'financial_only')) {
                app(\App\Services\Shoots\FinancialServiceClassification::class)->snapshot($serviceItem);
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('shoot_service', 'delivery_requirements')) {
                $serviceItem->deliveryExecutionReopened = app(\App\Services\Shoots\DeliveryComponentRequirements::class)->reopenIfRequested($serviceItem, $shoot);
                app(\App\Services\Shoots\DeliveryComponentRequirements::class)->ensure($serviceItem);
            }
        });
    }

    public function shoot()
    {
        return $this->belongsTo(Shoot::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function unit()
    {
        return $this->belongsTo(ShootUnit::class, 'shoot_unit_id');
    }

    public function photographer()
    {
        return $this->belongsTo(User::class, 'photographer_id');
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'editor_id');
    }

    public function unlockedBy()
    {
        return $this->belongsTo(User::class, 'unlocked_by');
    }

    public function paymentAllocations()
    {
        return $this->hasMany(PaymentServiceAllocation::class, 'shoot_service_id');
    }

    public function compReshootItem()
    {
        return $this->hasOne(CompReshootItem::class, 'shoot_service_id');
    }

    public function sourceForCompReshootItems()
    {
        return $this->hasMany(CompReshootItem::class, 'source_shoot_service_id');
    }

    public function compensations()
    {
        return $this->hasMany(ShootCompensation::class, 'shoot_service_id');
    }

    public function completedPaymentAllocations()
    {
        return $this->paymentAllocations()
            ->whereHas('payment', fn ($query) => $query->where('status', Payment::STATUS_COMPLETED));
    }

    public function files()
    {
        return $this->hasMany(ShootFile::class, 'shoot_service_id');
    }

    public function getSubtotalAttribute(): float
    {
        return round((float) ($this->price ?? 0) * max((int) ($this->quantity ?? 1), 1), 2);
    }

    public function getPaidAmountAttribute(): float
    {
        // Use the same net-of-refunds allocation as the client-facing summary.
        // Otherwise a refunded service can look locked but still download originals.
        return (float) (app(\App\Services\Shoots\ShootServiceItemSupport::class)->paidAmountsByItem(collect([$this]))[$this->id] ?? 0);
    }

    public function getBalanceDueAttribute(): float
    {
        return max(round($this->subtotal - $this->paid_amount, 2), 0);
    }

    public function getPaymentStatusAttribute(): string
    {
        if ($this->subtotal <= 0.01) return self::PAYMENT_PAID;
        if ($this->paid_amount <= 0) {
            return self::PAYMENT_UNPAID;
        }

        return $this->paid_amount + 0.01 >= $this->subtotal
            ? self::PAYMENT_PAID
            : self::PAYMENT_PARTIALLY_PAID;
    }

    public function getIsUnlockedForDeliveryAttribute(): bool
    {
        $shoot = $this->relationLoaded('shoot') ? $this->shoot : $this->shoot()->first();
        if ($shoot?->require_full_payment_before_downloads) {
            return ! app(\App\Services\Shoots\ShootClientReleaseAccessService::class)->fullPaymentDownloadsLocked($shoot);
        }

        if ($this->force_unlock_delivery) {
            return true;
        }

        if ($shoot?->bypass_paywall || $shoot?->payment_status === 'paid') {
            return true;
        }

        return $this->payment_status === self::PAYMENT_PAID;
    }
}
