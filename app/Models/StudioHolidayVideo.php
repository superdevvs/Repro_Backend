<?php

namespace App\Models;

use App\Support\LockedWrite;
use Illuminate\Database\Eloquent\Model;

class StudioHolidayVideo extends Model
{
    protected $guarded = ['id'];

    protected $visible = ['status'];

    protected $casts = ['submission_started_at' => 'immutable_datetime'];

    public static function stop(int $id, string $code): void
    {
        LockedWrite::run(fn () => self::whereKey($id)->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'failed', 'error_code' => $code]), 'holiday-video.stop');
    }
}
