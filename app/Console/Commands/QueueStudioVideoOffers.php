<?php

namespace App\Console\Commands;

use App\Models\StudioVideoInterest as Interest;
use App\Services\MarketingStudio\VideoInterestOffer;
use Illuminate\Console\Command;

final class QueueStudioVideoOffers extends Command
{
    protected $signature = 'studio:queue-video-offers {--limit=100}';

    protected $description = 'Queue requested Studio video offer emails that were held before activation';

    public function handle(VideoInterestOffer $offer): int
    {
        if (! $offer->enabled()) {
            $this->warn('Studio video offer delivery is disabled.');

            return self::FAILURE;
        }
        $ids = Interest::where('campaign', Interest::CAMPAIGN)->where('email_status', 'pending')
            ->whereNull('submitted_at')->orderBy('id')->limit(max(1, min(100, (int) $this->option('limit'))))->pluck('id');
        $count = $ids->filter(fn ($id) => $offer->queue($id))->count();
        $this->info("Queued {$count} requested emails.");

        return self::SUCCESS;
    }
}
