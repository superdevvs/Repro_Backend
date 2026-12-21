<?php

namespace App\Http\Controllers\API\Crm;

use App\Models\Crm\CrmContact;
use App\Services\Crm\CrmContactLists;
use App\Support\LockedWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CrmListController extends CrmController
{
    public function index(Request $request, CrmContactLists $lists)
    {
        $counts = CrmContact::query()->join('crm_list_members', 'crm_list_members.contact_id', '=', 'crm_contacts.id')
            ->whereColumn('list_id', 'crm_contact_lists.id')->where('stage', '!=', CrmContact::STAGE_LOST)->selectRaw('COUNT(*)');
        return response()->json(['data' => $lists->owned($this->actor($request))->select(['id', 'name'])
            ->selectSub($counts->toBase(), 'count')->orderBy('name')->get()]);
    }

    public function store(Request $request, CrmContactLists $lists)
    {
        if ($denied = $this->requirePermission($request, 'crm-contacts', 'import')) return $denied;
        $data = $request->validate(['name' => 'required|string|max:100']);
        $list = $lists->create($this->actor($request), $data['name']);
        return response()->json(['id' => $list->id, 'name' => $list->name], 201);
    }

    public function change(Request $request, int $list, CrmContactLists $lists)
    {
        if ($denied = $this->requirePermission($request, 'crm-contacts', 'import')) return $denied;
        $lists->get($this->actor($request), $list);
        $data = $request->validate(['action' => 'required|in:add,remove,delete', 'ids' => 'required_unless:action,delete|array|max:400|min:1',
            'ids.*' => 'required|integer|distinct']);
        if ($data['action'] === 'delete') {
            LockedWrite::run(fn () => $lists->owned($this->actor($request))->where('id', $list)->delete(), 'crm.list.delete');
            return response()->json(['deleted' => true]);
        }
        $ids = CrmContact::query()->whereKey($data['ids'])->pluck('id')->all();
        abort_unless(count($ids) === count($data['ids']), 404);
        $count = $data['action'] === 'add' ? $lists->add($list, $ids)
            : LockedWrite::run(fn () => DB::table('crm_list_members')->where('list_id', $list)->whereIn('contact_id', $ids)->delete(), 'crm.list.remove');
        return response()->json(['changed' => $count]);
    }
}
