<?php

namespace App\Services\Messaging;

use App\Events\EmailMessageReceived;
use App\Events\EmailMessageSent;
use App\Events\SmsMessageReceived;
use App\Events\SmsMessageSent;
use App\Events\SmsThreadUpdated;
use App\Exceptions\Messaging\SmsSendException;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\MessageChannel;
use App\Models\MessageTemplate;
use App\Models\MessageThread;
use App\Models\SmsNumber;
use App\Models\Shoot;
use App\Models\User;
use App\Services\MarketingStudio\VideoInterestOffer;
use App\Services\Messaging\Contracts\EmailProviderInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Illuminate\Support\Str;

class MessagingService
{
    // A manual envelope has one private To and at most 49 copied addresses.
    public const MAX_MANUAL_COPIES = 49;

    /**
     * Resolved on first email use, never at construction.
     *
     * Constructor-injecting the Cakemail provider meant a missing CAKEMAIL_PASSWORD
     * took down the whole service: SMS dispatch, scheduled messaging and any flow that
     * merely touched MessagingService failed with a TypeError from the email provider's
     * constructor. Email configuration must only be able to break email.
     */
    private ?Providers\CakemailProvider $cakemailProvider = null;

    public function __construct(
        private readonly TemplateRenderer $renderer,
        private readonly Providers\TelnyxSmsProvider $telnyxProvider,
        private readonly Providers\LocalSmtpProvider $localSmtpProvider,
        private readonly OutboundDeliveryGuard $deliveryGuard,
    ) {
    }

    /**
     * Container-resolved so the testing fake binding still applies.
     */
    protected function cakemail(): Providers\CakemailProvider
    {
        return $this->cakemailProvider ??= app(Providers\CakemailProvider::class);
    }

