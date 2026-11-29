# Feedback on `sealcomms-v1` from the Laravel adapter

## Draft 1.4.2

1. **Empty `SEALCOMMS_ENABLED` in test runners.** PHPUnit 11 turns `value="false"` into an empty string, which 4.4 reads as ON. This is safe, but surprising.
   - *Implemented:* a one-time warning in the testing environment, plus README guidance to use `0`.
   - *Suggest:* a non-normative note in 4.4.

## Draft 1.4.1

1. **N5 pinning for PHP libraries.** Composer applies commit references only in the root package. An adapter cannot enforce the core SHA for its users; it can only document the pin.
   - *Suggest:* word N5 for PHP as "applications pin both packages by SHA".
2. **R3 scope.** The guard is applied to every request under the mount point. The mount point is the "API prefix" here, and the endpoint routes live under it too.
3. **Unmatched protected paths (F3).** A request under the mount point that matches no host route has no host status the client can expect.
   - *Implemented:* the 404 (or maintenance 503) is sealed for a valid sealed request. Otherwise the request gets the mechanism error its carrier deserves.
   - *Suggest:* a sentence in 5.6/7.1 saying that hosts seal or refuse such answers like any protected route, so clients never see a non-mechanism clear body.

## Draft 1.4.0

1. **N4 and host refusals before the confirm step.** "Absence of the confirmed attribute refuses the request" would turn a host refusal produced before the confirm step (CSRF 419, an auth 401, a throttle 429 ordered before it) into `missing_key`. Clients end the session on `missing_key`.
   - *Implemented:* a session request is refused when:
     - its route lacks the confirm step (checked before the action);
     - it was explicitly not confirmed;
     - it comes back unconfirmed with a success status.
   - *Implemented:* unconfirmed host errors (>= 400) are sealed as they are. The action cannot have run, because the confirm step precedes it.
   - *Suggest:* state this reading.

2. **Errors outside the mechanism (5.6).** Maintenance mode, unknown paths and global middleware answer before any key is known, so they cannot be sealed.
   - *Implemented:* on protected paths their body is replaced by a bare status message with `no-store`.
   - *Suggest:* a sentence saying that host errors outside the sealed pipeline must not carry content, such as debug output.

3. **`published_exclusions` and the mount path (4.5).** The coverage check compares patterns literally, so both lists must use the same base. The client's lists are relative to its `apiBase`.
   - *Suggest:* say that `published_exclusions` is relative to the mount point, like `excluded_routes`. The vector server has no mount point.


## Draft 1.3.0

1. **Confirmation when no user is authenticated (NOTES 2.2, M5).** `confirm()` compares the authenticated session with the resolved one. On a protected route without host authentication (no `auth:` middleware), nothing is authenticated.
   - *Implemented:* the request is confirmed. The binding alone authorizes the exchange, and the action sees no user.
   - *Suggest:* state whether a protected route must be authenticated by the host. The alternative reading refuses every unauthenticated protected route.

2. **Identity of non-Redis stores (4.5).** The dedication rule is written for Redis (host, port, database, user).
   - *Implemented:* the adapter compares the identities of database-backed cache, session and queue stores as connection name plus table. Other drivers are compared by driver and store name.
   - *Implemented:* the eviction policy is reported as `noeviction` for database, file and array stores, and as an evicting policy for memcached.
   - *Suggest:* a sentence covering non-Redis stores.

3. **Default index of the dedicated connection.** When the application has not defined the connection, the adapter picks database `3`, which differs from Laravel's `default` (0) and `cache` (1).
   - *Suggest:* a non-normative note that a dedicated index on a shared server satisfies 13.4 only if the server's eviction policy is `noeviction` for the whole instance, because `maxmemory-policy` is global.

4. **Incident state on several hosts (12.2).** A per-host state directory keeps raise and clear once per host, not once per fleet.
   - *Suggest:* say whether "once" is per process, per host or per deployment.

5. **Points still open from 1.2.** Point 1 (mount point) is unchanged. Points 2, 4, 5 and 6 are unchanged as well. Point 7 (etag) is resolved by 1.3.

## Draft 1.2.0

1. **Mount point.** Endpoint paths are relative to the API mount point, but no variable names it.
   - *Implemented:* `SEALCOMMS_MOUNT_PATH` (default `/api`).
2. **Re-normalizing the query (7.6).** Re-running the framework normalizer also re-cleans the query string. This is harmless because the step is idempotent and the route binding has already compared the raw query.
   - *Suggest:* allow it explicitly.
3. **`missing_key` before carrier errors (7.1).** This is confirmed by the ordering in 1.3.
4. **Rate-limit windows.** It is not said whether the window is aligned to the clock or starts at the first hit.
   - *Implemented:* Laravel's `RateLimiter` starts it at the first hit, when `rate_limit_store` is set.
5. **Cookie sessions.** The binding is attached after the session id is regenerated (see the README example).
6. **Lifetime of decrypted uploads (9.3).** They are deleted at the end of the request, so hosts must copy them before queueing work on them.
7. **Etag for local files.** Resolved in 1.3 (14).
