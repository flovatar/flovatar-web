<?php

namespace App\Console\Commands;

use App\Chain\Solana\Indexer;
use App\Chain\Solana\SolanaRpc;
use Illuminate\Console\Command;

/**
 * Indexer v1 backfill (docs/SOLANA-SITE.md §F2): every asset of the configured Solana collections → sol_assets /
 * sol_equips (DAS listing confirmed by raw account reads; burned tombstones flagged). Idempotent: run it after a deploy,
 * after a gap in webhook deliveries, or on a schedule. --listings also refreshes sol_listings from the market reader.
 */
class SolBackfill extends Command
{
    protected $signature = 'sol:backfill {--kind= : flovatar|flobit|flobot|collectible|pack} {--listings : also refresh TCMP listings (SOLANA_MARKET)}
        {--events : instead of the assets, walk past transactions into sol_events (resumable; run the plain backfill first)}
        {--max-pages=20 : --events: signature pages read in this run} {--page=1000 : --events: signatures per page}
        {--rate=8 : --events: RPC calls per second}
        {--prune : first drop the read-model rows of collections no longer configured (an instance removed from SOLANA_CHAIN_EXTRA_PROGRAMS)}';

    protected $description = 'Backfill the Solana read model (sol_assets, sol_equips[, sol_listings]) from chain';

    public function handle(): int
    {
        $rpc = SolanaRpc::make();
        $this->info('cluster '.config('solana_chain.cluster').', programs '.implode(' + ', \App\Chain\Solana\Addresses::programs()).', DAS '.($rpc->hasDas() ? 'yes' : 'no (gPA)'));
        if ($this->option('events')) {
            // W1: past history (App\Chain\Solana\EventBackfill, docs/SOLANA-SITE.md §Past history)
            $ev = \App\Chain\Solana\EventBackfill::make((float) $this->option('rate'), max(1, min(1000, (int) $this->option('page'))));
            $this->info(json_encode($ev->run(max(1, (int) $this->option('max-pages')), null, fn ($line) => $this->line('  '.$line))));

            return self::SUCCESS;
        }
        if ($this->option('prune')) {
            $this->info('pruned '.json_encode(Indexer::prune()));
        }
        $kind = $this->option('kind') ?: null;
        $stats = Indexer::make()->backfill($kind, fn ($line) => $this->line('  '.$line));
        if ($this->option('listings')) {
            if (class_exists(\App\Chain\Solana\Listings::class)) {
                $stats['listings'] = \App\Chain\Solana\Listings::make()->sync();
            } else {
                $this->warn('  listings: market reader not available');
            }
        }
        $this->info(json_encode($stats));

        return self::SUCCESS;
    }
}
