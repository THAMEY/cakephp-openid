# cakephp-openid: OpenID Connect authenticator plugin for CakePHP 5

Status: draft 1 (2026-12-22). No implementation yet.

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
| D7 | Providers | One now; configuration shaped for more |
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

## 3. Constraints and assumptions

- The app uses server-side sessions and the `AuthenticationMiddleware`.
- The session cookie uses `SameSite=Lax` (or `None`). `Strict` loses the session on the callback.
- `App.fullBaseUrl` or `redirectUri` is set. URLs are never derived from the `Host` header.
- The app is served over HTTPS. Pocket ID 3 accepts plain HTTP callbacks only for localhost/loopback.
- Back-channel logout requires the app to be reachable from the Pocket ID server.
- Load is that of a small or medium web app: one indexed revocation query per authenticated request.

Pocket ID discovery, checked on 2026-12-22:

- Issuer `https://id.thamey.de`, response type `code`, PKCE `S256`.
- Client authentication `client_secret_basic`, `client_secret_post`, `none`.
- ID tokens can be signed with RS256, PS256, ES256, ES384, ML-DSA. The plugin allows `RS256` by default.
- Scopes `openid profile email groups`.
- `end_session_endpoint`, back-channel logout and the `iss` response parameter are supported.

## 4. Components

| Component | Responsibility |
|-----------|----------------|
| `OpenIdPlugin` | Routes, configuration defaults |
| `Authenticator\OpenIdConnectAuthenticator` | Acts only on the callback path; validates the response, gets claims, calls the identifier |
| `Authenticator\OpenIdSessionAuthenticator` | Extends the Session authenticator; rejects and clears revoked sessions |
| `Identifier\OpenIdConnectIdentifier` | Finds, links, creates and updates the local user |
| `Controller\OpenIdController` | `login`, `callback`, `logout`, `backchannelLogout` |
| `Oidc\ProviderMetadata` | Discovery and JWKS, cached; reloads JWKS on unknown `kid` (rate limited) |
| `Oidc\AuthorizationRequest` | Builds the URL; creates `state`, `nonce`, PKCE verifier |
| `Oidc\TokenClient` | Code exchange and UserInfo |
| `Oidc\TokenValidator` | Validates ID tokens and logout tokens |
| `Model\Table\RevocationsTable` | Stores and queries revocations |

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

- The page shown after OP logout is `logoutRedirect`; register it as logout callback URL.
- The controller does not extend the app's `AppController`.
- The app must exempt `/openid/backchannel-logout` from CSRF protection (`skipCheckCallback`).
- `redirect` targets must be local paths.

## 6. Flows

### 6.1 Login

```mermaid
sequenceDiagram
    participant B as Browser
    participant A as App and plugin
    participant P as Pocket ID
    B->>A: GET /openid/login
    A->>A: store state, nonce, verifier, target in session
    A-->>B: redirect to authorization endpoint
    B->>P: sign in with passkey
    P-->>B: redirect with code, state, iss
    B->>A: GET /openid/callback
    A->>A: check state and iss, consume state
    A->>P: exchange code with verifier
    P-->>A: ID token, access token
    A->>A: validate ID token
    A->>P: UserInfo
    A->>A: identify or provision user
    A-->>B: new session ID, redirect to target
```

Validation rules:

- `state` is single use and expires (default 10 minutes). Several parallel logins (tabs) work.
- ID token: signature, allowed `alg`, `iss`, `aud`, `azp`, `exp`, `iat`, `nonce`; clock leeway 60 s.
- UserInfo `sub` must equal the ID token `sub`.
- Failures give a `Result` with a specific status, a log entry without tokens or secrets, and a redirect to
  `failureRedirect` with a generic message.

### 6.2 User identification

1. Find the user by `(issuer, subject)`, using the configured finder (e.g. only active users).
2. If not found and `linkByEmail` is on: link if `email_verified` is `true` and exactly one user without a
   subject has that address (case-insensitive).
3. If not found and `autoCreate` is on: create the user. If the e-mail address is already taken, fail.
4. Otherwise fail with "identity not found".
5. For an existing user with `updateOnLogin`: write the mapped claims.
6. Before saving, call `userMapper` / dispatch `OpenId.beforeSave` with entity and claims. The app sets roles
   here (from `groups`) or rejects the login.

