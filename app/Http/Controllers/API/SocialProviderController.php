<?php

namespace App\Http\Controllers\API;

use App\Exceptions\PublicApiException;
use App\Services\SocialProviders\SocialAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

final class SocialProviderController
{
    public function __construct(private SocialAccounts $provider) {}

    public function index(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->provider->accounts($request->user()->id));
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['channel' => ['required', 'string', Rule::in($this->provider->channels())]]);

        return $this->respond(fn () => ['url' => $this->provider->link($request->user()->id, $data['channel'])]);
    }

    public function refresh(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->provider->sync($request->user()->id));
    }

    public function disconnect(Request $request, string $id): JsonResponse
    {
        return $this->respond(fn () => $this->provider->disconnect($request->user()->id, $id));
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action()])
                ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        } catch (Throwable) {
            // Do not log upstream responses, access tokens or single-use linking URLs.
            throw new PublicApiException('Account status could not be verified. Refresh accounts before trying again.', 'social_account_unavailable', 503);
        }
    }
}
