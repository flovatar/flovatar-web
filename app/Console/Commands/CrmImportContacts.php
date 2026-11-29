<?php

namespace App\Console\Commands;

use App\Services\Crm\ContactImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Import contacts from a CSV (Sender.net export format) into the CRM. Reads STDIN when no path (or "-") is given, so a
 * private file can be streamed over ssh without ever being stored on the server:
 *
 *   ssh host 'cd site && php artisan crm:import-contacts --dry-run' < export.csv
 *
 * Prints counts only (never an address). See ContactImporter for the status mapping.
 */
class CrmImportContacts extends Command
{
    protected $signature = 'crm:import-contacts {path? : CSV file, or - / nothing for STDIN}
        {--source=sender-2021 : source label stored on NEW contacts}
        {--dry-run : parse and compare with the database, write nothing}';

    protected $description = 'Import contacts from a Sender.net CSV export (only "active" becomes subscribed); counts only';

    public function handle(): int
    {
        $path = (string) ($this->argument('path') ?? '-');
        $stream = $path === '-' ? fopen('php://stdin', 'r') : @fopen($path, 'r');
        if (! $stream) {
            $this->error('cannot open input');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        try {
            $stats = (new ContactImporter((string) $this->option('source'), $dry))->import($stream);
        } catch (InvalidArgumentException $e) {
            $this->error('invalid CSV: '.$e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            // never echo the exception message: SQL errors would contain addresses from the file
            $this->error('import failed: '.$e::class.' (details suppressed: they may contain addresses)');

            return self::FAILURE;
        } finally {
            if ($path !== '-') {
                fclose($stream);
            }
        }

        $this->line(($dry ? 'DRY RUN (nothing written)' : 'IMPORTED').' source='.$this->option('source'));
        $this->line(sprintf('rows: %d  invalid: %d  duplicates: %d', $stats['rows'], $stats['invalid'], $stats['duplicates']));
        $this->line(sprintf('created: %d  updated: %d  unchanged: %d', $stats['created'], $stats['updated'], $stats['unchanged']));
        foreach ($stats['status'] as $status => $n) {
            $this->line(sprintf('  %s: %d', $status, $n));
        }
        foreach ($stats['tags'] as $tag => $n) {
            $this->line(sprintf('  tag "%s": %d', $tag, $n));
        }

        return self::SUCCESS;
    }
}
