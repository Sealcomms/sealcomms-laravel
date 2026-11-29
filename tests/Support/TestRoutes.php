<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Router;
use Sealcomms\Laravel\Facades\Sealcomms;

/**
 * Host application routes used by the feature tests, mounted under /api like routes/api.php.
 */
final class TestRoutes
{
    public const DOWNLOAD_SIZE = 1572864 + 1000;

    /** Number of times an action with a side effect ran. */
    public static int $actions = 0;

    public static function register(Router $router): void
    {
        $router->prefix('api')->group(function (Router $router): void {
            // Routes of the "api" middleware group, which the adapter seals at group level.
            $router->middleware('api')->group(function (Router $router): void {
                $router->middleware('auth:sanctum')->post('/v1/grouped/counter', function () {
                    self::$actions++;

                    return ['actions' => self::$actions];
                });
            });

            // A sealed session route that forgot the confirm step (N4: refused, fail closed).
            $router->middleware(['sealcomms', 'auth:sanctum'])->post('/v1/unconfirmed/counter', function () {
                self::$actions++;

                return ['actions' => self::$actions];
            });

            $router->sealcomms()->group(function (Router $router): void {
                $router->get('/v1/public/ping', fn () => ['pong' => true]);
                $router->get('/v1/public/ip', fn (Request $r) => ['ip' => $r->ip(), 'secure' => $r->isSecure(), 'host' => $r->getHost()]);
                $router->post('/v1/hooks/incoming', fn (Request $r) => ['received' => $r->all()])->name('webhooks.incoming');
                $router->post('/v1/auth/login', function (Request $request) {
                    $user = User::query()->firstOrCreate(['email' => (string) $request->input('email')], [
                        'name' => 'Test user',
                        'password' => 'x',
                    ]);
                    $token = $user->createToken('web');
                    $attached = Sealcomms::attach($request, $token);

                    return ['token' => $token->plainTextToken, 'attached' => $attached, 'input' => $request->all()];
                });
                $router->post('/v1/auth/password-reset', fn (Request $request) => [
                    'input' => $request->all(),
                    'sealed' => Sealcomms::isSealed($request),
                ])->name('password.reset');

                $router->middleware('auth:sanctum')->group(function (Router $router): void {
                    $router->post('/v1/auth/logout', function (Request $request) {
                        $token = $request->user()->currentAccessToken();
                        Sealcomms::detach($token);
                        $token->delete();

                        return response()->noContent();
                    });
                    $router->get('/v1/notes', fn (Request $request) => [
                        'query' => $request->query(),
                        'user' => $request->user()->getKey(),
                        'session' => Sealcomms::sessionId($request),
                    ]);
                    $router->post('/v1/notes', fn (Request $request) => [
                        'input' => $request->all(),
                        'title_is_null' => $request->input('title') === null,
                        'content' => json_decode($request->getContent(), true),
                    ]);
                    $router->delete('/v1/notes/{id}', fn (Request $request, string $id) => ['id' => $id, 'input' => $request->all()]);
                    $router->post('/v1/validate', fn (Request $request) => $request->validate(['title' => 'required']));
                    $router->get('/v1/empty', fn () => response()->noContent());
                    $router->get('/v1/counter', function () {
                        self::$actions++;

                        return ['actions' => self::$actions];
                    });
                    $router->post('/v1/counter', function () {
                        self::$actions++;

                        return ['actions' => self::$actions];
                    });
                    $router->post('/v1/redirect', fn () => redirect('/api/v1/notes/7', 303)->header('x-internal', 'kept'));
                    $router->post('/v1/upload', function (Request $request) {
                        $request->validate(['doc' => 'required|file', 'title' => 'required']);
                        $describe = static fn (UploadedFile $f): array => [
                            'name' => $f->getClientOriginalName(),
                            'type' => $f->getClientMimeType(),
                            'size' => $f->getSize(),
                            'sha256' => hash_file('sha256', $f->getRealPath()),
                            'valid' => $f->isValid(),
                        ];

                        return [
                            'input' => $request->except(['doc', 'attachments']),
                            'doc' => $describe($request->file('doc')),
                            'attachments' => array_map($describe, $request->file('attachments', [])),
                            'stored' => $request->file('doc')->storeAs('uploads', 'doc.bin', 'local') !== false,
                        ];
                    });
                    $router->put('/v1/raw', fn (Request $request) => [
                        'sha256' => hash('sha256', $request->getContent()),
                        'length' => strlen($request->getContent()),
                        'type' => $request->header('content-type'),
                        'input' => $request->all(),
                    ]);
                    $router->get('/v1/download', fn () => response(self::downloadContent(), 200, [
                        'content-type' => 'application/pdf',
                        'content-disposition' => 'attachment; filename="report.pdf"',
                    ]));
                    $router->get('/v1/file', function () {
                        $path = tempnam(sys_get_temp_dir(), 'sealcomms-test');
                        file_put_contents($path, 'hello file');

                        return response()->download($path, 'hello.txt', ['content-type' => 'text/plain']);
                    });
                    $router->get('/v1/stream', fn () => response()->streamDownload(function (): void {
                        echo 'streamed ';
                        echo 'content';
                    }, 'stream.txt', ['content-type' => 'text/plain']));
                    $router->get('/v1/etag/{kind}', fn (string $kind) => response('etag body', 200, [
                        'content-type' => 'text/plain',
                        'content-disposition' => 'attachment; filename="e.txt"',
                        'etag' => $kind === 'strong' ? '"v-42"' : 'W/"weak"',
                    ]));
                    $router->get('/v1/storage', fn () => Sealcomms::download('local', 'report.txt', 'report.txt'));
                    $router->get('/v1/sendfile', fn () => response('', 200, ['x-accel-redirect' => '/protected/file']));
                });
            });
        });
    }

    public static function downloadContent(): string
    {
        $out = '';
        for ($i = 0; $i < self::DOWNLOAD_SIZE; $i++) {
            $out .= chr(($i * 31 + 7) & 0xff);
        }

        return $out;
    }
}
