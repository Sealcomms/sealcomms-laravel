<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Sealcomms\Client\RequestSealer;
use Sealcomms\Config\Config;
use Sealcomms\Laravel\Tests\TestCase;

/**
 * Laravel items of spec 1.4.1 (third review: R1, R3; incident state directory).
 */
final class ThirdReviewTest extends TestCase
{
    public function test_r1_a_form_urlencoded_body_arrives_as_normal_request_input(): void
    {
        $login = $this->login();
        $body = 'title=+Hello+&tags%5B%5D=a&tags%5B%5D=b&meta%5Bnote%5D=x&empty=';
        $sealed = RequestSealer::sealBody($login['binding'], self::NOW, 'POST', '/api/v1/notes', '', 'application/x-www-form-urlencoded', $body);
        $this->assertNull($sealed['wire'], 'form bodies travel as envelope data');

        $response = $this->sendSealed($sealed['sealed'], 'POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $data = $this->open($login['binding'], $sealed['sealed'], $response)['data'];

        $this->assertSame(['title' => 'Hello', 'tags' => ['a', 'b'], 'meta' => ['note' => 'x'], 'empty' => null], $data['input']);
        $this->assertTrue($data['title_is_null'] === false);
    }

    public function test_r1_untyped_json_is_data_and_text_is_a_raw_body(): void
    {
        $login = $this->login();
        $json = RequestSealer::sealBody($login['binding'], self::NOW, 'POST', '/api/v1/notes', '', null, '{"title":"j"}');
        $response = $this->sendSealed($json['sealed'], 'POST', '/api/v1/notes', ['authorization' => 'Bearer ' . $login['token']]);
        $this->assertSame(['title' => 'j'], $this->open($login['binding'], $json['sealed'], $response)['data']['input']);

        $text = RequestSealer::sealBody($login['binding'], self::NOW, 'PUT', '/api/v1/raw', '', 'text/plain; charset=utf-8', "line one\nline two");
        $this->assertNotNull($text['wire']);
        $response = $this->send('PUT', '/api/v1/raw', [
            'authorization' => 'Bearer ' . $login['token'],
            'x-sealcomms-proof' => $text['sealed']->payload,
            'content-type' => 'application/octet-stream',
        ], $text['wire']);
        $data = $this->open($login['binding'], $text['sealed'], $response)['data'];
        $this->assertSame(hash('sha256', "line one\nline two"), $data['sha256']);
        $this->assertSame('text/plain; charset=utf-8', $data['type']);
    }

    public function test_r1_a_form_body_with_names_outside_the_grammar_cannot_be_sealed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RequestSealer::sealBody(str_repeat('b', 32), self::NOW, 'POST', '/api/v1/notes', '', 'application/x-www-form-urlencoded', 'a.b=1');
    }

    public function test_r3_the_414_guard_is_scoped_to_the_api_mount_point(): void
    {
        $long = implode('/', array_fill(0, 70, 'a'));

        $this->send('GET', '/api/' . $long)->assertStatus(414);
        $outside = $this->send('GET', '/web/' . $long, ['accept' => 'application/json']);
        $outside->assertStatus(404);
        $this->assertNull($outside->headers->get('x-sealcomms-error'));
    }

    public function test_incident_state_keys_are_mapped_and_the_default_dir_is_explicit(): void
    {
        $config = $this->app->make(Config::class);
        $this->assertSame($this->scratch . '/incidents', $config->incidentStateDir);

        $this->reconfigure(['incident_state_dir' => null]);
        $this->assertSame(
            $this->app->storagePath('framework/sealcomms/incidents'),
            \Sealcomms\Laravel\SealcommsServiceProvider::incidentStateDir($this->app),
        );
    }

    public function test_spec_142_lists_are_relative_to_the_api_mount(): void
    {
        $config = $this->app->make(Config::class);
        $this->assertSame('/api', $config->mountPath);
        $this->assertTrue($config->excludedRoutes->matches('/v1/public/ping'));

        // Excluded relative to the mount: the public route stays in clear, a browser-absolute pattern matches nothing.
        $this->send('GET', '/api/v1/public/ping')->assertStatus(200)->assertExactJson(['pong' => true]);
        $this->reconfigure(['excluded_routes' => ['/api/v1/public/**']]);
        $this->assertSame('missing_key', self::errorCode($this->send('GET', '/api/v1/public/ping')));
    }

