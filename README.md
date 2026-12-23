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
bin/cake migrations migrate -p Thamey/OpenId                            # openid_revocations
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

## 4. Application

```php
public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
{
    $service = new AuthenticationService([
        'unauthenticatedRedirect' => '/openid/login',
        'queryParam' => 'redirect',
    ]);
    // Replaces Authentication.Session. Never load both, the revocation and age checks would be bypassed.
    $service->loadAuthenticator('Thamey/OpenId.OpenIdSession');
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

With `cakephp/authorization`, its "authorization was checked" requirement must not apply to the plugin
routes.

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

Expired revocations are removed during back-channel requests. For cron:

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
