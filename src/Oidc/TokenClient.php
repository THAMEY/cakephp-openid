<?php
declare(strict_types=1);

namespace Thamey\OpenId\Oidc;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Closure;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use SensitiveParameter;
use Thamey\OpenId\LoginFailure;

/**
 * Code exchange and UserInfo request.
 */
class TokenClient
{
    private Client $client;

    /**
     * @param string $clientId Client ID.
     * @param string $clientSecret Client secret.
     * @param string $authMethod `client_secret_basic`, `client_secret_post` or `none`.
     * @param \Cake\Http\Client|null $client HTTP client.
     */
    public function __construct(
        private string $clientId,
        #[SensitiveParameter]
        private string $clientSecret,
        private string $authMethod = 'client_secret_basic',
        ?Client $client = null,
    ) {
        if (!in_array($authMethod, ['client_secret_basic', 'client_secret_post', 'none'], true)) {
            throw new RuntimeException(sprintf('Unsupported `clientAuthMethod` `%s`.', $authMethod));
        }
        $this->client = $client ?? new Client(['timeout' => 10]);
    }

    /**
     * @param string $endpoint Token endpoint.
     * @param string $code Authorization code.
     * @param string $redirectUri Redirect URI of the authorization request.
     * @param string $verifier PKCE verifier.
     * @return array{id_token: string, access_token: string|null}
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    public function exchangeCode(
        string $endpoint,
        #[SensitiveParameter]
        string $code,
        string $redirectUri,
        #[SensitiveParameter]
        string $verifier,
    ): array {
        $data = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ];
        $headers = ['Accept' => 'application/json'];
        if ($this->authMethod === 'client_secret_basic') {
            $headers['Authorization'] = 'Basic ' . base64_encode(
                urlencode($this->clientId) . ':' . urlencode($this->clientSecret),
            );
        } else {
            $data['client_id'] = $this->clientId;
            if ($this->authMethod === 'client_secret_post') {
                $data['client_secret'] = $this->clientSecret;
            }
        }

        $tokens = $this->send(
            'Token',
            fn(): Response => $this->client->post($endpoint, $data, ['headers' => $headers]),
        );
        if (!is_string($tokens['id_token'] ?? null)) {
            throw new OidcException(LoginFailure::TOKEN_INVALID, 'Token response has no ID token.');
        }
        $accessToken = $tokens['access_token'] ?? null;

        return ['id_token' => $tokens['id_token'], 'access_token' => is_string($accessToken) ? $accessToken : null];
    }

    /**
     * @param string $endpoint UserInfo endpoint.
     * @param string $accessToken Access token.
     * @return array<string, mixed>
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    public function userInfo(
        string $endpoint,
        #[SensitiveParameter]
        string $accessToken,
    ): array {
        return $this->send('UserInfo', fn(): Response => $this->client->get($endpoint, [], [
            'headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken],
        ]));
    }

    /**
     * @param string $name Request name for log messages.
     * @param \Closure(): \Cake\Http\Client\Response $request Request.
     * @return array<string, mixed>
     */
    private function send(string $name, Closure $request): array
    {
        try {
            $response = $request();
        } catch (ClientExceptionInterface | RuntimeException $e) {
            throw new OidcException(LoginFailure::PROVIDER_UNAVAILABLE, $name . ' request failed.', $e);
        }

        $status = $response->getStatusCode();
        $data = $response->getJson();
        if ($status !== 200 || !is_array($data)) {
            throw new OidcException(
                $status >= 400 && $status < 500 ? LoginFailure::OP_ERROR : LoginFailure::PROVIDER_UNAVAILABLE,
                sprintf('%s request answered %d without usable data.', $name, $status),
            );
        }

        return $data;
    }
}
