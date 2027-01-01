<?php

namespace App\Services\Crm\Email;

use App\Models\Crm\CrmContact;
use App\Models\User;
use App\Services\Crm\CrmAccess;
use App\Services\Messaging\AccountEmailEligibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** A campaign may only lose members after the author has selected client accounts. */
final class CrmClientAudience
{
    public function __construct(private readonly CrmAccess $access) {}

    public function allowed(?User $owner): bool
    {
        return $owner && in_array($owner->role, ['admin', 'superadmin'], true)
            && $owner->isAccountEligibleForAuthentication()
            && $this->access->can($owner, 'crm-campaigns', 'create')
            && $this->access->can($owner, 'crm-contacts', 'view');
    }

    public function snapshot(User $owner): array
    {
        if (! $this->allowed($owner)) {
            throw new AuthorizationException('You cannot select client accounts.');
        }
        $members = $this->members($owner);
        if (! $members) {
            throw ValidationException::withMessages(['audience' => 'No active client accounts match your CRM contacts.']);
        }

        return ['account_group' => 'client', 'account_snapshot' => $members];
    }

    /** Freeze both identities and the address, including for contacts without a client_user_id. */
    public function members(?User $owner, ?array $snapshot = null): array
    {
        if (! $this->allowed($owner) || $snapshot === []) {
            return [];
        }
        $rows = User::query()
            ->join('crm_contacts as c', function ($join) {
                $join->whereRaw('lower(trim(users.email)) = c.email_normalized')
                    ->whereRaw('lower(trim(c.email)) = c.email_normalized')
                    ->where(fn ($q) => $q->whereNull('c.client_user_id')->orWhereColumn('c.client_user_id', 'users.id'));
            })
            ->where('users.role', 'client')
            ->where('c.stage', '!=', CrmContact::STAGE_LOST)
            ->when(! $this->access->canViewAll($owner), fn ($q) => $q->where('c.assigned_rep_id', $owner->id))
            ->when($snapshot !== null, fn ($q) => $q->whereIntegerInRaw('c.id', array_keys($snapshot))
                ->whereIntegerInRaw('users.id', array_column($snapshot, 0)))
            ->orderBy('c.id')->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.email', 'users.role', 'users.account_status', 'users.locked_at',
                'users.deleted_at', 'users.email_status', 'users.email_last_bounced_at', 'users.metadata',
                'c.id as contact_id', 'c.email_normalized as address']);

        $members = [];
        foreach ($rows as $row) {
            $pair = [$row->id, $row->address];
            if ($snapshot !== null && ($snapshot[$row->contact_id] ?? null) !== $pair) {
                continue;
            }
            if (AccountEmailEligibility::allows($row)) {
                $members[$row->contact_id] = $pair;
            }
        }

        return $members;
    }
}
