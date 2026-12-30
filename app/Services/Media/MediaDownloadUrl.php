<?php

namespace App\Services\Media;

use App\Models\Shoot;
use App\Models\ShootShareLink;
use App\Models\User;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootClientReleaseAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/** Sign the final host, without changing the URL generator used by the app. */
class MediaDownloadUrl
{
    public function enabled(): bool
    {
        return trim((string) config('media.download_origin', '')) !== '';
    }

    public function signed(string $key, int $ttl, ?string $filename = null, bool $download = true): string
    {
        $generator = clone URL::getFacadeRoot();
        if ($download && $this->enabled()) {
            $origin = rtrim(trim((string) config('media.download_origin')), '/');
            $parts = parse_url($origin);
            if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
                || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])
                || ! filter_var($origin, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('MEDIA_DOWNLOAD_ORIGIN must be an HTTPS origin without a path, port or credentials.');
            }
            $generator->forceRootUrl($origin);
            $generator->forceScheme('https');
        } elseif (! $download && request()->routeIs('api.v1.featured-shoot', 'api.v1.featured-shoots')) {
            // The marketing proxy can call a different origin from the one
            // visitors use. Sign the public host before issuing the preview.
            $origin = rtrim((string) config('app.url'), '/');
            $generator->setRequest($generator->getRequest());
            $generator->useOrigin($origin);
            $generator->forceScheme(parse_url($origin, PHP_URL_SCHEME));
        }

        $parameters = ['path' => $key];
        if (preg_match('#^shoots/(\d+)/#', $key, $matches)) {
            $viewers = request()->attributes->get('authorized_media_staff_viewers', []);
            if (isset($viewers[(int) $matches[1]])) {
                $parameters['staff_viewer'] = $viewers[(int) $matches[1]];
                $ttl = min($ttl, 900);
            }
        }
        if ($filename !== null) {
            $parameters['download'] = basename(str_replace('\\', '/', $filename));
        }

        return $generator->temporarySignedRoute('api.public.shoot-media.file', now()->addSeconds(max(1, $ttl)), $parameters);
    }

    /** Called only by authorized dashboard media responses, never a share or public URL builder. */
    public function authorizeStaffHandoff(Request $request, Shoot $shoot, ?User $viewer): void
    {
        $authorization = app(ShootAuthorizationSupport::class);
        if (! $viewer?->isAccountEligibleForAuthentication() || $authorization->isClientUser($viewer)
            || ! app(ShootClientReleaseAccessService::class)->fullPaymentDownloadsLocked($shoot)
            || ! $authorization->canDownloadShootMedia($shoot, $viewer)) {
            return;
        }

        $viewers = $request->attributes->get('authorized_media_staff_viewers', []);
        $viewers[(int) $shoot->id] = (int) $viewer->id;
        $request->attributes->set('authorized_media_staff_viewers', $viewers);
    }

    public function mustUsePaymentCheckedUrl(string $key): bool
    {
        if (preg_match('#^(?:shoots|share-links)/(\d+)/#', $key, $matches)) {
            $cacheKey = (int) $matches[1];
        } elseif (str_starts_with($key, 'share-links/')) {
            $cacheKey = $key;
        } else {
            return false;
        }

        $request = request();
        $requirements = $request->attributes->get('media_payment_policy_shoots', []);
        if (! array_key_exists($cacheKey, $requirements)) {
            $requirements[$cacheKey] = $this->paymentPolicyShoot($key) !== null;
            $request->attributes->set('media_payment_policy_shoots', $requirements);
        }

        return $requirements[$cacheKey];
    }

    public function paymentPolicyShoot(string $key): ?Shoot
    {
        if (preg_match('#^(?:shoots|share-links)/(\d+)/#', $key, $matches)) {
            return Shoot::query()->withoutGlobalScope('private_import_drafts')
                ->where('require_full_payment_before_downloads', true)->find((int) $matches[1]);
        }

        if (str_starts_with($key, 'share-links/')) {
            return ShootShareLink::query()->where('dropbox_path', $key)
                ->withWhereHas('shoot', fn ($query) => $query->withoutGlobalScope('private_import_drafts')
                    ->where('require_full_payment_before_downloads', true))
                ->first()?->shoot;
        }

        return null;
    }
}