    /**
     * Record a message that was withheld instead of sent.
     *
     * Blocking is not a failure: the caller asked for something reasonable and
     * the environment declined to deliver it. The row is kept with a distinct
     * BLOCKED status so local work is auditable, and no exception is raised so
     * automation flows continue exactly as they would after a real send.
     */
    private function markMessageBlocked(Message $message, string $channel): Message
    {
        $verdict = $this->deliveryGuard->decide($channel, $message->to_address);

        $this->deliveryGuard->logBlocked($channel, $message->to_address, [
            'message_id' => $message->id,
            'send_source' => $message->send_source ?? null,
        ]);

        $message->update([
            'status' => 'BLOCKED',
            'error_message' => 'Outbound delivery blocked: ' . $verdict['reason'],
            'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                'status' => 'BLOCKED',
                'blocked_reason' => $verdict['reason'],
                'blocked_environment' => $verdict['environment'],
                'blocked_at' => now()->toIso8601String(),
            ]),
        ]);

        return $message->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */

    /**
     * Staff/manual sends are post-import meaningful actions. Release legacy-import
     * mute on related shoot/invoice so intentional messages are not blocked.
     * Import drafts and internal tests remain suppressed by the gates below.
     *
     * @param  array<string, mixed>  $payload
     */
    private function releaseLegacyImportMuteForOutboundPayload(array $payload): void
    {
        if (! empty($payload['related_invoice_id'])) {
            Invoice::find($payload['related_invoice_id'])
                ?->releaseLegacyImportMuteForPostImportOperation('manual_message');
        }
        if (! empty($payload['related_shoot_id'])) {
            Shoot::withoutGlobalScope('private_import_drafts')
                ->find($payload['related_shoot_id'])
                ?->releaseLegacyImportMuteForPostImportOperation('manual_message');
        }
    }

    private function applyEmailNotificationPermissions(Message $message): bool
    {
        $preferences = app(EmailNotificationPermissions::class);
        $category = $preferences->category($message->toArray());
        if (! $preferences->allows((string) $message->to_address, $category)) {
            $message->forceFill([
                'status' => 'BLOCKED',
                'error_message' => 'Recipient email notification permission is disabled.',
            ])->save();

            return false;
        }
        $message->forceFill([
            'cc_addresses_json' => array_values(array_filter($message->cc_addresses_json ?? [], fn ($address) => $preferences->allows($address, $category))),
            'bcc_addresses_json' => array_values(array_filter($message->bcc_addresses_json ?? [], fn ($address) => $preferences->allows($address, $category))),
        ])->save();

        return true;
    }

    public function sendEmail(array $payload): Message
    {
        $this->releaseLegacyImportMuteForOutboundPayload($payload);
        if (!empty($payload['related_invoice_id']) && Invoice::find($payload['related_invoice_id'])?->suppressesExternalNotifications()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'invoice' => ['External notifications are disabled for this invoice.'],
            ]);
        }
        if (!empty($payload['related_shoot_id']) && Shoot::withoutGlobalScope('private_import_drafts')->find($payload['related_shoot_id'])?->suppressesExternalNotifications()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'shoot' => ['External notifications are disabled for this shoot.'],
            ]);
        }

        $channel = $this->resolveEmailChannel($payload);
        $cc = $this->normalizeEmailAddresses($payload['cc'] ?? []);
        $bcc = $this->normalizeEmailAddresses($payload['bcc'] ?? []);
        $payload['cc'] = $cc;
        $payload['bcc'] = $bcc;

        $message = $this->storeMessageRecord($payload, $channel, 'EMAIL');

        if (! $this->applyEmailNotificationPermissions($message)) {
            return $message->fresh();
        }
        $cc = $message->cc_addresses_json ?? [];
        $bcc = $message->bcc_addresses_json ?? [];

        // Environment gate, checked before the provider is even resolved.
        if (! $this->deliveryGuard->allows('EMAIL', (string) ($payload['to'] ?? $message->to_address))) {
            return $this->markMessageBlocked($message, 'EMAIL');
        }

        if ($this->deferClientNotification($message, $payload['attachments'] ?? [])) {
            return $message->fresh();
        }

        try {
            $provider = $this->getEmailProvider($channel);
            $providerName = $this->emailProviderName($channel);
            $providerMessageId = $provider->send($channel, [
                'from' => $message->from_address,
                'idempotency_key' => 'repro-message-'.$message->id,
                'to' => $payload['to'],
                'cc' => $cc,
                'bcc' => $bcc,
                'subject' => $payload['subject'] ?? $message->subject,
                'html' => $payload['body_html'] ?? $message->body_html,
                'text' => $payload['body_text'] ?? $message->body_text,
                'reply_to' => $payload['reply_to'] ?? null,
                'attachments' => $payload['attachments'] ?? [],
                'send_source' => $message->send_source,
            ]);

            $providerName = $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->lastProvider : $providerName;

            $message->update([
                'provider' => $providerName,
                'status' => 'SENT',
                'sent_at' => now(),
                'provider_message_id' => $providerMessageId,
                'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                    'provider' => $providerName,
                    'fallback_reason' => $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->fallbackReason : null,
                    'provider_message_id' => $providerMessageId,
                    'status' => 'SENT',
                    'sent_at' => now()->toIso8601String(),
                ]),
            ]);
        } catch (\Throwable $exception) {
            $this->markMessageFailed(
                $message,
                $exception,
                'Email send failed',
                isset($provider) && $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->lastProvider : $this->emailProviderName($channel)
            );

            throw $exception;
        }

        return $message->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function scheduleEmail(array $payload, CarbonInterface $scheduledAt): Message
    {
        $channel = $this->resolveEmailChannel($payload);

        return $this->storeMessageRecord(
            array_merge($payload, ['scheduled_at' => $scheduledAt]),
            $channel,
            'EMAIL',
            status: 'SCHEDULED'
        );
    }

    /**
     * Store an internal-only email message (no provider send).
     *
     * @param  array<string, mixed>  $payload
     */
    public function storeInternalEmail(array $payload, string $direction = 'INBOUND'): Message
    {
        $message = $this->storeMessageRecord(
            $payload,
            null,
            'EMAIL',
            direction: $direction,
            status: 'SENT',
            providerOverride: 'INTERNAL'
        );

        return $message->fresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    /**
     * Store an already-sent SMS on a thread without calling the provider.
     * Used for the single group conversation that represents a blast.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordSentSmsCopy(array $payload): Message
    {
        $number = $this->resolveSmsNumber($payload);
        $message = $this->storeMessageRecord(
            array_merge($payload, ['from' => $number->phone_number]),
            null,
            'SMS',
            direction: 'OUTBOUND',
            status: 'SENT',
            providerOverride: 'TELNYX'
        );
        $message->update(['sent_at' => now(), 'status' => 'SENT']);

        return $message->fresh();
    }

    public function sendSms(array $payload): Message
    {
        $this->releaseLegacyImportMuteForOutboundPayload($payload);
        if (!empty($payload['related_invoice_id']) && Invoice::find($payload['related_invoice_id'])?->suppressesExternalNotifications()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'invoice' => ['External notifications are disabled for this invoice.'],
            ]);
        }
        if (!empty($payload['related_shoot_id']) && Shoot::withoutGlobalScope('private_import_drafts')->find($payload['related_shoot_id'])?->suppressesExternalNotifications()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'shoot' => ['External notifications are disabled for this shoot.'],
            ]);
        }

        $number = $this->resolveSmsNumber($payload);

        // App-level opt-out suppression. Honors bypass_opt_out flag for the single
        // post-opt-out STOP confirmation reply (set only by SmsAiAgentService/admin tools).
        $bypassOptOut = (bool) ($payload['bypass_opt_out'] ?? false);
        if (!$bypassOptOut && $this->isRecipientOptedOut((string) ($payload['to'] ?? ''))) {
            Log::info('sms_blocked_opt_out', [
                'to' => $payload['to'] ?? null,
                'send_source' => $payload['send_source'] ?? 'MANUAL',
            ]);
            throw new RuntimeException('Recipient is opted out of SMS.');
        }

        $preferences = app(SmsNotificationPreferences::class);
        $category = $preferences->category($payload);
        $payload['metadata'] = array_replace_recursive((array) ($payload['metadata'] ?? []), [
            'sms_notification' => ['category' => $category, 'weekly_summary' => $preferences->isWeeklySummary($payload)],
        ]);

        $message = $this->storeMessageRecord(
            array_merge($payload, ['from' => $number->phone_number]),
            null,
            'SMS',
            direction: 'OUTBOUND',
            status: 'QUEUED',
            providerOverride: 'TELNYX'
        );

        if ($reason = $preferences->blockedReason($payload, $category)) {
            return $this->markSmsPreferenceBlocked($message, $reason);
        }

        // Environment gate. A fixture number or a non-opted-in local run stops
        // here, before any Telnyx call is constructed.
        if (! $this->deliveryGuard->allows('SMS', (string) ($payload['to'] ?? $message->to_address))) {
            return $this->markMessageBlocked($message, 'SMS');
        }

        if ($this->deferClientNotification($message)) {
            return $message->fresh();
        }

        try {
            $providerMessageId = $this->telnyxProvider->send($number, [
                'to' => $payload['to'],
                'text' => $payload['body_text'] ?? '',
                'single_attempt' => (bool) ($payload['single_attempt'] ?? false) || request()->attributes->has('message_media_send_key'),
            ]);

            $message->update([
                'status' => 'SENT',
                'sent_at' => now(),
                'provider_message_id' => $providerMessageId,
            ]);
        } catch (\Throwable $e) {
            // Defensive failure-write: never let recording the failure raise a new fatal error.
            // Staff inbox reads error_message; keep it concise and actionable, raw provider
            // text stays in metadata for support (Req: surface carrier failures in Messages).
            try {
                $staffError = $this->staffFacingSmsError($e);
                $message->update([
                    'status' => 'FAILED',
                    'failed_at' => now(),
                    'error_message' => $staffError,
                    'hidden_from_inbox' => $message->hidden_from_inbox,
                    'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                        'provider' => 'TELNYX',
                        'status' => 'FAILED',
                        'failed_at' => now()->toIso8601String(),
                        'error' => $e->getMessage(),
                        'error_class' => get_class($e),
                        'staff_error' => $staffError,
                    ]),
                ]);
            } catch (\Throwable $writeError) {
                Log::error('SMS failure-write failed; continuing with provider error', [
                    'message_id' => $message->id,
                    'provider_error' => $e->getMessage(),
                    'write_error' => $writeError->getMessage(),
                ]);
            }

            Log::error('SMS send failed', [
                'message_id' => $message->id,
                'to_address' => $message->to_address,
                'error' => $e->getMessage(),
            ]);

            // Typed exception lets the controller map to a clean 4xx (Req 2.1, 2.2).
            throw new SmsSendException($this->clientSafeSmsError($e), previous: $e);
        }

        return $message->fresh();
    }

    private function markSmsPreferenceBlocked(Message $message, string $reason): Message
    {
        $message->update([
            'status' => 'BLOCKED',
            'error_message' => $reason,
            'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                'status' => 'BLOCKED',
                'blocked_reason' => 'notification_preferences',
                'blocked_at' => now()->toIso8601String(),
            ]),
        ]);

        return $message->fresh();
    }

    private function deferClientNotification(Message $message, array $attachments = []): bool
    {
        if (app(PropertyAccessReminderEligibility::class)->storedReminderIsStale($message)) {
            $message->update(['status' => 'CANCELLED', 'error_message' => 'Property access reminder is no longer current.']);

            return true;
        }
        $window = app(ClientNotificationDeliveryWindow::class);
        if ($window->staleDelivery($message)) {
            $message->update(['status' => 'CANCELLED', 'error_message' => 'Delivery notification no longer matches the current completed work.']);

            return true;
        }
        if ($window->staleAppointment($message)) {
            $message->update(['status' => 'CANCELLED', 'error_message' => 'Appointment reminder is no longer current.']);

            return true;
        }
        $next = $window->nextAllowedAt($message);
        if (! $next) {
            return false;
        }

        // Web and queue processes have different users; the private shared adapter
        // preserves www-data group access without making these attachments public.
        $stored = $message->attachments_json ?? [];
        if ($stored === []) {
            if ($attachments !== []) {
                $this->prepareDeferredAttachmentDirectory($message);
            }
            foreach ($attachments as $index => $attachment) {
                $path = 'messaging/deferred/'.$message->id.'/'.$index;
                if (! Storage::disk('media_local')->put($path, $attachment['content'] ?? '')) {
                    throw new RuntimeException('Unable to store deferred notification attachment.');
                }
                $stored[] = ['disk' => 'media_local', 'storage_path' => $path,
                    'name' => $attachment['filename'] ?? 'attachment', 'type' => $attachment['content_type'] ?? 'application/octet-stream'];
            }
        }
        $message->update([
            'status' => 'SCHEDULED', 'scheduled_at' => $next, 'attachments_json' => $stored ?: null,
            'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                'status' => 'SCHEDULED', 'deferred_reason' => 'client_notification_quiet_hours',
                'deferred_until' => $next->toIso8601String(),
            ]),
        ]);

        return true;
    }

    private function prepareDeferredAttachmentDirectory(Message $message): void
    {
        $disk = Storage::disk('media_local');
        $sharedGroup = config('filesystems.disks.media_local.shared_group', 'www-data');
        $group = function_exists('posix_getgrnam') ? posix_getgrnam($sharedGroup) : false;
        $relative = '';
        foreach (['messaging', 'deferred', (string) $message->id] as $part) {
            $relative = $relative === '' ? $part : $relative.'/'.$part;
            $disk->makeDirectory($relative);
            $path = $disk->path($relative);
            clearstatcache(true, $path);
            if ($group && filegroup($path) !== $group['gid'] && ! @chgrp($path, $group['gid'])) {
                throw new RuntimeException('Deferred attachment service-group access requires repair.');
            }
            if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 07777) !== 02770 && ! @chmod($path, 02770)) {
                throw new RuntimeException('Deferred attachment directory permissions require repair.');
            }
        }
    }

    private function completeDeferredClientNotification(Message $message): void
    {
        if (data_get($message->metadata, 'delivery.deferred_reason') !== 'client_notification_quiet_hours') {
            return;
        }
        $dispatch = \App\Models\SystemEmailDispatch::where('message_id', $message->id)->first();
        if ($dispatch) {
            app(\App\Services\SystemEmails\EmailAuditService::class)->sent($dispatch, $message);
        }
        $fullDelivery = data_get($message->metadata, 'canonical_email.is_full_order_delivery') === true
            || (data_get($message->metadata, 'notification.trigger') === 'SHOOT_COMPLETED'
                && data_get($message->metadata, 'notification.full_order_delivery') === true);
        if ($fullDelivery && $message->related_shoot_id && $shoot = Shoot::find($message->related_shoot_id)) {
            $recorder = app(ShootDeliveryNotificationRecorder::class);
            if ($recorder->record($shoot, collect([$message]))) {
                app(\App\Services\Shoots\FinalizeProgressTracker::class)->stageCompleted($shoot->id,
                    \App\Services\Shoots\FinalizeProgressTracker::STAGE_DELIVERY_EMAIL, 'Client notification accepted for delivery');
            }
        }
    }

    /**
     * Build a client-safe error message for a failed SMS send. When the provider error
     * indicates the Telnyx sending number is unverified, surface that condition; otherwise
     * return a generic provider-error message (Req 2.4).
     */
    protected function clientSafeSmsError(\Throwable $e): string
    {
        $raw = strtolower($e->getMessage());
        if (preg_match('/\b40300\b/', $raw)) {
            return SmsDeliveryFailure::message(['40300']);
        }
        if (str_contains($raw, 'unverified') || str_contains($raw, 'not verified')
            || str_contains($raw, 'toll-free') || str_contains($raw, '40329')) {
            return 'SMS could not be sent: the Telnyx sending number is not verified.';
        }

        return 'SMS could not be sent due to a provider error.';
    }

    /**
     * Staff-facing Messages inbox copy for a failed outbound SMS.
     * Prefer specific carrier/ops reasons over raw HTTP JSON dumps.
     */
    protected function staffFacingSmsError(\Throwable $e): string
    {
        $raw = $e->getMessage();
        $lower = strtolower($raw);

        if (str_contains($lower, 'ops.telnyx_sms_paused') || str_contains($lower, 'sms paused by ops')) {
            return 'Outbound SMS paused by ops (TELNYX_SMS_PAUSED / ops.telnyx_sms_paused). Not retried.';
        }

        if (str_contains($lower, 'invalid destination region') || str_contains($lower, '40309')) {
            return 'Telnyx rejected destination region (HTTP 409 / 40309). Fix number/region coverage; this attempt will not auto-retry.';
        }

        if (preg_match('/\b40300\b/', $lower)) {
            return SmsDeliveryFailure::message(['40300']);
        }

        if (str_contains($lower, 'unverified') || str_contains($lower, 'not verified')
            || str_contains($lower, 'toll-free') || str_contains($lower, '40329')) {
            return 'Telnyx sending number is not verified. Verify the from-number; this attempt will not auto-retry.';
        }

        $compact = preg_replace('/\s+/', ' ', $raw) ?? $raw;
        if (strlen($compact) > 280) {
            $compact = substr($compact, 0, 277).'...';
        }

        return 'SMS send failed (not auto-retried): '.$compact;
    }

    public function listThreads(array $filters = []): Builder
    {
        return MessageThread::query()
            ->with('contact')
            ->when(isset($filters['channel']), fn ($query) => $query->where('channel', $filters['channel']))
            ->when(
                isset($filters['contact_id']),
                fn ($query) => $query->where('contact_id', $filters['contact_id'])
            )
            ->orderByDesc('last_message_at');
    }

    public function getMessageLogs(array $filters = []): Builder
    {
        return Message::query()
            ->with(['thread.contact'])
            ->when(isset($filters['channel']), fn ($query) => $query->where('channel', $filters['channel']))
            ->when(isset($filters['status']), fn ($query) => $query->whereIn('status', (array) $filters['status']))
            ->orderByDesc('created_at');
    }

    /**
     * Helper for rendering templates.
     *
     * @param  array<string, mixed>  $variables
     */
    public function renderTemplate(MessageTemplate $template, array $variables): array
    {
        return $this->renderer->render($template, $variables);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function storeMessageRecord(
        array $payload,
        ?MessageChannel $channel,
        string $channelType,
        string $direction = 'OUTBOUND',
        string $status = 'QUEUED',
        ?string $providerOverride = null,
        bool $deferSmsBroadcast = false
    ): Message {
        // Only the in-process Siri route adapter sets this attribute. HTTP input cannot supply it.
        $assistantReceipt = request()->attributes->get('assistant_action_id');
        if ($direction === 'OUTBOUND' && is_string($assistantReceipt) && \Illuminate\Support\Str::isUuid($assistantReceipt)) {
            $payload['metadata'] = array_merge($payload['metadata'] ?? [], ['assistant_action_id' => $assistantReceipt]);
        }
        if ($channelType === 'SMS' && ! empty($payload['sms_group_id']) && ! $deferSmsBroadcast) {
            $message = \App\Support\LockedWrite::run(fn () => DB::transaction(fn () => $this->storeMessageRecord(
                $payload, $channel, $channelType, $direction, $status, $providerOverride, deferSmsBroadcast: true
            )), 'sms.group-message');
            $this->broadcastSmsMessage($message);

            return $message;
        }
        $thread = null;
        if ($channelType === 'SMS') {
            if (! empty($payload['sms_group_id'])) {
                $thread = app(SmsInboxPolicy::class)->threadForGroup((int) $payload['sms_group_id'], (string) ($payload['from'] ?? ''));
            } elseif (! empty($payload['sms_thread_id'])) {
                $thread = MessageThread::query()->where('channel', 'SMS')->find($payload['sms_thread_id']);
            } else {
                $thread = app(SmsInboxPolicy::class)->threadForPair((string) $payload['to'], (string) ($payload['from'] ?? ''));
            }
        }
        $contact = $thread?->contact ?? $this->resolveContact($payload);
        $thread ??= $channelType === 'SMS'
            ? MessageThread::create(['contact_id' => $contact->id, 'channel' => 'SMS', 'last_message_at' => now(), 'sms_group_id' => $payload['sms_group_id'] ?? null])
            : $this->findOrCreateThread($contact, $channelType, $this->resolveThreadShootId($payload, $channelType, $providerOverride));

        $message = Message::create([
            'channel' => $channelType,
            'direction' => $direction,
            'provider' => $providerOverride ?? $channel?->provider,
            'from_address' => $payload['from'] ?? $channel?->from_email,
            'to_address' => $payload['to'],
            'cc_addresses_json' => $this->normalizeEmailAddresses($payload['cc'] ?? []),
            'bcc_addresses_json' => $this->normalizeEmailAddresses($payload['bcc'] ?? []),
            'reply_to_email' => $payload['reply_to'] ?? null,
            'subject' => $payload['subject'] ?? null,
            'body_text' => $payload['body_text'] ?? null,
            'body_html' => $payload['body_html'] ?? null,
            'attachments_json' => $payload['attachments_json'] ?? null,
            'status' => $status,
            'send_source' => $payload['send_source'] ?? 'MANUAL',
            'tags_json' => $payload['tags_json'] ?? null,
            'metadata' => $payload['metadata'] ?? null,
            'scheduled_at' => $payload['scheduled_at'] ?? null,
            'created_by' => $payload['user_id'] ?? null,
            'sender_user_id' => $payload['sender_user_id'] ?? null,
            'sender_account_id' => $payload['sender_account_id'] ?? null,
            'sender_role' => $payload['sender_role'] ?? null,
            'sender_display_name' => $payload['sender_display_name'] ?? null,
            'template_id' => $payload['template_id'] ?? null,
            'related_shoot_id' => $payload['related_shoot_id'] ?? null,
            'related_shoot_context_type' => $payload['related_shoot_context_type'] ?? null,
            'related_account_id' => $payload['related_account_id'] ?? null,
            'related_invoice_id' => $payload['related_invoice_id'] ?? null,
            'thread_id' => $thread->id,
            'message_channel_id' => $channel?->id,
            'hidden_from_inbox' => (bool) ($payload['hidden_from_inbox'] ?? false),
        ]);

        MessageMediaService::bindPending(strtolower($channelType), (string) $message->id, $message->created_by);
        $thread = $this->updateThreadForMessage($thread, $message);

        if ($channelType === 'SMS' && ! $deferSmsBroadcast) {
            $message->setRelation('thread', $thread);
            $this->broadcastSmsMessage($message);
        }

        // Dispatch email events for real-time notifications
        if ($channelType === 'EMAIL' && $message->send_source !== StaffEmailGroups::SOURCE) {
            $message->loadMissing(['channelConfig', 'shoot', 'creator']);

            if ($direction === 'OUTBOUND') {
                EmailMessageSent::dispatch($message);
            } else {
                EmailMessageReceived::dispatch($message);
            }
        }

        return $message;
    }

    private function broadcastSmsMessage(Message $message): void
    {
        if ($message->hidden_from_inbox) {
            return;
        }
        $message->loadMissing('thread.contact');
        if ($message->direction === 'OUTBOUND') {
            SmsMessageSent::dispatch($message);
        } else {
            SmsMessageReceived::dispatch($message);
        }
        SmsThreadUpdated::dispatch($message->thread);
    }

    protected function findOrCreateThread(Contact $contact, string $channel, ?int $relatedShootId = null): MessageThread
    {
        return DB::transaction(function () use ($contact, $channel, $relatedShootId) {
            return MessageThread::firstOrCreate(
                [
                    'contact_id' => $contact->id,
                    'channel' => $channel,
                    'related_shoot_id' => $relatedShootId,
                ],
                [
                    'last_message_at' => now(),
                    'related_shoot_id' => $relatedShootId,
                ]
            );
        });
    }

    protected function updateThreadForMessage(MessageThread $thread, Message $message): MessageThread
    {
        if ($message->channel === 'SMS' && $message->hidden_from_inbox) {
            return $thread->refresh()->load(['contact', 'assignedTo', 'latestSmsMessage']);
        }
        $snippet = $this->extractThreadSnippet($message);

        $thread->fill([
            'related_shoot_id' => $this->resolvePersistentThreadShootId($thread, $message),
            'last_message_at' => $message->created_at ?? now(),
            'last_direction' => $message->direction,
            'last_snippet' => $snippet,
            'unread_for_user_ids_json' => $this->resolveUnreadRecipients($thread, $message),
        ])->save();

        return $thread->refresh()->load($thread->channel === 'SMS' ? ['contact', 'assignedTo', 'latestSmsMessage'] : ['contact', 'assignedTo']);
    }

    public function rebuildThreadState(MessageThread $thread): MessageThread
    {
        $messages = $thread->messages()
            ->when($thread->channel === 'SMS', fn ($q) => app(SmsInboxPolicy::class)->visibleMessages($q))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($messages->isEmpty()) {
            $thread->fill([
                'last_message_at' => null,
                'last_direction' => null,
                'last_snippet' => null,
                'unread_for_user_ids_json' => [],
            ])->save();

            return $thread->refresh()->load(['contact', 'assignedTo']);
        }

        $latestMessage = $messages->last();
        $unreadRecipients = [];

        foreach ($messages as $message) {
            $unreadRecipients = $this->resolveUnreadRecipientsFromState($unreadRecipients, $message);
        }

        $thread->fill([
            'related_shoot_id' => $thread->related_shoot_id,
            'last_message_at' => $latestMessage?->created_at,
            'last_direction' => $latestMessage?->direction,
            'last_snippet' => $latestMessage ? $this->extractThreadSnippet($latestMessage) : null,
            'unread_for_user_ids_json' => $unreadRecipients,
        ])->save();

        return $thread->refresh()->load(['contact', 'assignedTo']);
    }

    public function backfillLinkedInternalContactThreadsByShoot(): void
    {
        $messages = Message::query()
            ->with(['thread', 'thread.contact'])
            ->where('channel', 'EMAIL')
            ->where('provider', 'INTERNAL')
            ->whereNotNull('related_shoot_id')
            ->orderBy('id')
            ->get();

        if ($messages->isEmpty()) {
            return;
        }

        $touchedThreadIds = [];

        DB::transaction(function () use ($messages, &$touchedThreadIds) {
            foreach ($messages as $message) {
                $currentThread = $message->thread;
                $contact = $currentThread?->contact;

                if (!$contact instanceof Contact) {
                    $contact = Contact::query()->find($message->thread?->contact_id);
                }

                if (!$contact instanceof Contact) {
                    continue;
                }

                $targetThread = MessageThread::firstOrCreate(
                    [
                        'contact_id' => $contact->id,
                        'channel' => 'EMAIL',
                        'related_shoot_id' => (int) $message->related_shoot_id,
                    ],
                    [
                        'assigned_to_user_id' => $currentThread?->assigned_to_user_id,
                        'status' => $currentThread?->status,
                        'tags_json' => $currentThread?->tags_json,
                        'last_message_at' => $currentThread?->last_message_at ?? $message->created_at ?? now(),
                        'created_at' => $currentThread?->created_at ?? $message->created_at ?? now(),
                        'updated_at' => $currentThread?->updated_at ?? $message->updated_at ?? now(),
                    ]
                );

                if ((int) $message->thread_id !== (int) $targetThread->id) {
                    $touchedThreadIds[] = (int) $message->thread_id;
                    $touchedThreadIds[] = (int) $targetThread->id;

                    $message->thread_id = $targetThread->id;
                    $message->save();
                }
            }
        });

        $threadIds = collect($touchedThreadIds)
            ->filter(fn ($id) => (int) $id > 0)
            ->unique()
            ->values();

        foreach ($threadIds as $threadId) {
            $thread = MessageThread::query()->find($threadId);

            if (!$thread) {
                continue;
            }

            if (!$thread->messages()->exists()) {
                $thread->delete();
                continue;
            }

            $this->rebuildThreadState($thread);
        }
    }

    protected function resolveUnreadRecipients(MessageThread $thread, Message $message): array
    {
        return $this->resolveUnreadRecipientsFromState($thread->unread_for_user_ids_json ?? [], $message);
    }

    /**
     * @param  array<int, int|string>  $currentUnread
     * @return array<int, int>
     */
    protected function resolveUnreadRecipientsFromState(array $currentUnread, Message $message): array
    {
        if ($message->channel === 'SMS' && ! in_array(app(SmsInboxPolicy::class)->kind($message), ['incoming', 'manual'], true)) {
            return $currentUnread;
        }
        $current = collect($currentUnread)->map(fn ($id) => (int) $id);

        if ($message->direction === 'OUTBOUND') {
            $current = $current
                ->reject(fn ($id) => (int) $id === (int) ($message->created_by ?? 0));

            // An internal staff reply remains in the dashboard conversation;
            // mark the client unread instead of treating the reply as an
            // external email. Preserve unread staff who have not yet opened the
            // client's preceding message.
            if ($this->isLinkedInternalContactMessage($message)) {
                $clientId = $message->related_account_id;

                if (!$clientId && $message->related_shoot_id) {
                    $clientId = Shoot::query()->whereKey($message->related_shoot_id)->value('client_id');
                }

                if ($clientId && (int) $clientId !== (int) ($message->created_by ?? 0)) {
                    $current->push((int) $clientId);
                }
            }

            return $current->unique()->values()->all();
        }

        if ($this->isLinkedInternalContactMessage($message)) {
            return $this->resolveLinkedInternalUnreadRecipients($message);
        }

        $roles = $message->channel === 'SMS'
            ? ['admin', 'superadmin', 'editing_manager', 'salesRep', 'sales_rep', 'salesrep']
            : ['admin', 'superadmin', 'salesRep'];

        $userIds = User::query()
            ->whereIn('role', $roles)
            ->pluck('id')
            ->all();
        if ($message->channel === 'SMS' && $message->thread) {
            $userIds = array_merge($userIds, app(SmsInboxPolicy::class)->photographerRecipients($message->thread));
        }

        return array_values(array_unique($userIds));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveThreadShootId(array $payload, string $channelType, ?string $providerOverride): ?int
    {
        if (!$this->isLinkedInternalContactPayload($payload, $channelType, $providerOverride)) {
            return null;
        }

        $relatedShootId = $payload['related_shoot_id'] ?? null;

        return is_numeric($relatedShootId) ? (int) $relatedShootId : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function isLinkedInternalContactPayload(array $payload, string $channelType, ?string $providerOverride): bool
    {
        return $channelType === 'EMAIL'
            && $providerOverride === 'INTERNAL'
            && !empty($payload['related_shoot_id']);
    }

    protected function resolveLinkedInternalUnreadRecipients(Message $message): array
    {
        $recipients = User::query()
            ->select(['id', 'role', 'secondary_roles'])
            ->get()
            ->filter(fn (User $user) => $this->userHasAnyNormalizedRole($user, ['admin', 'superadmin', 'editingmanager']))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $salesRepId = $this->resolveAssociatedSalesRepId(
            $message->related_shoot_id ? (int) $message->related_shoot_id : null,
            $message->related_account_id ? (int) $message->related_account_id : null,
        );

        if ($salesRepId !== null) {
            $recipients[] = $salesRepId;
        }

        return array_values(array_unique(array_map('intval', $recipients)));
    }

    protected function isLinkedInternalContactMessage(Message $message): bool
    {
        return $message->provider === 'INTERNAL' && !empty($message->related_shoot_id);
    }

    protected function extractThreadSnippet(Message $message): string
    {
        return Str::limit(trim($message->body_text ?? $message->body_html ?? ''), 200);
    }

    protected function resolvePersistentThreadShootId(MessageThread $thread, Message $message): ?int
    {
        if ($thread->related_shoot_id !== null) {
            return (int) $thread->related_shoot_id;
        }

        if (!$this->isLinkedInternalContactMessage($message)) {
            return null;
        }

        return $message->related_shoot_id ? (int) $message->related_shoot_id : null;
    }

    protected function resolveAssociatedSalesRepId(?int $shootId, ?int $accountId = null): ?int
    {
        $shoot = null;

        if ($shootId !== null) {
            $shoot = Shoot::query()
                ->with('client')
                ->find($shootId);
        }

        if ($shoot?->rep_id) {
            return (int) $shoot->rep_id;
        }

        $client = $shoot?->client;

        if (!$client && $accountId !== null) {
            $candidate = User::query()->find($accountId);
            if ($candidate && $this->normalizedRole($candidate->role) === 'client') {
                $client = $candidate;
            }
        }

        if (!$client instanceof User) {
            return null;
        }

        return $this->resolveClientRepId($client);
    }

    protected function resolveClientRepId(User $client): ?int
    {
        $metadata = is_array($client->metadata) ? $client->metadata : [];
        $repCandidate = $client->created_by_id
            ?? $metadata['accountRepId']
            ?? $metadata['account_rep_id']
            ?? $metadata['repId']
            ?? $metadata['rep_id']
            ?? null;

        return is_numeric($repCandidate) ? (int) $repCandidate : null;
    }

    /**
     * @param  array<int, string>  $roles
     */
    protected function userHasAnyNormalizedRole(User $user, array $roles): bool
    {
        $normalizedRoles = $this->normalizedRolesForUser($user);

        foreach ($roles as $role) {
            if (in_array($this->normalizedRole($role), $normalizedRoles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function normalizedRolesForUser(User $user): array
    {
        $roles = [$user->role];

        if (is_array($user->secondary_roles)) {
            $roles = array_merge($roles, $user->secondary_roles);
        }

        return collect($roles)
            ->filter(fn ($role) => is_string($role) && trim($role) !== '')
            ->map(fn ($role) => $this->normalizedRole($role))
            ->unique()
            ->values()
            ->all();
    }

    protected function normalizedRole(?string $role): string
    {
        return strtolower(str_replace(['-', '_', ' '], '', (string) $role));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveContact(array $payload): Contact
    {
        $contact = Contact::firstOrCreate(
            [
                'email' => $payload['contact_email'] ?? $payload['to'],
                'phone' => $payload['contact_phone'] ?? $payload['to'],
            ],
            [
                'name' => $payload['contact_name'] ?? 'Unknown',
                'type' => $payload['contact_type'] ?? 'other',
                'user_id' => $payload['contact_user_id'] ?? null,
                'account_id' => $payload['contact_account_id'] ?? null,
            ]
        );

        $updates = [];
        if (!empty($payload['contact_name']) && $contact->name !== $payload['contact_name']) {
            $updates['name'] = $payload['contact_name'];
        }
        if (!empty($payload['contact_type']) && $contact->type !== $payload['contact_type']) {
            $updates['type'] = $payload['contact_type'];
        }
        if (!empty($payload['contact_user_id']) && $contact->user_id !== $payload['contact_user_id']) {
            $updates['user_id'] = $payload['contact_user_id'];
        }
        if (!empty($payload['contact_account_id']) && $contact->account_id !== $payload['contact_account_id']) {
            $updates['account_id'] = $payload['contact_account_id'];
        }
        if ($updates) {
            $contact->fill($updates)->save();
        }

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveEmailChannel(array $payload): MessageChannel
    {
        if (!empty($payload['channel_id'])) {
            return MessageChannel::findOrFail($payload['channel_id']);
        }

        $query = MessageChannel::ofType('EMAIL')
            ->orderByDesc('is_default');

        if (!empty($payload['user_id'])) {
            $query->where(function ($sub) use ($payload) {
                $sub->where(function ($inner) use ($payload) {
                    $inner->where('owner_scope', 'USER')->where('owner_id', $payload['user_id']);
                })->orWhere('owner_scope', 'GLOBAL');
            });
        }

        $channel = $query->first();

        if (!$channel) {
            $defaultName = config('mail.from.name', 'Cakemail');
            $defaultEmail = config('mail.from.address', 'noreply@reprophotos.com');

            $channel = MessageChannel::create([
                'type' => 'EMAIL',
                'provider' => 'CAKEMAIL',
                'display_name' => $defaultName,
                'from_email' => $defaultEmail,
                'is_default' => true,
                'owner_scope' => 'GLOBAL',
            ]);
        }

        if (!$channel) {
            throw new RuntimeException('No email channels configured.');
        }

        return $channel;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveSmsNumber(array $payload): SmsNumber
    {
        if (!empty($payload['sms_number_id'])) {
            return SmsNumber::findOrFail($payload['sms_number_id']);
        }

        $number = SmsNumber::where('is_default', true)->first();

        if (!$number) {
            throw new RuntimeException('No SMS numbers configured.');
        }

        return $number;
    }

    /**
     * Check if a recipient phone has opted out (Contact.sms_opt_out or User.sms_opt_out).
     */
    protected function isRecipientOptedOut(string $to): bool
    {
        $to = trim($to);
        if ($to === '') {
            return false;
        }

        $digits = preg_replace('/\D/', '', $to) ?? '';
        $suffix = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

        $contactOptOut = Contact::query()
            ->where(function ($q) use ($to, $suffix) {
                $q->where('phone', $to);
                if ($suffix !== '') {
                    $q->orWhere('phone', 'like', '%' . $suffix);
                }
            })
            ->where('sms_opt_out', true)
            ->exists();

        if ($contactOptOut) {
            return true;
        }

        return User::query()
            ->where(function ($q) use ($to, $suffix) {
                $q->where('phonenumber', $to)->orWhere('phone', $to);
                if ($suffix !== '') {
                    $q->orWhere('phonenumber', 'like', '%' . $suffix)
                        ->orWhere('phone', 'like', '%' . $suffix);
                }
            })
            ->where('sms_opt_out', true)
            ->exists();
    }

    protected function getEmailProvider(MessageChannel $channel): EmailProviderInterface
    {
        return match ($this->emailProviderName($channel)) {
            'LOCAL_SMTP' => $this->localSmtpProvider,
            'RESEND' => app(Providers\ResendWithCakemailFallbackProvider::class),
            'CAKEMAIL' => $this->cakemail(),
            default => $this->logAndReturnCakeMailProvider($channel),
        };
    }

    public function emailProviderName(MessageChannel $channel): string
    {
        $provider = strtoupper((string) $channel->provider);
        if ($provider === 'CAKEMAIL' && strtoupper((string) config('messaging.email_primary')) === 'RESEND') {
            return 'RESEND';
        }

        return $provider;
    }

    protected function logAndReturnCakeMailProvider(MessageChannel $channel): EmailProviderInterface
    {
        Log::warning('Unknown email provider requested; defaulting to CakeMail.', [
            'channel_id' => $channel->id,
            'provider' => $channel->provider,
        ]);

        return $this->cakemail();
    }

    /**
     * Get the Cakemail provider instance for direct access
     */
    public function getCakemailProvider(): Providers\CakemailProvider
    {
        return $this->cakemail();
    }

    public function dispatchScheduledMessage(Message $message): Message
    {
        $sent = Cache::lock('scheduled-message:'.$message->getKey(), 300)->get(function () use ($message): Message {
            $message->refresh();
            if ($message->status !== 'SCHEDULED'
                || ($message->scheduled_at?->isFuture()
                    && ! app(ClientNotificationDeliveryWindow::class)->canReleaseQuietHoursDeferral($message))) {
                return $message;
            }
            $channel = strtoupper((string) $message->channel);
            $provider = strtoupper((string) $message->provider);

            if ($channel === 'SMS') {
                return $this->dispatchStoredSmsMessage($message);
            }
            if ($channel === 'EMAIL' && $provider === 'INTERNAL') {
                return $this->dispatchStoredInternalEmailMessage($message);
            }
            if ($channel === 'EMAIL') {
                return $this->dispatchStoredEmailMessage($message);
            }

            return $message;
        });

        return $sent instanceof Message ? $sent : $message->refresh();
    }

    public function dispatchStoredEmailMessage(Message $message): Message
    {
        // Recipients may have been locked since a manual message was scheduled or deferred.
        if ($message->channel === 'EMAIL' && $message->send_source === 'MANUAL') {
            if (count($message->cc_addresses_json ?? []) + count($message->bcc_addresses_json ?? []) > self::MAX_MANUAL_COPIES) {
                $message->update(['status' => 'CANCELLED', 'error_message' => 'Too many copied email recipients.']);

                return $message->refresh();
            }
            try {
                PhotographerEmailGuard::check($message->to_address, $message->cc_addresses_json ?? [], $message->bcc_addresses_json ?? []);
            } catch (ValidationException $exception) {
                $message->forceFill(['status' => 'CANCELLED', 'error_message' => $exception->getMessage()])->save();

                return $message->refresh();
            }
        }

        if (app(ShootPaymentReminderEligibility::class)->storedReminderIsStale($message)) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Payment reminder is no longer current.'])->save();

            return $message->refresh();
        }
        $this->releaseLegacyImportMuteForOutboundPayload([
            'related_invoice_id' => $message->related_invoice_id,
            'related_shoot_id' => $message->related_shoot_id,
        ]);
        if ($message->related_invoice_id && Invoice::find($message->related_invoice_id)?->suppressesExternalNotifications()) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Invoice notification policy: external message suppressed'])->save();
            return $message->refresh();
        }
        if ($message->related_shoot_id && Shoot::withoutGlobalScope('private_import_drafts')->find($message->related_shoot_id)?->suppressesExternalNotifications()) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Shoot notification policy: external message suppressed'])->save();
            return $message->refresh();
        }

        if ($message->channel !== 'EMAIL') {
            return $message;
        }
        if (! $this->deliveryGuard->allows('EMAIL', (string) $message->to_address)) {
            return $this->markMessageBlocked($message, 'EMAIL');
        }

        if (! $this->applyEmailNotificationPermissions($message)) {
            return $message->refresh();
        }

        if ($this->deferClientNotification($message)) {
            return $message->refresh();
        }

        if ($message->send_source === VideoInterestOffer::SOURCE
            && ! app(VideoInterestOffer::class)->mayDispatchStored($message)) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Studio offer delivery is no longer authorized.'])->save();

            return $message->refresh();
        }

        $channel = $message->channelConfig ?? $this->resolveEmailChannel([
            'channel_id' => $message->message_channel_id,
            'user_id' => $message->created_by,
        ]);

        if ($message->send_source === StaffEmailGroups::SOURCE) {
            if (! app(StaffEmailGroups::class)->mayDispatch($message)) {
                $message->update(['status' => 'CANCELLED', 'error_message' => 'Staff announcement eligibility changed.']);

                return $message->refresh();
            }
            // If the worker disappears during handoff, never blindly retry a potentially accepted copy.
            if (! Message::query()->whereKey($message->id)->where('status', 'SCHEDULED')->update(['status' => 'SENDING'])) {
                return $message->refresh();
            }
        }

        try {
            $provider = $this->getEmailProvider($channel);
            $providerName = $this->emailProviderName($channel);

            $providerMessageId = $provider->send($channel, [
                'from' => $message->from_address,
                'idempotency_key' => 'repro-message-'.$message->id,
                'to' => $message->to_address,
                'cc' => $this->normalizeEmailAddresses($message->cc_addresses_json ?? []),
                'bcc' => $this->normalizeEmailAddresses($message->bcc_addresses_json ?? []),
                'subject' => $message->subject ?? '',
                'html' => $message->body_html ?? '',
                'text' => $message->body_text ?? '',
                'reply_to' => $message->reply_to_email,
                'attachments' => $this->resolveScheduledAttachments($message),
                'send_source' => $message->send_source,
            ]);

            $providerName = $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->lastProvider : $providerName;

            $message->update([
                'status' => 'SENT',
                'provider' => $providerName,
                'sent_at' => now(),
                'provider_message_id' => $providerMessageId,
                'message_channel_id' => $channel->id,
                'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                    'provider' => $providerName,
                    'fallback_reason' => $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->fallbackReason : null,
                    'provider_message_id' => $providerMessageId,
                    'status' => 'SENT',
                    'sent_at' => now()->toIso8601String(),
                ]),
            ]);
        } catch (\Throwable $exception) {
            $this->markMessageFailed(
                $message,
                $exception,
                'Scheduled email dispatch failed',
                isset($provider) && $provider instanceof Providers\ResendWithCakemailFallbackProvider ? $provider->lastProvider : $this->emailProviderName($channel)
            );

            throw $exception;
        }

        if ($message->send_source === StaffEmailGroups::SOURCE) {
            EmailMessageSent::dispatch($message->refresh());
        }
        $this->completeDeferredClientNotification($message->refresh());

        return $message->refresh();
    }

    public function dispatchStoredSmsMessage(Message $message): Message
    {
        if ($message->send_source === 'CRM' && ! app(\App\Services\Crm\CrmSmsSender::class)->mayDispatchStored($message)) {
            $message->update(['status' => 'CANCELLED', 'error_message' => 'CRM texting access or recipient consent changed.']);

            return $message->refresh();
        }
        if (data_get($message->metadata, 'groundwire_request_id')) {
            // A stalled native send may already have reached the carrier. Only an
            // operator can reconcile it; generic queue recovery must never resend.
            return $message;
        }
        if (app(ShootPaymentReminderEligibility::class)->storedReminderIsStale($message)) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Payment reminder is no longer current.'])->save();

            return $message->refresh();
        }
        $this->releaseLegacyImportMuteForOutboundPayload([
            'related_invoice_id' => $message->related_invoice_id,
            'related_shoot_id' => $message->related_shoot_id,
        ]);
        if ($message->related_invoice_id && Invoice::find($message->related_invoice_id)?->suppressesExternalNotifications()) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Invoice notification policy: external message suppressed'])->save();
            return $message->refresh();
        }
        if ($message->related_shoot_id && Shoot::withoutGlobalScope('private_import_drafts')->find($message->related_shoot_id)?->suppressesExternalNotifications()) {
            $message->forceFill(['status' => 'CANCELLED', 'error_message' => 'Shoot notification policy: external message suppressed'])->save();
            return $message->refresh();
        }

        if ($message->channel !== 'SMS') {
            return $message;
        }

        $preferences = app(SmsNotificationPreferences::class);
        $payload = [
            'to' => $message->to_address,
            'contact_user_id' => $message->thread?->contact?->user_id,
            'template_id' => $message->template_id,
            'send_source' => $message->send_source,
            'metadata' => $message->metadata,
        ];
        $category = $preferences->category($payload);
        if ($reason = $preferences->blockedReason($payload, $category)) {
            $message->metadata = array_replace_recursive((array) $message->metadata, [
                'sms_notification' => ['category' => $category],
            ]);

            return $this->markSmsPreferenceBlocked($message, $reason);
        }
        if (! $this->deliveryGuard->allows('SMS', (string) $message->to_address)) {
            return $this->markMessageBlocked($message, 'SMS');
        }

        if ($this->deferClientNotification($message)) {
            return $message->refresh();
        }

        try {
            if ($this->isRecipientOptedOut((string) $message->to_address)) {
                throw new RuntimeException('Recipient is opted out of SMS.');
            }

            $number = $this->resolveSmsNumberForMessage($message);
            if ($message->send_source === 'CRM') {
                // Keep an interrupted carrier attempt out of the scheduled retry queue.
                $claimed = Message::query()->whereKey($message->id)->where('status', 'SCHEDULED')->update(['status' => 'SENDING']);
                if (! $claimed) {
                    return $message->refresh();
                }
            }
            $providerMessageId = $this->telnyxProvider->send($number, [
                'to' => $message->to_address,
                'text' => $message->body_text ?? '',
                'single_attempt' => $message->send_source === 'CRM',
            ]);

            $message->update([
                'status' => 'SENT',
                'sent_at' => now(),
                'provider' => 'TELNYX',
                'from_address' => $number->phone_number,
                'provider_message_id' => $providerMessageId,
                'error_message' => null,
                'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                    'provider' => 'TELNYX',
                    'provider_message_id' => $providerMessageId,
                    'status' => 'SENT',
                    'sent_at' => now()->toIso8601String(),
                    'blocked_reason' => null,
                    'blocked_at' => null,
                ]),
            ]);

            $message->refresh()->loadMissing('thread.contact');
            SmsMessageSent::dispatch($message);
            if ($message->thread) {
                SmsThreadUpdated::dispatch($message->thread);
            }
        } catch (\Throwable $exception) {
            $this->markMessageFailed(
                $message,
                $exception,
                'Scheduled SMS dispatch failed',
                'TELNYX'
            );
            if ($message->send_source === 'CRM' && app(\App\Services\Crm\CrmSmsSender::class)->uncertain($exception)) {
                $message->update(['status' => 'UNCERTAIN', 'error_message' => 'Carrier acceptance is unknown. Review before resending.']);
            }

            throw $exception;
        }

        $this->completeDeferredClientNotification($message->refresh());

        return $message->refresh();
    }

    public function dispatchStoredInternalEmailMessage(Message $message): Message
    {
        if ($message->channel !== 'EMAIL') {
            return $message;
        }

        $message->update([
            'status' => 'SENT',
            'sent_at' => now(),
            'provider' => 'INTERNAL',
            'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                'provider' => 'INTERNAL',
                'status' => 'SENT',
                'sent_at' => now()->toIso8601String(),
            ]),
        ]);

        return $message->refresh();
    }

    protected function resolveSmsNumberForMessage(Message $message): SmsNumber
    {
        $from = trim((string) $message->from_address);
        if ($from !== '') {
            $number = SmsNumber::query()
                ->where('phone_number', $from)
                ->first();

            if ($number) {
                return $number;
            }
        }

        return $this->resolveSmsNumber([]);
    }

    protected function markMessageFailed(
        Message $message,
        \Throwable $exception,
        string $operation,
        ?string $provider = null
    ): void
    {
        $message->update([
            'provider' => $provider ?? $message->provider,
            'status' => 'FAILED',
            'failed_at' => now(),
            'error_message' => $exception->getMessage(),
            'metadata' => $this->mergeDeliveryMetadata($message->metadata, [
                'provider' => $provider ?? $message->provider,
                'status' => 'FAILED',
                'failed_at' => now()->toIso8601String(),
                'error' => $exception->getMessage(),
                'error_class' => get_class($exception),
                'provider_rejected' => $exception instanceof \App\Exceptions\Messaging\EmailProviderRejectedException,
            ]),
        ]);

        Log::error($operation, [
            'message_id' => $message->id,
            'to_address' => $message->to_address,
            'message_channel_id' => $message->message_channel_id,
            'send_source' => $message->send_source,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, mixed>  $delivery
     * @return array<string, mixed>
     */
    protected function mergeDeliveryMetadata(?array $metadata, array $delivery): array
    {
        $base = is_array($metadata) ? $metadata : [];
        $existingDelivery = is_array($base['delivery'] ?? null) ? $base['delivery'] : [];
        $base['delivery'] = array_merge($existingDelivery, $delivery);

        return $base;
    }

    /**
     * @param  mixed  $emails
     * @return array<int, string>
     */
    protected function normalizeEmailAddresses(mixed $emails): array
    {
        return collect(is_array($emails) ? $emails : [])
            ->filter(fn ($email) => is_string($email) && trim($email) !== '')
            ->map(fn ($email) => strtolower(trim($email)))
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{filename: string, content: string, content_type: string}>
     */
    protected function resolveScheduledAttachments(Message $message): array
    {
        return collect($message->attachments_json ?? [])
            ->map(function ($attachment) {
                if (!is_array($attachment)) {
                    return null;
                }

                $disk = $attachment['disk'] ?? config('filesystems.default', 'local');
                $storagePath = $attachment['storage_path'] ?? null;
                if (!is_string($storagePath) || $storagePath === '' || !Storage::disk($disk)->exists($storagePath)) {
                    return null;
                }

                return [
                    'filename' => (string) ($attachment['name'] ?? 'attachment'),
                    'content' => Storage::disk($disk)->get($storagePath),
                    'content_type' => (string) ($attachment['type'] ?? 'application/octet-stream'),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
