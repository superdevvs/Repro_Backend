<?php

namespace App\Services\SocialProviders;

interface Publisher
{
    public function canPublish(int $userId, string $connectionId, string $channel, string $format, array $options = []): bool;

    public function validMedia(string $channel, string $format, string $caption, array $files): bool;

    /** Recheck approval before each upload and immediately before submission. Never retry a submission. */
    public function publish(
        int $userId,
        string $connectionId,
        string $channel,
        string $format,
        string $caption,
        string $altText,
        array $files,
        array $options = [],
        ?callable $beforeSubmit = null,
        ?string $postId = null,
    ): array;

    /** Read the existing request only, including while new submissions are paused. */
    public function poll(int $clientId, array $post): array;
}
