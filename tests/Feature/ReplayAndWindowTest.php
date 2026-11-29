<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Sealcomms\Laravel\Tests\TestCase;

final class ReplayAndWindowTest extends TestCase
{
    public function test_a_replayed_request_is_refused_before_the_action(): void
    {
        $login = $this->login();
        $first = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/notes', ['title' => 'once']);
        $this->open($login['binding'], $first['sealed'], $first['response']);

        $again = $this->sendSealed($first['sealed'], 'POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $again->assertStatus(409);
        $this->assertSame('replayed', self::errorCode($again));
        $this->assertContains('replayed', $this->incidentTypes());
    }

    public function test_the_same_nonce_in_another_session_does_not_collide(): void
    {
        $a = $this->login(['email' => 'a@example.test', 'password' => 'x']);
        $b = $this->login(['email' => 'b@example.test', 'password' => 'x']);
        $nonce = random_bytes(24);

        $first = $this->sealed($a['token'], $a['binding'], 'GET', '/api/v1/notes', null, [], null, null, $nonce);
        $second = $this->sealed($b['token'], $b['binding'], 'GET', '/api/v1/notes', null, [], null, null, $nonce);
        $this->assertSame(200, $this->open($a['binding'], $first['sealed'], $first['response'])['status']);
        $this->assertSame(200, $this->open($b['binding'], $second['sealed'], $second['response'])['status']);
    }

    public function test_one_minute_of_skew_is_accepted(): void
    {
        $login = $this->login();
        foreach ([-60, 60] as $skew) {
            $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes', null, [], self::NOW + $skew);
            $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
        }
    }

    public function test_outside_the_window_is_window_expired_with_server_time(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes', null, [], self::NOW - 300);

        $result['response']->assertStatus(400);
        $this->assertSame('window_expired', self::errorCode($result['response']));
        $this->assertSame('2026-11-29T12:34:56Z', $result['response']->json('sealcomms_error.server_time'));
        $this->assertContains('window_expired', $this->incidentTypes());
    }

    public function test_disabled_skew_probe_reports_invalid_payload(): void
    {
        $this->reconfigure(['skew_probe_minutes' => '1']);
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes', null, [], self::NOW - 300);

        $this->assertSame('invalid_payload', self::errorCode($result['response']));
    }

    public function test_requests_stay_valid_while_the_clock_moves(): void
    {
        $login = $this->login();
        $this->clock->advance(3600);
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');

        $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
    }
}
