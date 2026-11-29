<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Sealcomms\Client\RequestSealer;
use Sealcomms\Crypto\Kdf;
use Sealcomms\Crypto\RouteSignature;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\Support\User;
use Sealcomms\Laravel\Tests\Support\Vectors;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Time\TimeFormat;

/**
 * Laravel items of the spec 1.3 security review: M5, BFF client binding, HEAD, allowlist.
 */
final class SecurityReviewTest extends TestCase
{
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = Vectors::load('bff-route.json')['secrets']['web'];
    }

    public function test_m5_a_victim_session_cookie_with_an_attacker_token_is_refused(): void
    {
        $attacker = $this->login(['email' => 'attacker@example.test', 'password' => 'x']);
        $victim = User::query()->create(['name' => 'Victim', 'email' => 'victim@example.test', 'password' => 'x']);

        // The host authenticates the victim through the stateful session cookie (Sanctum's web guard),
        // while the sealed request carries the attacker's own token and binding.
        $this->keepGuards = true;
        $this->actingAs($victim, 'web');
        $result = $this->sealed($attacker['token'], $attacker['binding'], 'POST', '/api/v1/counter', ['x' => 1]);

        $result['response']->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($result['response']));
        $this->assertSame(0, TestRoutes::$actions);
        $this->assertContains('missing_key', $this->incidentTypes());
    }

    public function test_m5_the_token_owner_is_confirmed(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/counter', ['x' => 1]);

        $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
        $this->assertSame(1, TestRoutes::$actions);
    }

    public function test_head_on_a_protected_route_is_refused_before_the_action(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'HEAD', '/api/v1/counter');

        $result['response']->assertStatus(405);
        $this->assertSame('unsupported_method', $result['response']->headers->get('x-sealcomms-error'));
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_the_bff_client_of_the_login_is_stored_and_enforced(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]]]);
        $login = $this->bffLogin();
        $this->assertSame('web', DB::table('personal_access_tokens')->value('sealcomms_bff_client'));

        $ok = $this->bffRequest($login, 'GET', '/bff/notes', '/api/v1/notes');
        $this->assertSame(200, $this->open($login['binding'], $ok[0], $ok[1])['status']);

        $direct = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $direct['response']->assertStatus(403);
        $this->assertSame('client_mismatch', self::errorCode($direct['response']));
        $this->assertContains('bff_client_mismatch', $this->incidentTypes());
    }

    public function test_a_direct_session_cannot_be_used_through_a_bff(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]]]);
        $login = $this->login();
        $this->assertNull(DB::table('personal_access_tokens')->value('sealcomms_bff_client'));

        [, $response] = $this->bffRequest($login, 'GET', '/bff/notes', '/api/v1/notes');
        $this->assertSame('client_mismatch', self::errorCode($response));
    }

    public function test_a_record_from_before_the_bff_client_column_resolves_to_no_session(): void
    {
        $login = $this->login();
        DB::table('personal_access_tokens')->update(['sealcomms_binding' => Crypt::encryptString(base64_encode($login['binding']))]);

        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');
        $this->assertSame('missing_key', self::errorCode($result['response']));
    }

    public function test_bff_allowlist_in_production(): void
    {
        $this->production([
            'bff_clients' => [['web', $this->secret]],
            'bff_routes' => ['web' => [
                ['browser' => 'POST /bff/login', 'api' => 'POST /api/v1/auth/login'],
                ['browser' => 'GET /bff/notes', 'api' => 'GET /api/v1/notes'],
            ]],
        ]);
        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
        $login = $this->bffLogin();

        $allowed = $this->bffRequest($login, 'GET', '/bff/notes', '/api/v1/notes');
        $this->assertSame(200, $this->open($login['binding'], $allowed[0], $allowed[1])['status']);

        [, $refused] = $this->bffRequest($login, 'GET', '/bff/anything', '/api/v1/notes');
        $refused->assertStatus(403);
        $this->assertSame('route_not_allowed', self::errorCode($refused));
        $this->assertContains('route_not_allowed', $this->incidentTypes());
    }

    public function test_every_bff_client_needs_an_allowlist_in_production(): void
    {
        $this->production(['bff_clients' => [['web', $this->secret]]]);

        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));
    }

    public function test_allowlisted_response_headers_travel_inside_the_envelope(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/redirect');

        $envelope = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(303, $envelope['status']);
        $this->assertStringEndsWith('/api/v1/notes/7', $envelope['headers']['location']);
        $this->assertNull($result['response']->headers->get('location'));
        $this->assertSame('kept', $result['response']->headers->get('x-internal'));
    }

    /**
     * @return array{binding: string, token: string}
     */
    private function bffLogin(): array
    {
        $handshake = $this->handshake();
        $pair = sodium_crypto_box_keypair();
        $binding = Kdf::binding(sodium_crypto_box_secretkey($pair), base64_decode($handshake['public_key']), false);
        $sealed = RequestSealer::seal($binding, self::NOW, 'POST', '/bff/login', '', ['email' => 'user@example.test', 'password' => 'x']);
        $response = $this->send('POST', '/api/v1/auth/login', ['content-type' => 'application/json'] + $this->routeHeaders('POST /bff/login', 'POST', '/api/v1/auth/login', $sealed->nonceBase64()), json_encode([
            'handshake' => ['id' => $handshake['id'], 'public_key' => base64_encode(sodium_crypto_box_publickey($pair))],
            'request' => $sealed->payload,
        ]));

        return ['binding' => $binding, 'token' => $this->open($binding, $sealed, $response)['data']['token']];
    }

    /**
     * @return array{0: \Sealcomms\Client\SealedRequest, 1: \Illuminate\Testing\TestResponse}
     */
    private function bffRequest(array $login, string $method, string $browserPath, string $apiPath): array
    {
        $sealed = RequestSealer::seal($login['binding'], self::NOW, $method, $browserPath);
        $response = $this->sendSealed($sealed, $method, $apiPath, [
            'authorization' => 'Bearer ' . $login['token'],
            'accept' => 'application/json',
        ] + $this->routeHeaders(RouteSignature::route($method, $browserPath), $method, $apiPath, $sealed->nonceBase64()));

        return [$sealed, $response];
    }

    /**
     * @return array<string, string>
     */
    private function routeHeaders(string $route, string $apiMethod, string $apiPath, string $nonce): array
    {
        return [
            'x-sealcomms-client' => 'web',
            'x-sealcomms-route' => $route,
            'x-sealcomms-route-signature' => RouteSignature::sign($this->secret, RouteSignature::stringToSign('web', $route, $apiMethod, $apiPath, TimeFormat::minute(self::NOW), $nonce)),
        ];
    }
}
