<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Sealcomms\Config\TransportState;
use Sealcomms\Incident\IncidentEvent;
use Sealcomms\Incident\IncidentState;
use Sealcomms\Incident\IncidentType;
use Sealcomms\Server\SealcommsServer;
use Sealcomms\Store\NonceStoreException;

/**
 * Optional nonce-store watchdog (SPEC 12.3): pings the store and raises the
 * replay_store_unavailable state incident after consecutive failures, clearing it on recovery.
 * While encryption is disabled or misconfigured it idles instead of exiting, so a process
 * supervisor does not restart it in a loop.
 */
final class WatchCommand extends Command
{
    protected $signature = 'sealcomms:watch
        {--interval= : Seconds between pings (default config sealcomms.watch.interval)}
        {--failures= : Consecutive failures before raising (default config sealcomms.watch.failures)}
        {--iterations=0 : Stop after this many iterations (0 = run until stopped)}';

    protected $description = 'Watch the Sealcomms nonce store and raise incidents when it is unreachable';

    private bool $stop = false;

    public function handle(SealcommsServer $server): int
    {
        $interval = max(1, (int) ($this->option('interval') ?? config('sealcomms.watch.interval', 30)));
        $threshold = max(1, (int) ($this->option('failures') ?? config('sealcomms.watch.failures', 2)));
        $iterations = max(0, (int) $this->option('iterations'));
        if (extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT], function (): void {
                $this->stop = true;
            });
        }

        $failures = 0;
        $raised = false;
        $idleReported = null;
        for ($i = 1; !$this->stop; $i++) {
            $state = $server->state();
            if ($state !== TransportState::Secure || $server->store === null) {
                if ($idleReported !== $state) {
                    $this->line($state === TransportState::Plain
                        ? 'sealcomms is disabled (plain state): idling.'
                        : 'sealcomms is misconfigured: idling (run sealcomms:check).');
                    $idleReported = $state;
                }
            } else {
                $idleReported = null;
                try {
                    $server->store->add('sealcomms:watch:' . bin2hex(random_bytes(8)), 5);
                    if ($failures > 0 || $raised) {
                        $this->info('nonce store reachable again.');
                    }
                    $failures = 0;
                    if ($raised) {
                        $server->incidents->clear(IncidentType::ReplayStoreUnavailable, ['reason' => 'watchdog: nonce store reachable']);
                        $raised = false;
                    }
                } catch (NonceStoreException) {
                    $failures++;
                    $this->warn('nonce store unreachable (' . $failures . '/' . $threshold . ').');
                    if ($failures >= $threshold && !$raised) {
                        $server->incidents->emit(new IncidentEvent(
                            IncidentType::ReplayStoreUnavailable,
                            IncidentState::Raise,
                            true,
                            'replay_store_unavailable',
                            503,
                            ['reason' => 'watchdog: nonce store unreachable'],
                        ));
                        $raised = true;
                    }
                }
            }
            if ($iterations > 0 && $i >= $iterations) {
                break;
            }
            Sleep::sleep($interval);
        }

        return self::SUCCESS;
    }
}
