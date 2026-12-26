<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use Cake\Core\Configure;
use Cake\Routing\Router;
use InvalidArgumentException;
use RuntimeException;
use Thamey\OpenId\Oidc\ProviderMetadata;
use Thamey\OpenId\Oidc\TokenClient;
use Thamey\OpenId\Oidc\TokenValidator;

/**
 * The plugin defaults, the `OpenId` configuration and authenticator parameters merged, and the objects built
 * from them.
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
        'maxSessionAge' => 28800,
        'leeway' => 60,
        'stateTtl' => 600,
        'metadataCache' => 'default',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * @param array<string, mixed> $parameters Settings overriding `Configure`, structured like the `OpenId` array.
     * @throws \InvalidArgumentException For settings that cannot be given as a parameter.
     */
    public function __construct(array $parameters = [])
    {
        $this->rejectParameters($parameters);

        $defaults = self::DEFAULTS + [
            'providers' => ['default' => self::PROVIDER_DEFAULTS],
            'users' => self::USER_DEFAULTS,
        ];
        $this->config = $this->merge($this->merge($defaults, (array)Configure::read('OpenId')), $parameters);
    }

    /**
     * A top level setting.
     *
     * @param string $key Setting name.
     * @return mixed
     */
    public function get(string $key): mixed
    {
        return $this->config[$key] ?? null;
    }

    /**
     * The `default` provider.
     *
     * @return array<string, mixed>
     * @throws \RuntimeException When the issuer or client ID is missing.
     */
    public function provider(): array
    {
        $provider = $this->config['providers']['default'];
        if (empty($provider['issuer']) || empty($provider['clientId'])) {
            throw new RuntimeException('`OpenId.providers.default` requires `issuer` and `clientId`.');
        }

        return $provider;
    }

    /**
     * @return array<string, mixed>
     */
    public function users(): array
    {
        return $this->config['users'];
    }

    /**
     * Base path of the plugin routes, without trailing slash. Only read from `Configure`.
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
    public function redirectUri(): string
    {
        return $this->provider()['redirectUri'] ?: self::absoluteUrl(self::path('callback'));
    }

    /**
     * @return \Thamey\OpenId\Oidc\ProviderMetadata
     */
    public function metadata(): ProviderMetadata
    {
        return new ProviderMetadata((string)$this->provider()['issuer'], (string)$this->get('metadataCache'));
    }

    /**
     * @return \Thamey\OpenId\Oidc\TokenClient
     */
    public function tokenClient(): TokenClient
    {
        $provider = $this->provider();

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
    public function tokenValidator(ProviderMetadata $metadata): TokenValidator
    {
        $provider = $this->provider();

        return new TokenValidator(
            $metadata,
            (string)$provider['clientId'],
            (array)$provider['allowedAlgorithms'],
            (int)$this->get('leeway'),
        );
    }

    /**
     * @param array<string, mixed> $parameters Authenticator parameters.
     * @return void
     * @throws \InvalidArgumentException Without the value, it may be a secret.
     */
    private function rejectParameters(array $parameters): void
    {
        $rejected = [];
        foreach ((array)($parameters['providers'] ?? []) as $name => $provider) {
            foreach (['clientId', 'clientSecret'] as $key) {
                if (array_key_exists($key, (array)$provider)) {
                    $rejected[] = 'providers.' . $name . '.' . $key;
                }
            }
        }
        if (array_key_exists('maxSessionAge', $parameters)) {
            $rejected[] = 'maxSessionAge';
        }
        if (array_key_exists('path', (array)($parameters['routes'] ?? []))) {
            $rejected[] = 'routes.path';
        }
        if ($rejected !== []) {
            throw new InvalidArgumentException(sprintf(
                'Settings not allowed as authenticator parameters: `%s`.',
                implode('`, `', $rejected),
            ));
        }
    }

    /**
     * Overrides single keys of the settings, the users settings and each provider. Deeper lists and maps
     * are replaced as a whole.
     *
     * @param array<string, mixed> $base Settings.
     * @param array<string, mixed> $override Settings taking precedence.
     * @return array<string, mixed>
     */
    private function merge(array $base, array $override): array
    {
        $merged = array_replace($base, $override);
        $merged['users'] = array_replace($base['users'], (array)($override['users'] ?? []));
        $merged['providers'] = $base['providers'];
        foreach ((array)($override['providers'] ?? []) as $name => $provider) {
            $merged['providers'][$name] = array_replace($merged['providers'][$name] ?? [], (array)$provider);
        }

        return $merged;
    }
}
