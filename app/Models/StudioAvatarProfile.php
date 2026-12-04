<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A user's own face and voice reference. Paths and provider ids are never serialised. */
class StudioAvatarProfile extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['reference_path', 'provider_refs'];

    protected $casts = ['consent' => 'array', 'provider_refs' => 'array', 'expires_at' => 'datetime', 'user_id' => 'integer'];
}
