<?php
declare(strict_types=1);

namespace Thamey\OpenId\Oidc;

use Cake\Cache\Cache;
use Cake\Http\Client;
use Cake\I18n\DateTime;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use Thamey\OpenId\LoginFailure;
use Throwable;

/**
 * Cached discovery document and JWKS of the provider.
 */
class ProviderMetadata
{
    private const RELOAD_INTERVAL = 60;

    private const REQUIRED_ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'jwks_uri'];

    private const OPTIONAL_ENDPOINTS = ['userinfo_endpoint', 'end_session_endpoint'];

    private Client $client;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $discovery = null;

    /**
     * @param string $issuer Issuer URL.
     * @param string $cacheConfig Cache configuration name.
     * @param \Cake\Http\Client|null $client HTTP client.
     */
    public function __construct(
        public readonly string $issuer,
        private string $cacheConfig = 'default',
        ?Client $client = null,
    ) {
        $this->client = $client ?? new Client(['timeout' => 10]);
    }

    /**
     * A required endpoint.
     *
     * @param string $name Discovery key.
     * @return string
     */
    public function endpoint(string $name): string
    {
        return $this->optionalEndpoint($name)
            ?? throw $this->unavailable(sprintf('Discovery has no `%s`.', $name));
    }

    /**
     * @param string $name Discovery key.
     * @return string|null
     */
    public function optionalEndpoint(string $name): ?string
    {
        return $this->discovery()[$name] ?? null;
    }

    /**
     * Whether authorization responses carry the `iss` parameter.
     *
     * @return bool
     */
    public function sendsIssuerParameter(): bool
    {
        return ($this->discovery()['authorization_response_iss_parameter_supported'] ?? false) === true;
    }

    /**
     * The signing key with the given ID. Reloads the JWKS for an unknown ID, at most once per minute.
     *
     * @param string|null $kid Key ID. Without it the JWKS must contain exactly one signing key.
     * @return array<string, mixed>
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    public function key(?string $kid): array
    {
        $keys = Cache::read($this->cacheKey('jwks'), $this->cacheConfig);
        if (!is_array($keys)) {
            $key = $this->find($this->loadKeys(), $kid);
        } else {
            $key = $this->find($keys, $kid);
            $reloadKey = $this->cacheKey('jwks_reload');
            $now = DateTime::now()->getTimestamp();
            if (
                $key === null &&
                $now - (int)Cache::read($reloadKey, $this->cacheConfig) >= self::RELOAD_INTERVAL
            ) {
                Cache::write($reloadKey, $now, $this->cacheConfig);
                $key = $this->find($this->loadKeys(), $kid);
            }
        }

        return $key ?? throw new OidcException(LoginFailure::TOKEN_INVALID, 'No matching signing key.');
    }

    /**
     * @param array<mixed> $keys JWKS keys.
     * @param string|null $kid Key ID.
     * @return array<string, mixed>|null
     */
    private function find(array $keys, ?string $kid): ?array
    {
        $matches = array_values(array_filter(
            $keys,
            fn(mixed $key): bool => is_array($key)
                && ($key['use'] ?? 'sig') === 'sig'
                && ($kid === null || ($key['kid'] ?? null) === $kid),
        ));

        return $kid !== null || count($matches) === 1 ? ($matches[0] ?? null) : null;
    }

    /**
     * @return array<mixed>
     */
    private function loadKeys(): array
    {
        $keys = $this->fetch($this->endpoint('jwks_uri'))['keys'] ?? null;
        if (!is_array($keys) || $keys === []) {
            throw $this->unavailable('JWKS contains no keys.');
        }
        Cache::write($this->cacheKey('jwks'), $keys, $this->cacheConfig);

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    private function discovery(): array
    {
        if ($this->discovery !== null) {
            return $this->discovery;
        }
        $cached = Cache::read($this->cacheKey('discovery'), $this->cacheConfig);
        if (is_array($cached)) {
            return $this->discovery = $cached;
        }

        $document = $this->fetch(rtrim($this->issuer, '/') . '/.well-known/openid-configuration');
        if (($document['issuer'] ?? null) !== $this->issuer) {
            throw $this->unavailable('Discovery issuer does not match the configured issuer.');
        }
        // Plain HTTP endpoints are only acceptable when the configured issuer itself uses it (development).
        $pattern = str_starts_with($this->issuer, 'http://') ? '#^https?://#' : '#^https://#';
        foreach ([...self::REQUIRED_ENDPOINTS, ...self::OPTIONAL_ENDPOINTS] as $name) {
            if (!isset($document[$name]) && !in_array($name, self::REQUIRED_ENDPOINTS, true)) {
                continue;
            }
            if (!is_string($document[$name] ?? null) || !preg_match($pattern, $document[$name])) {
                throw $this->unavailable(sprintf('Discovery `%s` is missing or insecure.', $name));
            }
        }
        Cache::write($this->cacheKey('discovery'), $document, $this->cacheConfig);

        return $this->discovery = $document;
    }

    /**
     * @param string $url URL.
     * @return array<string, mixed>
     */
    private function fetch(string $url): array
    {
        try {
            $response = $this->client->get($url, [], ['headers' => ['Accept' => 'application/json']]);
        } catch (ClientExceptionInterface | RuntimeException $e) {
            throw $this->unavailable('Provider request failed.', $e);
        }
        $data = $response->getStatusCode() === 200 ? $response->getJson() : null;
        if (!is_array($data)) {
            throw $this->unavailable(sprintf('Provider answered %d without JSON.', $response->getStatusCode()));
        }

        return $data;
    }

    /**
     * @param string $type Cache entry type.
     * @return string
     */
    private function cacheKey(string $type): string
    {
        return 'openid_' . $type . '_' . sha1($this->issuer);
    }

    /**
     * @param string $message Message.
     * @param \Throwable|null $previous Previous exception.
     * @return \Thamey\OpenId\Oidc\OidcException
     */
    private function unavailable(string $message, ?Throwable $previous = null): OidcException
    {
        return new OidcException(LoginFailure::PROVIDER_UNAVAILABLE, $message, $previous);
    }
}
