<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http;

use Closure;
use Illuminate\Http\Request;
use Nyholm\Psr7\Response as PsrResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sealcomms\Error\ErrorCode;
use Sealcomms\Error\SealcommsException;
use Sealcomms\Http\Attributes;
use Sealcomms\Laravel\Support\TempDirectory;
use Sealcomms\Protocol;
use Sealcomms\Server\OpenedRequest;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * PSR-15 handler given to the core middleware: applies the opened request to the Illuminate
 * request (decrypted input, uploads, attributes), re-runs input normalization, and runs the
 * rest of the Laravel pipeline.
 */
final class LaravelHandler implements RequestHandlerInterface
{
    /** Request attribute set by ConfirmSealcommsSession when the host session differs. */
    public const SESSION_NOT_CONFIRMED = 'sealcomms.laravel.session_not_confirmed';

    /** Positive confirmation set by ConfirmSealcommsSession (SPEC 1.4, N4: fail closed without it). */
    public const SESSION_CONFIRMED = 'sealcomms.laravel.session_confirmed';

    private const ATTRIBUTES = [Attributes::OPENED, Attributes::BINDING, Attributes::HANDSHAKE_ROUTE, Attributes::SESSION_ID, Attributes::BFF_CLIENT, Attributes::VIA_BFF];
    private const STRIPPED_HEADERS = [Protocol::HEADER_PROOF, Protocol::HEADER_NONCE, Protocol::HEADER_CLIENT, Protocol::HEADER_ROUTE, Protocol::HEADER_ROUTE_SIGNATURE];

    private ?Response $original = null;
    private ?ResponseInterface $marker = null;

    /**
     * @param list<string> $passwordFields
     */
    public function __construct(
        private readonly Request $request,
        private readonly Closure $next,
        private readonly RequestBridge $bridge,
        private readonly InputNormalizer $normalizer,
        private readonly array $passwordFields,
        private readonly ?TempDirectory $temp = null,
        private readonly bool $routeHasConfirmStep = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $opened = $request->getAttribute(Attributes::OPENED);
        if (!$opened instanceof OpenedRequest) {
            // Not a protected request (excluded, disabled, endpoint with another method): pass the response through untouched.
            $this->original = ($this->next)($this->request);
            $this->marker = new PsrResponse(204);

            return $this->marker;
        }

        $session = $opened->sessionId !== null;
        if ($session && !$this->routeHasConfirmStep) {
            // Fail closed: a session route must run the confirm step after host authentication.
            throw SealcommsException::of(ErrorCode::MissingKey, 'route without the confirm step');
        }
        $this->apply($request, $opened);
        $response = ($this->next)($this->request);
        // Fail closed: a session request must come back confirmed. A host refusal answered before the
        // confirm step (CSRF 419, auth 401, ...) is sealed as it is; any other unconfirmed answer is refused.
        $confirmed = $this->request->attributes->get(self::SESSION_CONFIRMED) === true;
        if ($this->request->attributes->get(self::SESSION_NOT_CONFIRMED) === true
            || ($session && !$confirmed && $response->getStatusCode() < 400)) {
            throw SealcommsException::of(ErrorCode::MissingKey, 'host session not confirmed');
        }

        return $this->bridge->toPsrResponse($response);
    }

    /**
     * The untouched Laravel response when the core passed the request through.
     */
    public function passedThrough(ResponseInterface $result): ?Response
    {
        return $this->marker !== null && $result === $this->marker ? $this->original : null;
    }

    private function apply(ServerRequestInterface $psr, OpenedRequest $opened): void
    {
        $request = $this->request;
        foreach (self::STRIPPED_HEADERS as $header) {
            $request->headers->remove($header);
        }
        foreach (self::ATTRIBUTES as $name) {
            $value = $psr->getAttribute($name);
            if ($value !== null) {
                $request->attributes->set($name, $value);
            }
        }

        $parsed = $psr->getParsedBody();
        $data = is_array($parsed) ? $parsed : [];
        $method = strtoupper($request->getMethod());
        $envelope = $opened->payload->envelope;

        if ($request->isJson()) {
            $bag = new InputBag($data);
            $request->setJson($bag);
            $request->request = $bag;
            $this->setContent($this->contents($psr));
        } elseif (array_key_exists('files', $envelope)) {
            $request->request->replace($data);
            $files = RequestBridge::toLaravelFiles($psr->getUploadedFiles());
            array_walk_recursive($files, fn ($file) => $this->temp?->track($file->getPathname()));
            $request->files = new FileBag($files);
            (fn () => $this->convertedFiles = null)->call($request);
        } elseif (array_key_exists('body', $envelope)) {
            $request->request->replace($data);
            $uri = $psr->getBody()->getMetadata('uri');
            if (is_string($uri) && is_file($uri)) {
                $this->temp?->track($uri);
            }
            $body = $psr->getBody()->detach();
            $this->setContent(is_resource($body) ? $body : '');
            $request->headers->set('content-length', $psr->getHeaderLine('content-length'));
            // The original media type (body.type); the body itself is never parsed, the form input is "data".
            $request->headers->set('content-type', $psr->getHeaderLine('content-type'));
            $request->setJson(new InputBag($data));
        } elseif ($method !== 'GET' && $method !== 'HEAD') {
            $request->request->replace($data);
        }

        $this->normalizer->normalize($request, $this->passwordFields);
    }

    /**
     * @param string|resource $content
     */
    private function setContent(mixed $content): void
    {
        (function ($content): void {
            $this->content = $content;
        })->call($this->request, $content);
    }

    private function contents(ServerRequestInterface $psr): string
    {
        $body = $psr->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $body->getContents();
    }
}
