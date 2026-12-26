<?php

namespace App\Services\StudioVideo;

use App\Exceptions\PublicApiException;
use App\Models\User;
use App\Services\Studio\HolidayWeather;

/** Applies only when starting new work. Existing jobs, deliveries and drafts keep their usual rules. */
final class VideoGenerationAccess
{
    public const OPENS_AT = '2027-01-01T00:00:00-05:00';

    public static function authorize(User $actor): void
    {
        if (now()->gte(self::OPENS_AT)) {
            return;
        }

        // A secondary role or an impersonated staff account must not grant early access.
        if (in_array($actor->role, ['superadmin', 'editing_manager'], true)
            && ! request()->attributes->get('is_impersonating') && ! request()->hasHeader('X-Impersonate-User-Id')) {
            return;
        }

        throw new PublicApiException(
            'Video generation opens January 1 at midnight Eastern time. You can still edit and save drafts.',
            'studio_video_beta', 403, ['opensAt' => self::OPENS_AT],
        );
    }

    public static function authorizeHoliday(User $actor, string $service, array $options): void
    {
        if ($service === 'holiday' && HolidayWeather::includesVideo($options)) {
            self::authorize($actor);
        }
    }
}
