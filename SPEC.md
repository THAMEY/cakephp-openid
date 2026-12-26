# cakephp-openid: OpenID Connect authenticator plugin for CakePHP 5

Status: draft 4 (2026-12-26). Draft 2 is implemented; the session monitor rework (D25 to D28) and the
authenticator parameters (D24, D29 to D31) are not (section 10). The manual test against Pocket ID (and its
test app, D17) is open.

## 1. Summary

A plugin for [`cakephp/authentication`](https://book.cakephp.org/authentication/4/) 4.x that logs users
in at an external OpenID Provider (OP). It acts only as a client (Relying Party) and provides no OpenID
service. It uses the authorization code flow with PKCE and is configured through a CakePHP configuration
array and authenticator parameters. The reference OP is Pocket ID 3 at `https://id.thamey.de`.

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
| D8 | Logout | Local, RP-initiated and back-channel (the last one only with the session monitor, D28) |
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
| D24 | Configuration sources | `Configure` and authenticator parameters; parameters win (section 8) |
| D25 | Session checks | Optional middleware `OpenIdSessionMonitorMiddleware`; works with any session authenticator. Replaces `OpenIdSessionAuthenticator` |
| D26 | OpenID session data | Written, restored and removed by `OpenIdConnectAuthenticator`; the monitor only reads it and removes it on a failed check |
| D27 | Failed session check | Only identity, impersonation and OpenID data are removed and the session ID is renewed; other session data is kept. The key names come from the authentication service |
| D28 | Activation of the checks | Back-channel logout and maximum age are active exactly when the monitor runs; there is no `backchannelLogout` setting |
| D29 | Provider credentials | `clientId` and `clientSecret` only from `Configure`, so they are not committed with app code |
| D30 | Settings shared with the middleware or routing | Primarily from `Configure`; `maxSessionAge` can be overridden on the monitor, `routes.path` cannot be overridden |
| D31 | Effective configuration | Held by the authenticator; controller and identifier take it from there |

## 3. Constraints and assumptions

- The app uses server-side sessions and the `AuthenticationMiddleware`.
- The session authenticator is the app's choice, e.g. `Authentication.Session` or
  `Authentication.PrimaryKeySession`.
- The app ends and replaces logins through `clearIdentity()`, `setIdentity()` or `logout()`, not by editing
  the identity session key.
- The session cookie uses `SameSite=Lax` (or `None`). `Strict` loses the session on the callback.
- `App.fullBaseUrl` or `redirectUri` is set. URLs are never derived from the `Host` header.
- The app is served over HTTPS. Pocket ID 3 accepts plain HTTP callbacks only for localhost/loopback.
- Back-channel logout requires the app to be reachable from the Pocket ID server.
- Load is that of a small or medium web app: with the monitor, one indexed revocation query per request of
  an OpenID session.

Pocket ID discovery, checked on 2026-12-22:

- Issuer `https://id.thamey.de`, response type `code`, PKCE `S256`.
- Client authentication `client_secret_basic`, `client_secret_post`, `none`.
- ID tokens can be signed with RS256, PS256, ES256, ES384, ML-DSA. The plugin allows `RS256` by default.
- Scopes `openid profile email groups`.
- `end_session_endpoint`, back-channel logout and the `iss` response parameter are supported.

## 4. Components

| Component | Responsibility |
|-----------|----------------|
| `OpenIdPlugin` | Routes, console command |
| `OpenIdConfig` | Merges defaults, `Configure` and parameters (section 8) |
| `Authenticator\OpenIdConnectAuthenticator` | Validates the response on the callback path, gets claims, calls the identifier; maintains the OpenID session data |
| `Middleware\OpenIdSessionMonitorMiddleware` | Optional; ends revoked or too old OpenID sessions and enables the back-channel route |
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
    B[Browser] --> G["OpenIdSessionMonitor middleware (optional)"]
    G --> M[AuthenticationMiddleware]
    M --> S["Session authenticator (stock)"]
    M --> A[OpenIdConnect authenticator]
    A --> O[Oidc services]
    A --> I[OpenIdConnect identifier]
    I --> U[(users)]
    G --> R[(openid_revocations)]
    M --> C[OpenIdController]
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
- The back-channel route answers 404 unless the session monitor has handled the request (6.4).
- All four routes need the `OpenIdConnectAuthenticator` in the authentication service of the request,
  because it holds the configuration (D31). Without it they fail with a `RuntimeException`.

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
    A->>A: persist identity and OpenID session data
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

Callback while already logged in: the session authenticator is loaded first and succeeds, so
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

The session authenticator stores the identity. A separate session key (`OpenId.session`) holds `iss`, `sub`,
`sid`, the user's primary key, the login time (local server clock) and the ID token. It marks the session as
an OpenID session.

#### Session data (`OpenIdConnectAuthenticator`)

The authenticator implements `PersistenceInterface`, so this works without the monitor and with any session
authenticator.

- `authenticate()` keeps the data in memory. `persistIdentity()` writes it, together with the identity. An
  interrupted callback therefore leaves no data behind.
- `clearIdentity()` removes the data (renewing the session alone would keep it). `setIdentity()` calls
  `clearIdentity` and then `persistIdentity`; within that one request the data is restored if the primary
  key is the same.
- `persistIdentity()` never removes data because the user differs. `AuthenticationMiddleware` calls it on
  every authenticated request, and during impersonation it receives the impersonated user.
- Sessions from other login methods have no OpenID data and are not affected.

#### Checks (`OpenIdSessionMonitorMiddleware`)

The app adds the monitor to the middleware queue, directly before `AuthenticationMiddleware`, and passes it
the same service provider (or service). On every request it:

1. Throws a `RuntimeException` if the request already has the `authentication` attribute, i.e. the monitor
   runs after `AuthenticationMiddleware`. In that order, `persistIdentity` would write the identity back into
   the cleared session, without OpenID data.
2. Marks the request as monitored (request attribute), which enables the back-channel route. The attribute
   holds the monitor's effective `maxSessionAge`.
3. Passes on if there is no OpenID data (one session read).
4. Ends the login (see below) if the data is incomplete, the login is older than `maxSessionAge` (default
   8 hours, independent of activity), or a revocation matches: same issuer and `sid`; or, for a revocation
   without `sid`, same issuer and `sub`, with a login time not after `revoked_at`.

To end the login, the monitor gets the authentication service for the request and, for every loaded
authenticator that is a `SessionAuthenticator` (this includes `PrimaryKeySessionAuthenticator`), deletes its
`sessionKey` and `impersonateSessionKey`. It then deletes `OpenId.session` and renews the session ID. The
session authenticator finds no identity. The checks apply to the real user during impersonation, because the
data belongs to that user.

Session data unknown to the plugin is kept, e.g. a language choice or Flash messages. As with a CakePHP
logout, removing user-specific app data is the app's job.

The monitor must never leave a revoked user logged in:

- If it finds no `SessionAuthenticator` (e.g. only a custom one that does not extend it), it destroys the
  whole session.
- Not supported: a custom session-based authenticator that does not extend `SessionAuthenticator` next to one
  that does, and session key names that differ between routes. The monitor would not delete all identity keys.

#### With and without the monitor

| | With monitor | Without monitor |
|---|---|---|
| OIDC login, local and RP-initiated logout | Yes | Yes |
| Back-channel route | Active | 404 |
| `maxSessionAge` | Enforced | Ignored; the app's session lifetime applies |
| `openid_revocations` table | Required | Not used |

A forgotten monitor fails open: login works, but sessions are not ended by the OP or by age. The 404 makes
this visible to the OP for back-channel logout.

The monitor must be in the application-wide middleware queue. The back-channel route is a plugin route, and
all routes with a login need the checks.

### 6.5 Logout

- **RP-initiated:** read the ID token, log out locally, redirect to `end_session_endpoint` with
  `id_token_hint` and `post_logout_redirect_uri`. No `state` is sent. `post_logout_redirect_uri` is the
  absolute form of `logoutRedirect` (a local path is prefixed with `App.fullBaseUrl`).
- **Local only:** without OpenID data (e.g. form login), with `rpLogout` off or with the OP metadata
  unavailable, log out and redirect to `logoutRedirect`.
- **Back-channel** (only with the monitor, otherwise 404): validate the logout token (signature, allowed `alg`, `iss`, `aud`, `iat`, `exp`,
  `events`, `jti`, no `nonce`, `sub` and/or `sid`, unused `jti`) and store a revocation. Answer 200, or 400
  if invalid, with `Cache-Control: no-store`. Then purge expired revocations. `expires_at` uses
  `maxSessionAge` from the monitored request and `leeway` from the authenticator.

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

The table is only needed with the session monitor.

| Column | Note |
|--------|------|
| `id` | Primary key |
| `issuer` | Unique together with `jti` |
| `subject`, `sid` | Nullable; indexed as `(issuer, subject)` and `(issuer, sid)` |
| `jti` | |
| `revoked_at` | Local server time |
| `expires_at` | `revoked_at` + the monitor's `maxSessionAge` + `leeway`; indexed |

Rows past `expires_at` can no longer affect a session. They are purged during back-channel requests and by
`bin/cake openid purge_revocations` (for cron). Lowering `maxSessionAge` is safe; after raising it, older
rows may expire too early for sessions that are still open.

The two migrations are kept in separate sources so the users table one stays optional:

```bash
bin/cake migrations migrate -p Thamey/OpenId                            # openid_revocations, for the monitor
bin/cake migrations migrate -p Thamey/OpenId --source UsersMigrations   # users columns
```

`userMapper` or database defaults must fill every required column of an auto-created user, e.g. a
`NOT NULL` `password` or `username`. Auto-created users have no password. `claimsMap` entries for columns
that do not exist are not saved.

## 8. Configuration

Settings come from three sources. Later ones win:

1. Plugin defaults.
2. The configuration array, `Configure::read('OpenId')`.
3. Parameters: the second argument of `loadAuthenticator()` for the authenticator, constructor options for
   the monitor.

The values below are defaults, apart from the provider's `issuer` and credentials.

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
        'maxSessionAge' => 28800,
        'leeway' => 60,
        'stateTtl' => 600,
        'metadataCache' => 'default',
    ],
];
```

### Authenticator parameters

Parameters have the structure of the `OpenId` array, without the `OpenId` key:

```php
$service->loadAuthenticator('Thamey/OpenId.OpenIdConnect', [
    'providers' => ['default' => ['scopes' => ['openid', 'profile', 'email', 'groups']]],
    'users' => ['finder' => 'active', 'linkByEmail' => true],
    'loginRedirect' => '/dashboard',
]);
```

- Parameters override single keys; settings not given keep their value from `Configure` or the default.
- Lists and maps (`scopes`, `allowedAlgorithms`, `claimsMap`) are replaced as a whole. The plugin merges
  itself, because CakePHP's `setConfig()` would combine them.
- A key that is present wins, also with `null` or `false`.
- The base class option `identifier` works as in other authenticators. The `users` settings apply to the
  plugin's identifier only.

| Setting | `Configure` | Authenticator parameter | Monitor option |
|---------|-------------|-------------------------|----------------|
| `providers.default.clientId`, `clientSecret` | Yes | Rejected | |
| Other `providers.default.*` | Yes | Yes | |
| `users.*` | Yes | Yes | |
| `loginRedirect`, `logoutRedirect`, `failureRedirect`, `rpLogout` | Yes | Yes | |
| `leeway`, `stateTtl`, `metadataCache` | Yes | Yes | |
| `maxSessionAge` | Yes (preferred) | Rejected | Yes |
| `routes.path` | Yes | Rejected | |

- A rejected parameter throws an `InvalidArgumentException` when the authenticator is loaded. It is not
  ignored, so a misplaced secret or setting is noticed. The message does not contain the value.
- The authenticator holds the effective configuration (D31). The controller reads it from the authenticator
  of the request's authentication service, the identifier gets it from the authenticator.
- Settings shared with the middleware or the routing belong in `Configure` (D30). `routes.path` is needed
  when the routes are built, before an authenticator exists.
- `maxSessionAge` is used by the monitor only, which also passes it to the back-channel action (6.4). Session
  checks and revocation expiry therefore cannot differ.

### Wiring

Required, in `getAuthenticationService()`: a session authenticator first, then `Thamey/OpenId.OpenIdConnect`.
The order matters; otherwise a callback while logged in would mix two users. Form login can stay in parallel.
The app's `unauthenticatedRedirect` points to `/openid/login` or to a page linking there.

```php
$service->loadAuthenticator('Authentication.Session'); // or Authentication.PrimaryKeySession
$service->loadAuthenticator('Thamey/OpenId.OpenIdConnect');
```

Optional, in `middleware()`, for back-channel logout and session expiry:

```php
$middlewareQueue
    // ... routing, body parser, CSRF protection
    ->add(new OpenIdSessionMonitorMiddleware($this)) // optional override: ['maxSessionAge' => 3600]
    ->add(new AuthenticationMiddleware($this));
