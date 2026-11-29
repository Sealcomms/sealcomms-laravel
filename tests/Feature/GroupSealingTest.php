<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Sealcomms\Laravel\Http\Middleware\ConfirmSealcommsSession;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\Support\ThrowsTokenMismatch;
use Sealcomms\Laravel\Tests\TestCase;

/**
 * Group-level sealing (1.3 e2e N3): responses of the api group's own middleware are sealed, and
 * errors outside the sealcomms middleware never carry debug details in clear.
 */
final class GroupSealingTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.debug', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::for('sealed-test', static fn () => Limit::perMinute(2));
        $kernel = $this->app->make(Kernel::class);
        $groups = $kernel->getMiddlewareGroups();
        // As statefulApi() does: group middleware between sealcomms (first) and confirm (last).
        array_splice($groups['api'], 1, 0, [ThrowsTokenMismatch::class, 'throttle:sealed-test']);
        $kernel->setMiddlewareGroups($groups);
    }

    public function test_the_api_group_runs_sealcomms_first_and_confirm_after_auth(): void
    {
        $route = $this->app['router']->getRoutes()->getByAction('Closure') ?? null;
        $stack = app(\Sealcomms\Laravel\Http\SealedRoutes::class)->middleware(
            collect($this->app['router']->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/v1/grouped/counter'),
        );
        $this->assertSame(SealcommsMiddleware::class, $stack[0]);
        $auth = array_search(\Illuminate\Auth\Middleware\Authenticate::class, $stack, true);
        $this->assertNotFalse($auth);
        $this->assertGreaterThan($auth, array_search(ConfirmSealcommsSession::class, $stack, true));
    }

    public function test_group_routes_are_sealed_and_confirmed(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/grouped/counter', ['x' => 1]);

        $this->assertSame(200, $this->open($login['binding'], $result['sealed'], $result['response'])['status']);
        $this->assertSame(1, TestRoutes::$actions);
    }

    public function test_a_csrf_refusal_of_the_group_is_sealed_without_leaking(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/grouped/counter', ['x' => 1], ['x-test-csrf' => '1']);

        $envelope = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(419, $envelope['status']);
        $this->assertStringNotContainsString('ThrowsTokenMismatch', (string) $result['response']->getContent());
        $this->assertStringNotContainsString('CSRF', (string) $result['response']->getContent());
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_a_throttle_refusal_of_the_group_is_sealed(): void
    {
        $login = $this->login();
        $statuses = [];
        for ($i = 0; $i < 3; $i++) {
            $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/grouped/counter', ['x' => $i]);
            $statuses[] = $this->open($login['binding'], $result['sealed'], $result['response'])['status'];
        }

        $this->assertSame([200, 200, 429], $statuses);
        $this->assertSame(2, TestRoutes::$actions);
    }

    public function test_an_unmatched_protected_path_answers_a_mechanism_error_without_debug_details(): void
    {
        $response = $this->send('GET', '/api/v1/does-not-exist', ['accept' => 'application/json']);

        $response->assertStatus(401);
        $this->assertSame('missing_key', self::errorCode($response));
        $this->assertStringNotContainsString('exception', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('cache-control'));
    }

    public function test_f3_a_sealed_request_to_an_unmatched_protected_path_gets_a_sealed_404(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'GET', '/api/v1/files/1%2F..%2F2');

        $envelope = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(404, $envelope['status']);
        $this->assertSame(['message' => 'Not Found'], $envelope['data']);
        $this->assertStringNotContainsString('NotFoundHttpException', (string) $result['response']->getContent());
    }

    public function test_f3_an_unsealed_request_to_an_unmatched_path_with_a_token_is_classifiable(): void
    {
        $login = $this->login();
        $response = $this->send('GET', '/api/v1/nowhere', ['authorization' => 'Bearer ' . $login['token']]);

        $response->assertStatus(400);
        $this->assertSame('missing_proof', self::errorCode($response));
    }

    public function test_errors_outside_the_mount_path_are_left_to_the_application(): void
    {
        $response = $this->send('GET', '/web/does-not-exist', ['accept' => 'application/json']);

        $response->assertStatus(404);
        $this->assertArrayHasKey('exception', $response->json());
    }

    public function test_incident_state_can_be_cleared(): void
    {
        file_put_contents($this->app->make(\Sealcomms\Incident\IncidentStateStore::class) ? $this->scratch . '/incidents/x' : '', '1');
        Artisan::call('sealcomms:incidents:clear');

        $this->assertStringContainsString('1 incident state file(s) cleared', Artisan::output());
        $this->assertFileDoesNotExist($this->scratch . '/incidents/x');
    }
}
