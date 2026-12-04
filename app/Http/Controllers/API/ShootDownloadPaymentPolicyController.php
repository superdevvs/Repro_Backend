<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Services\AuditLogService;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootClientReleaseAccessService;
use App\Support\LockedWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShootDownloadPaymentPolicyController extends Controller
{
    public function __invoke(
        Request $request,
        Shoot $shoot,
        ShootAuthorizationSupport $authorization,
        ShootClientReleaseAccessService $release,
        AuditLogService $audit,
    ): JsonResponse {
        $actor = $request->user();
        $authorization->ensureRole(['admin', 'superadmin', 'super_admin'], $actor);
        $input = $request->validate(['require_full_payment_before_downloads' => 'required|boolean']);
        $enabled = (bool) $input['require_full_payment_before_downloads'];
        $updated = LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $enabled, $audit) {
            $current = Shoot::query()->lockForUpdate()->findOrFail($shoot->id);
            if ($current->require_full_payment_before_downloads !== $enabled) {
                $current->update(['require_full_payment_before_downloads' => $enabled]);
                $audit->record('shoot.download_payment_policy_updated', $actor, $current, [
                    'require_full_payment_before_downloads' => $enabled,
                ]);
            }

            return $current;
        }), 'shoot.download-payment-policy');

        return response()->json(['data' => [
            'require_full_payment_before_downloads' => $updated->require_full_payment_before_downloads,
            'full_payment_downloads_locked' => $release->fullPaymentDownloadsLocked($updated),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
