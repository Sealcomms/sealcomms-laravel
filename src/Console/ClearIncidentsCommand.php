<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Console;

use Illuminate\Console\Command;

/**
 * Clears the open state of state incidents kept on this host (incidents.state_path), e.g. between
 * test runs or after a manual recovery. The next occurrence raises again.
 */
final class ClearIncidentsCommand extends Command
{
    protected $signature = 'sealcomms:incidents:clear';

    protected $description = 'Clear the Sealcomms incident state kept on this host';

    public function handle(): int
    {
        $path = (string) (config('sealcomms.incidents.state_path') ?: $this->laravel->storagePath('framework/sealcomms/incidents'));
        $deleted = 0;
        if (is_dir($path)) {
            foreach (new \DirectoryIterator($path) as $entry) {
                if ($entry->isFile() && @unlink($entry->getPathname())) {
                    $deleted++;
                }
            }
        }
        $this->info(sprintf('%d incident state file(s) cleared in %s.', $deleted, $path));

        return self::SUCCESS;
    }
}
