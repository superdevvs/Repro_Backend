<?php

namespace App\Services\Messaging;

use App\Models\Crm\CrmContact;
use App\Models\Crm\EmailSuppression;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Minimum delivery checks for account audiences. Client marketing also requires CRM opt-in. */
final class AccountEmailEligibility
{
    public static function allows(User $user): bool
    {
        $email = strtolower(trim((string) $user->email));
        if (! $user->isAccountEligibleForAuthentication() || ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || $user->email_last_bounced_at
            || ! in_array(strtolower(trim((string) $user->email_status)), ['', 'verified', 'unverified'], true)) {
            return false;
        }

        [$local, $domain] = explode('@', $email, 2);
        foreach ([...config('messaging.fixture_email_domains', []), 'test.com', 'example'] as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return false;
            }
        }
        foreach (['is_test', 'test_account', 'internal_test', 'email_opt_out', 'email_unsubscribed'] as $flag) {
            if (filter_var($user->metadata[$flag] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }
        // notificationEmail only controls alerts for internal dashboard messages.
        foreach (['emailNotifications', 'marketingEmails', 'notificationSettings.email', 'notificationSettings.marketing'] as $setting) {
            $preference = data_get($user->metadata, 'preferences.'.$setting);
            if ($preference !== null && ! filter_var($preference, FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }

        return ! preg_match('/(?:^|[^a-z0-9])(?:test|testing|demo|dummy|fixture|qa)\d*(?:$|[^a-z0-9])/i', $user->name.' '.$local);
    }

    /** @return array<string, true> Address-level exclusions apply even if a second CRM record looks healthy. */
    public static function blockedAddresses(array $normalizedAddresses): array
    {
        if (! $normalizedAddresses) {
            return [];
        }
        $blocked = PhotographerEmailGuard::blockedAddresses();
        $contacts = CrmContact::unscopedForSystem()->whereIn('email_normalized', $normalizedAddresses)
            ->where(fn ($query) => $query->whereNotNull('email_opt_out_at')
                ->orWhereIn('email_status', ['bounced', 'complained', 'unsubscribed', 'suppressed', 'invalid']))
            ->pluck('email_normalized');
        $suppressed = EmailSuppression::query()->whereIn('email_normalized', $normalizedAddresses)->pluck('email_normalized');
        $failures = Message::query()->where('channel', 'EMAIL')->where('direction', 'OUTBOUND')
            ->whereIn('status', ['BOUNCED', 'COMPLAINED', 'UNSUBSCRIBED', 'SUPPRESSED'])
            ->whereIn(DB::raw('lower(trim(to_address))'), $normalizedAddresses)
            ->distinct()->pluck('to_address');
        foreach ($contacts->concat($suppressed)->concat($failures) as $address) {
            $blocked[strtolower(trim($address))] = true;
        }

        return $blocked;
    }
}
