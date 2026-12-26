# cakephp-openid

OpenID Connect login (authorization code flow with PKCE) for CakePHP 5 and `cakephp/authentication` 4.
The plugin is a Relying Party only. It was designed for [Pocket ID](https://pocket-id.org/).
See [SPEC.md](SPEC.md) for the exact behaviour.

Requirements: PHP 8.3+, CakePHP 5.1+, server-side sessions with a `SameSite=Lax` (or `None`) cookie, HTTPS.

## 1. Register the client in Pocket ID

| Pocket ID field | Value |
|---|---|
| Callback URL | `https://app.example.com/openid/callback` |
| Logout callback URL | Absolute form of `logoutRedirect`, e.g. `https://app.example.com/` |
| Back-channel logout URL | `https://app.example.com/openid/backchannel-logout` |

## 2. Install

The package is not published on Packagist; add it as a path (or VCS) repository first.

```bash
composer config repositories.cakephp-openid path ../cakephp-openid
composer require thamey/cakephp-openid:@dev
bin/cake plugin load Thamey/OpenId
bin/cake migrations migrate -p Thamey/OpenId                            # openid_revocations, for the monitor
bin/cake migrations migrate -p Thamey/OpenId --source UsersMigrations   # users columns (optional)
```

Without the second migration, add the two nullable string columns (`openid_issuer`, `openid_subject`,
unique together) yourself, or configure other column names.

## 3. Configure

`App.fullBaseUrl` must be set (or `redirectUri`, which only covers the callback). Put the settings in a
file loaded into `Configure`, and keep the secret in the environment.

```php
'OpenId' => [
    'providers' => [
        'default' => [
            'issuer' => 'https://id.example.com',
            'clientId' => env('OPENID_CLIENT_ID'),
            'clientSecret' => env('OPENID_CLIENT_SECRET'),
            // 'clientAuthMethod' => 'client_secret_basic', // client_secret_post, none
            // 'scopes' => ['openid', 'profile', 'email', 'groups'],
            // 'allowedAlgorithms' => ['RS256'],
        ],
    ],
    // All other settings with their defaults: SPEC.md, section 8
],
```

Settings can also be given as authenticator parameters, with the same structure without the `OpenId` key.
Parameters win over `Configure`; lists and `claimsMap` are replaced as a whole.

```php
$service->loadAuthenticator('Thamey/OpenId.OpenIdConnect', [
    'users' => ['finder' => 'active', 'linkByEmail' => true],
    'loginRedirect' => '/dashboard',
]);
```

`providers.*.clientId`, `providers.*.clientSecret`, `maxSessionAge` and `routes.path` are rejected as
parameters with an `InvalidArgumentException`.

## 4. Application

```php
public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
{
    $service = new AuthenticationService([
        'unauthenticatedRedirect' => '/openid/login',
        'queryParam' => 'redirect',
    ]);
    // The session authenticator must come first. Authentication.PrimaryKeySession works too.
    $service->loadAuthenticator('Authentication.Session');
    $service->loadAuthenticator('Thamey/OpenId.OpenIdConnect');
    // Form login can follow here.

    return $service;
}
```

`RoutingMiddleware` and `AuthenticationMiddleware` must be active for the plugin routes. Exempt the
back-channel route from CSRF protection:

```php
$csrf = new CsrfProtectionMiddleware(['httponly' => true]);
$csrf->skipCheckCallback(
    fn(ServerRequestInterface $request): bool => $request->getParam('plugin') === 'Thamey/OpenId'
        && $request->getParam('action') === 'backchannelLogout',
);
```

### Session monitor (optional)

Back-channel logout and the maximum session age (`maxSessionAge`, 8 hours) work only with the monitor, added
to the application-wide queue directly before `AuthenticationMiddleware`:

```php
use Thamey\OpenId\Middleware\OpenIdMonitorMiddleware;

$middlewareQueue
    // ... routing, body parser, CSRF protection
    ->add(new OpenIdMonitorMiddleware($this)) // optional: ['maxSessionAge' => 3600]
    ->add(new AuthenticationMiddleware($this));
```

Without it, login and logout work, but the OP cannot end sessions and the back-channel route answers 404.
A failed check removes only the login data (identity, impersonation, OpenID data); other session data is kept.
Change the logged-in user only through `setIdentity()`, `clearIdentity()` or `logout()`.

With `cakephp/authorization`, its "authorization was checked" requirement must not apply to the plugin
routes.

### Starting the OIDC login

The plugin never contacts the OP on its own: `OpenIdConnectAuthenticator` only reacts to the callback
request. The flow is started by a plain `GET /openid/login`, so the app has two options:

- Point `unauthenticatedRedirect` at `/openid/login` (as above). An unauthenticated request to a
  protected page then redirects straight to the OP. The original URL is carried in the `redirect` query
  parameter (`queryParam`), validated at `/openid/login` via the service's `getLoginRedirect()`, and the
  user lands there after the login.
- Keep your own form login page as `unauthenticatedRedirect` and link to the plugin endpoint from it,
  optionally with a validated target:

```php
// On the form login page:
echo $this->Html->link('Sign in with SSO', ['plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => 'login']);
// With the originally requested page:
echo $this->Html->link('Sign in with SSO', ['plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => 'login', '?' => ['redirect' => $this->request->getQuery('redirect')]]);
```

Either way, `/openid/login` and `/openid/callback` must be reachable without authentication (public
pages), otherwise the redirect loops. A user who is already logged in and opens `/openid/login` is
redirected to the target without contacting the OP.

Everything after that is automatic: `/openid/login` stores `state`, `nonce` and the PKCE verifier in the
session and redirects to the OP's authorization endpoint. When the OP redirects back to
`/openid/callback`, `OpenIdConnectAuthenticator::authenticate()` (it only acts on that path) consumes the
state, exchanges the code, validates the ID token, fetches UserInfo, identifies or provisions the local user
and persists the identity. `OpenIdController::callback()` then redirects to the stored target. The
developer does not write any code for the callback.

### Logout button

Logout is a `POST`:

```php
echo $this->Form->postLink('Log out', ['plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => 'logout']);
```

### Login failures

The plugin renders nothing. It redirects to `failureRedirect`, which **must be a public page**, and the app
reads the code once:

```php
use Thamey\OpenId\LoginFailure;

$code = LoginFailure::consume($this->request); // e.g. 'email_unverified', or null
```

Codes: the constants of `LoginFailure`.

### Roles and additional data

Use `users.userMapper` or the event. Both run on every login; returning `null` or stopping the event rejects it.

```php
EventManager::instance()->on('OpenId.beforeSave', function (EventInterface $event): void {
    $groups = (array)($event->getData('claims')['groups'] ?? []); // needs the `groups` scope
    $event->getData('user')->set('role', in_array('admins', $groups, true) ? 'admin' : 'user');
});
```

## Users

- Defaults: unknown users are created (`autoCreate`) if their e-mail address is verified, existing accounts
  are **not** linked by e-mail (`linkByEmail`), and mapped claims are updated on each login (`updateOnLogin`).
- `email_verified` only applies to the `email` claim. If `claimsMap` fills `emailField` from another claim,
  that address counts as unverified.
- The `finder` also applies to users just created or changed by a login.
- Required columns of new users must be filled by database defaults or `userMapper`.

## Maintenance

With the session monitor, expired revocations are removed during back-channel requests. For cron:

```bash
bin/cake openid purge_revocations
```

## Development

```bash
composer install
composer test
composer cs-check
composer stan
```
