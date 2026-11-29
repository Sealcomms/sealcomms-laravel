# Feedback on `sealcomms-php` from the Laravel adapter

## Spec 1.3 update (core 1.0.x-dev at `4d49d42`)

None of these points blocked the adapter. Each one has a workaround in place.

1. **No branch alias in the core `composer.json`.** The adapter now requires `santosalan/sealcomms-php: ^1.0@dev` instead of `dev-main`, so apps are not forced onto a branch constraint once the core is tagged. Until then the core resolves only as `dev-main`:
   - `path` repositories work around it with the `versions` option;
   - `vcs` installs need an inline alias, `"dev-main as 1.0.x-dev"`.

   *Proposal:* add `"extra": {"branch-alias": {"dev-main": "1.0.x-dev"}}` to the core.

2. **`RedisNonceStore` needs a connected client at construction.** phpredis connects when Laravel creates the client. An unreachable Redis at boot would therefore look like a missing store, which is `misconfigured`, instead of `503 replay_store_unavailable`.
   - *Workaround:* the adapter's `LazyNonceStore` creates the core store on first use and maps creation failures to `NonceStoreException`.
   - *Proposal:* accept a client factory, or document the behaviour.

3. **Eviction policy read per request.** `Config::problems()` calls `evictionPolicy()` in production. Under PHP-FPM every request builds a new server, so every request pays one `CONFIG GET` round trip, as the core's SPEC-FEEDBACK point 5 already notes.
   - *Status:* the adapter keeps the per-instance cache.
   - *Proposal:* add an optional PSR-16 cache for the policy, or a TTL, so adapters can keep it across requests.

4. **`ConfirmSessionMiddleware` is PSR-15 only.** In Laravel, host authentication runs inside the route pipeline, which converts exceptions into responses before the core can see them. A thrown `missing_key` never reaches the core's error responder.
   - *Workaround:* the adapter's `sealcomms.confirm` middleware marks the request and short-circuits the pipeline. `LaravelHandler` then throws `missing_key` back into the core.
   - *Proposal:* a public `SealcommsServer::refuse(SealcommsException, IncidentContext): PlainResponse`, so framework-side middleware can answer with the clear error body and the incident directly.

5. **Earlier points still open.** Points 1–5 of the previous round remain open:
   - an input normalizer that receives the request;
   - a pass-through marker;
   - the carrier kind;
   - extra health check items;
   - a memoized state.

   The download point is addressed by 1.3: etags now come from metadata.

## Previous round (spec 1.2)

1. **Input normalizer without the request (7.6).** `InputNormalizer::normalize()` gets only the data, so Laravel's `TrimStrings` and `ConvertEmptyStringsToNull`, and their skip callbacks, cannot run behind it.
   - *Workaround:* the adapter gives the core `NullInputNormalizer` and normalizes on the real Illuminate request, restoring `password_fields` afterwards.
   - *Proposal:* add an optional request argument.

2. **No marker for "passed through untouched".** The handler infers it from the absence of `Attributes::OPENED`.
   - *Proposal:* `SealcommsMiddleware::isProtected()` and a public `appPath()`.

3. **Carrier kind is not exposed.** The handler infers it from the content type and from the `files`/`body` envelope keys.
   - *Proposal:* `OpenedRequest::$carrier`.

4. **HealthCheck extension.** The adapter renders `HealthReport::$items` plus its own items.
   - *Proposal:* `HealthCheck::run(HealthItem ...$extra)`.

5. **`SealcommsServer::state()` is memoized for the process.**
   - *Proposal:* add `refreshState()`, or document it.
