<?php

namespace App\Console\Commands;

use App\Support\UpstreamOutage;
use Illuminate\Console\Command;

/** Tell the owners of every bot whose parent shop is down why their bot went quiet — once a week while it lasts. */
class UpstreamOutageCommand extends Command
{
    protected $signature = 'bot:upstream-outage';

    protected $description = 'Notify owners of bots that are down because their parent shop is suspended';

    public function handle(): int
    {
        $this->info('Owners told: '.UpstreamOutage::notifyOwners());

        return self::SUCCESS;
    }
}
