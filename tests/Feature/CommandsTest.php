<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Sleep;
use Sealcomms\Encoding\Base64;
use Sealcomms\Keys\KeyId;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Store\NonceStore;
use Sealcomms\Store\NonceStoreException;

final class CommandsTest extends TestCase
{
    private ?string $envDir = null;

    protected function tearDown(): void
    {
        if ($this->envDir !== null) {
            @unlink($this->envDir . '/.env');
            @rmdir($this->envDir);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private static function parse(string $output): array
    {
        preg_match_all('/^(SEALCOMMS_[A-Z0-9_]+)=(.*)$/m', $output, $m, PREG_SET_ORDER);

        return array_column($m, 2, 1);
    }

    private function useEnvFile(string $content): string
    {
        $this->envDir = sys_get_temp_dir() . '/sealcomms-env-' . bin2hex(random_bytes(4));
        mkdir($this->envDir);
        file_put_contents($this->envDir . '/.env', $content);
        $this->app->useEnvironmentPath($this->envDir);

        return $this->envDir . '/.env';
    }

    public function test_generate_keys_prints_valid_keys_and_stores_nothing(): void
    {
        $path = $this->useEnvFile("APP_NAME=x\n");
        Artisan::call('sealcomms:generate-keys');
        $output = Artisan::output();
        $values = self::parse($output);

        $this->assertSame(['SEALCOMMS_TRANSPORT_KEY', 'SEALCOMMS_SIGNING_KEY'], array_keys($values));
        $this->assertSame(32, strlen((string) Base64::decode($values['SEALCOMMS_TRANSPORT_KEY'])));
        $signing = (string) Base64::decode($values['SEALCOMMS_SIGNING_KEY']);
        $this->assertSame(64, strlen($signing));
        $public = sodium_crypto_sign_publickey_from_secretkey($signing);
        $this->assertStringContainsString(Base64::encode($public), $output);
        $this->assertStringContainsString(KeyId::of($public), $output);
        $this->assertSame("APP_NAME=x\n", file_get_contents($path));
    }

    public function test_generate_keys_for_bff_clients_and_rotation(): void
    {
        $this->artisan('sealcomms:generate-keys', ['--bff' => ['web,admin-ui'], '--next' => true])->assertSuccessful();
        Artisan::call('sealcomms:generate-keys', ['--bff' => ['web,admin-ui'], '--next' => true]);
        $values = self::parse(Artisan::output());

        $this->assertSame('web,admin-ui', $values['SEALCOMMS_BFF_CLIENTS']);
        $this->assertGreaterThanOrEqual(32, strlen($values['SEALCOMMS_BFF_SECRET_WEB']));
        $this->assertArrayHasKey('SEALCOMMS_BFF_SECRET_ADMIN_UI', $values);
        $this->assertArrayHasKey('SEALCOMMS_SIGNING_NEXT_KEY', $values);
        $this->assertArrayNotHasKey('SEALCOMMS_TRANSPORT_KEY', $values);

        $this->artisan('sealcomms:generate-keys', ['--bff' => ['Bad Id']])->assertFailed();
    }

    public function test_write_requires_confirmation(): void
    {
        $path = $this->useEnvFile("APP_NAME=x\nSEALCOMMS_TRANSPORT_KEY=old\n");

        $this->artisan('sealcomms:generate-keys', ['--write' => true])
            ->expectsOutputToContain('every existing session ends')
            ->expectsConfirmation('Write SEALCOMMS_TRANSPORT_KEY, SEALCOMMS_SIGNING_KEY into ' . $path . '?', 'no')
            ->assertFailed();
        $this->assertSame("APP_NAME=x\nSEALCOMMS_TRANSPORT_KEY=old\n", file_get_contents($path));

        $this->artisan('sealcomms:generate-keys', ['--write' => true])
            ->expectsConfirmation('Write SEALCOMMS_TRANSPORT_KEY, SEALCOMMS_SIGNING_KEY into ' . $path . '?', 'yes')
            ->assertSuccessful();
        $values = self::parse((string) file_get_contents($path));
        $this->assertNotSame('old', $values['SEALCOMMS_TRANSPORT_KEY']);
        $this->assertSame(32, strlen((string) Base64::decode($values['SEALCOMMS_TRANSPORT_KEY'])));
        $this->assertSame(64, strlen((string) Base64::decode($values['SEALCOMMS_SIGNING_KEY'])));
        $this->assertSame(1, substr_count((string) file_get_contents($path), 'SEALCOMMS_TRANSPORT_KEY='));
    }

    public function test_check_succeeds_when_configured_and_never_prints_secrets(): void
    {
        Artisan::call('sealcomms:check');
        $output = Artisan::output();

        $this->assertSame(0, Artisan::call('sealcomms:check'));
        $this->assertStringContainsString('sealcomms state: secure', $output);
        $this->assertStringContainsString('7701d26e3d766896', $output);
        $this->assertStringContainsString('session_binding: sanctum', $output);
        $this->assertStringContainsString('SEALCOMMS_TRUSTED_PROXIES is empty', $output);
        $this->assertStringNotContainsString((string) config('sealcomms.transport_key'), $output);
        $this->assertStringNotContainsString((string) config('sealcomms.signing_key'), $output);
    }

    public function test_check_fails_when_misconfigured(): void
    {
        $this->reconfigure(['transport_key' => null]);

        $this->artisan('sealcomms:check')->expectsOutputToContain('sealcomms state: misconfigured')->assertFailed();
    }

    public function test_check_fails_without_the_binding_column(): void
    {
        \Illuminate\Support\Facades\Schema::table('personal_access_tokens', fn ($t) => $t->dropColumn('sealcomms_binding'));

        $this->artisan('sealcomms:check')->expectsOutputToContain('sealcomms-migrations')->assertFailed();
    }

    public function test_watch_idles_while_disabled(): void
    {
        Sleep::fake();
        $this->reconfigure(['enabled' => 'false']);

        $this->artisan('sealcomms:watch', ['--iterations' => 3, '--interval' => 5])
            ->expectsOutputToContain('idling')
            ->assertSuccessful();
        Sleep::assertSleptTimes(2);
    }

    public function test_watch_raises_and_clears_the_store_incident(): void
    {
        Sleep::fake();
        $store = new class () implements NonceStore {
            public int $calls = 0;

            public function add(string $key, int $ttlSeconds): bool
            {
                $this->calls++;
                if ($this->calls <= 2) {
                    throw new NonceStoreException('down');
                }

                return true;
            }

            public function put(string $key, string $value, int $ttlSeconds): void
            {
            }

            public function take(string $key): ?string
            {
                return null;
            }

            public function increment(string $key, int $delta, int $ttlSeconds): int
            {
                return $delta;
            }

            public function isShared(): bool
            {
                return false;
            }

            public function identity(): string
            {
                return 'fake://watch';
            }

            public function evictionPolicy(): ?string
            {
                return 'noeviction';
            }
        };
        $this->reconfigure([]);
        $this->app->instance(NonceStore::class, $store);

        $this->artisan('sealcomms:watch', ['--iterations' => 3, '--failures' => 2])->assertSuccessful();

        $events = array_values(array_filter($this->incidents, static fn ($e): bool => $e->type->value === 'replay_store_unavailable'));
        $this->assertCount(2, $events);
        $this->assertTrue($events[0]->isRaise());
        $this->assertTrue($events[1]->isClear());
    }
}
