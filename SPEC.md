# cakephp-openid: OpenID Connect authenticator plugin for CakePHP 5

Status: draft 2 (2026-12-23). Implemented; the manual test against Pocket ID (and its test app, D17) is open.

## 1. Summary

A plugin for [`cakephp/authentication`](https://book.cakephp.org/authentication/4/) 4.x that logs users
in at an external OpenID Provider (OP). It acts only as a client (Relying Party) and provides no OpenID
service. It uses the authorization code flow with PKCE and is configured through a CakePHP configuration
array. The reference OP is Pocket ID 3 at `https://id.thamey.de`.

## 2. Decisions

| # | Topic | Decision |
|---|-------|----------|
| D1 | Earlier implementation (`../OpenID`) | Ignored, designed from scratch |
| D2 | Namespace | `Thamey\OpenId`, plugin name `Thamey/OpenId`, package `thamey/cakephp-openid` |
| D3 | Protocol | Own flow logic, `firebase/php-jwt` ^7 and the CakePHP HTTP client |
| D4 | User lookup | Issuer and subject columns on the app's users table |
| D5 | Provisioning | Auto-create, link by verified e-mail, update on login, each configurable |
| D6 | Groups and roles | No built-in mapping; callback/event, the app decides |
| D7 | Providers | One (`default`) in version 1; configuration shaped for more |
| D8 | Logout | Local, RP-initiated and back-channel |
| D9 | Revocation store | Plugin database table with migration |
| D10 | Endpoints | Plugin controller and routes, paths configurable |
| D11 | Tokens | Access and refresh tokens are discarded; only the ID token is kept (logout hint) |
| D12 | Users table columns | Optional migration shipped by the plugin |
| D13 | Platform | PHP 8.3+, CakePHP ^5.1, authentication ^4.0 |
| D14 | Tests | Mocked OP in automated tests, manual end-to-end test against Pocket ID |
| D15 | License | MIT |
| D16 | Provisioning defaults | `autoCreate` on, `linkByEmail` off, `updateOnLogin` on |
| D17 | Test app | New minimal CakePHP app next to the plugin, `http://localhost:8765` |
| D18 | Maximum OpenID session age | 8 hours, absolute, configurable |
| D19 | Callback while already logged in | Rejected; the current identity is kept |
| D20 | Auto-create with unverified e-mail | Refused by default, configurable |
| D21 | E-mail update with unverified or used address | Keep the old address, log a warning, log in |
| D22 | Login failures | Reported as a code through a PHP method; the plugin renders no UI |
| D23 | Purging revocations | Console command and during back-channel requests |
| D24 | Configuration source | `Configure` only for provider, user and flow settings |

## 3. Constraints and assumptions

- The app uses server-side sessions and the `AuthenticationMiddleware`.
- The session cookie uses `SameSite=Lax` (or `None`). `Strict` loses the session on the callback.
- `App.fullBaseUrl` or `redirectUri` is set. URLs are never derived from the `Host` header.
- The app is served over HTTPS. Pocket ID 3 accepts plain HTTP callbacks only for localhost/loopback.
- Back-channel logout requires the app to be reachable from the Pocket ID server.
- Load is that of a small or medium web app: one indexed revocation query per request of an OpenID session.

Pocket ID discovery, checked on 2026-12-22:

- Issuer `https://id.thamey.de`, response type `code`, PKCE `S256`.
- Client authentication `client_secret_basic`, `client_secret_post`, `none`.
- ID tokens can be signed with RS256, PS256, ES256, ES384, ML-DSA. The plugin allows `RS256` by default.
- Scopes `openid profile email groups`.
- `end_session_endpoint`, back-channel logout and the `iss` response parameter are supported.

## 4. Components

| Component | Responsibility |
|-----------|----------------|
| `OpenIdPlugin` | Routes, configuration defaults, console command |
| `Authenticator\OpenIdConnectAuthenticator` | Acts only on the callback path; validates the response, gets claims, calls the identifier |
| `Authenticator\OpenIdSessionAuthenticator` | Extends the Session authenticator; rejects and clears revoked or too old OpenID sessions |
| `Identifier\OpenIdConnectIdentifier` | Finds, links, creates and updates the local user |
| `Controller\OpenIdController` | `login`, `callback`, `logout`, `backchannelLogout` |
| `Oidc\ProviderMetadata` | Discovery and JWKS, cached; reloads JWKS on unknown `kid` (rate limited) |
| `Oidc\AuthorizationRequest` | Builds the URL; creates `state`, `nonce`, PKCE verifier |
| `Oidc\TokenClient` | Code exchange and UserInfo |
| `Oidc\TokenValidator` | Validates ID tokens and logout tokens |
| `Model\Table\RevocationsTable` | Stores, queries and purges revocations |
| `Command\PurgeRevocationsCommand` | `bin/cake openid purge_revocations` |
| `LoginFailure` | Failure codes; `consume($request)` returns the last code once |

The `Oidc\` classes do not depend on controllers or the ORM, so they can be tested alone.

```mermaid
flowchart LR
    B[Browser] --> M[AuthenticationMiddleware]
    M --> S[OpenIdSession authenticator]
    M --> A[OpenIdConnect authenticator]
    A --> O[Oidc services]
    A --> I[OpenIdConnect identifier]
    I --> U[(users)]
    S --> R[(openid_revocations)]
    B --> C[OpenIdController]
    C --> O
    C --> R
    O <--> P[Pocket ID]
    P -- logout token --> C
```

## 5. Endpoints

| Route (default) | Method | Purpose | Register in Pocket ID as |
|-----------------|--------|---------|--------------------------|
| `/openid/login` | GET | Start the login, optional `?redirect=` | |
| `/openid/callback` | GET | Authorization response | Callback URL |
| `/openid/logout` | POST | Local and OP logout | |
| `/openid/backchannel-logout` | POST | Logout token from the OP | Back-channel logout URL |

- The page shown after OP logout is `logoutRedirect`; register its absolute URL as logout callback URL.
- The controller does not extend the app's `AppController`.
- The app must exempt the back-channel route from CSRF protection (`skipCheckCallback`), also when
  `routes.path` is changed.
- `redirect` is validated only at `/openid/login`, with the authentication service's `getLoginRedirect()`
  (the app sets `queryParam` to `redirect`). Only the validated local path is stored; otherwise
  `loginRedirect` is used.
- With an authenticated user, `/openid/login` redirects to the target without contacting the OP.
- With `backchannelLogout` off, the back-channel route answers 404 and no revocation query is made.

## 6. Flows

### 6.1 Login

```mermaid
sequenceDiagram
    participant B as Browser
    participant A as App and plugin
    participant P as Pocket ID
    B->>A: GET /openid/login
    A->>A: add state entry (nonce, verifier, target) to session
    A-->>B: redirect to authorization endpoint
    B->>P: sign in with passkey
    P-->>B: redirect with code, state, iss
    B->>A: GET /openid/callback
    A->>A: check state and iss, consume state entry
    A->>P: exchange code with verifier
    P-->>A: ID token, access token
    A->>A: validate ID token
    A->>P: UserInfo
    A->>A: identify or provision user
    A->>A: store OpenID session data
    A-->>B: new session ID, redirect to target
```

State handling:

- The session holds a map keyed by `state`; each entry has `nonce`, PKCE verifier, target and expiry
  (default 10 minutes). Several parallel logins (tabs) work.
- An entry is single use. Expired entries are dropped, and at most 10 are kept (the oldest goes first).

Validation rules:

- ID token: signature, allowed `alg`, `iss`, `aud`, `azp`, `exp`, `iat`, `nonce`; `exp` and `iat` must be
  present; clock leeway 60 s.
- The `iss` response parameter must equal the configured issuer, and is required if discovery announces it.
- UserInfo `sub` must equal the ID token `sub`.
- An error response from the OP (e.g. `error=access_denied`) is checked for `state` and `iss` like a
  success response, consumes the entry and fails.

Callback while already logged in: `OpenIdSessionAuthenticator` succeeds first, so
`OpenIdConnectAuthenticator` does not run. The controller consumes the state entry, records
`already_authenticated` and redirects to `failureRedirect`. The current identity is unchanged. To switch
users, log out first.

### 6.2 Failures

The authenticator returns a `Result` with a specific status and has no UI features. The controller writes a
log entry without tokens or secrets, stores only the status code in the session and redirects to
`failureRedirect`. The app reads the code with `LoginFailure::consume($request)`, which returns it once
(or `null`), and decides what to do with it. A successful login removes a stored code.

Codes: `state_invalid`, `op_error`, `provider_unavailable`, `token_invalid`, `userinfo_mismatch`,
`already_authenticated`, `identity_not_found`, `user_excluded`, `email_unverified`, `email_taken`,
`rejected_by_app`, `user_invalid` (saving failed).

`failureRedirect` must be a public page. A protected page leads to a redirect loop, because the OP can sign
the user in again without interaction.

### 6.3 User identification

1. Find the user by `(issuer, subject)` without the finder. If found but excluded by the configured finder
   (e.g. only active users), fail with `user_excluded`; do not link or create.
2. If not found and `linkByEmail` is on: link if `email_verified` is `true` and exactly one user without a
   subject has that address (case-insensitive, independent of the database collation). A user excluded by
   the finder is not linked (`user_excluded`).
3. If not found and `autoCreate` is on: create the user. With `requireVerifiedEmail`, fail with
   `email_unverified` unless an address is present and verified. If the address is already taken, fail
   with `email_taken`.
4. Otherwise fail with `identity_not_found`.
5. For an existing user with `updateOnLogin`: write the mapped claims. A changed e-mail address is written
   only if it is verified and not used by another user; otherwise keep the old one, log a warning and
   continue. This rule also applies when `requireVerifiedEmail` is off.
6. On every login, call `userMapper`, then dispatch `OpenId.beforeSave`. Save if the entity changed.

`userMapper` is `callable(EntityInterface $user, array $claims, array $provider): ?EntityInterface`;
returning `null` rejects the login (`rejected_by_app`). `OpenId.beforeSave` is dispatched by the identifier
with `user` and `claims`; listeners are attached to the global event manager, and stopping the event rejects
the login. The app sets roles here (from `groups`).

Pocket ID sends `email_verified: false` for unverified addresses; linking then does not happen, and
auto-creation only with `requireVerifiedEmail` off.

### 6.4 OpenID session

The identity is stored as with the Session authenticator. A separate session key (`OpenId.session`) holds
`iss`, `sub`, `sid`, the user's primary key, the login time (local server clock) and the ID token. It marks
the session as an OpenID session.

On every request of an OpenID session, `OpenIdSessionAuthenticator` clears identity, impersonation and
OpenID data if:

- the login is older than `maxSessionAge` (default 8 hours, independent of activity), or
- a revocation matches: same issuer and `sid`; or, for a revocation without `sid`, same issuer and `sub`,
  with a login time not after `revoked_at`.

Rules for the session data:

- Sessions from other login methods have no OpenID data and are not affected.
- `clearIdentity` removes the data (renewing the session alone would keep it). `setIdentity()` calls
  `clearIdentity` and then `persistIdentity`; within that one request the data is restored if the primary
  key is the same.
- Data found without an identity (e.g. an interrupted callback) is removed.
- During impersonation the checks still apply to the real user.

### 6.5 Logout

- **RP-initiated:** read the ID token, log out locally, redirect to `end_session_endpoint` with
  `id_token_hint` and `post_logout_redirect_uri`. No `state` is sent. `post_logout_redirect_uri` is the
  absolute form of `logoutRedirect` (a local path is prefixed with `App.fullBaseUrl`).
- **Local only:** without OpenID data (e.g. form login), with `rpLogout` off or with the OP metadata
  unavailable, log out and redirect to `logoutRedirect`.
- **Back-channel:** validate the logout token (signature, allowed `alg`, `iss`, `aud`, `iat`, `exp`,
  `events`, `jti`, no `nonce`, `sub` and/or `sid`, unused `jti`) and store a revocation. Answer 200, or 400
  if invalid, with `Cache-Control: no-store`. Then purge expired revocations.

### 6.6 Provider metadata

Discovery and JWKS are cached in `metadataCache`. An unknown `kid` reloads the JWKS at most once per 60 s
(time of the last reload kept in the same cache). If discovery or JWKS cannot be loaded, login fails with
`provider_unavailable` and the back-channel route answers 400. Failures are not cached. There is no stampede
protection in version 1.

## 7. Data model

Users table (optional migration, column names configurable):

| Column | Type | Note |
|--------|------|------|
| `openid_issuer` | string, nullable | Unique together with `openid_subject` |
| `openid_subject` | string, nullable | |

`openid_revocations`:

| Column | Note |
|--------|------|
| `id` | Primary key |
| `issuer` | Unique together with `jti` |
| `subject`, `sid` | Nullable; indexed as `(issuer, subject)` and `(issuer, sid)` |
| `jti` | |
| `revoked_at` | Local server time |
| `expires_at` | `revoked_at` + `maxSessionAge` + `leeway`; indexed |

Rows past `expires_at` can no longer affect a session. They are purged during back-channel requests and by
`bin/cake openid purge_revocations` (for cron). Lowering `maxSessionAge` is safe; after raising it, older
rows may expire too early for sessions that are still open.

The two migrations are kept in separate sources so the users table one stays optional:

```bash
bin/cake migrations migrate -p Thamey/OpenId                            # openid_revocations
bin/cake migrations migrate -p Thamey/OpenId --source UsersMigrations   # users columns
```

`userMapper` or database defaults must fill every required column of an auto-created user, e.g. a
`NOT NULL` `password` or `username`. Auto-created users have no password. `claimsMap` entries for columns
that do not exist are not saved.

## 8. Configuration

Read from `Configure::read('OpenId')`. This is the only source for provider, user and flow settings, so the
authenticators and the controller always agree. Authenticator options are limited to those of the base
classes (e.g. `sessionKey`). Values below are defaults.

```php
return [
    'OpenId' => [
        'providers' => [
            'default' => [
                'issuer' => 'https://id.thamey.de',
                'clientId' => env('OPENID_CLIENT_ID'),
                'clientSecret' => env('OPENID_CLIENT_SECRET'),
                'clientAuthMethod' => 'client_secret_basic',
                'scopes' => ['openid', 'profile', 'email'], // add 'groups' for role mapping
                'redirectUri' => null, // null: fullBaseUrl + callback route
                'allowedAlgorithms' => ['RS256'],
                'useUserInfo' => true,
            ],
        ],
        'routes' => ['path' => '/openid'],
        'users' => [
            'model' => 'Users',
            'finder' => 'all',
            'issuerField' => 'openid_issuer',
            'subjectField' => 'openid_subject',
            'emailField' => 'email',
            'autoCreate' => true,
            'requireVerifiedEmail' => true, // for autoCreate
            'linkByEmail' => false,
            'updateOnLogin' => true,
            'claimsMap' => ['email' => 'email', 'name' => 'name'], // field => claim
            'userMapper' => null, // callable
        ],
        'loginRedirect' => '/',
        'logoutRedirect' => '/',
        'failureRedirect' => '/', // must be public
        'rpLogout' => true,
        'backchannelLogout' => true,
        'maxSessionAge' => 28800,
        'leeway' => 60,
        'stateTtl' => 600,
        'metadataCache' => 'default',
    ],
];
```

In the app's `getAuthenticationService()`, load `Thamey/OpenId.OpenIdSession` first, then
`Thamey/OpenId.OpenIdConnect`. `OpenIdSession` replaces `Authentication.Session`; do not load both, or the
revocation and age checks are bypassed. Form login can stay in parallel. The app's
`unauthenticatedRedirect` points to `/openid/login`.

## 9. Trade-offs

| Choice | Gain | Cost |
|--------|------|------|
| Own flow logic (D3) | Fits CakePHP sessions and requests, testable, few dependencies | Security checks are our responsibility |
| Columns on users (D4) | Simple, one query | One external identity per user; more providers per user needs a later migration |
| Revocation table (D9) | Survives cache clears, works on several servers | Migration and a query per OpenID request |
| Absolute session age (D18) | Bounded lifetime, revocations can be purged safely | Active users log in again after 8 hours |
| Reject callback when logged in (D19) | No silent identity switch | Switching users needs a logout first |
| Failure code, no UI (D22) | Works with any front end | The app must present the failure itself |
| Discard tokens (D11) | Little sensitive data in the session | No API calls for the user; no check of the OP session |

## 10. Roadmap

1. **Skeleton:**
   - Use `Thamey\OpenId\` in the autoload (now `Thamey\Openid\`) and in `src/` (now `OpenId\`).
   - Change the scaffold route path `/open-id` to `/openid`.
   - Require `cakephp/authentication` ^4.0, `firebase/php-jwt` ^7, `cakephp/migrations` ^5 and
     `ext-openssl`.
   - Set up PHPUnit (`^11.5.3 || ^12.1.3 || ^13.0`), PHPCS and PHPStan.
   - Remove the scaffold `AppController`.
   - `vendor/` is a symlink to `../OpenCoins/vendor`: remove the link before `composer install`.
2. **Protocol core:** metadata, authorization request, token client, validator, with tests (own test keys).
3. **MVP login:** both authenticators (including `maxSessionAge` and OpenID session data), identifier (find,
   auto-create), login and callback, failure codes; manual test with Pocket ID.
4. **Provisioning:** e-mail linking, update, mapper/event, users migration.
5. **Logout:** local and RP-initiated.
6. **Back-channel logout:** revocation table, endpoint, enforcement, purge command.
7. **Release:** README (setup in app and in Pocket ID), LICENSE.

Each step includes its automated tests. They cover at least:

- State: parallel logins, expiry, reuse, OP error response, callback while logged in.
- Provisioning: excluded user, unverified or taken e-mail, rejection by mapper or event.
- Session: maximum age, revocation by `sid` and by `sub`, `setIdentity()`, form login unaffected,
  impersonation.
- Logout: RP-initiated, local only, invalid and replayed logout tokens, purge.

For the manual test, register in Pocket ID:

- Callback URL `http://localhost:8765/openid/callback`
- Logout callback URL `http://localhost:8765/` (the default `logoutRedirect` with this `fullBaseUrl`)

## 11. Non-goals (version 1)

Providing an OP, refresh tokens and API access, several providers per user, implicit/hybrid flows,
`form_post`, PAR, device flow, ML-DSA and encrypted ID tokens, bearer token authentication for APIs,
front-channel logout, `at_hash` validation (optional in the code flow), selecting between several providers,
`state` on RP-initiated logout.

## 12. Open items

- [ ] Client ID and secret for the test (via environment, never committed).
- [ ] Back-channel logout cannot be tested end to end on `localhost`. It needs a URL reachable from
  `id.thamey.de` (deployment or tunnel); until then only automated tests cover it.
- [ ] Verify against Pocket ID: `sid` in ID and logout tokens, claims in the ID token.
