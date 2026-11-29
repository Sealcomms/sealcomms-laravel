<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Sealcomms\Client\RequestSealer;
use Sealcomms\Client\SealedRequest;
use Sealcomms\Crypto\Kdf;
use Sealcomms\Crypto\SecretBox;
use Sealcomms\Encoding\Base64;
use Sealcomms\Envelope\BodyDescriptor;
use Sealcomms\Envelope\FileManifestEntry;
use Sealcomms\Protocol;
use Sealcomms\Time\TimeFormat;

/**
 * Drives the Laravel application like a browser client (SPEC 8).
 */
trait SealcommsClient
{
    protected string $host = 'app.example.test';

    /** Keep the guards' cached users between calls (e.g. after actingAs()). */
    protected bool $keepGuards = false;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $files
     */
    protected function send(string $method, string $target, array $headers = [], ?string $content = null, array $server = [], array $parameters = [], array $files = []): TestResponse
    {
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
        }
        $server += ['REMOTE_ADDR' => '203.0.113.5'];
        // Every call is a new request: drop the user the guards cached during the previous one.
        if (!$this->keepGuards) {
            $this->app['auth']->forgetGuards();
        }

        return $this->call($method, 'https://' . $this->host . $target, $parameters, [], $files, $server, $content);
    }

    protected function details(): TestResponse
    {
        return $this->send('GET', '/api/sealcomms/details');
    }

    /**
     * @return array<string, mixed>
     */
    protected function handshake(string $ip = '203.0.113.5'): array
    {
        $response = $this->send('POST', '/api/sealcomms/handshake', [], null, ['REMOTE_ADDR' => $ip]);
        $response->assertStatus(200);

        return $response->json('handshake');
    }

    /**
     * Handshake, binding derivation and sealed login (JSON body with handshake).
     *
     * @return array{binding: string, token: string|null, sealed: SealedRequest, response: TestResponse, envelope: array<string, mixed>|null}
     */
    protected function login(mixed $data = ['email' => 'user@example.test', 'password' => ' secret '], string $path = '/api/v1/auth/login'): array
    {
        $handshake = $this->handshake();
        $pair = sodium_crypto_box_keypair();
        $binding = Kdf::binding(sodium_crypto_box_secretkey($pair), Base64::decode($handshake['public_key']), false);
        $sealed = RequestSealer::seal($binding, $this->clock->now()->getTimestamp(), 'POST', $path, '', $data);
        $body = json_encode([
            'handshake' => ['id' => $handshake['id'], 'public_key' => Base64::encode(sodium_crypto_box_publickey($pair))],
            'request' => $sealed->payload,
        ]);
        $response = $this->send('POST', $path, ['content-type' => 'application/json', 'accept' => 'application/json'], $body);
        $envelope = $response->json('response') !== null ? $this->open($binding, $sealed, $response) : null;

        return [
            'binding' => $binding,
            'token' => is_array($envelope['data'] ?? null) ? ($envelope['data']['token'] ?? null) : null,
            'sealed' => $sealed,
            'response' => $response,
            'envelope' => $envelope,
        ];
    }

    /**
     * Sealed request: proof header for GET/HEAD/DELETE, JSON body otherwise.
     *
     * @param array<string, string> $headers
     *
     * @return array{sealed: SealedRequest, response: TestResponse}
     */
    protected function sealed(?string $token, string $binding, string $method, string $target, mixed $data = null, array $headers = [], ?int $clientNow = null, ?int $segment = null, ?string $nonce = null): array
    {
        [$path, $query] = array_pad(explode('?', $target, 2), 2, '');
        $sealed = RequestSealer::seal($binding, $clientNow ?? $this->clock->now()->getTimestamp(), $method, $path, $query, $data, $segment, null, null, $nonce);
        if ($token !== null) {
            $headers += ['authorization' => 'Bearer ' . $token];
        }
        $headers += ['accept' => 'application/json'];

        return ['sealed' => $sealed, 'response' => $this->sendSealed($sealed, $method, $target, $headers)];
    }

    /**
     * @param array<string, string> $headers
     */
    protected function sendSealed(SealedRequest $sealed, string $method, string $target, array $headers): TestResponse
    {
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'DELETE'], true)) {
            return $this->send($method, $target, $headers + ['x-sealcomms-proof' => $sealed->payload]);
        }

        return $this->send($method, $target, $headers + ['content-type' => 'application/json'], json_encode(['request' => $sealed->payload]));
    }

    /**
     * Multipart upload (SPEC 9.3).
     *
     * @param array<string, array{field: string, name: string, type: string, content: string}> $files
     *
     * @return array{sealed: SealedRequest, response: TestResponse}
     */
    protected function multipart(string $token, string $binding, string $path, mixed $data, array $files): array
    {
        $now = $this->clock->now()->getTimestamp();
        $prefixes = [];
        $manifest = [];
        $i = 0;
        foreach ($files as $file) {
            $part = 'f' . $i++;
            $prefixes[$part] = random_bytes(Protocol::PREFIX_BYTES);
            $manifest[$part] = new FileManifestEntry($file['field'], $file['name'], $file['type'], strlen($file['content']), $prefixes[$part]);
        }
        $sealed = RequestSealer::seal($binding, $now, 'POST', $path, '', $data, null, $manifest);
        $uploads = [];
        $i = 0;
        foreach ($files as $file) {
            $part = 'f' . $i++;
            $uploads[$part] = UploadedFile::fake()->createWithContent($part, RequestSealer::sealFile($sealed->minuteKey, $prefixes[$part], $file['content']));
        }
        $response = $this->send('POST', $path, [
            'authorization' => 'Bearer ' . $token,
            'accept' => 'application/json',
            'content-type' => 'multipart/form-data; boundary=sealcomms',
            'x-sealcomms-nonce' => $sealed->nonceBase64(),
        ], null, [], ['request' => $sealed->payload], $uploads);

        return ['sealed' => $sealed, 'response' => $response];
    }

    /**
     * Raw sealed body upload (SPEC 9.3).
     *
     * @return array{sealed: SealedRequest, response: TestResponse}
     */
    protected function rawUpload(string $token, string $binding, string $method, string $path, string $content, mixed $data = null, string $type = 'application/octet-stream'): array
    {
        $prefix = random_bytes(Protocol::PREFIX_BYTES);
        $sealed = RequestSealer::seal($binding, $this->clock->now()->getTimestamp(), $method, $path, '', $data, null, null, new BodyDescriptor($prefix, strlen($content), $type));
        $response = $this->send($method, $path, [
            'authorization' => 'Bearer ' . $token,
            'accept' => 'application/json',
            'x-sealcomms-proof' => $sealed->payload,
            'content-type' => 'application/octet-stream',
        ], RequestSealer::sealFile($sealed->minuteKey, $prefix, $content));

        return ['sealed' => $sealed, 'response' => $response];
    }

    /**
     * Opens a sealed JSON response or download descriptor and checks its binding to the request (SPEC 7.5).
     * The HTTP status is not compared: the envelope status is authoritative.
     *
     * @return array<string, mixed> the response envelope
     */
    protected function open(string $binding, SealedRequest $sealed, TestResponse $response, ?string $payload = null): array
    {
        if ($payload === null) {
            // SPEC 1.2: sealed JSON always travels as HTTP 200; the envelope status is authoritative.
            $this->assertSame(200, $response->getStatusCode(), 'sealed JSON must use HTTP 200');
        }
        $payload ??= $response->json('response');
        $this->assertIsString($payload, 'sealed response expected, got: ' . $response->getContent());
        $split = SecretBox::split($payload);
        $this->assertNotNull($split, 'payload encoding');
        [$nonce, $box] = $split;
        $now = $this->clock->now()->getTimestamp();
        foreach ([0, -60, 60] as $delta) {
            $minute = TimeFormat::minute($now + $delta);
            $plain = SecretBox::open($box, $nonce, Kdf::minuteKey($binding, $minute, Kdf::RESPONSE));
            if ($plain === null) {
                continue;
            }
            $envelope = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(Protocol::VERSION, $envelope['v']);
            $this->assertSame($minute, $envelope['minute']);
            $this->assertSame($sealed->nonceBase64(), $envelope['rid']);
            $this->assertSame($sealed->envelope->method, $envelope['method']);
            $this->assertSame($sealed->envelope->path, $envelope['path']);
            $envelope['_minute_key'] = Kdf::minuteKey($binding, $minute, Kdf::RESPONSE);

            return $envelope;
        }
        $this->fail('the sealed response could not be opened');
    }

    protected static function errorCode(TestResponse $response): ?string
    {
        return $response->json('sealcomms_error.code');
    }
}