```

## 9. Trade-offs

| Choice | Gain | Cost |
|--------|------|------|
| Own flow logic (D3) | Fits CakePHP sessions and requests, testable, few dependencies | Security checks are our responsibility |
| Columns on users (D4) | Simple, one query | One external identity per user; more providers per user needs a later migration |
| Revocation table (D9) | Survives cache clears, works on several servers | With the monitor: migration and a query per OpenID request |
| Absolute session age (D18) | Bounded lifetime, revocations can be purged safely | Active users log in again after 8 hours |
| Reject callback when logged in (D19) | No silent identity switch | Switching users needs a logout first |
| Failure code, no UI (D22) | Works with any front end | The app must present the failure itself |
| Discard tokens (D11) | Little sensitive data in the session | No API calls for the user; no check of the OP session |
| Monitor as middleware (D25) | Any session authenticator, no subclasses; one ordering anchor; opt-in | Logic split over two classes; forgetting it fails open |
| Session data in the connect authenticator (D26) | Correct without the monitor; no key settings | Relies on the app using the authentication service to change the identity |
| Delete only login data (D27) | Unknown session data survives; no key settings to keep in sync | Monitor depends on the authentication service; custom session handling is limited (6.4) |
| Parameters and `Configure` (D24) | Behaves like other authenticators; per-app code such as `userMapper` | Two places to look for a value |
| Credentials only in `Configure` (D29) | Secrets stay out of app code | Differs from the other provider settings |
| Configuration held by the authenticator (D31) | Controller and authenticator always agree | All plugin routes need the authenticator loaded |
| No `backchannelLogout` setting (D28) | Nothing to keep in sync | Maximum age cannot be used without the revocation table, nor back-channel without maximum age |

A first-position guard authenticator was rejected: all wiring would stay in `getAuthenticationService()`,
but it must precede every session authenticator, present and future.

## 10. Roadmap

Draft 2 (skeleton, protocol core, login, provisioning, logout, back-channel) is implemented. Rework for
drafts 3 and 4; steps 1 to 5 belong to one release, because the plugin has no working checks in between:

1. **Configuration:** `OpenIdConfig` merges defaults, `Configure` and parameters; the authenticator holds
   the result and rejects the parameters listed in section 8; controller and identifier use it.
2. **Session data:** `OpenIdConnectAuthenticator` implements `PersistenceInterface` (6.4).
3. **Monitor:** add `OpenIdSessionMonitorMiddleware` with its `maxSessionAge` option (D27, D30); delete
   `OpenIdSessionAuthenticator`.
4. **Back-channel:** the controller requires the monitored request instead of `backchannelLogout`; remove
   the setting from `OpenIdConfig`.
5. **Tests:** add the monitor to the test app; move the session cases from `SessionTest` and add those below.
6. **Docs:** README sections 2 (migration), 3 and 4 (configuration and wiring).
7. **OpenCoins:** in `Application`, load `Authentication.Session`, then `Thamey/OpenId.OpenIdConnect` and
   Form; add the monitor before `AuthenticationMiddleware`. Update OpenCoins SPEC section 12.

Automated tests cover at least:

- State: parallel logins, expiry, reuse, OP error response, callback while logged in.
- Provisioning: excluded user, unverified or taken e-mail, rejection by mapper or event.
- Monitor: maximum age, revocation by `sid` and by `sub`, incomplete data, form login unaffected, monitor
  after `AuthenticationMiddleware` throws.
- Failed check: other session data kept, session ID renewed, custom `sessionKey` and
  `impersonateSessionKey` removed, whole session destroyed without a `SessionAuthenticator`.
- Session data: `setIdentity()` with the same and another user; kept through impersonation and still
  revocable afterwards; removed on logout; interrupted callback leaves none.
- Without monitor: login and logout work, no expiry, back-channel route answers 404.
- Both `Authentication.Session` and `Authentication.PrimaryKeySession`.
- Logout: RP-initiated, local only, invalid and replayed logout tokens, purge.
- Configuration: parameter wins over `Configure` in authenticator, controller and identifier; lists and
  `claimsMap` replaced; rejected parameters throw; monitor `maxSessionAge` used for checks and `expires_at`.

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
