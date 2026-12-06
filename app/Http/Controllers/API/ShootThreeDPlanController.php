<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Models\ShootThreeDPlan;
use App\Services\Shoots\GeneratedThreeDPlans;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootThreeDPlanViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShootThreeDPlanController extends Controller
{
    public function __construct(private GeneratedThreeDPlans $plans, private ShootAuthorizationSupport $access) {}

    public function show(Request $request, Shoot $shoot): JsonResponse
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);

        return $this->status($shoot, $this->plans->current($shoot));
    }

    public function retry(Request $request, Shoot $shoot): JsonResponse
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);

        return $this->status($shoot, $this->plans->refresh((int) $shoot->id, true), 202);
    }

    public function preview(Request $request, Shoot $shoot, ShootThreeDPlanViewer $viewer): Response
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);
        $plan = $this->plans->current($shoot);
        $model = $plan ? $this->plans->read($plan) : null;
        abort_if($model === null, 404, '', ['Cache-Control' => 'private, no-store']);

        return $viewer->generated($model, $shoot);
    }

    private function status(Shoot $shoot, ?ShootThreeDPlan $plan, int $status = 200): JsonResponse
    {
        return response()->json([
            'enabled' => $this->plans->enabledFor($shoot),
            'data' => $plan ? [
                'status' => $plan->status,
                'error_code' => $plan->status === ShootThreeDPlan::QUEUED ? null : $plan->error_code,
                'can_retry' => $this->plans->canRetry($plan),
                'preview_url' => $plan->status === ShootThreeDPlan::READY
                    ? route('api.shoots.3d-plan.preview', ['shoot' => $plan->shoot_id], false) : null,
            ] : null,
        ], $status)->header('Cache-Control', 'private, no-store');
    }
}
