<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Sealcomms\Client\RequestSealer;
use Sealcomms\Crypto\RouteSignature;
use Sealcomms\Laravel\Tests\Support\Vectors;
use Sealcomms\Laravel\Tests\TestCase;
use Sealcomms\Time\TimeFormat;

final class RouteSignatureTest extends TestCase
{
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = Vectors::load('bff-route.json')['secrets']['web'];
    }

    /**
     * @return array{0: \Sealcomms\Client\SealedRequest, 1: \Illuminate\Testing\TestResponse}
     */
    private function viaBff(array $login, string $secret): array
    {
        $sealed = RequestSealer::seal($login['binding'], self::NOW, 'POST', '/bff/notes', '', ['title' => 'via bff']);
        $route = RouteSignature::route('POST', '/bff/notes');
        $signature = RouteSignature::sign($secret, RouteSignature::stringToSign('web', $route, 'POST', '/api/v1/notes', TimeFormat::minute(self::NOW), $sealed->nonceBase64()));
        $response = $this->sendSealed($sealed, 'POST', '/api/v1/notes', [
            'authorization' => 'Bearer ' . $login['token'],
            'accept' => 'application/json',
            'x-sealcomms-client' => 'web',
            'x-sealcomms-route' => $route,
            'x-sealcomms-route-signature' => $signature,
        ]);

        return [$sealed, $response];
    }

    public function test_bff_route_signature_maps_the_browser_route(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]]]);
        $login = $this->loginViaBff();
        [$sealed, $response] = $this->viaBff($login, $this->secret);

        $opened = $this->open($login['binding'], $sealed, $response);
        $this->assertSame(200, $opened['status']);
        $this->assertSame('/bff/notes', $opened['path']);
        $this->assertSame(['title' => 'via bff'], $opened['data']['input']);
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]]]);
        $login = $this->login();
        [, $response] = $this->viaBff($login, str_repeat('x', 40));

        $response->assertStatus(400);
        $this->assertSame('route_signature', self::errorCode($response));
        $this->assertContains('route_signature_invalid', $this->incidentTypes());
    }

    public function test_required_route_signature_refuses_direct_access(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]], 'require_route_signature' => 'true']);
        $login = $this->loginViaBff();
        $direct = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');

        $direct['response']->assertStatus(403);
        $this->assertSame('route_signature_required', self::errorCode($direct['response']));
        $this->assertContains('route_signature_missing', $this->incidentTypes());

        [$sealed, $response] = $this->viaBff($login, $this->secret);
        $this->assertSame(200, $this->open($login['binding'], $sealed, $response)['status']);
    }

    public function test_excluded_routes_are_not_affected_by_the_requirement(): void
    {
        $this->reconfigure(['bff_clients' => [['web', $this->secret]], 'require_route_signature' => true]);

        $this->send('GET', '/api/v1/public/ping')->assertStatus(200);
        $this->assertSame('secure', $this->details()->json('sealcomms.state'));
    }

    /**
     * Login through the BFF when direct access is refused.
     *
     * @return array{binding: string, token: string}
     */
    private function loginViaBff(): array
    {
        $handshake = $this->handshake();
        $pair = sodium_crypto_box_keypair();
        $binding = \Sealcomms\Crypto\Kdf::binding(sodium_crypto_box_secretkey($pair), base64_decode($handshake['public_key']), false);
        $sealed = RequestSealer::seal($binding, self::NOW, 'POST', '/bff/login', '', ['email' => 'user@example.test', 'password' => 'x']);
        $route = RouteSignature::route('POST', '/bff/login');
        $response = $this->send('POST', '/api/v1/auth/login', [
            'content-type' => 'application/json',
            'x-sealcomms-client' => 'web',
            'x-sealcomms-route' => $route,
            'x-sealcomms-route-signature' => RouteSignature::sign($this->secret, RouteSignature::stringToSign('web', $route, 'POST', '/api/v1/auth/login', TimeFormat::minute(self::NOW), $sealed->nonceBase64())),
        ], json_encode([
            'handshake' => ['id' => $handshake['id'], 'public_key' => base64_encode(sodium_crypto_box_publickey($pair))],
            'request' => $sealed->payload,
        ]));
        $envelope = $this->open($binding, $sealed, $response);

        return ['binding' => $binding, 'token' => $envelope['data']['token']];
    }
}
