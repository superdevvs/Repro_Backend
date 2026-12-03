<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** Viewers refetch their own authorized media list on the private shoot channel. */
final class ShootGalleryChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(public readonly int $shootId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('shoot.'.$this->shootId);
    }

    public function broadcastAs(): string
    {
        return 'ShootGalleryChanged';
    }

    public function broadcastWith(): array
    {
        return ['shootId' => $this->shootId];
    }
}
