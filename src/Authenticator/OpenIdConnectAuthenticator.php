<?php
declare(strict_types=1);

namespace Thamey\OpenId\Authenticator;

use Authentication\Authenticator\AbstractAuthenticator;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Authentication\Identifier\IdentifierInterface;
use Cake\I18n\DateTime;
use Psr\Http\Message\ServerRequestInterface;
use Thamey\OpenId\Identifier\OpenIdConnectIdentifier;
use Thamey\OpenId\LoginFailure;
use Thamey\OpenId\Oidc\OidcException;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\SessionData;
use Thamey\OpenId\StateStore;

/**
 * Handles the authorization response on the callback path.
 */
class OpenIdConnectAuthenticator extends AbstractAuthenticator
{
    /**
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [];

    private ?ResultInterface $lastResult = null;

    /**
     * @var array<mixed>|string|null
     */
    private array|string|null $target = null;

    /**
     * @return \Authentication\Identifier\IdentifierInterface
     */
    public function getIdentifier(): IdentifierInterface
    {
        return $this->_identifier ??= new OpenIdConnectIdentifier();
    }

    /**
     * Result of the last authorization response, `null` if there was none.
     *
     * @return \Authentication\Authenticator\ResultInterface|null
     */
    public function getLastResult(): ?ResultInterface
    {
        return $this->lastResult;
    }

    /**
     * Redirect target of the successful login.
     *
     * @return array<mixed>|string|null
     */
    public function getTarget(): array|string|null
    {
        return $this->target;
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return \Authentication\Authenticator\ResultInterface
     */
    public function authenticate(ServerRequestInterface $request): ResultInterface
    {
        if (
            $request->getMethod() !== 'GET' ||
            rtrim($request->getUri()->getPath(), '/') !== OpenIdConfig::path('callback')
        ) {
            return new Result(null, ResultInterface::FAILURE_CREDENTIALS_MISSING);
        }

        try {
            return $this->lastResult = $this->handleResponse($request);
        } catch (OidcException $e) {
            return $this->lastResult = new Result(null, $e->failureCode, [$e->getMessage()]);
        }
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return \Authentication\Authenticator\ResultInterface
     * @throws \Thamey\OpenId\Oidc\OidcException
     */
    private function handleResponse(ServerRequestInterface $request): ResultInterface
    {
        $query = $request->getQueryParams();
        /** @var \Cake\Http\Session $session */
        $session = $request->getAttribute('session');

        $entry = (new StateStore($session))->consume($query['state'] ?? null);
        if ($entry === null) {
            throw new OidcException(LoginFailure::STATE_INVALID, 'Unknown or expired `state`.');
        }

        $metadata = OpenIdConfig::metadata();
        $issuer = $query['iss'] ?? null;
        if (($issuer !== null || $metadata->sendsIssuerParameter()) && $issuer !== $metadata->issuer) {
            throw new OidcException(LoginFailure::STATE_INVALID, 'Missing or wrong `iss` parameter.');
        }

        if (isset($query['error'])) {
            $error = is_string($query['error']) && preg_match('/^[a-z_]{1,64}$/', $query['error'])
                ? $query['error']
                : 'unknown';
            throw new OidcException(LoginFailure::OP_ERROR, 'Provider error: ' . $error);
        }
        $code = $query['code'] ?? null;
        if (!is_string($code) || $code === '') {
            throw new OidcException(LoginFailure::OP_ERROR, 'Response has no code.');
        }

        $client = OpenIdConfig::tokenClient();
        $tokens = $client->exchangeCode(
            $metadata->endpoint('token_endpoint'),
            $code,
            OpenIdConfig::redirectUri(),
            $entry['verifier'],
        );
        $claims = OpenIdConfig::tokenValidator($metadata)->validateIdToken($tokens['id_token'], $entry['nonce']);
        $sid = $claims['sid'] ?? null;

        $userInfoEndpoint = $metadata->optionalEndpoint('userinfo_endpoint');
        if (OpenIdConfig::provider()['useUserInfo'] && $userInfoEndpoint !== null) {
            if ($tokens['access_token'] === null) {
                throw new OidcException(LoginFailure::TOKEN_INVALID, 'Token response has no access token.');
            }
            $userInfo = $client->userInfo($userInfoEndpoint, $tokens['access_token']);
            if (($userInfo['sub'] ?? null) !== $claims['sub']) {
                throw new OidcException(LoginFailure::USERINFO_MISMATCH, 'UserInfo `sub` does not match.');
            }
            // A verification flag must never be applied to an address from another source.
            if (isset($userInfo['email'])) {
                unset($claims['email_verified']);
            } else {
                unset($userInfo['email_verified']);
            }
            $claims = array_merge($claims, $userInfo, ['iss' => $claims['iss'], 'sub' => $claims['sub']]);
        }

        $identifier = $this->getIdentifier();
        $user = $identifier->identify(['claims' => $claims]);
        if ($user === null) {
            $code = array_values($identifier->getErrors())[0] ?? LoginFailure::IDENTITY_NOT_FOUND;

            return new Result(null, $code, ['No user for these claims.']);
        }

        $session->write(SessionData::KEY, [
            'iss' => $claims['iss'],
            'sub' => $claims['sub'],
            'sid' => is_string($sid) ? $sid : null,
            'user' => (new SessionData())->userKey($user),
            'login_time' => DateTime::now()->getTimestamp(),
            'id_token' => $tokens['id_token'],
        ]);
        $this->target = $entry['target'];

        return new Result($user, ResultInterface::SUCCESS);
    }
}