    public function test_spec_142_published_exclusions_are_always_checked_for_coverage(): void
    {
        $secret = \Sealcomms\Laravel\Tests\Support\Vectors::load('bff-route.json')['secrets']['web'];
        $this->reconfigure(['bff_clients' => [['web', $secret]], 'published_exclusions' => ['/v1/other/*']]);

        $this->assertSame('misconfigured', $this->details()->json('sealcomms.state'));
    }

    public function test_spec_142_endpoints_are_recognised_only_under_the_mount(): void
    {
        $this->send('GET', '/api/sealcomms/details')->assertStatus(200);
        $this->send('GET', '/sealcomms/details', ['accept' => 'application/json'])->assertStatus(404);
    }

    public function test_an_empty_enabled_flag_in_testing_warns_once_and_stays_on(): void
    {
        \Sealcomms\Laravel\SealcommsServiceProvider::resetWarnings();
        putenv('SEALCOMMS_ENABLED=');
        $_ENV['SEALCOMMS_ENABLED'] = $_SERVER['SEALCOMMS_ENABLED'] = '';
        try {
            $this->app['config']->set('sealcomms.enabled', '');
            \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->withArgs(static fn (string $m): bool => str_contains($m, 'value="0"'));
            $provider = new \Sealcomms\Laravel\SealcommsServiceProvider($this->app);
            $provider->boot();
            $provider->boot();
            $this->reconfigure(['enabled' => '']);
            $this->assertSame('secure', $this->details()->json('sealcomms.state'));

            $this->reconfigure(['enabled' => '0']);
            $this->assertSame('plain', $this->details()->json('sealcomms.state'));
        } finally {
            putenv('SEALCOMMS_ENABLED');
            unset($_ENV['SEALCOMMS_ENABLED'], $_SERVER['SEALCOMMS_ENABLED']);
        }
    }

    public function test_a_widened_incident_state_dir_owned_by_the_process_user_is_repaired(): void
    {
        if (!function_exists('posix_geteuid')) {
            $this->markTestSkipped('ext-posix is not loaded');
        }
        \Sealcomms\Laravel\SealcommsServiceProvider::resetWarnings();
        $dir = $this->scratch . '/widened';
        mkdir($dir, 0700);
        chmod($dir, 0775);
        $this->reconfigure(['incident_state_dir' => $dir]);
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->withArgs(static fn (string $m): bool => str_contains($m, 'was 0775; reset to 0700'));

        $this->app->make(\Sealcomms\Incident\IncidentStateStore::class);
        clearstatcache();
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));

        chmod($dir, 0775);
        $this->app->forgetInstance(\Sealcomms\Incident\IncidentStateStore::class);
        $this->app->make(\Sealcomms\Incident\IncidentStateStore::class);   // repaired again, logged once per process
        clearstatcache();
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4));
    }

    public function test_a_symlinked_incident_state_dir_is_not_repaired_and_fails_closed(): void
    {
        if (!function_exists('posix_geteuid')) {
            $this->markTestSkipped('ext-posix is not loaded');
        }
        $target = $this->scratch . '/real';
        mkdir($target, 0775);
        chmod($target, 0775);
        symlink($target, $this->scratch . '/link');

        $this->assertFalse(\Sealcomms\Laravel\SealcommsServiceProvider::repairIncidentStateDir($this->scratch . '/link'));
        $this->reconfigure(['incident_state_dir' => $this->scratch . '/link']);
        $this->expectException(\RuntimeException::class);
        new \Sealcomms\Incident\FileIncidentStateStore($this->scratch . '/link');
    }

    public function test_trust_owner_is_ignored_while_ext_posix_is_available(): void
    {
        $this->reconfigure(['incident_state_trust_owner' => 'true']);

        $this->assertSame(!function_exists('posix_geteuid'), \Sealcomms\Laravel\SealcommsServiceProvider::trustIncidentStateOwner($this->app));
        $this->assertSame(!function_exists('posix_geteuid'), $this->app->make(\Sealcomms\Config\Config::class)->incidentStateTrustOwner);
    }
}
