<?php

namespace App\Http\Controllers\API;

use App\Jobs\FinalizeShootJob;
use App\Models\Shoot;
use App\Services\Shoots\{FinalizeProgressTracker, ShootMediaRelease};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShootMediaReleaseController
{
    public function __construct(
        private readonly ShootMediaRelease $release,
        private readonly FinalizeProgressTracker $progress,
    ) {}

    public function show(Request $request, Shoot $shoot)
    {
        $actor = $request->user();
        $this->release->authorize($shoot, $actor);
        $request->validate(['operation' => 'sometimes|uuid']);
        if ($key = $request->query('operation')) {
            $committed = DB::table('shoot_delivery_receipts')->where('shoot_id', $shoot->id)
                ->where('actor_id', $actor->id)->where('operation_key', $key)->exists();
            $progress = $this->progress->get($shoot->id);
            $failed = ($progress['context']['operation'] ?? null) === $key
                && ($progress['status'] ?? null) === FinalizeProgressTracker::STATUS_FAILED;
            $data = ['status' => $committed ? 'released' : ($failed ? 'failed' : 'pending')];
        } else {
            $data = $this->release->review($shoot, $actor);
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Shoot $shoot)
    {
        $actor = $request->user();
        $this->release->authorize($shoot, $actor);
        $input = $request->validate([
            'action' => 'required|in:release,restore',
            'file_ids' => 'required|array|list|min:1|max:5000',
            'file_ids.*' => 'required|integer|distinct|min:1',
            'revision' => 'required|string|size:64',
            'confirmed' => 'required|accepted',
            'idempotency_key' => 'required|uuid',
            'reason' => 'nullable|string|max:500',
        ]);
        $input['file_ids'] = array_map('intval', $input['file_ids']);
        sort($input['file_ids']);
        $input['reason'] = trim($input['reason'] ?? '');
        if ($input['action'] === 'restore') {
            $this->release->restore($shoot, $actor, $input);
            return response()->json(['data' => ['status' => 'restored']]);
        }

        [$intent] = $this->release->prepare($shoot, $actor, $input);
        if (! $intent) return response()->json(['data' => ['status' => 'released']]);
        $key = $intent['idempotency_key'];
        $this->progress->start($shoot->id, ['queued_by' => $actor->id, 'operation' => $key, 'mode' => ShootMediaRelease::MODE]);
        FinalizeShootJob::dispatch($shoot->id, $actor->id, 'admin_verified', null, false, $key, $intent);
        return response()->json(['data' => ['status' => 'pending']], 202);
    }
}
