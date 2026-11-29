<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Sealcomms\Client\DetailsDecider;
use Sealcomms\Client\HandshakeVerifier;
use Sealcomms\Laravel\Tests\Support\Vectors;
use Sealcomms\Laravel\Tests\TestCase;

final class FlowTest extends TestCase
{
    public function test_details_match_the_secure_vector(): void
    {
        $vector = Vectors::case('details.json', 'details_secure');
        // The published list must be covered by excluded_routes (no BFF client): use the same patterns.
        $published = $vector['response']['sealcomms']['excluded_routes'];
        $this->reconfigure([
            'signing_next_key' => Vectors::key('signing_next')['secret_key_b64'],
            'excluded_routes' => $published,
            'published_exclusions' => $published,
        ]);
        $response = $this->details();

        $response->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
        $this->assertSame($vector['response'], $response->json());
        $decision = DetailsDecider::decide($response->json(), Vectors::key('signing_current')['public_key_b64'], 'app.example.test', self::NOW);
        $this->assertTrue($decision->verified);
    }

    public function test_handshake_is_signed_for_the_audience(): void
    {
        $handshake = $this->handshake();

        $result = HandshakeVerifier::verify($handshake, Vectors::key('signing_current')['public_key_b64'], 'app.example.test', self::NOW);
        $this->assertSame('ok', $result->result);
    }

