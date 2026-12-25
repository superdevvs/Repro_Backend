<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\MessageChannel;

class Message extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::created(fn (Message $message) => app(\App\Services\Messaging\SmsInboxPolicy::class)->record($message));
        static::updated(function (Message $message): void {
            if ($message->channel === 'SMS' && $message->direction === 'OUTBOUND' && $message->wasChanged('status')) {
                app(\App\Services\Messaging\SmsInboxPolicy::class)->deliveryChanged($message);
            }
        });
    }

    protected $fillable = [
        'channel',
        'direction',
        'provider',
        'provider_message_id',
        'message_channel_id',
        'from_address',
        'to_address',
        'cc_addresses_json',
        'bcc_addresses_json',
        'reply_to_email',
        'subject',
        'body_text',
        'body_html',
        'attachments_json',
        'status',
        'send_source',
        'tags_json',
        'metadata',
        'error_message',
        'scheduled_at',
        'sent_at',
        'delivered_at',
        'failed_at',
        'created_by',
        'sender_user_id',
        'sender_account_id',
        'sender_role',
        'sender_display_name',
        'template_id',
        'related_shoot_id',
        'related_shoot_context_type',
        'related_account_id',
        'related_invoice_id',
        'thread_id',
        'hidden_from_inbox',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'failed_at' => 'datetime',
        'attachments_json' => 'array',
        'tags_json' => 'array',
        'cc_addresses_json' => 'array',
        'bcc_addresses_json' => 'array',
        'metadata' => 'array',
        'hidden_from_inbox' => 'boolean',
    ];

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        if (array_key_exists('error_message', $attributes)) {
            $attributes['error_message'] = $this->publicDeliveryFailure($attributes['error_message']);
        }
        if (is_array($attributes['metadata']['delivery'] ?? null)
            && array_key_exists('error', $attributes['metadata']['delivery'])) {
            $attributes['metadata']['delivery']['error'] = $this->publicDeliveryFailure($attributes['metadata']['delivery']['error']);
        }

        return $attributes;
    }

    private function publicDeliveryFailure(mixed $value): ?string
    {
        if (\App\Services\Messaging\SmsDeliveryFailure::isReviewed($value)) {
            return $value;
        }
        // Keep reviewed recipient guidance; old provider text stays private.
        if (in_array($value, [
            'Recipient email notification permission is disabled.',
            'SMS could not be sent: the Telnyx sending number is not verified.',
            'SMS could not be sent due to a provider error.',
            'Recipient has disabled all text messages in notification settings.',
            'Recipient has disabled this type of text message in notification settings.',
        ], true)) {
            return $value;
        }

        return \App\Services\ApiErrorResponder::storedFailure(
            $value, 'The message could not be delivered. Please retry or contact support.',
        );
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(MessageThread::class, 'thread_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function channelConfig(): BelongsTo
    {
        return $this->belongsTo(MessageChannel::class, 'message_channel_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'template_id');
    }

    public function shoot(): BelongsTo
    {
        return $this->belongsTo(Shoot::class, 'related_shoot_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'related_invoice_id');
    }
}
