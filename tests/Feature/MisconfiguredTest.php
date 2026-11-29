<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Sealcomms\Laravel\Tests\TestCase;

final class MisconfiguredTest extends TestCase
{
    private function assertMisconfigured(): void
    {
        $details = $this->details();
        $details->assertStatus(200);
        $this->assertSame('misconfigured', $details->json('sealcomms.state'));

        $handshake = $this->send('POST', '/api/sealcomms/handshake');
        $handshake->assertStatus(503);
        $this->assertSame('misconfigured', self::errorCode($handshake));

        $protected = $this->send('GET', '/api/v1/notes', ['x-sealcomms-proof' => base64_encode(random_bytes(64))]);
        $protected->assertStatus(503);
        $this->assertSame('misconfigured', self::errorCode($protected));
        $event = $this->incident('misconfigured');
        $this->assertNotNull($event);
        $this->assertTrue($event->isRaise());
    }

    public function test_missing_transport_key(): void
    {
        $this->reconfigure(['transport_key' => null]);
        $this->assertMisconfigured();
    }

    public function test_invalid_transport_key(): void
    {
        $this->reconfigure(['transport_key' => 'not base64!']);
        $this->assertMisconfigured();
    }

    public function test_missing_signing_key_in_production(): void
    {
        $this->reconfigure(['signing_key' => null, 'nonce_store_shared' => true], 'production');
        $this->assertMisconfigured();
    }

    public function test_missing_signing_key_outside_production_is_secure_without_statement(): void
    {
        $this->reconfigure(['signing_key' => null]);
        $details = $this->details();

        $this->assertSame('secure', $details->json('sealcomms.state'));
        $this->assertNull($details->json('sealcomms.statement'));
    }

    public function test_unknown_nonce_store(): void
    {
        $this->reconfigure(['nonce_store' => 'nope']);
        $this->assertMisconfigured();
    }

    public function test_non_shared_store_in_production(): void
    {
        $this->reconfigure(['require_shared_store' => 'false'], 'production');
        $this->assertMisconfigured();
    }

    public function test_non_shared_store_when_shared_storage_is_required(): void
    {
        $this->reconfigure(['require_shared_store' => null]);
        $this->assertMisconfigured();
    }

    public function test_out_of_range_numbers(): void
    {
        $this->reconfigure(['handshake_ttl' => '10']);
        $this->assertMisconfigured();
    }

    public function test_route_signature_required_without_bff_clients(): void
    {
        $this->reconfigure(['require_route_signature' => 'true']);
        $this->assertMisconfigured();
    }

    public function test_bff_client_without_secret(): void
    {
        $this->reconfigure(['bff_clients' => [['web', null]]]);
        $this->assertMisconfigured();
    }
}
