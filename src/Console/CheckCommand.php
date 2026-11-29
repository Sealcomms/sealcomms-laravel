<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Sealcomms\Health\HealthCheck;
use Sealcomms\Health\HealthItem;
use Sealcomms\Laravel\Contracts\SessionBinding;
use Sealcomms\Laravel\Session\SanctumSessionBinding;
use Sealcomms\Server\SealcommsServer;
use Throwable;

/**
 * Configured check of SPEC 4.5; exits non-zero on failure. Never prints secrets.
 */
final class CheckCommand extends Command
{
    protected $signature = 'sealcomms:check {--no-probe : Do not write a probe key to the nonce store}';

    protected $description = 'Check the Sealcomms configuration, keys and nonce store';

    public function handle(SealcommsServer $server, SessionBinding $sessions): int
    {
        $report = (new HealthCheck($server->config, $server->store, !$this->option('no-probe')))->run();
        $items = $report->items;
        foreach ($this->storeItems($server) as $item) {
            $items[] = $item;
        }
        $items[] = $this->bindingItem($sessions);

        $this->line('sealcomms state: ' . $report->state->value);
        $failed = false;
        foreach ($items as $item) {
            $line = sprintf('[%s] %s: %s', strtoupper($item->status), $item->name, $item->message);
            match ($item->status) {
                HealthItem::FAIL => $this->error($line),
                HealthItem::WARN => $this->warn($line),
                HealthItem::OK => $this->info($line),
                default => $this->line($line),
            };
            $failed = $failed || $item->status === HealthItem::FAIL;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Dedication and eviction policy of the nonce store, shown in every environment
     * (they are configuration problems in production).
     *
     * @return list<HealthItem>
     */
    private function storeItems(SealcommsServer $server): array
    {
        $store = $server->store;
        if ($store === null) {
            return [];
        }
        $production = $server->config->production;
        $items = [];
        $shared = in_array($store->identity(), $server->config->hostStoreIdentities, true);
        $items[] = new HealthItem(
            'nonce_store_dedicated',
            $shared ? ($production ? HealthItem::FAIL : HealthItem::WARN) : HealthItem::OK,
            $shared ? 'shares its connection with the cache, session or queue store (' . $store->identity() . ')' : 'dedicated (' . $store->identity() . ')',
        );
        try {
            $policy = $store->evictionPolicy();
            $items[] = match (true) {
                $policy === 'noeviction' => new HealthItem('nonce_store_eviction', HealthItem::OK, 'noeviction'),
                $policy === null => new HealthItem('nonce_store_eviction', HealthItem::WARN, 'maxmemory-policy could not be read (CONFIG GET refused); make sure it is noeviction'),
                default => new HealthItem('nonce_store_eviction', $production ? HealthItem::FAIL : HealthItem::WARN, 'maxmemory-policy is ' . $policy . '; it must be noeviction'),
            };
        } catch (Throwable) {
            $items[] = new HealthItem('nonce_store_eviction', HealthItem::FAIL, 'nonce store unreachable');
        }

        return $items;
    }

    private function bindingItem(SessionBinding $sessions): HealthItem
    {
        if (!$sessions instanceof SanctumSessionBinding || !class_exists(Sanctum::class)) {
            return new HealthItem('session_binding', HealthItem::INFO, $sessions::class);
        }
        $columns = [(string) config('sealcomms.sanctum.column', 'sealcomms_binding'), (string) config('sealcomms.sanctum.bff_client_column', 'sealcomms_bff_client')];
        try {
            $model = Sanctum::$personalAccessTokenModel;
            $table = (new $model())->getTable();
            if (!Schema::hasTable($table)) {
                return new HealthItem('session_binding', HealthItem::FAIL, 'table ' . $table . ' not found (install Sanctum and run its migration)');
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    return new HealthItem('session_binding', HealthItem::FAIL, $table . '.' . $column . ' missing: php artisan vendor:publish --tag=sealcomms-migrations && php artisan migrate');
                }
            }

            return new HealthItem('session_binding', HealthItem::OK, 'sanctum (' . $table . '.' . implode(', ', $columns) . ')');
        } catch (Throwable) {
            return new HealthItem('session_binding', HealthItem::WARN, 'sanctum: database not reachable, column not checked');
        }
    }
}
