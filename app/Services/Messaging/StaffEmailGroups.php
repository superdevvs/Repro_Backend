<?php

namespace App\Services\Messaging;

use App\Models\Message;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Support\LockedWrite;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One private, individually rendered message per account for internal staff announcements. */
final class StaffEmailGroups
{
    public const SOURCE = 'STAFF_ANNOUNCEMENT';

    public const ROLES = ['photographer', 'salesRep'];

    public function canSend(?User $sender): bool
    {
        return $sender && in_array($sender->role, ['admin', 'superadmin'], true)
            && app(DashboardMessagingPolicy::class)->canEmail($sender, true)
            && app(RolePermissionService::class)->userCan($sender, 'accounts', 'view');
    }

    public function preview(): array
    {
        return array_intersect_key($this->audience(), array_flip(['groups', 'fingerprint']));
    }

    /** Count by primary role as in Accounts. The response never contains a directory of staff addresses. */
    private function audience(): array
    {
        $users = User::query()->whereIn('role', self::ROLES)->orderBy('id')->get();
        $blocked = AccountEmailEligibility::blockedAddresses($users->map(fn (User $user) => strtolower(trim($user->email)))->all());
        $groups = [];
        foreach (self::ROLES as $role) {
            $groups[$role] = ['role' => $role, 'eligible' => 0, 'excluded' => 0];
        }
        $recipients = [];
        $members = [];
        foreach ($users as $user) {
            if (! isset($groups[$user->role])) {
                continue;
            }
            $email = strtolower(trim($user->email));
            if (! AccountEmailEligibility::allows($user) || isset($blocked[$email]) || isset($recipients[$email])) {
                $groups[$user->role]['excluded']++;

                continue;
            }
            $groups[$user->role]['eligible']++;
            $recipients[$email] = $user;
            $members[] = [$user->id, $user->role, $email, $user->name, $user->company_name, $user->phonenumber, $user->phone];
        }

        return [
            'groups' => array_values($groups),
            'fingerprint' => hash('sha256', json_encode([$members, $groups], JSON_THROW_ON_ERROR)),
            'recipients' => $recipients,
        ];
    }

    private function checkedAudience(string $expected): array
    {
        $audience = $this->audience();
        abort_unless(hash_equals($audience['fingerprint'], $expected), 409, 'The staff audience changed. Refresh the groups and review the counts again.');

        return $audience['recipients'];
    }

    public function schedule(User $sender, array $data, callable $render): array
    {
        abort_unless($this->canSend($sender), 403);
        sort($data['roles']);
        $id = $data['request_id'] = strtolower($data['request_id']);
        ksort($data);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $replay = function () use ($sender, $id, $hash) {
            $row = DB::table('account_email_batches')->where('request_id', $id)->first();
            if (! $row) {
                return null;
            }
            abort_unless((int) $row->sender_id === (int) $sender->id && hash_equals($row->request_hash, $hash), 409, 'This request ID was already used for another announcement.');

            return ['scheduled' => (int) $row->scheduled, 'scheduled_at' => Carbon::parse($row->scheduled_at)->toISOString()];
        };
        if ($receipt = $replay()) {
            return $receipt;
        }
        $at = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->utc()->startOfSecond() : now()->startOfSecond();
        if (isset($data['scheduled_at']) && ! $at->isFuture()) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a time in the future.']);
        }

        // Prepare outside the SQLite write transaction. The snapshot is checked a second time under the write lock.
        $payloads = [];
        foreach ($this->checkedAudience($data['fingerprint']) as $address => $person) {
            if (! in_array($person->role, $data['roles'], true)) {
                continue;
            }
            $payload = $render($person, $address);
            $payload['send_source'] = self::SOURCE;
            $payload['metadata'] = ['staff_group' => ['request_id' => $id, 'recipient_id' => $person->id, 'role' => $person->role]];
            $payloads[] = $payload;
        }
        if (! $payloads) {
            throw ValidationException::withMessages(['roles' => 'There are no eligible recipients in the selected groups.']);
        }

        return LockedWrite::run(fn () => DB::transaction(function () use ($id, $hash, $data, $sender, $payloads, $at, $replay) {
            $claimed = DB::table('account_email_batches')->insertOrIgnore([
                'request_id' => $id, 'sender_id' => $sender->id, 'request_hash' => $hash,
                'scheduled' => count($payloads), 'scheduled_at' => $at, 'created_at' => now(),
            ]);
            if (! $claimed) {
                return $replay();
            }
            $this->checkedAudience($data['fingerprint']);
            $messaging = app(MessagingService::class);
            foreach ($payloads as $payload) {
                $messaging->scheduleEmail($payload, $at);
            }

            return ['scheduled' => count($payloads), 'scheduled_at' => $at->toISOString()];
        }), 'staff-email.schedule');
    }

    public function mayDispatch(Message $message): bool
    {
        $member = $message->metadata['staff_group'] ?? [];
        $role = $member['role'] ?? null;
        $email = strtolower(trim($message->to_address));
        if (! in_array($role, self::ROLES, true) || $message->cc_addresses_json || $message->bcc_addresses_json
            || $message->attachments_json || $message->related_shoot_id || ! $this->canSend(User::query()->find($message->created_by))) {
            return false;
        }

        $recipient = User::query()->find($member['recipient_id'] ?? null);

        return $recipient && $recipient->role === $role && strtolower(trim($recipient->email)) === $email
            && AccountEmailEligibility::allows($recipient) && ! isset(AccountEmailEligibility::blockedAddresses([$email])[$email]);
    }
}
