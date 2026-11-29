<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Sealcomms\Laravel\Tests\TestCase;

final class EnabledFlagTest extends TestCase
{
    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function onValues(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'true' => [true];
        yield 'garbage' => ['maybe'];
        yield 'disable typo' => ['flase'];
    }

    #[DataProvider('onValues')]
    public function test_encryption_is_on_unless_explicitly_false(mixed $value): void
    {
        $this->reconfigure(['enabled' => $value]);

        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
        $this->assertSame('missing_key', self::errorCode($this->send('GET', '/api/v1/notes')));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function offValues(): iterable
    {
        yield 'boolean false (env "false")' => [false];
        yield '"0"' => ['0'];
        yield '"off"' => ['off'];
        yield '" No "' => [' No '];
    }

    #[DataProvider('offValues')]
    public function test_explicit_false_outside_production_is_plain(mixed $value): void
    {
        $this->reconfigure(['enabled' => $value]);

        $details = $this->details();
        $this->assertSame('plain', $details->json('sealcomms.state'));
        $this->assertNotNull($details->json('sealcomms.statement'));
        $handshake = $this->send('POST', '/api/sealcomms/handshake');
        $handshake->assertStatus(404);
        $this->assertSame('not_enabled', self::errorCode($handshake));

        $login = $this->send('POST', '/api/v1/auth/login', ['content-type' => 'application/json'], '{"email":"user@example.test","password":"x"}');
        $login->assertStatus(200);
        $this->assertFalse($login->json('attached'));
    }

    public function test_explicit_false_in_production_stays_on_and_raises_an_incident(): void
    {
        $this->production(['enabled' => false]);

        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
        $this->assertSame('missing_key', self::errorCode($this->send('GET', '/api/v1/notes')));
        $event = $this->incident('production_disable_attempt');
        $this->assertNotNull($event);
        $this->assertSame('critical', $event->severity->value);
        $this->assertSame(1, count(array_filter($this->incidentTypes(), static fn (string $t): bool => $t === 'production_disable_attempt')));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function environments(): iterable
    {
        yield 'local' => ['local', 'plain'];
        yield 'testing' => ['testing', 'plain'];
        yield 'development' => [' Development ', 'plain'];
        yield 'staging is production' => ['staging', 'secure'];
        yield 'prod is production' => ['prod', 'secure'];
        yield 'empty is production' => ['', 'secure'];
    }

    #[DataProvider('environments')]
    public function test_production_rule_follows_the_app_environment(string $environment, string $state): void
    {
        $this->production(['enabled' => 'off'], $environment);

        $this->assertSame($state, $this->details()->json('sealcomms.state'));
    }
}
