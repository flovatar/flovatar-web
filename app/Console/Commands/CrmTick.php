<?php

namespace App\Console\Commands;

use App\Services\Crm\CampaignRunner;
use Illuminate\Console\Command;

/** Email CRM scheduler tick (every minute): start scheduled campaigns, breaker checks, paced batch dispatch. */
class CrmTick extends Command
{
    protected $signature = 'crm:tick';

    protected $description = 'Email CRM: start due campaigns and dispatch the next paced batch of each sending campaign';

    public function handle(CampaignRunner $runner): int
    {
        foreach ($runner->tick() as $id => $what) {
            $this->line("campaign {$id}: {$what}");
        }

        return self::SUCCESS;
    }
}
