<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Sealcomms\Laravel\Http\Middleware\SealcommsMiddleware;
use Sealcomms\Laravel\Http\SealedRoutes;
use Sealcomms\Laravel\Tests\Support\AlwaysTokenMismatch;
use Sealcomms\Laravel\Tests\Support\TestRoutes;
use Sealcomms\Laravel\Tests\TestCase;

/**
 * F2: with Sanctum statefulApi(), the app's prepend puts EnsureFrontendRequestsAreStateful ahead of
 * sealcomms in the api group; the priority list must still run sealcomms first so the CSRF 419 is sealed.
 */
final class StatefulApiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.debug', true);
        $app['config']->set('sanctum.stateful', ['app.example.test']);
        // Stands for Laravel's CSRF validation, which is skipped while running unit tests.
        $app['config']->set('sanctum.middleware.validate_csrf_token', AlwaysTokenMismatch::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $kernel = $this->app->make(Kernel::class);
        $groups = $kernel->getMiddlewareGroups();
        array_unshift($groups['api'], EnsureFrontendRequestsAreStateful::class);   // as $middleware->statefulApi() after the adapter
        $kernel->setMiddlewareGroups($groups);
    }

    public function test_sealcomms_runs_before_the_stateful_frontend_middleware(): void
    {
        $route = collect($this->app['router']->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/v1/grouped/counter');
        $groups = $this->app->make(Kernel::class)->getMiddlewareGroups();
        $this->assertSame(EnsureFrontendRequestsAreStateful::class, $groups['api'][0], 'the app prepended it first');

        $stack = $this->app->make(SealedRoutes::class)->middleware($route);
        $this->assertLessThan(
            array_search(EnsureFrontendRequestsAreStateful::class, $stack, true),
            array_search(SealcommsMiddleware::class, $stack, true),
        );
    }

    public function test_a_stateful_csrf_refusal_is_sealed(): void
    {
        $login = $this->login();
        $result = $this->sealed($login['token'], $login['binding'], 'POST', '/api/v1/grouped/counter', ['x' => 1], [
            'origin' => 'https://app.example.test',
            'referer' => 'https://app.example.test/notes',
        ]);

        $envelope = $this->open($login['binding'], $result['sealed'], $result['response']);
        $this->assertSame(419, $envelope['status']);
        // Sealed by the route pipeline itself (the application's own 419 body), not by the outer guard.
        $this->assertStringContainsString('CSRF token mismatch', (string) $envelope['data']['message']);
        $this->assertStringNotContainsString('AlwaysTokenMismatch', (string) $result['response']->getContent());
        $this->assertSame(0, TestRoutes::$actions);
    }

    public function test_check_reports_no_middleware_before_sealcomms(): void
    {
        $this->artisan('sealcomms:check')->doesntExpectOutputToContain('runs before sealcomms');
    }

    public function test_check_warns_about_middleware_that_answer_before_sealcomms(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $groups = $kernel->getMiddlewareGroups();
        array_unshift($groups['api'], \Sealcomms\Laravel\Tests\Support\ThrowsTokenMismatch::class);
        $kernel->setMiddlewareGroups($groups);

        $this->artisan('sealcomms:check')->expectsOutputToContain('ThrowsTokenMismatch runs before sealcomms');
    }
}
