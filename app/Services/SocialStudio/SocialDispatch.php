<?php

namespace App\Services\SocialStudio;

use App\Models\User;
use App\Services\SocialProviders\Publisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Scheduling never contacts a provider. Only one worker can change scheduled to dispatching. */
final class SocialDispatch
{
    public function __construct(
        private readonly SocialPosts $posts,
        private readonly SocialMedia $media,
        private readonly SocialDesigns $designs,
    ) {}

    public function run(string $id): void
    {
        $row = DB::table('social_posts')->find($id);
        if (! $row || CarbonImmutable::parse($row->scheduled_at, 'UTC')->isFuture()) {
            return;
        }
        if ($row->status === 'processing') {
            $this->poll($row);

            return;
        }
        if ($row->status === 'dispatching' && CarbonImmutable::parse($row->updated_at, 'UTC')->lt(now()->subMinutes(10))) {
            $this->posts->change($row, 'unknown', ['error' => 'Check the destination before posting again.']);

            return;
        }
        if ($row->status !== 'scheduled') {
            return;
        }
        $post = $this->posts->present($row);
        if ($row->mode === 'direct' && CarbonImmutable::parse($row->scheduled_at, 'UTC')->lt(now()->subMinutes(10))) {
            $this->attention($row, 'The time slot was missed. Review and schedule a new time.');

            return;
        }
        $user = User::find($row->client_id);
        if (! $user || $user->role !== 'client' || ! $user->isAccountEligibleForAuthentication() ||
            ! $row->approved_at || ! $row->rights_confirmed_at) {
            $this->attention($row, 'Account or approval unavailable.');

            return;
        }
        try {
            $design = $this->designs->get($user, $row->design_id, $row->version);
            $this->media->sources($user, $design['listingId'], $design['assetIds']);
            if ($row->mode === 'manual') {
                $this->media->sources($user, $design['listingId'], $post['assetIds'], verifyUploads: true);
                // Persist the reminder for calendar and inbox reads. It is never a provider receipt.
                $this->posts->change($row, 'manual_ready', ['reminder_at' => now('UTC')]);

                return;
            }
            $files = $this->media->rendered($user, $post['assetIds']);
        } catch (\Throwable) {
            $this->attention($row, 'The approved media is no longer available. Review the source and its release status.');

            return;
        }
        if (! $this->posts->ready($user, $post['format'], $post)) {
            $this->attention($row, 'Publishing is paused or the account no longer has access.');

            return;
        }
        if (! $this->posts->change($row, 'dispatching')) {
            return;
        }

        // A crash after this point may follow acceptance. Never create the same post again.
        $claim = DB::table('social_posts')->find($id);
        if (! $claim || $claim->status !== 'dispatching') {
            return;
        }
        try {
            $result = app(Publisher::class)->publish($user->id, $post['connectionId'], $post['channel'], $post['format'],
                $post['caption'], $post['altText'], $files, $post['options'],
                fn (bool $final = true) => $this->stillApproved($claim, $design, $post, $final), $claim->id);
        } catch (\Throwable) {
            $result = ['status' => 'unknown'];
        }
        $this->record($claim, $result);
    }

    private function stillApproved(object $claim, array $design, array $post, bool $final): bool
    {
        try {
            $fresh = DB::table('social_posts')->find($claim->id);
            $user = User::find($claim->client_id);
            if (! $fresh || $fresh->status !== 'dispatching' || $fresh->client_id !== $claim->client_id
                || $fresh->request_hash !== $claim->request_hash || ! $fresh->approved_at || ! $fresh->rights_confirmed_at
                || CarbonImmutable::parse($fresh->scheduled_at, 'UTC')->lt(now()->subMinutes(10))
                || ! $user || $user->role !== 'client' || ! $user->isAccountEligibleForAuthentication()) {
                return false;
            }
            if ($final) {
                $this->media->rendered($user, $post['assetIds']);
            }
            $this->media->sources($user, $design['listingId'], $design['assetIds']);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function poll(object $row): void
    {
        if (! $row->next_check_at || CarbonImmutable::parse($row->next_check_at, 'UTC')->isFuture()) {
            return;
        }
        $post = $this->posts->present($row);
        // The receipt's original destination is server-only. It cannot authorize a new submission.
        $post['providerAccountId'] = $row->provider_account_id;
        $user = User::find($row->client_id);
        if (! $user || $user->role !== 'client' || ! $user->isAccountEligibleForAuthentication()
            || ! $row->receipt_id || $row->checks >= 24) {
            $this->posts->change($row, 'unknown', ['error' => 'Check the existing provider receipt before posting again.']);

            return;
        }
        if (! $this->posts->change($row, 'processing', ['next_check_at' => now('UTC')->addMinutes(5), 'checks' => $row->checks + 1])) {
            return;
        }
        $fresh = DB::table('social_posts')->find($row->id);
        if (! $fresh || $fresh->status !== 'processing') {
            return;
        }
        try {
            $result = app(Publisher::class)->poll($user->id, $post);
        } catch (\Throwable) {
            // A read failed. Only the existing receipt may be queried again.
            return;
        }
        $this->record($fresh, $result);
    }

    private function record(object $row, array $result): void
    {
        $id = $result['receiptId'] ?? null;
        $status = $result['status'] ?? 'unknown';
        $url = $result['receiptUrl'] ?? null;
        $fields = [];
        $requestId = $result['providerRequestId'] ?? ($status === 'processing' ? $id : null);
        if (! $row->provider_request_id && is_string($requestId) && preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $requestId)) {
            $fields['provider_request_id'] = $requestId;
        }
        if (is_string($id) && trim($id) !== '' && strlen($id) <= 255 && ! preg_match('/[\x00-\x1f]/', $id)) {
            $fields['receipt_id'] = $id;
        }
        // TikTok inbox delivery always needs a final action in TikTok. A transport receipt cannot prove publication.
        if ($status === 'manual_ready' && $row->channel === 'tiktok' && isset($fields['receipt_id'])) {
            $fields['reminder_at'] = now('UTC');
        } elseif ($status === 'published' && $row->channel !== 'tiktok' && isset($fields['receipt_id'])) {
            $fields['finished_at'] = now('UTC');
            if (is_string($url) && strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_SCHEME) === 'https' && ! parse_url($url, PHP_URL_USER)) {
                $fields['receipt_url'] = $url;
            }
        } elseif ($status === 'processing' && ($row->receipt_id || isset($fields['receipt_id']))) {
            $account = $result['providerAccountId'] ?? null;
            if ($row->status === 'dispatching' && is_string($account) && preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $account)) {
                $fields['provider_account_id'] = $account;
            }
            $fields['next_check_at'] = now('UTC')->addMinutes(min(15, $row->checks + 1));
        } elseif ($status === 'needs_attention') {
            $fields['error'] = 'Approval, timing or media access changed during upload. No post was submitted.';
        } elseif ($status === 'failed') {
            $fields['error'] = 'The destination rejected this post. Review the account and format.';
            $fields['finished_at'] = now('UTC');
        } else {
            $status = 'unknown';
            $fields['error'] = 'The provider has not confirmed publication. Check that account before posting again.';
        }
        $this->posts->change($row, $status, $fields);
    }

    private function attention(object $row, string $message): void
    {
        $this->posts->change($row, 'needs_attention', ['error' => $message]);
    }
}
