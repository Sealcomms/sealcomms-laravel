# Feedback on `sealcomms-php` from the Laravel adapter

None of these points blocked the adapter. Each one has a workaround in this package. The proposals would let adapters drop that glue.

1. **Input normalizer without the request (7.6).** `Server\InputNormalizer::normalize(mixed $input, array $passwordFields)` gets only the data. Laravel's `TrimStrings` and `ConvertEmptyStringsToNull` work on a request, and their skip callbacks inspect it, so they cannot run behind this signature.
   - *Workaround:* the adapter gives the core `NullInputNormalizer`. It then runs the middleware on the real Illuminate request after the decrypted input has been applied, and restores the `password_fields` afterwards.
   - *Proposal:* add an optional `?ServerRequestInterface $request` argument, or an option to skip normalization in the middleware and leave it to the handler. In both cases, document that `password_fields` must be restored by the adapter.

2. **No marker for "passed through untouched".** The handler cannot tell a protected request from an excluded or disabled one, or from an endpoint called with another method, except by the absence of `Attributes::OPENED`. Adapters need that distinction so they never convert, and never buffer, responses that are not sealed, such as streamed responses.
   - *Workaround:* the adapter checks for `OPENED`. It also has a fast path that skips the PSR-7 conversion for disabled and excluded routes, which duplicates the mount and exclusion matching.
   - *Proposal:* a public `SealcommsMiddleware::isProtected(ServerRequestInterface): bool`, or an attribute set on every request, and a public `appPath()` helper.

3. **Carrier kind is not exposed.** The handler has to rebuild the Illuminate request: JSON bag, form bag, files or raw body. It infers the carrier from the content type and from the `files`/`body` envelope keys.
   - *Proposal:* add `OpenedRequest::$carrier`, holding a `Carrier::*` value.

4. **Download source from a file.** `DefaultFileResponseInspector` only sees a PSR-7 stream. For a `BinaryFileResponse` without an `ETag`, every segment request hashes the whole file to compute the stable etag.
   - *Proposal:* add a `FileDownloadSource(path, name, type, etag?)` and let `FileResponseInspector` receive a host hint, so an adapter can derive the etag from file metadata or storage. The adapter keeps the default for now and documents sending an `ETag` header.

5. **HealthCheck extension.** Adapters want to add their own items to the report, such as the Sanctum binding column check.
   - *Workaround:* the adapter takes `HealthReport::$items` and renders them itself.
   - *Proposal:* `HealthCheck::run(HealthItem ...$extra)`, or an `extraItems` callback.

6. **`SealcommsServer::state()` is memoized for the process.** This is fine for requests. A long-running `sealcomms:watch` cannot notice a store that was absent at boot and became available later.
   - *Proposal:* add a `refreshState()` method, or document that the state is per process.

7. **`production_disable_attempt` once per process.** Under PHP-FPM this means once per request, as noted in the core's own SPEC-FEEDBACK. Under Octane it is once per worker. The adapter keeps the core behaviour.

8. **Clock injection for Laravel.** This is not an issue, only a note. The adapter binds the core clock under the container key `sealcomms.clock` rather than `Psr\Clock\ClockInterface`, to avoid colliding with an application binding.
