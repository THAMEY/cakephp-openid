<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use Cake\Core\Configure;
use Cake\Routing\Router;
use RuntimeException;
use Thamey\OpenId\Oidc\ProviderMetadata;
use Thamey\OpenId\Oidc\TokenClient;
use Thamey\OpenId\Oidc\TokenValidator;

/**
 * The `OpenId` configuration merged with the defaults, and the objects built from it.
 */
class OpenIdConfig
{
    /**
     * @var array<string, mixed>
     */
    private const PROVIDER_DEFAULTS = [
        'issuer' => null,
        'clientId' => null,
        'clientSecret' => null,
        'clientAuthMethod' => 'client_secret_basic',
        'scopes' => ['openid', 'profile', 'email'],
        'redirectUri' => null,
        'allowedAlgorithms' => ['RS256'],
        'useUserInfo' => true,
    ];

    /**
     * @var array<string, mixed>
     */
    private const USER_DEFAULTS = [
        'model' => 'Users',
        'finder' => 'all',
        'issuerField' => 'openid_issuer',
        'subjectField' => 'openid_subject',
        'emailField' => 'email',
        'autoCreate' => true,
        'requireVerifiedEmail' => true,
        'linkByEmail' => false,
        'updateOnLogin' => true,
        'claimsMap' => ['email' => 'email', 'name' => 'name'],
        'userMapper' => null,
    ];

    /**
     * @var array<string, mixed>
     */
    private const DEFAULTS = [
        'loginRedirect' => '/',
        'logoutRedirect' => '/',
        'failureRedirect' => '/',
        'rpLogout' => true,
        'backchannelLogout' => true,
        'maxSessionAge' => 28800,
        'leeway' => 60,
        'stateTtl' => 600,
        'metadataCache' => 'default',
    ];

    /**
     * A top level setting.
     *
     * @param string $key Setting name.
     * @return mixed
     */
    public static function get(string $key): mixed
    {
        return Configure::read('OpenId.' . $key) ?? self::DEFAULTS[$key] ?? null;
    }

    /**
     * The `default` provider. Lists such as `scopes` replace the default, they are not merged.
     *
     * @return array<string, mixed>
     * @throws \RuntimeException When the issuer or client ID is missing.
     */
    public static function provider(): array
    {
        $provider = (array)Configure::read('OpenId.providers.default') + self::PROVIDER_DEFAULTS;
        if (empty($provider['issuer']) || empty($provider['clientId'])) {
            throw new RuntimeException('`OpenId.providers.default` requires `issuer` and `clientId`.');
        }

        return $provider;
    }

    /**
     * @return array<string, mixed>
     */
    public static function users(): array
    {
        return (array)Configure::read('OpenId.users') + self::USER_DEFAULTS;
    }

    /**
     * Base path of the plugin routes, without trailing slash.
     *
     * @return string
     */
    public static function routesPath(): string
    {
        return '/' . trim((string)(Configure::read('OpenId.routes.path') ?? '/openid'), '/');
    }

    /**
     * Path of a plugin endpoint.
     *
     * @param string $endpoint Endpoint name, e.g. `callback`.
     * @return string
     */
    public static function path(string $endpoint): string
    {
        return rtrim(self::routesPath(), '/') . '/' . $endpoint;
    }

    /**
     * Absolute form of a local path or route. Uses `App.fullBaseUrl`, never the `Host` header.
     *
     * @param array<mixed>|string $target Path, route array or absolute URL.
     * @return string
     * @throws \RuntimeException When `App.fullBaseUrl` is needed but not set.
     */
    public static function absoluteUrl(array|string $target): string
    {
        $url = Router::url($target);
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        $base = (string)Configure::read('App.fullBaseUrl');
        if ($base === '') {
            throw new RuntimeException('`App.fullBaseUrl` must be set.');
        }

        return rtrim($base, '/') . '/' . ltrim($url, '/');
    }

    /**
     * @return string
     */
    public static function redirectUri(): string
    {
        return self::provider()['redirectUri'] ?: self::absoluteUrl(self::path('callback'));
    }

    /**
     * @return \Thamey\OpenId\Oidc\ProviderMetadata
     */
    public static function metadata(): ProviderMetadata
    {
        return new ProviderMetadata((string)self::provider()['issuer'], (string)self::get('metadataCache'));
    }

    /**
     * @return \Thamey\OpenId\Oidc\TokenClient
     */
    public static function tokenClient(): TokenClient
    {
        $provider = self::provider();

        return new TokenClient(
            (string)$provider['clientId'],
            (string)$provider['clientSecret'],
            (string)$provider['clientAuthMethod'],
        );
    }

    /**
     * @param \Thamey\OpenId\Oidc\ProviderMetadata $metadata Metadata of the provider.
     * @return \Thamey\OpenId\Oidc\TokenValidator
     */
    public static function tokenValidator(ProviderMetadata $metadata): TokenValidator
    {
        $provider = self::provider();

        return new TokenValidator(
            $metadata,
            (string)$provider['clientId'],
            (array)$provider['allowedAlgorithms'],
            (int)self::get('leeway'),
        );
    }
}
