<?php
declare(strict_types=1);

namespace Thamey\OpenId\Oidc;

use Cake\I18n\DateTime;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use SensitiveParameter;
use stdClass;
use Thamey\OpenId\LoginFailure;
use Throwable;

/**
 * Validates ID tokens and logout tokens.
 */
class TokenValidator
{
    private const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /**
     * @param \Thamey\OpenId\Oidc\ProviderMetadata $metadata Provider metadata.
     * @param string $clientId Client ID.
     * @param array<string> $allowedAlgorithms Accepted signature algorithms.
     * @param int $leeway Clock leeway in seconds.
     */
    public function __construct(
        private ProviderMetadata $metadata,
        private string $clientId,
        private array $allowedAlgorithms = ['RS256'],
        private int $leeway = 60,
    ) {
    }

    /**
     * @param string $token ID token.
     * @param string $nonce Nonce of the authorization request.
     * @return array<string, mixed> Claims.
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    public function validateIdToken(
        #[SensitiveParameter]
        string $token,
        string $nonce,
    ): array {
        $claims = $this->decode($token);
        $azp = $claims->azp ?? null;
        if ($azp !== null && $azp !== $this->clientId) {
            throw $this->invalid('Wrong `azp`.');
        }
        if ($azp === null && count((array)$claims->aud) > 1) {
            throw $this->invalid('`azp` is required with several audiences.');
        }
        if (!is_string($claims->nonce ?? null) || !hash_equals($nonce, $claims->nonce)) {
            throw $this->invalid('Wrong `nonce`.');
        }
        if (!$this->isIdentifier($claims->sub ?? null)) {
            throw $this->invalid('Missing or invalid `sub`.');
        }

        return (array)json_decode((string)json_encode($claims), true);
    }

    /**
     * @param string $token Logout token.
     * @return array{sub: string|null, sid: string|null, jti: string}
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    public function validateLogoutToken(
        #[SensitiveParameter]
        string $token,
    ): array {
        $claims = $this->decode($token);
        $events = $claims->events ?? null;
        if (!$events instanceof stdClass || !($events->{self::LOGOUT_EVENT} ?? null) instanceof stdClass) {
            throw $this->invalid('Not a logout token.');
        }
        if (property_exists($claims, 'nonce')) {
            throw $this->invalid('A logout token must not contain `nonce`.');
        }
        if (!$this->isIdentifier($claims->jti ?? null)) {
            throw $this->invalid('Missing or invalid `jti`.');
        }
        $sub = $claims->sub ?? null;
        $sid = $claims->sid ?? null;
        if (
            ($sub === null && $sid === null) ||
            ($sub !== null && !$this->isIdentifier($sub)) ||
            ($sid !== null && !$this->isIdentifier($sid))
        ) {
            throw $this->invalid('Missing or invalid `sub` / `sid`.');
        }

        return ['sub' => $sub, 'sid' => $sid, 'jti' => $claims->jti];
    }

    /**
     * Verifies the signature and the claims common to both token types.
     *
     * @param string $token JWT.
     * @return \stdClass
     */
    private function decode(
        #[SensitiveParameter]
        string $token,
    ): stdClass {
        $previousLeeway = JWT::$leeway;
        $previousTimestamp = JWT::$timestamp;
        $now = DateTime::now()->getTimestamp();
        try {
            $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token)[0]), true);
            $alg = $header['alg'] ?? null;
            // Symmetric algorithms are never accepted, whatever the configuration says.
            if (!is_string($alg) || !in_array($alg, $this->allowedAlgorithms, true) || str_starts_with($alg, 'HS')) {
                throw $this->invalid('Signature algorithm is not allowed.');
            }
            $kid = $header['kid'] ?? null;
            $key = JWK::parseKey($this->metadata->key(is_string($kid) ? $kid : null), $alg)
                ?? throw $this->invalid('Unsupported signing key.');

            JWT::$leeway = $this->leeway;
            JWT::$timestamp = $now;
            $claims = JWT::decode($token, $key);
        } catch (OidcException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new OidcException(LoginFailure::TOKEN_INVALID, 'Token rejected: ' . $e->getMessage(), $e);
        } finally {
            JWT::$leeway = $previousLeeway;
            JWT::$timestamp = $previousTimestamp;
        }

        if (($claims->iss ?? null) !== $this->metadata->issuer) {
            throw $this->invalid('Wrong `iss`.');
        }
        if (!in_array($this->clientId, (array)($claims->aud ?? []), true)) {
            throw $this->invalid('Wrong `aud`.');
        }
        if (!isset($claims->exp, $claims->iat)) {
            throw $this->invalid('`exp` and `iat` are required.');
        }
        if ($claims->iat > $now + $this->leeway) {
            throw $this->invalid('`iat` is in the future.');
        }

        return $claims;
    }

    /**
     * @param mixed $value Claim value.
     * @return bool Whether it is a non-empty string that fits the database columns.
     */
    private function isIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 255;
    }

    /**
     * @param string $message Message.
     * @return \Thamey\OpenId\Oidc\OidcException
     */
    private function invalid(string $message): OidcException
    {
        return new OidcException(LoginFailure::TOKEN_INVALID, $message);
    }
}
