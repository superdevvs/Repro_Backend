<?php

namespace App\Services\MarketingStudio;

use App\Jobs\SendStudioVideoOffer;
use App\Models\Message;
use App\Models\StudioVideoInterest as Interest;
use App\Models\User;
use App\Services\Crm\Email\CrmSuppression;
use App\Services\Messaging\MessagingService;
use App\Services\Users\EmailHealthService;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;

final class VideoInterestOffer
{
    public const SOURCE = 'STUDIO_VIDEO_LAUNCH_OFFER';

    public function enabled(): bool
    {
        return config('studio_videos.launch_offer.email_enabled') === true
            && config('studio_videos.launch_offer.bonus_grants_ready') === true
            && config('studio_videos.launch_offer.annual_billing_ready') === true;
    }

    public function queue(int $id): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        // The database job and its claim commit together. Failure leaves the original consent pending.
        return LockedWrite::run(fn () => DB::transaction(function () use ($id) {
            if (! Interest::whereKey($id)->where('campaign', Interest::CAMPAIGN)->where('email_status', 'pending')
                ->whereNull('submitted_at')->update(['email_status' => 'queued'])) {
                return false;
            }
            SendStudioVideoOffer::dispatch($id);

            return true;
        }), 'studio.video-interest.queue');
    }

    public function deliver(int $id): void
    {
        $row = Interest::whereKey($id)->where('campaign', Interest::CAMPAIGN)
            ->where('email_status', 'queued')->whereNull('submitted_at')->first();
        if (! $row) {
            return;
        }

        if (! $this->enabled()) {
            LockedWrite::run(fn () => Interest::whereKey($id)->where('email_status', 'queued')->whereNull('submitted_at')
                ->update(['email_status' => 'pending']), 'studio.video-interest.pause');
            return;
        }

        // Claim once before provider I/O. A duplicate job or an uncertain provider response must never send twice.
        $claimed = LockedWrite::run(fn () => Interest::whereKey($id)->where('email_status', 'queued')->whereNull('submitted_at')
            ->update(['submitted_at' => now('UTC')]), 'studio.video-interest.claim');
        if (! $claimed) {
            return;
        }

        $user = $this->recipient($row);
        if (! $user) {
            $this->finish($id, 'skipped');
            return;
        }

        $copy = $this->presentation(app(CrmSuppression::class)->url($user->email));
        $monthly = collect($copy['monthly'])->map(fn ($percent, $name) => $name.' +'.$percent.'%')->implode(', ');
        $message = app(MessagingService::class)->sendEmail([
            'to' => $user->email,
            'subject' => 'Your first-month Studio offer',
            'body_html' => view('emails.studio_video_interest', $copy)->render(),
            'body_text' => 'You requested one email about the Studio video launch. For the first month of a new subscription, '
                .'monthly plans include extra usage ('.$monthly.'). An annual plan gives you +'.$copy['annual'].'% instead. '
                .'Only one bonus applies. Standard usage resumes in month two. Compare plans at '.$copy['plansUrl']
                .".\nUnsubscribe at ".$copy['emailUnsubscribeUrl'],
            'sender_name' => 'R/E Pro Photos',
            'send_source' => self::SOURCE,
            'related_account_id' => $user->id,
            'metadata' => ['studio_video_interest_id' => $id],
        ]);
        $this->finish($id, Interest::status('queued', $message->status), $message->id);
    }

    // A scheduled message can outlive the campaign settings or the recipient's consent.
    public function mayDispatchStored(Message $message): bool
    {
        if (! $this->enabled() || $message->send_source !== self::SOURCE
            || $message->status !== 'SCHEDULED' || $message->direction !== 'OUTBOUND'
            || $message->cc_addresses_json || $message->bcc_addresses_json) {
            return false;
        }

        $row = Interest::where('campaign', Interest::CAMPAIGN)
            ->where('message_id', $message->id)->where('user_id', $message->related_account_id)
            ->where('email_status', 'queued')->whereNotNull('submitted_at')->first();
        if (! $row || $row->id !== ($message->metadata['studio_video_interest_id'] ?? null)) {
            return false;
        }

        $user = $this->recipient($row);

        return $user && strcasecmp(trim($user->email), trim((string) $message->to_address)) === 0;
    }

    private function recipient(Interest $row): ?User
    {
        $user = User::find($row->user_id);
        if (! $user || ! $user->isAccountEligibleForAuthentication()
            || ! hash_equals($row->email_fingerprint, Interest::fingerprint($user))
            || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)
            || app(EmailHealthService::class)->automatedSendBlockedReason($user, self::SOURCE)
            || app(CrmSuppression::class)->isSuppressed($user->email)) {
            return null;
        }

        return $user;
    }

    public function failed(int $id): void
    {
        $this->finish($id, 'failed');
    }

    private function finish(int $id, string $status, ?int $messageId = null): void
    {
        LockedWrite::run(fn () => Interest::whereKey($id)->where('email_status', 'queued')->whereNull('message_id')
            ->update(['email_status' => $status, 'message_id' => $messageId]), 'studio.video-interest.finish');
    }

    public function presentation(string $unsubscribeUrl): array
    {
        $monthly = [];
        foreach (config('studio_videos.launch_offer.monthly') as $code => $percent) {
            $monthly[config("listing-studio.plans.{$code}.name")] = $percent;
        }

        return [
            'monthly' => $monthly,
            'annual' => config('studio_videos.launch_offer.annual'),
            'plansUrl' => rtrim((string) config('app.url'), '/').'/marketing-studio/listing?tab=billing',
            'emailOutreachFooter' => true,
            'emailUnsubscribeUrl' => $unsubscribeUrl,
        ];
    }
}
