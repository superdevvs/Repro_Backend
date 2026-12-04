<?php

namespace App\Services\ListingStudio;

use App\Contracts\ListingStudio\ListingStudioFulfillmentDispatcher;
use App\Jobs\FinalizeListingStudioRevision;
use App\Models\ListingStudioOutbox;

class ListingStudioPaidFulfillment implements ListingStudioFulfillmentDispatcher
{
    public function dispatch(ListingStudioOutbox $event): void
    {
        $payload = $event->payload;
        match ($event->type) {
            'process_item' => \App\Models\ListingStudioOrderItem::whereKey($payload['itemId'])->value('kind') === 'video'
                ? app(\App\Services\StudioVideo\VideoBilling::class)->startFunded($payload['itemId'])
                : app(ListingStudioPaidPipeline::class)->start($payload['itemId'], $payload['attemptId']),
            'process_ai_revision' => app(ListingStudioAiRevisionService::class)->start($payload['revisionId']),
            'create_revision_task' => app(ListingStudioRevisionService::class)->create($payload['itemId']),
            'finalize_revision_delivery' => FinalizeListingStudioRevision::dispatch($payload['deliveryId']),
            default => throw new \RuntimeException('Unsupported Listing Studio fulfillment event.'),
        };
    }
}
