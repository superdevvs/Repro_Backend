<?php

namespace App\Console\Commands;

use App\Jobs\ExpireStudioEarlyCheckout;
use App\Services\ListingStudio\StudioEarlyAccess;
use Illuminate\Console\Command;

final class ExpireStudioEarlyAccess extends Command
{
    protected $signature = 'listing-studio:expire-early-access';

    protected $description = 'Close unpaid early-access Starter checkouts during the Jan 1 cutoff window';

    public function handle(): int
    {
        if (! StudioEarlyAccess::expiryWindow()) {
            return self::SUCCESS;
        }

        foreach (ExpireStudioEarlyCheckout::candidates()->select('id')->lazyById(100) as $attempt) {
            // Per-attempt isolation keeps a slow or unavailable session from stopping the sweep.
            ExpireStudioEarlyCheckout::dispatch($attempt->id)->onConnection('database');
        }

        return self::SUCCESS;
    }
}
