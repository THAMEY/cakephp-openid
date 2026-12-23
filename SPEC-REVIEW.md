# SPEC-REVIEW: cakephp-openid SPEC.md (draft 1, 2026-12-22)

Reviewer verdict: **NEEDS REVISION**

Reviewed against the current scaffold (`composer.json`, `src/OpenIdPlugin.php`, `src/Controller/AppController.php`)
and cross-checked with `../OpenCoins/SPEC.md` section 12.

## CRITICAL

1. **Missing dependencies in `composer.json`.** D3 requires `firebase/php-jwt` ^7 and the CakePHP HTTP
   client, D13 requires `cakephp/authentication` ^4.0 (the authenticators implement its interfaces), and
   D9/D12 ship plugin migrations (`cakephp/migrations`). None of `cakephp/authentication`,
   `firebase/php-jwt`, `cakephp/migrations` are in `require`. The plugin cannot work as specified
   without them.
2. **Namespace inconsistency between spec and scaffold.** D2 says namespace `Thamey\OpenId`, plugin
   `Thamey/OpenId`, but the scaffold code is `namespace OpenId;` (no vendor prefix at all) and the
   composer autoload is `Thamey\Openid\`. Roadmap step 1 only mentions the `Openid` vs `OpenId` casing,
   not the missing `Thamey\` prefix in `src/`. As scaffolded, the plugin registers as `OpenId`, so the
   load strings in section 8 (`Thamey/OpenId.OpenIdSession`) would fail.
3. **Parallel logins contradict the state storage.** Section 6.1 stores a single `state`, `nonce`,
   verifier and target in the session, but the validation rules say "Several parallel logins (tabs)
   work". A single slot is overwritten by a second tab. The session must hold a map keyed by `state`
   (state → nonce, verifier, target, expiry), consumed on callback.

## MAJOR

4. **Revocation enforcement data is unspecified.** Section 6.3 has `OpenIdSessionAuthenticator` compare
   the session's `iss`, `sub`, `sid` and login time with the revocation table, but nowhere does the spec
   say what the identifier puts into the identity/session. It must state that the identity (or a separate
   session key) carries `iss`, `sub`, `sid` and the login time (`iat`), otherwise the session
   authenticator has nothing to compare.
5. **Revocation table has no indexes.** Section 3 promises "one indexed revocation query per
   authenticated request", but section 7 defines only the unique `(issuer, jti)`. Add indexes on
   `(issuer, subject)` and `(issuer, sid)` (plus `revoked_at`/`expires_at` for the purge).
6. **Purge mechanism for expired revocations is unspecified.** "Kept longer than the longest session
   lifetime and then purged" — by what? A console command, a cron, on-request cleanup?
7. **PHPUnit constraint incompatible with CakePHP 5.4.** `require-dev` allows `^10.5 || ^11.1`, but the
   `Cake\Test\` autoload-dev maps to `vendor/cakephp/cakephp/tests/`, which needs the same PHPUnit range
   as the app (`^11.5.3 || ^12.1.3 || ^13.0`).
8. **Scaffold route path differs from the spec.** `OpenIdPlugin::routes()` uses `/open-id`; sections 5,
   8 and the roadmap use `/openid`. Align the scaffold default with `routes.path => '/openid'`.
9. **`redirect` validation has no owner.** Section 5 says targets must be local paths, but it is not
   specified where this is enforced (controller, `AuthorizationRequest`, or the service's
   `getLoginRedirect()`).
10. **RP-initiated logout `state` is unverifiable.** Section 6.3 sends `state` to
    `end_session_endpoint`, but there is no post-logout callback route to check it — `logoutRedirect`
    is a static page. Either drop `state` or add a route that validates it.
11. **Auto-create with unverified e-mail is undefined.** Section 6.2 requires `email_verified: true`
    only for `linkByEmail`; it says nothing about `autoCreate` with an unverified address.
12. **Auto-created users and other NOT NULL columns.** Section 7 mentions only the password column;
    OpenCoins also requires `username` (see OpenCoins SPEC section 12). Generalize: `userMapper` must be
    able to fill every required column, not just `password`.

## MINOR

13. `userMapper` callable signature is unspecified (entity, claims, provider config? return value?).
14. The `OpenId.beforeSave` event does not say on which object it is dispatched (identifier? users table?).
15. JWKS reload on unknown `kid` is "rate limited" — the mechanism (cache key TTL?) is unspecified.
16. D7 says configuration is "shaped for more" providers, but the selection mechanism (match the
    callback `iss` to a provider entry) is not described.
17. `failureRedirect` shows "a generic message", but the controller does not extend `AppController`,
    so there is no Flash component — how is the message rendered (query param?)?
18. Local logout when the session has no ID token (parallel form login) is unspecified.
19. Front-channel logout is not listed in the section 11 non-goals.
20. `linkByEmail` case-insensitivity depends on the database collation — worth a note.
21. `at_hash` validation is neither implemented nor listed as a non-goal.
22. Discovery failure handling and metadata cache stampede protection are unspecified.
23. Test plan (D14) does not list coverage for revocation enforcement, provisioning edge cases or
    RP-initiated logout.
24. `ext-openssl` is needed for RS256 verification but not declared (only `ext-json` is).

## Clarification questions

- Where exactly is `redirect` validated, and by which component?
- What exactly does the identifier store in the session identity for revocation enforcement (finding 4)?
- How should parallel logins work given the single state slot (finding 3)?
- What purges expired revocations, and when (finding 6)?
- Should `autoCreate` be allowed with `email_verified: false` (finding 11)?
- How is the optional users-table migration run (source name, command), given it is kept in a separate
  source (section 7)?

## Positive notes

- CSRF exemption for the back-channel route is called out (section 5).
- URLs are never derived from the `Host` header (section 3) — matches OpenCoins' `HostHeaderMiddleware`.
- Generic failure messages and log entries without tokens/secrets (section 6.1) are good.
- `UserInfo.sub` must equal the ID token `sub` (section 6.1).
- The `vendor` symlink and scaffold `AppController` removal are already on the roadmap (step 1).
