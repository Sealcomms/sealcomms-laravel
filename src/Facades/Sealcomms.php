<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool attach(\Illuminate\Http\Request $request, mixed $session)
 * @method static void detach(mixed $session)
 * @method static string|null binding(\Illuminate\Http\Request $request)
 * @method static \Sealcomms\Server\OpenedRequest|null opened(\Illuminate\Http\Request $request)
 * @method static bool isSealed(\Illuminate\Http\Request $request)
 * @method static string|null bffClient(\Illuminate\Http\Request $request)
 * @method static string|null sessionId(\Illuminate\Http\Request $request)
 * @method static \Symfony\Component\HttpFoundation\StreamedResponse download(\Illuminate\Filesystem\FilesystemAdapter|string $disk, string $path, ?string $name = null, array $headers = [])
 * @method static \Sealcomms\Config\TransportState state()
 * @method static bool enabled()
 * @method static \Sealcomms\Config\Config config()
 * @method static \Sealcomms\Server\SealcommsServer server()
 * @method static \Sealcomms\Laravel\Contracts\SessionBinding sessions()
 *
 * @see \Sealcomms\Laravel\Sealcomms
 */
final class Sealcomms extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Sealcomms\Laravel\Sealcomms::class;
    }
}
