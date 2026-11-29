<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Sealcomms\Crypto\FileBlocks;
use Sealcomms\Crypto\Kdf;
use Sealcomms\Encoding\Base64;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\TestCase;

final class FilesTest extends TestCase
{
    public function test_multipart_upload_becomes_laravel_uploaded_files(): void
    {
        Storage::fake('local');
        $login = $this->login();
        $doc = random_bytes(70000);
        $result = $this->multipart($login['token'], $login['binding'], '/api/v1/upload', ['title' => '  Report  ', 'note' => ''], [
            ['field' => 'doc', 'name' => 'report.pdf', 'type' => 'application/pdf', 'content' => $doc],
            ['field' => 'attachments[]', 'name' => 'a.txt', 'type' => 'text/plain', 'content' => 'first'],
            ['field' => 'attachments[]', 'name' => 'b.txt', 'type' => 'text/plain', 'content' => ''],
        ]);

        $opened = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(200, $opened['status'], json_encode($opened['data']));
        $data = $opened['data'];
        $this->assertSame(['title' => 'Report', 'note' => null], $data['input']);
        $this->assertSame(['name' => 'report.pdf', 'type' => 'application/pdf', 'size' => 70000, 'sha256' => hash('sha256', $doc), 'valid' => true], $data['doc']);
        $this->assertSame(['a.txt', 'b.txt'], array_column($data['attachments'], 'name'));
        $this->assertSame(hash('sha256', 'first'), $data['attachments'][0]['sha256']);
        $this->assertSame(0, $data['attachments'][1]['size']);
        $this->assertTrue($data['stored']);
        Storage::disk('local')->assertExists('uploads/doc.bin');
        $this->assertSame($doc, Storage::disk('local')->get('uploads/doc.bin'));
    }

    public function test_decrypted_temporary_files_are_deleted_after_the_request(): void
    {
        $dir = sys_get_temp_dir() . '/sealcomms-tests-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->reconfigure(['temp_dir' => $dir]);
        Storage::fake('local');
        $login = $this->login();
        $result = $this->multipart($login['token'], $login['binding'], '/api/v1/upload', ['title' => 'x'], [
            ['field' => 'doc', 'name' => 'x.bin', 'type' => 'application/octet-stream', 'content' => 'abc'],
        ]);

        $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
        $this->assertSame([], glob($dir . '/*'));
        rmdir($dir);
    }

    public function test_tampered_file_blocks_are_refused_before_the_action(): void
    {
        $login = $this->login();
        $sealed = \Sealcomms\Client\RequestSealer::seal($login['binding'], self::NOW, 'POST', '/api/v1/upload', '', ['title' => 'x'], null, [
            'f0' => new \Sealcomms\Envelope\FileManifestEntry('doc', 'x.bin', 'application/octet-stream', 3, random_bytes(16)),
        ]);
        $response = $this->send('POST', '/api/v1/upload', [
            'authorization' => 'Bearer ' . $login['token'],
            'content-type' => 'multipart/form-data; boundary=x',
        ], null, [], ['request' => $sealed->payload], ['f0' => \Illuminate\Http\UploadedFile::fake()->createWithContent('f0', random_bytes(20))]);

        $response->assertStatus(400);
        $this->assertSame('file_invalid', self::errorCode($response));
        $this->assertContains('file_invalid', $this->incidentTypes());
    }

