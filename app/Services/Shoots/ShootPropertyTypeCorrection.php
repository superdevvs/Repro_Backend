<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Models\User;
use App\Services\ShootActivityLogger;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A property label correction does not edit the appointment, services or invoice. */
final class ShootPropertyTypeCorrection
{
    public const METADATA_KEYS = ['property_type', 'year_built', 'yearBuilt'];

    public function __construct(
        private ShootManagementAccess $access,
        private ShootActivityLogger $activity
    ) {}

    public static function applies(array $validated): bool
    {
        $details = $validated['property_details'] ?? [];

        return array_key_exists('property_type', $details)
            && ! array_diff(array_keys($details), self::METADATA_KEYS)
            && ! array_diff(array_keys($validated), ['property_details', 'expected_edit_version', 'notify_client', 'notify_photographer']);
    }

    public function apply(Shoot $shoot, User $actor, array $validated): Shoot
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $validated) {
            $current = Shoot::query()->lockForUpdate()->findOrFail($shoot->id);
            abort_unless($this->access->canEdit($current, $actor), 403);
            $this->access->assertVersion($current, $validated['expected_edit_version'] ?? null);

            $details = $current->property_details ?? [];
            if (is_string($details)) {
                $details = json_decode($details, true);
            }
            if (! is_array($details)) {
                throw ValidationException::withMessages(['property_details' => 'The saved property details could not be read.']);
            }

            $changes = [];
            foreach ($validated['property_details'] as $key => $value) {
                if (($details[$key] ?? null) !== $value) {
                    $changes[$key] = ['from' => $details[$key] ?? null, 'to' => $value];
                    $details[$key] = $value;
                }
            }
            if ($changes !== []) {
                // Normal shoot observers sync calendars and provider orders on property_details changes.
                $current->property_details = $details;
                $current->saveQuietly();
                $this->activity->log($current, 'shoot_updated', [
                    'by' => $actor->name, 'changes' => $changes, 'suppress_notifications' => true,
                ], $actor);
            }

            return $current;
        }), 'shoot-property-type-correction');
    }
}
