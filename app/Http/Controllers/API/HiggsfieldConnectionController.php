<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\MediaEnhance\HiggsfieldConnection;
use App\Services\MediaEnhance\TopazVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class HiggsfieldConnectionController extends Controller
{
    private const COOKIE = 'higgsfield_connect_browser';

    public function metadata(HiggsfieldConnection $connection): JsonResponse
    {
        return response()->json($connection->metadata());
    }

    public function status(HiggsfieldConnection $connection): JsonResponse
    {
        return response()->json([
            'connected' => $connection->connected(),
            'enabled' => TopazVideo::selectedProvider() === 'higgsfield' && TopazVideo::enabled(),
        ])->header('Cache-Control', 'no-store');
    }

    public function connect(Request $request, HiggsfieldConnection $connection): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        [$url, $browser] = $connection->start($request->user(), $token instanceof PersonalAccessToken ? $token->getKey() : null);

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store')
            ->cookie(self::COOKIE, $browser, 10, HiggsfieldConnection::COOKIE_PATH, null, true, true, false, 'lax');
    }

    public function callback(Request $request, HiggsfieldConnection $connection): RedirectResponse
    {
        try {
            $outcome = $connection->complete(
                (string) $request->query('state'), (string) $request->cookie(self::COOKIE), $request->query('code'),
                $request->query('error'), $request->query('iss')
            );
        } catch (\Throwable) {
            // Authorization codes, verifier material and provider responses never travel back to the browser.
            $outcome = 'reconnect_required';
        }

        return redirect()->away(rtrim(config('app.url'), '/').'/settings?tab=integrations&integration=higgsfield&higgsfield='.$outcome.'#api-integrations', 303)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
            ->withoutCookie(self::COOKIE, HiggsfieldConnection::COOKIE_PATH);
    }

    public function disconnect(HiggsfieldConnection $connection): JsonResponse
    {
        $connection->disconnect();

        return response()->json(['connected' => false, 'enabled' => false])->header('Cache-Control', 'no-store');
    }
}
