<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StudioVideoInterest extends Model
{
    public const CAMPAIGN = 'video-launch-2027-01';

    public const SOURCES = ['reels', 'video_editor', 'studio', 'holiday'];

    public const STATUSES = ['pending', 'queued', 'sent', 'failed', 'skipped'];

    protected $fillable = ['user_id', 'campaign', 'source', 'email_fingerprint', 'consented_at'];

    protected $hidden = ['email_fingerprint'];

    public static function fingerprint(User $user): string
    {
        // Bind this one-time consent to the account address without storing a second mailing list.
        return hash_hmac('sha256', strtolower(trim((string) $user->email)), config('app.key'));
    }

    public static function status(string $status, ?string $messageStatus): string
    {
        // Messaging can defer delivery until the recipient's local notification window.
        return match ($messageStatus) {
            'SENT', 'DELIVERED' => 'sent',
            'BLOCKED', 'CANCELLED' => 'skipped',
            'FAILED', 'BOUNCED' => 'failed',
            default => $status,
        };
    }
}
