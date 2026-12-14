<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Models\ShootThreeDPlan;
use App\Services\Shoots\GeneratedThreeDPlans;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootThreeDPlanAccess;
use App\Services\Shoots\ShootThreeDPlanViewer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShootThreeDPlanController extends Controller
{
    public function __construct(
        private GeneratedThreeDPlans $plans,
        private ShootAuthorizationSupport $access,
        private ShootThreeDPlanAccess $planAccess,
    ) {}

    public function show(Request $request, Shoot $shoot): JsonResponse
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);

        return $this->status($shoot, $this->plans->current($shoot), reviewedRevision: $this->reviewed($shoot)['revision'] ?? null);
    }

    public function retry(Request $request, Shoot $shoot): JsonResponse
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);

        return $this->status($shoot, $this->plans->refresh((int) $shoot->id, true), 202, $this->reviewed($shoot)['revision'] ?? null);
    }

    public function preview(Request $request, Shoot $shoot, ShootThreeDPlanViewer $viewer): Response
    {
        abort_unless($this->access->canManageTourVisibility($shoot, $request->user()), 403);
        $plan = $this->plans->current($shoot);
        $model = $this->reviewed($shoot)['model'] ?? ($plan ? $this->plans->read($plan) : null);
        abort_if($model === null, 404, '', ['Cache-Control' => 'private, no-store']);

        return $viewer->generated($model, $shoot);
    }

    private function reviewed(Shoot $shoot): ?array
    {
        return $this->plans->enabledFor($shoot) ? $this->planAccess->reviewedModel($shoot) : null;
    }

    private function status(Shoot $shoot, ?ShootThreeDPlan $plan, int $status = 200, ?string $reviewedRevision = null): JsonResponse
    {
        $state = $reviewedRevision !== null ? ShootThreeDPlan::READY : $plan?->status;
        $ready = $state === ShootThreeDPlan::READY;

        return response()->json([
            'enabled' => $this->plans->enabledFor($shoot),
            'data' => $state !== null ? [
                'status' => $state,
                'error_code' => $reviewedRevision !== null || $state === ShootThreeDPlan::QUEUED ? null : $plan?->error_code,
                'can_retry' => $reviewedRevision === null && $plan !== null && $this->plans->canRetry($plan),
                'revision' => $ready ? ($reviewedRevision ?? $plan?->fingerprint) : null,
                'preview_url' => $ready ? route('api.shoots.3d-plan.preview', ['shoot' => $shoot->id], false) : null,
            ] : null,
        ], $status)->header('Cache-Control', 'private, no-store');
    }
}
