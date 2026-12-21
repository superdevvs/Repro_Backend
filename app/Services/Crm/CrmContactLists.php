<?php

namespace App\Services\Crm;

use App\Models\Crm\CrmContact;
use App\Models\User;
use App\Support\LockedWrite;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CrmContactLists
{
    public function owned(User $user): Builder
    {
        return DB::table('crm_contact_lists')->where('owner_id', $user->id);
    }

    public function get(User $user, int $id): object
    {
        return $this->owned($user)->where('id', $id)->first() ?? abort(404);
    }

    public function create(User $user, string $name): object
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') throw ValidationException::withMessages(['name' => 'Give the list a name.']);
        $match = ['owner_id' => $user->id, 'normalized_name' => mb_strtolower($name)];
        return LockedWrite::run(function () use ($match, $name) {
            DB::table('crm_contact_lists')->insertOrIgnore($match + ['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            return DB::table('crm_contact_lists')->where($match)->firstOrFail();
        }, 'crm.list.create');
    }

    public function members(int $id): Builder
    {
        return DB::table('crm_list_members')->where('list_id', $id)->select('contact_id');
    }

    public function add(int $id, array $ids): int
    {
        $rows = array_map(fn ($contact) => ['list_id' => $id, 'contact_id' => (int) $contact], $ids);
        return $rows ? LockedWrite::run(fn () => DB::table('crm_list_members')->insertOrIgnore($rows), 'crm.list.add') : 0;
    }

    /** Capture exactly the contacts the creator can see. Later list growth cannot expand an existing draft. */
    public function snapshot(User $user, int $id, ?string $group): array
    {
        $list = $this->get($user, $id);
        $contacts = CrmContact::query()->whereIn('id', $this->members($id))->where('stage', '!=', CrmContact::STAGE_LOST);
        self::group($contacts, $group);
        $ids = $contacts->whereNotNull('email_normalized')->orderBy('id')->pluck('id')->all();
        if (! $ids) throw ValidationException::withMessages(['audience' => 'This list has no matching contacts with email addresses.']);
        return ['list_id' => $id, 'list_name' => $list->name, 'list_group' => $group, 'list_snapshot' => $ids];
    }

    public static function group($query, ?string $group): void
    {
        if ($group === 'clients') $query->where('stage', CrmContact::STAGE_CLIENT_POOL);
        if ($group === 'prospects') $query->whereIn('stage', CrmContact::PIPELINE_STAGES);
    }
}
