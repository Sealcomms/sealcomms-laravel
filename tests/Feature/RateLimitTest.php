<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Sealcomms\Laravel\Tests\TestCase;

final class RateLimitTest extends TestCase
{
    public function test_handshakes_are_limited_per_client_ip(): void
    {
        $this->reconfigure(['handshake_per_minute' => '2']);
        $this->handshake();
        $this->handshake();
        $third = $this->send('POST', '/api/sealcomms/handshake');

        $third->assertStatus(429);
        $this->assertSame('rate_limited', self::errorCode($third));
        $this->assertContains('handshake_rate_limited', $this->incidentTypes());
        $this->handshake('198.51.100.7');
    }

    public function test_the_limit_resets_after_the_window(): void
    {
        $this->reconfigure(['handshake_per_minute' => '1']);
        $this->handshake();
        $this->assertSame(429, $this->send('POST', '/api/sealcomms/handshake')->getStatusCode());

        $this->travel(61)->seconds();
        $this->handshake();
    }

    public function test_prelogin_reports_are_limited_and_not_recorded_beyond_the_limit(): void
    {
        $this->reconfigure(['prelogin_reports_per_minute' => '1']);
        $report = fn () => $this->send('POST', '/api/sealcomms/client-incidents', ['content-type' => 'application/json'], '{"code":"downgrade_attempt"}');

        $report()->assertStatus(202);
        $report()->assertStatus(429);
        $this->assertSame(1, count(array_filter($this->incidentTypes(), static fn (string $t): bool => $t === 'downgrade_attempt')));
    }

    public function test_session_reports_are_limited_per_session_with_a_sealed_429(): void
    {
        $this->reconfigure(['session_reports_per_minute' => '1']);
        $login = $this->login();
        $first = $this->sealed($login['token'], $login['binding'], 'POST', '/api/sealcomms/incidents', ['code' => 'response_invalid']);
        $this->assertSame(200, $this->open($login['binding'], $first['sealed'], $first['response'])['status']);

        $second = $this->sealed($login['token'], $login['binding'], 'POST', '/api/sealcomms/incidents', ['code' => 'response_invalid']);
        $this->assertSame(429, $this->open($login['binding'], $second['sealed'], $second['response'])['status']);
    }

    public function test_limits_use_the_client_ip_behind_a_trusted_proxy(): void
    {
        $this->reconfigure(['handshake_per_minute' => '1', 'trusted_proxies' => '10.0.0.0/8']);
        $via = fn (string $client) => $this->send('POST', '/api/sealcomms/handshake', ['x-forwarded-for' => $client], null, ['REMOTE_ADDR' => '10.1.2.3']);

        $via('198.51.100.1')->assertStatus(200);
        $via('198.51.100.2')->assertStatus(200);
        $via('198.51.100.1')->assertStatus(429);
    }
}