    public function test_full_flow_login_sealed_requests_and_logout(): void
    {
        $login = $this->login();
        $envelope = $login['envelope'];
        $this->assertNotNull($envelope, (string) $login['response']->getContent());
        $this->assertSame(200, $envelope['status']);
        $this->assertTrue($envelope['data']['attached']);
        $this->assertSame(' secret ', $envelope['data']['input']['password']);
        $this->assertArrayHasKey('server_time', $envelope['data']);
        $this->assertStringContainsString('no-store', (string) $login['response']->headers->get('cache-control'));
        $token = $login['token'];
        $binding = $login['binding'];

        $stored = DB::table('personal_access_tokens')->value('sealcomms_binding');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString(base64_encode($binding), $stored);

        $get = $this->sealed($token, $binding, 'GET', '/api/v1/notes?b=2&a=1');
        $opened = $this->open($binding, $get['sealed'], $get['response']);
        $this->assertSame(200, $opened['status']);
        $this->assertSame(['b' => '2', 'a' => '1'], $opened['data']['query']);
        $this->assertSame(DB::table('personal_access_tokens')->value('id'), (int) $opened['data']['session']);

        $post = $this->sealed($token, $binding, 'POST', '/api/v1/notes', ['title' => 'Hello', 'body' => 'World']);
        $opened = $this->open($binding, $post['sealed'], $post['response']);
        $this->assertSame(['title' => 'Hello', 'body' => 'World'], $opened['data']['input']);
        $this->assertSame(['title' => 'Hello', 'body' => 'World'], $opened['data']['content']);

        $delete = $this->sealed($token, $binding, 'DELETE', '/api/v1/notes/7', ['reason' => 'old']);
        $opened = $this->open($binding, $delete['sealed'], $delete['response']);
        $this->assertSame(['id' => '7', 'input' => ['reason' => 'old']], $opened['data']);

        $logout = $this->sealed($token, $binding, 'POST', '/api/v1/auth/logout');
        $opened = $this->open($binding, $logout['sealed'], $logout['response']);
        $this->assertSame(204, $opened['status']);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        $after = $this->sealed($token, $binding, 'GET', '/api/v1/notes');
        $after['response']->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($after['response']));
    }

    public function test_host_errors_are_sealed_with_their_status(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/validate', ['title' => '']);

        $opened = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(422, $opened['status']);
        $this->assertArrayHasKey('title', $opened['data']['errors']);
        $this->assertNull($result['response']->json('errors'));
    }

    public function test_protected_route_without_session_is_missing_key(): void
    {
        $response = $this->send('GET', '/api/v1/notes', ['x-sealcomms-proof' => base64_encode(random_bytes(64))]);

        $response->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($response));
        $this->assertSame('missing_key', $response->headers->get('x-sealcomms-error'));
        $this->assertContains('missing_key', $this->incidentTypes());
    }

    public function test_a_binding_that_cannot_be_decrypted_is_absent(): void
    {
        $login = $this->login();
        DB::table('personal_access_tokens')->update(['sealcomms_binding' => 'not-encrypted']);

        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $result['response']->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($result['response']));
    }

    public function test_expired_token_resolves_to_no_session(): void
    {
        $login = $this->login();
        DB::table('personal_access_tokens')->update(['expires_at' => '2026-11-29 12:00:00']);

        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $this->assertSame('missing_key', self::errorCode($result['response']));
    }

    public function test_plain_requests_on_protected_routes_are_refused(): void
    {
        $login = $this->login();

        $plain = $this->send('POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token'], 'content-type' => 'application/json'], '{"title":"x"}');
        $plain->assertStatus(400);
        $this->assertSame('plain_body', self::errorCode($plain));

        $missing = $this->send('GET', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $this->assertSame('missing_proof', self::errorCode($missing));
        $this->assertContains('plain_request', $this->incidentTypes());
    }

    public function test_route_mismatch_and_tampering(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes?a=1');
        $replayedElsewhere = $this->send('GET', '/api/v1/notes?a=2', [
            'authorization' => 'Bearer ' . $login['token'],
            'x-sealcomms-proof' => $this->sealed(null, $login['binding'], 'GET', '/api/v1/notes?a=1', null, ['authorization' => 'Bearer x'])['sealed']->payload,
        ]);
        $this->assertSame('route_mismatch', self::errorCode($replayedElsewhere));

        $raw = base64_decode($result['sealed']->payload);
        $raw[30] = chr(ord($raw[30]) ^ 1);
        $tampered = $this->send('GET', '/api/v1/notes?a=1', ['authorization' => 'Bearer ' . $login['token'], 'x-sealcomms-proof' => base64_encode($raw)]);
        $this->assertSame('invalid_payload', self::errorCode($tampered));
        $this->assertContains('decrypt_failed', $this->incidentTypes());
    }

    public function test_excluded_routes_pass_through_in_clear(): void
    {
        $this->send('GET', '/api/v1/public/ping')->assertStatus(200)->assertExactJson(['pong' => true]);
        $this->send('POST', '/api/v1/hooks/incoming', ['content-type' => 'application/json'], '{"event":"x"}')
            ->assertStatus(200)->assertExactJson(['received' => ['event' => 'x']]);
    }

    public function test_other_handshake_routes_use_the_binding_for_one_exchange(): void
    {
        $result = $this->login(['email' => 'user@example.test'], '/api/v1/auth/password-reset');

        $this->assertTrue($result['envelope']['data']['sealed']);
        $this->assertSame(['email' => 'user@example.test'], $result['envelope']['data']['input']);
    }

    public function test_handshake_is_single_use(): void
    {
        $handshake = $this->handshake();
        $pair = sodium_crypto_box_keypair();
        $body = static fn (): string => json_encode([
            'handshake' => ['id' => $handshake['id'], 'public_key' => base64_encode(sodium_crypto_box_publickey($pair))],
            'request' => base64_encode(random_bytes(64)),
        ]);
        $first = $this->send('POST', '/api/v1/auth/login', ['content-type' => 'application/json'], $body());
        $this->assertSame('invalid_payload', self::errorCode($first));
        $second = $this->send('POST', '/api/v1/auth/login', ['content-type' => 'application/json'], $body());
        $this->assertSame('handshake_expired', self::errorCode($second));

        $none = $this->send('POST', '/api/v1/auth/login', ['content-type' => 'application/json'], '{"request":"x"}');
        $this->assertSame('handshake_required', self::errorCode($none));
    }

    public function test_session_incident_reports_are_sealed(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/sealcomms/incidents', ['code' => 'rid_mismatch', 'path' => '/api/v1/notes?secret=1']);

        $opened = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(200, $opened['status']);
        $this->assertNull($opened['data']);
        $event = $this->incident('client_response_invalid');
        $this->assertNotNull($event);
        $this->assertSame('rid_mismatch', $event->incident->context['reported_code']);
        $this->assertSame('/api/v1/notes', $event->incident->context['path']);
    }

    public function test_prelogin_client_incidents(): void
    {
        $ok = $this->send('POST', '/api/sealcomms/client-incidents', ['content-type' => 'application/json'], '{"code":"handshake_signature","path":"/login"}');
        $ok->assertStatus(202);
        $event = $this->incident('handshake_signature');
        $this->assertFalse($event->incident->verified);
        $this->assertSame('203.0.113.0', $event->incident->context['ip']);

        $this->send('POST', '/api/sealcomms/client-incidents', ['content-type' => 'application/json'], '{"code":"other"}')->assertStatus(422);
    }

    public function test_direct_file_serving_is_refused(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/sendfile');

        $result['response']->assertStatus(500);
        $this->assertSame('unsupported_response', self::errorCode($result['response']));
    }
}
