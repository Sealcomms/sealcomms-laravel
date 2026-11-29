<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Console;

use Illuminate\Console\Command;
use Sealcomms\Laravel\Support\TempDirectory;

/**
 * Deletes decrypted uploads left behind by crashed workers. Scheduled hourly by default.
 */
final class PruneTempCommand extends Command
{
    protected $signature = 'sealcomms:prune-temp {--minutes= : Delete files older than this (default config sealcomms.temp_prune_minutes)}';

    protected $description = 'Delete stale decrypted Sealcomms uploads from the temporary directory';

    public function handle(TempDirectory $temp): int
    {
        $minutes = (int) ($this->option('minutes') ?? config('sealcomms.temp_prune_minutes', 60));
        $deleted = $temp->prune($minutes);
        $this->info(sprintf('%d stale file(s) deleted from %s.', $deleted, $temp->path));

        return self::SUCCESS;
    }
}
