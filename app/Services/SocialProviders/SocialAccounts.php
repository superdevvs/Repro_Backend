<?php

namespace App\Services\SocialProviders;

interface SocialAccounts
{
    /** Channel codes for which OAuth account linking is configured. */
    public function channels(): array;

    /** Channel codes with both account linking and media delivery configured. */
    public function publishingChannels(): array;

    public function link(int $userId, string $channel): string;

    /** Only local connection IDs, display names and supported formats may leave the provider. */
    public function accounts(int $userId): array;

    public function sync(int $userId): array;

    public function disconnect(int $userId, string $id): array;
}
