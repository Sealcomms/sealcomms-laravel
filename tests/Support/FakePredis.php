<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use Predis\Client;
use Predis\Command\CommandInterface;
use RuntimeException;

/**
 * In-memory Predis client for the commands RedisNonceStore uses (SET NX EX, the GET+DEL and
 * INCRBY scripts, CONFIG GET). No server is contacted.
 */
final class FakePredis extends Client
{
    /** @var array<string, array{0: string, 1: int|null}> */
    public array $data = [];
    public bool $down = false;
    public string $policy = 'noeviction';
    public int $commands = 0;

    /**
     * @param array<string, mixed> $options Predis client options, e.g. ['prefix' => 'app_'] (applied by Predis itself)
     */
    public function __construct(private readonly \Closure $now, array $options = [])
    {
        parent::__construct(['host' => '127.0.0.1', 'port' => 1], $options);
    }

    public function executeCommand(CommandInterface $command)
    {
        $this->commands++;
        if ($this->down) {
            throw new RuntimeException('Connection refused');
        }
        $args = $command->getArguments();

        return match (strtoupper($command->getId())) {
            'SET' => $this->set_(...$args),
            'EVAL' => $this->eval_(...$args),
            'CONFIG' => ['maxmemory-policy', $this->policy],
            default => throw new RuntimeException('unsupported command ' . $command->getId()),
        };
    }

    private function set_(string $key, string $value, mixed ...$options): ?string
    {
        $options = array_map(static fn ($o): string => strtoupper((string) $o), $options);
        $ttl = null;
        if (($i = array_search('EX', $options, true)) !== false) {
            $ttl = (int) $options[$i + 1];
        }
        if (in_array('NX', $options, true) && $this->get_($key) !== null) {
            return null;
        }
        $this->data[$key] = [$value, $ttl === null ? null : ($this->now)() + $ttl];

        return 'OK';
    }

    private function eval_(string $script, int $keys, string $key, string ...$argv): mixed
    {
        if (str_contains($script, "'DEL'")) {
            $value = $this->get_($key);
            unset($this->data[$key]);

            return $value;
        }
        if (str_contains($script, 'INCRBY')) {
            $value = (int) ($this->get_($key) ?? 0) + (int) $argv[0];
            $expires = $this->data[$key][1] ?? (($this->now)() + (int) $argv[1]);
            $this->data[$key] = [(string) $value, $expires];

            return $value;
        }
        throw new RuntimeException('unsupported script');
    }

    private function get_(string $key): ?string
    {
        if (!isset($this->data[$key])) {
            return null;
        }
        [$value, $expires] = $this->data[$key];
        if ($expires !== null && $expires <= ($this->now)()) {
            unset($this->data[$key]);

            return null;
        }

        return $value;
    }
}
