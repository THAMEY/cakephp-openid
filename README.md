# cakephp-openid

OpenID Connect Relying Party plugin for CakePHP 5 and `cakephp/authentication` 4: authorization code flow
with PKCE, optional back-channel logout and OpenID session monitoring. Designed against
[Pocket ID](https://pocket-id.org), but works with any conforming OP.

The plugin is RP-only: it never starts an HTTP request to the OP except during the callback (token exchange,
UserInfo) and discovery/JWKS fetches. The login itself is a plain redirect to `/openid/login`.

Requirements (see `composer.json`): PHP >= 8.3, `cakephp/cakephp` ^5.1, `cakephp/authentication` ^4.0,
`cakephp/migrations` ^5.0 (for the bundled migrations), `firebase/php-jwt` ^7. Server-side sessions with a
`SameSite=Lax` (or `None`) cookie, HTTPS, and `App.fullBaseUrl` set (used for all absolute URLs; the `Host`
header is never trusted).

## Installation

The package is not on Packagist; add it as a path (or VCS) repository:

```bash
composer config repositories.cakephp-openid path ../cakephp-openid
composer require thamey/cakephp-openid:@dev
bin/cake plugin load Thamey/OpenId
# openid_revocations table, required by the session monitor and back-channel logout:
bin/cake migrations migrate -p Thamey/OpenId
# optional: adds the issuer/subject columns to your users table (names come from the `users` config):
bin/cake migrations migrate -p Thamey/OpenId --source UsersMigrations
```

Without the second migration, add the two nullable string columns yourself and a unique index on
(`issuerField`, `subjectField`) — defaults `openid_issuer`, `openid_subject`.

## Routes

Registered by [OpenIdPlugin::routes()](src/OpenIdPlugin.php) under the base path `OpenId.routes.path`
(default `/openid`, `Configure`-only). The plugin registers no middleware and no authentication service of
its own (`$middlewareEnabled = false`, `$servicesEnabled = false`).

| Path | Method | Action | Purpose |
|---|---|---|---|
| `/openid/login` | GET (enforced) | `OpenIdController::login()` | Starts the flow: stores `state`/`nonce`/PKCE verifier in the session, redirects to the OP |
| `/openid/callback` | GET | `OpenIdController::callback()` | Consumed by `OpenIdConnectAuthenticator::authenticate()`, which only acts on this exact path |
| `/openid/logout` | POST (enforced) | `OpenIdController::logout()` | Local logout plus optional RP-initiated logout at the OP |
| `/openid/backchannel-logout` | POST | `OpenIdController::backchannelLogout()` | Receives logout tokens; answers 404 without the monitor |

`/openid/login` and `/openid/callback` must be reachable without authentication (public pages), otherwise the
redirect loops. The back-channel route must be exempt from CSRF protection (see below).

## Integration

### Middleware queue

`RoutingMiddleware` and `AuthenticationMiddleware` are required. Add the monitor directly before
`AuthenticationMiddleware` — it throws a `RuntimeException` if it runs after it:

```php
use Authentication\Middleware\AuthenticationMiddleware;
use Cake\Http\Middleware\BodyParserMiddleware;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Routing\Middleware\RoutingMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Thamey\OpenId\Middleware\OpenIdMonitorMiddleware;

public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
{
    $csrf = new CsrfProtectionMiddleware(['httponly' => true]);
    $csrf->skipCheckCallback(
        fn(ServerRequestInterface $request): bool => $request->getParam('plugin') === 'Thamey/OpenId'
            && $request->getParam('action') === 'backchannelLogout',
    );

    return $middlewareQueue
        ->add(new RoutingMiddleware($this))
        ->add(new BodyParserMiddleware())
        ->add($csrf)
        ->add(new OpenIdMonitorMiddleware($this)) // optional, but needed for back-channel logout and maxSessionAge
        ->add(new AuthenticationMiddleware($this));
}
```

### Authentication service

A session authenticator must come first, then the plugin authenticator (the order matters: a callback while
already logged in must not mix two users). Form login can follow in parallel:

```php
use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Psr\Http\Message\ServerRequestInterface;

public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
{
    $service = new AuthenticationService([
        'unauthenticatedRedirect' => '/openid/login', // or your own login page that links to it
        'queryParam' => 'redirect',
    ]);
    $service->loadAuthenticator('Authentication.Session'); // Authentication.PrimaryKeySession works too
    $service->loadAuthenticator('Thamey/OpenId.OpenIdConnect', [
        // optional parameters, see "Configuration" below
    ]);

    return $service;
}
```

If you use `cakephp/authorization`, its "authorization was checked" requirement must not apply to the plugin
routes.

### Starting the login and logging out

Pointing `unauthenticatedRedirect` at `/openid/login` sends unauthenticated users straight to the OP; the originally
requested URL travels in the `redirect` query parameter (`queryParam`) and is used as the post-login target.
Alternatively keep your own login page and link to the plugin endpoint:

```php
echo $this->Html->link('Sign in with SSO', [
    'plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => 'login',
    '?' => ['redirect' => $this->request->getQuery('redirect')], // optional, validated target
]);
```

A user who is already logged in and opens `/openid/login` is redirected to the target without contacting the OP.

Logout is a POST:

```php
echo $this->Form->postLink('Log out', ['plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => 'logout']);
```

## Configuration

Settings come from three sources, later ones win (see [OpenIdConfig](src/OpenIdConfig.php)):

1. Plugin defaults.
2. The `Configure` array under the `OpenId` key.
3. Parameters: the second argument of `loadAuthenticator('Thamey/OpenId.OpenIdConnect', $params)` for the
   authenticator, and the constructor options of `OpenIdMonitorMiddleware` for the monitor.

Parameters have the structure of the `OpenId` array without the `OpenId` key. Merging overrides single keys;
lists and maps (`scopes`, `allowedAlgorithms`, `claimsMap`) are replaced as a whole. A key that is present wins,
also with `null` or `false`.

Rejected as authenticator parameters (they throw an `InvalidArgumentException` when the authenticator is loaded,
without echoing the value): `providers.*.clientId`, `providers.*.clientSecret`, `maxSessionAge`,
`routes.path`. Keep secrets and routing in `Configure`.

```php
// config/app.php (or any file loaded into Configure)
return [
    'OpenId' => [
        'providers' => [
            'default' => [
                'issuer' => 'https://id.example.com',
                'clientId' => env('OPENID_CLIENT_ID'),
                'clientSecret' => env('OPENID_CLIENT_SECRET'),
            ],
        ],
        // ... everything below has defaults, see the tables
    ],
];
```

### Top-level settings

| Key | Default | `Configure` | Authenticator parameter | Monitor option | Read by |
|---|---|---|---|---|---|
| `routes.path` | `'/openid'` | yes | **rejected** | – | [OpenIdPlugin::routes()](src/OpenIdPlugin.php), `OpenIdConfig::routesPath()`; needed when routes are built, before any authenticator exists |
| `loginRedirect` | `'/'` | yes | yes | – | `OpenIdController::login()`/`callback()` as fallback target |
| `logoutRedirect` | `'/'` | yes | yes | – | `OpenIdController::logout()`; also sent as `post_logout_redirect_uri` |
| `failureRedirect` | `'/'` | yes | yes | – | `OpenIdController::loginFailed()`; **must be a public page** |
| `rpLogout` | `true` | yes | yes | – | `logout()`: redirect to the OP's `end_session_endpoint` with `id_token_hint` |
| `maxSessionAge` | `28800` (8 h) | yes (preferred) | **rejected** | yes | [OpenIdMonitorMiddleware](src/Middleware/OpenIdMonitorMiddleware.php) session-age check; also passed to the back-channel action via the `openIdMonitor` request attribute, so checks and revocation expiry cannot diverge |
| `leeway` | `60` | yes | yes | – | `TokenValidator` clock-skew tolerance; added to the revocation lifetime |
| `stateTtl` | `600` | yes | yes | – | [StateStore](src/StateStore.php) lifetime of pending logins (session key `OpenId.states`, max 10 entries) |
| `metadataCache` | `'default'` | yes | yes | – | [ProviderMetadata](src/Oidc/ProviderMetadata.php) cache config for the discovery document and JWKS |

### `providers.default.*` (the OP client)

| Key | Default | `Configure` | Authenticator parameter | Read by |
|---|---|---|---|---|
| `issuer` | – (required) | yes | yes | `ProviderMetadata` (discovery at `<issuer>/.well-known/openid-configuration`), `iss` check on the callback |
| `clientId` | – (required) | yes | **rejected** | `AuthorizationRequest`, `TokenClient`, `TokenValidator` (`aud`) |
| `clientSecret` | – | yes | **rejected** | `TokenClient` |
| `clientAuthMethod` | `'client_secret_basic'` | yes | yes | `TokenClient` token-endpoint authentication (`client_secret_post`, `none`) |
| `scopes` | `['openid', 'profile', 'email']` | yes | yes | `AuthorizationRequest` (replaced as a whole) |
| `redirectUri` | `null` | yes | yes | Code exchange and authorization request; `null` = `App.fullBaseUrl` + `routes.path` + `/callback` |
| `allowedAlgorithms` | `['RS256']` | yes | yes | `TokenValidator` ID-token and logout-token signature algorithms |
| `useUserInfo` | `true` | yes | yes | Authenticator: fetch `userinfo_endpoint` when present and require a matching `sub` |

### `users.*` (local user mapping, read by [OpenIdConnectIdentifier](src/Identifier/OpenIdConnectIdentifier.php))

These apply to the plugin's identifier only; the base-class `identifier` option replaces it entirely.

| Key | Default | `Configure` | Authenticator parameter | Meaning |
|---|---|---|---|---|
| `model` | `'Users'` | yes | yes | Table used for lookups, creation and saving |
| `finder` | `'all'` | yes | yes | Finder applied to every user found, linked, created or updated; no result → `user_excluded` |
| `issuerField` | `'openid_issuer'` | yes | yes | Column storing `iss` |
| `subjectField` | `'openid_subject'` | yes | yes | Column storing `sub`; subjects are compared case-sensitively |
| `emailField` | `'email'` | yes | yes | Column used for e-mail linking/creation |
| `autoCreate` | `true` | yes | yes | Create unknown users |
| `requireVerifiedEmail` | `true` | yes | yes | `autoCreate` requires a verified e-mail (`email_verified` on the standard `email` claim only) |
| `linkByEmail` | `false` | yes | yes | Link an existing account without a subject when exactly one user has the verified address (case-insensitive) |
| `updateOnLogin` | `true` | yes | yes | Write mapped claims on every login; an e-mail change is only applied when verified and unused |
| `claimsMap` | `['email' => 'email', 'name' => 'name']` | yes | yes | `column => claim`; only existing columns, never the primary key or issuer/subject fields; replaced as a whole |
| `userMapper` | `null` | yes | yes | `callable(EntityInterface $user, array $claims, array $provider): ?EntityInterface`; returning non-entity rejects the login (`rejected_by_app`) |

After the mapper, the `OpenId.beforeSave` event fires with `user` and `claims`; stopping it rejects the login:

```php
use Cake\Event\EventManager;
use Cake\Event\EventInterface;

EventManager::instance()->on('OpenId.beforeSave', function (EventInterface $event): void {
    $groups = (array)($event->getData('claims')['groups'] ?? []); // needs the `groups` scope
    $event->getData('user')->set('role', in_array('admins', $groups, true) ? 'admin' : 'user');
});
```

Required columns of newly created users must be filled by database defaults or `userMapper`.

## Behaviour

### Login flow

1. `GET /openid/login` builds an [AuthorizationRequest](src/Oidc/AuthorizationRequest.php) (state, nonce, PKCE
   verifier), stores it via `StateStore` and redirects to `authorization_endpoint`.
2. The OP redirects to `GET /openid/callback`. [OpenIdConnectAuthenticator](src/Authenticator/OpenIdConnectAuthenticator.php)
   consumes the `state` (single use, `stateTtl`), checks `iss` when the OP sends it, handles `error`,
   exchanges the code at `token_endpoint` with the verifier and `redirectUri`, validates the ID token
   (`iss`, `aud`, `exp`, `iat`, `nonce`, signature against `jwks_uri` with `allowedAlgorithms` and `leeway`),
   optionally merges UserInfo (its `sub` must match), and identifies the user.
3. On success the identity is persisted and `OpenIdController::callback()` redirects to the stored target.
   The developer writes no code for the callback.

### OpenID session data

On every successful login the authenticator's `persistIdentity()` writes
[SessionData::KEY](src/SessionData.php) (`OpenId.session`) into the session: `iss`, `sub`, `sid`, `user`
(comparable primary key), `login_time`, `id_token`. `clearIdentity()` removes it but remembers it, so a
`setIdentity()` of the same user within the same request restores it. Change the logged-in user only through
`setIdentity()`, `clearIdentity()` or `logout()`.

### Session monitor

[OpenIdMonitorMiddleware](src/Middleware/OpenIdMonitorMiddleware.php) runs on every request and sets the
`openIdMonitor` request attribute to the effective `maxSessionAge`. If `OpenId.session` exists and is
invalid — missing keys, age >= `maxSessionAge`, or revoked — it removes the login: the session authenticator's
`sessionKey` and `impersonateSessionKey` plus `OpenId.session`, then renews the session. Other session data is
kept; if no `SessionAuthenticator` is loaded the whole session is destroyed. Revocation is checked against
`openid_revocations` ([RevocationsTable::isRevoked()](src/Model/Table/RevocationsTable.php)): a row with a `sid`
ends that provider session, one without ends all logins of the subject newer than `login_time`.

Without the monitor, login and logout still work, but the OP cannot end sessions and the back-channel route
answers 404.

### Back-channel logout

`POST /openid/backchannel-logout` (CSRF-exempt) expects a `logout_token` form field. The token is validated
(`http://schemas.openid.net/event/backchannel-logout` event, `sub` or `sid`, `jti`, signature) and stored as a
revocation with lifetime `maxSessionAge + leeway`; a replayed `jti` gets `400 {"error": "invalid_request"}`,
a valid token gets `200` with `Cache-Control: no-store`. Expired revocations are purged on each accepted call.

### Login failures

The plugin renders nothing; it logs a warning and redirects to `failureRedirect` (must be public), recording a
code in the session that the app reads once:

```php
use Thamey\OpenId\LoginFailure;

$code = LoginFailure::consume($this->request); // e.g. LoginFailure::EMAIL_UNVERIFIED, or null
```

Codes (constants of [LoginFailure](src/LoginFailure.php)): `state_invalid`, `op_error`, `provider_unavailable`,
`token_invalid`, `userinfo_mismatch`, `already_authenticated`, `identity_not_found`, `user_excluded`,
`email_unverified`, `email_taken`, `rejected_by_app`, `user_invalid`.

### Logout

`POST /openid/logout` always clears the local identity. With `rpLogout` and a stored `id_token` it then redirects
to the OP's `end_session_endpoint` with `id_token_hint` and the absolute `logoutRedirect` as
`post_logout_redirect_uri`; if the OP has no such endpoint the logout stays local (logged as a warning).

### Maintenance

```bash
bin/cake openid purge_revocations   # deletes expired rows from openid_revocations (cron)
```

## Data model

- `openid_revocations` (migration `CreateOpenidRevocations`): `issuer`, `subject` (nullable), `sid` (nullable),
  `jti`, `revoked_at`, `expires_at`; unique index on (`issuer`, `jti`), indexes on (`issuer`, `subject`),
  (`issuer`, `sid`), (`expires_at`).
- Users table (migration `UsersMigrations/AddOpenidColumnsToUsers`): nullable string columns named by
  `users.issuerField`/`users.subjectField` with a unique index on both.

## Development

```bash
composer install
composer test      # phpunit
composer cs-check  # phpcs
composer stan      # phpstan
```
