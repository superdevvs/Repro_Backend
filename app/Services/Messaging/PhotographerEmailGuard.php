<?php

namespace App\Services\Messaging;

use App\Models\Contact;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Manual email can be addressed directly or through a saved contact. */
final class PhotographerEmailGuard
{
    /** @return array<string, true> Normalized address lookup, refreshed at each delivery. */
    public static function blockedAddresses(): array
    {
        $photographers = User::withTrashed()->photographers()
            ->get(['id', 'email', 'account_status', 'locked_at', 'deleted_at'])
            ->reject(fn (User $user) => $user->isAccountEligibleForAuthentication());

        if ($photographers->isEmpty()) {
            return [];
        }

        $contacts = Contact::query()->whereIn('user_id', $photographers->modelKeys())->pluck('email');

        return $photographers->pluck('email')->concat($contacts)
            ->map(fn ($address) => strtolower(trim((string) $address)))
            ->filter(fn ($address) => str_contains($address, '@'))
            ->mapWithKeys(fn ($address) => [$address => true])->all();
    }

    public static function check(string $to, array $cc = [], array $bcc = []): void
    {
        $blocked = self::blockedAddresses();
        foreach (['to' => [$to], 'cc' => $cc, 'bcc' => $bcc] as $field => $addresses) {
            foreach ($addresses as $address) {
                if (isset($blocked[strtolower(trim($address))])) {
                    throw ValidationException::withMessages([
                        $field => "Cannot email a locked or inactive photographer. Remove {$address} from the recipients.",
                    ]);
                }
            }
        }
    }
}
