<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response as IlluminateResponse;
use Illuminate\Http\UploadedFile;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conversions between Illuminate/Symfony and PSR-7 messages around the core middleware.
 */
final class RequestBridge
{
    /** PSR-7 attribute holding the Illuminate request (used by the session binding). */
    public const LARAVEL_REQUEST = 'sealcomms.laravel.request';

    /** PSR-7 attribute holding the Laravel route name. */
    public const ROUTE_NAME = 'sealcomms.laravel.route_name';

    private readonly PsrHttpFactory $psr;

    public function __construct(public readonly Psr17Factory $factory = new Psr17Factory())
    {
        $this->psr = new PsrHttpFactory($factory, $factory, $factory, $factory);
    }

    public function toPsrRequest(Request $request): ServerRequestInterface
    {
        $psr = $this->psr->createRequest($request);
        // The scheme follows the raw connection, not Laravel's TrustProxies: the core applies its own proxy rule.
        $https = $request->server->get('HTTPS');
        $scheme = is_string($https) && $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';
        $psr = $psr->withUri($psr->getUri()->withScheme($scheme), true);

        return $psr
            ->withAttribute(self::LARAVEL_REQUEST, $request)
            ->withAttribute(self::ROUTE_NAME, $request->route()?->getName());
    }

    public function toPsrResponse(Response $response): ResponseInterface
    {
        return $this->psr->createResponse($response);
    }

    public function toLaravelResponse(ResponseInterface $response): IlluminateResponse
    {
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $out = new IlluminateResponse($body->getContents(), $response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            $out->headers->set($name, $values);
        }
        $reason = $response->getReasonPhrase();
        if ($reason !== '') {
            $out->setStatusCode($response->getStatusCode(), $reason);
        }

        return $out;
    }

    /**
     * Converts the core's decrypted PSR-7 uploads into Illuminate uploaded files.
     *
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    public static function toLaravelFiles(array $files): array
    {
        $out = [];
        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFileInterface) {
                $path = $file->getStream()->getMetadata('uri');
                if (!is_string($path) || !is_file($path)) {
                    continue;
                }
                $out[$key] = new UploadedFile(
                    $path,
                    $file->getClientFilename() ?? 'file',
                    $file->getClientMediaType(),
                    UPLOAD_ERR_OK,
                    true,
                );
            } elseif (is_array($file)) {
                $out[$key] = self::toLaravelFiles($file);
            }
        }

        return $out;
    }
}
