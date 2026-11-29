# Feedback on `sealcomms-v1` (SPEC draft 1.2.0) from the Laravel adapter

1. **Mount point.** 4.1 says endpoint paths are "relative to the API mount point", and route patterns are relative to the client's `apiBase`. No variable names the mount point.
   - *Implemented:* the adapter adds `SEALCOMMS_MOUNT_PATH` (default `/api`, the prefix of Laravel's `routes/api.php`).
   - *Suggest:* name the mount point in 4.1, so adapters do not each invent a variable.

2. **Re-normalizing the query (7.6).** Framework normalizers usually clean the query string too. 7.6 speaks of "decrypted input" only.
   - *Implemented:* re-running the framework normalizer also re-cleans the query. This is harmless because the step is idempotent, and the route binding has already compared the raw query.
   - *Suggest:* say explicitly that re-normalizing the query is allowed.

3. **Order of `missing_key` and carrier errors (7.1).** A plain body on a protected route without a session answers `401 missing_key`, not `400 plain_body`, because key resolution comes before carrier selection.
   - *Implemented:* the order of 7.1.
   - *Suggest:* add a sentence confirming this order, since the incident type then differs (`missing_key` instead of `plain_request`).

4. **Rate-limit windows (5.2, 5.3, 5.4).** "per 60 s window" does not say whether the window is aligned to the clock or starts at the first hit.
   - *Implemented:* Laravel's `RateLimiter` starts the window at the first hit.
   - *Suggest:* allow either explicitly.

5. **Cookie-session authentication.** 7.7 and NOTES 2.2 describe token sessions. With cookie sessions (Sanctum SPA mode, the `web` guard), the login regenerates the session id after authentication, so the session id seen by `attach` must be the regenerated one.
   - *Suggest:* add a note that the binding is attached after any session-fixation regeneration, and that it belongs to the server-side session store, not to a cookie.

6. **Lifetime of decrypted uploads (9.3 step 4).** Decrypted uploads are deleted "when the request ends". Hosts that hand uploads to queued jobs must therefore copy them first.
   - *Suggest:* a non-normative line in 9.3.

7. **Download etag for local files (9.5).** "Use the storage object's entity tag" leaves local files served from disk without an `ETag` unclear.
   - *Implemented:* SHA-256 of the content, the rule for generated content.
   - *Suggest:* allow an etag derived from stable file metadata (inode, size and mtime) as long as it is identical across segments.
