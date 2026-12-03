<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Shoot;
use App\Services\Shoots\WalkthroughOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShootWalkthroughOrderController extends Controller
{
    public function __construct(private WalkthroughOrderService $orders) {}

    public function store(Request $request, Shoot $shoot): JsonResponse
    {
        $proposal = $this->orders->start($shoot, $request->user(), $this->fileIds($request));

        return $this->privateResponse($proposal, $proposal['status'] === 'ready' ? 200 : 202);
    }

    public function show(Request $request, Shoot $shoot, string $proposal): JsonResponse
    {
        return $this->privateResponse($this->orders->status($shoot, $request->user(), $proposal));
    }

    public function apply(Request $request, Shoot $shoot, string $proposal): JsonResponse
    {
        return $this->privateResponse($this->orders->apply($shoot, $request->user(), $proposal, $this->fileIds($request)));
    }

    private function privateResponse(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
    }

    /** @return list<int> */
    private function fileIds(Request $request): array
    {
        $data = $request->validate([
            'file_ids' => ['required', 'array', 'list', 'min:2', 'max:'.WalkthroughOrderService::MAX_PHOTOS],
            'file_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        return array_map('intval', $data['file_ids']);
    }
}
