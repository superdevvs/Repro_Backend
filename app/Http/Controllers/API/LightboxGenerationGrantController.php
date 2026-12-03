<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LightboxAi\EditAllowance;
use App\Support\LockedWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LightboxGenerationGrantController extends Controller
{
    public function __construct(private EditAllowance $allowance) {}

    public function search(Request $request)
    {
        $this->authorizeStaff($request, $request->user());
        $search = $request->validate(['search' => 'required|string|max:160'])['search'];
        // Treat wildcard characters as literal parts of an account name or address.
        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';
        $matches = User::query()->where(function ($accounts) use ($term, $search) {
            $accounts->whereRaw("name LIKE ? ESCAPE '!'", [$term])->orWhereRaw("email LIKE ? ESCAPE '!'", [$term]);
            if (ctype_digit($search)) $accounts->orWhere('id', $search);
        })->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name', 'email', 'role']);
        return response()->json(['data' => $matches->map->only(['id', 'name', 'email', 'role'])], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function show(Request $request, User $account)
    {
        $this->authorizeStaff($request, $request->user());
        return response()->json(['data' => $this->allowance->account($account)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, User $account)
    {
        $actor = $request->user();
        $this->authorizeStaff($request, $actor);
        $input = $request->validate(['amount' => 'required|integer|between:1,1000000', 'idempotency_key' => 'required|uuid']);
        $receipt = LockedWrite::run(fn () => DB::transaction(function () use ($request, $actor, $account, $input) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::statement('UPDATE lightbox_generation_grants SET amount = amount WHERE 0');
            }
            // Serialize with other grants and edit reservations; recheck authorization inside the lock.
            $users = User::whereKey([$actor->id, $account->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($users->has($actor->id) && $users->has($account->id), 404);
            $this->authorizeStaff($request, $users[$actor->id]);
            $key = strtolower($input['idempotency_key']);
            $row = DB::table('lightbox_generation_grants')->where(['actor_id' => $actor->id, 'request_key' => $key])->first();
            $amount = (int) $input['amount'];
            if ($row) {
                abort_unless((int) $row->account_id === (int) $account->id && (int) $row->amount === $amount, 409, 'This request was used for another top-up.');
                $id = (int) $row->id;
            } else {
                $id = DB::table('lightbox_generation_grants')->insertGetId(['actor_id' => $actor->id, 'account_id' => $account->id,
                    'request_key' => $key, 'amount' => $amount, 'created_at' => now()]);
            }
            return ['data' => $this->allowance->account($users[$account->id]), 'grant' => ['id' => $id, 'amount' => $amount]];
        }), 'lightbox-generation-top-up');
        return response()->json($receipt, 200, ['Cache-Control' => 'private, no-store']);
    }

    private function authorizeStaff(Request $request, User $actor): void
    {
        abort_unless(EditAllowance::staffPlan($actor) === 'superadmin' && $actor->isAccountEligibleForAuthentication()
            && ! $request->attributes->get('is_impersonating') && ! filled($request->header('X-Impersonate-User-Id')), 403);
    }
}