Pocket ID sends `email_verified: false` for unverified addresses; linking then does not happen.

### 6.3 Logout

- **RP-initiated:** read the ID token, log out locally, redirect to `end_session_endpoint` with
  `id_token_hint`, `post_logout_redirect_uri` and `state`.
- **Back-channel:** validate the logout token (signature, `iss`, `aud`, `iat`, `exp`, `events`, no `nonce`,
  `sub` and/or `sid`, unused `jti`) and store a revocation. Answer 200, or 400 if invalid.
- **Enforcement:** `OpenIdSessionAuthenticator` compares the session's `iss`, `sub`, `sid` and login time
  with the table. With `sid` one session is revoked; with only `sub` all earlier sessions of that user.
  Sessions from other login methods are not affected.

## 7. Data model

Users table (optional migration, column names configurable):

| Column | Type | Note |
|--------|------|------|
| `openid_issuer` | string, nullable | Unique together with `openid_subject` |
| `openid_subject` | string, nullable | |

`openid_revocations`: `id`, `issuer`, `subject` (nullable), `sid` (nullable), `jti` (unique with issuer),
`revoked_at`, `expires_at`. Entries are kept longer than the longest session lifetime and then purged.

The two migrations are kept in separate sources so the users table one stays optional.
Auto-created users have no password, so a `NOT NULL` password column needs a change or a value set in
`userMapper`.

## 8. Configuration

Read from `Configure::read('OpenId')`. Authenticator options override it. Values below are defaults.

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
            'linkByEmail' => false,
            'updateOnLogin' => true,
            'claimsMap' => ['email' => 'email', 'name' => 'name'], // field => claim
            'userMapper' => null, // callable
        ],
        'loginRedirect' => '/',
        'logoutRedirect' => '/',
        'failureRedirect' => '/',
        'rpLogout' => true,
        'backchannelLogout' => true,
        'leeway' => 60,
        'stateTtl' => 600,
        'metadataCache' => 'default',
    ],
];
```

In the app's `getAuthenticationService()`, load `Thamey/OpenId.OpenIdSession` first, then
`Thamey/OpenId.OpenIdConnect`. The app's `unauthenticatedRedirect` points to `/openid/login`.

## 9. Trade-offs

| Choice | Gain | Cost |
|--------|------|------|
| Own flow logic (D3) | Fits CakePHP sessions and requests, testable, few dependencies | Security checks are our responsibility |
| Columns on users (D4) | Simple, one query | One external identity per user; more providers per user needs a later migration |
| Revocation table (D9) | Survives cache clears, works on several servers | Migration and a query per authenticated request |
| Discard tokens (D11) | Little sensitive data in the session | No API calls for the user; no check of the OP session |

## 10. Roadmap

1. **Skeleton:** fix the autoload (`Openid\` in `composer.json` vs. `OpenId\` in code) and use
   `Thamey\OpenId\`; add dependencies, PHPUnit, PHPCS, PHPStan; remove the scaffold `AppController`.
   `vendor/` is a symlink to `../OpenCoins/vendor`: remove the link before `composer install`.
2. **Protocol core:** metadata, authorization request, token client, validator, with tests (own test keys).
3. **MVP login:** authenticator, identifier (find, auto-create), login and callback; manual test with Pocket ID.
4. **Provisioning:** e-mail linking, update, mapper/event, users migration.
5. **Logout:** local and RP-initiated.
6. **Back-channel logout:** revocation table, endpoint, session authenticator.
7. **Release:** README (setup in app and in Pocket ID), LICENSE.

For the manual test, register in Pocket ID:

- Callback URL `http://localhost:8765/openid/callback`
- Logout callback URL `http://localhost:8765/` (and set `logoutRedirect` to this absolute URL)

## 11. Non-goals (version 1)

Providing an OP, refresh tokens and API access, several providers per user, implicit/hybrid flows,
`form_post`, PAR, device flow, ML-DSA and encrypted ID tokens, bearer token authentication for APIs.

## 12. Open items

- [ ] Client ID and secret for the test (via environment, never committed).
- [ ] Back-channel logout cannot be tested end to end on `localhost`. It needs a URL reachable from
  `id.thamey.de` (deployment or tunnel); until then only automated tests cover it.
- [ ] Verify against Pocket ID: `sid` in ID and logout tokens, claims in the ID token.
