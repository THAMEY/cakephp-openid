<?php
declare(strict_types=1);

namespace Thamey\OpenId\Oidc;

/**
 * An authorization code request with PKCE.
 */
class AuthorizationRequest
{
    public readonly string $state;

    public readonly string $nonce;

    public readonly string $verifier;

    public readonly string $url;

    /**
     * @param string $endpoint Authorization endpoint.
     * @param string $clientId Client ID.
     * @param string $redirectUri Redirect URI.
     * @param array<string> $scopes Scopes, `openid` is always requested.
     */
    public function __construct(string $endpoint, string $clientId, string $redirectUri, array $scopes)
    {
        $this->state = self::random();
        $this->nonce = self::random();
        $this->verifier = self::random();

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', array_unique(['openid', ...$scopes])),
            'state' => $this->state,
            'nonce' => $this->nonce,
            'code_challenge' => self::encode(hash('sha256', $this->verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        $this->url = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query;
    }

    /**
     * @return string
     */
    private static function random(): string
    {
        return self::encode(random_bytes(32));
    }

    /**
     * @param string $bytes Raw bytes.
     * @return string Base64url without padding.
     */
    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
