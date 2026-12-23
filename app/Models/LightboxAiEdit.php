<?php

namespace App\Models;

use App\Services\Studio\HolidayWeather;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LightboxAiEdit extends Model
{
    public const DISK = 'studio_media_enhancements';
    public const ACTIVE = ['queued', 'processing', 'reconciling'];

    protected $guarded = ['id'];

    protected $casts = [
        'actor_id' => 'integer', 'quota_owner_id' => 'integer', 'shoot_id' => 'integer',
        'shoot_file_id' => 'integer', 'parent_id' => 'integer', 'source_version' => 'integer',
        'source_ids' => 'array', 'options' => 'array', 'lineage' => 'array', 'provider_state' => 'array',
        'width' => 'integer', 'height' => 'integer', 'published_at' => 'datetime',
        'undone_at' => 'datetime', 'expires_at' => 'datetime', 'private_bytes_deleted_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function shoot(): BelongsTo
    {
        return $this->belongsTo(Shoot::class);
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ShootFile::class, 'shoot_file_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function expired(): bool
    {
        return $this->status === 'expired' || ($this->status === 'ready' && $this->expires_at?->isPast());
    }

    public function usable(): bool
    {
        return in_array($this->status, ['ready', 'published'], true) && ! $this->expired();
    }

    public function includesHolidayVideo(): bool
    {
        return $this->tool === 'holiday' && $this->source_kind !== 'ordered'
            && HolidayWeather::includesVideo($this->options ?? []);
    }
}