    public function test_uploads_refused_by_php_limits_are_payload_too_large(): void
    {
        $login = $this->login();
        $sealed = \Sealcomms\Client\RequestSealer::seal($login['binding'], self::NOW, 'POST', '/api/v1/upload', '', ['title' => 'x'], null, [
            'f0' => new \Sealcomms\Envelope\FileManifestEntry('doc', 'big.bin', 'application/octet-stream', 3, random_bytes(16)),
        ]);
        $path = tempnam($this->scratch, 'part');
        $response = $this->send('POST', '/api/v1/upload', [
            'authorization' => 'Bearer ' . $login['token'],
            'content-type' => 'multipart/form-data; boundary=x',
        ], null, [], ['request' => $sealed->payload], ['f0' => new \Illuminate\Http\UploadedFile($path, 'f0', null, UPLOAD_ERR_INI_SIZE, true)]);

        $response->assertStatus(413);
        $this->assertSame('payload_too_large', self::errorCode($response));
        $this->assertNotContains('file_invalid', $this->incidentTypes());
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_raw_sealed_body_replaces_the_request_body(): void
    {
        $login = $this->login();
        $content = random_bytes(140000);
        $result = $this->rawUpload($login['token'], $login['binding'], 'PUT', '/api/v1/raw', $content, ['kind' => ' image ']);

        $opened = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(['sha256' => hash('sha256', $content), 'length' => 140000, 'type' => 'application/octet-stream', 'input' => ['kind' => 'image']], $opened['data']);
    }

    public function test_a_raw_json_typed_body_is_never_parsed(): void
    {
        $login = $this->login();
        $content = '{"title":"from body"}';
        $result = $this->rawUpload($login['token'], $login['binding'], 'PUT', '/api/v1/raw', $content, ['kind' => 'doc'], 'application/json');

        $opened = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame('application/json', $opened['data']['type']);
        $this->assertSame(['kind' => 'doc'], $opened['data']['input']);
        $this->assertSame(hash('sha256', $content), $opened['data']['sha256']);
    }

    public function test_segmented_download_of_generated_content(): void
    {
        $this->reconfigure(['segment_mib' => '1']);
        $login = $this->login();
        $expected = TestRoutes::downloadContent();
        $plain = '';
        $etags = [];
        for ($segment = 0; $segment < 2; $segment++) {
            $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/download', null, [], null, $segment);
            $response = $result['response'];
            $response->assertStatus(200);
            $this->assertSame('application/octet-stream', $response->headers->get('content-type'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
            $this->assertNull($response->headers->get('content-disposition'));
            $envelope = $this->open($login['binding'], $result['sealed'], $response, $response->headers->get('x-sealcomms-envelope'));
            $file = $envelope['file'];
            $this->assertSame(['report.pdf', 'application/pdf', strlen($expected), $segment, 2, 1048576, $segment * 16], [
                $file['name'], $file['type'], $file['size'], $file['segment'], $file['segments'], $file['segment_size'], $file['first_block'],
            ]);
            $etags[] = $file['etag'];
            $prefix = Base64::decode($file['prefix']);
            $plain .= FileBlocks::open($response->getContent(), Kdf::fileKey($envelope['_minute_key'], $prefix), $prefix, $file['first_block'], 65536, null, $segment === 1);
        }
        $this->assertSame($expected, $plain);
        $this->assertSame($etags[0], $etags[1]);
        $this->assertSame(substr(hash('sha256', $expected), 0, 32), $etags[0]);

        $out = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/download', null, [], null, 2);
        $this->assertSame('segment_out_of_range', self::errorCode($out['response']));
    }

    public function test_binary_file_and_streamed_downloads(): void
    {
        $login = $this->login();
        foreach (['/api/v1/file' => ['hello.txt', 'hello file'], '/api/v1/stream' => ['stream.txt', 'streamed content']] as $path => [$name, $content]) {
            $result = $this->sealed($login['token'], $login['binding'], 'GET', $path);
            $response = $result['response'];
            $envelope = $this->open($login['binding'], $result['sealed'], $response, $response->headers->get('x-sealcomms-envelope'));
            $file = $envelope['file'];
            $this->assertSame($name, $file['name']);
            $this->assertSame(1, $file['segments']);
            $prefix = Base64::decode($file['prefix']);
            $this->assertSame($content, FileBlocks::open($response->getContent(), Kdf::fileKey($envelope['_minute_key'], $prefix), $prefix, 0, 65536, strlen($content), true));
        }
    }

    public function test_json_responses_are_never_downloads(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/notes');

        $this->assertNull($result['response']->headers->get('x-sealcomms-envelope'));
        $this->assertIsArray($this->open($login['binding'], $result['sealed'], $result['response'])['data']);
    }
}
