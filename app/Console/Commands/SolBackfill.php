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
    protected $signature = 'sol:backfill {--kind= : flovatar|flobit|flobot|collectible|pack} {--listings : also refresh TCMP listings (SOLANA_MARKET)}';

    protected $description = 'Backfill the Solana read model (sol_assets, sol_equips[, sol_listings]) from chain';

    public function handle(): int
    {
        $rpc = SolanaRpc::make();
        $this->info('cluster '.config('solana_chain.cluster').', program '.config('solana_chain.flovatar_program').', DAS '.($rpc->hasDas() ? 'yes' : 'no (gPA)'));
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
