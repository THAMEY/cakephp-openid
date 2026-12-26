<?php
declare(strict_types=1);

namespace Thamey\OpenId\Authenticator;

use ArrayAccess;
use Authentication\Authenticator\AbstractAuthenticator;
use Authentication\Authenticator\PersistenceInterface;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Authentication\Identifier\IdentifierInterface;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Thamey\OpenId\Identifier\OpenIdConnectIdentifier;
use Thamey\OpenId\LoginFailure;
use Thamey\OpenId\Oidc\OidcException;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\SessionData;
use Thamey\OpenId\StateStore;

/**
 * Handles the authorization response on the callback path and maintains the OpenID session data.
 */
class OpenIdConnectAuthenticator extends AbstractAuthenticator implements PersistenceInterface
{
    use LocatorAwareTrait;

    /**
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [];

    private ?ResultInterface $lastResult = null;

    /**
     * @var array<mixed>|string|null
     */
    private array|string|null $target = null;

    private OpenIdConfig $openIdConfig;

    /**
     * Session data to write with the next persisted identity of the same user.
     *
     * @var array<string, mixed>|null
     */
    private ?array $pending = null;

    /**
     * @param \Authentication\Identifier\IdentifierInterface|null $identifier Identifier.
     * @param array<string, mixed> $config Parameters, structured like the `OpenId` configuration.
     * @throws \InvalidArgumentException For settings that cannot be given as a parameter.
     */
    public function __construct(?IdentifierInterface $identifier = null, array $config = [])
    {
        $this->openIdConfig = new OpenIdConfig($config);
        parent::__construct($identifier, $config);
    }

    /**
     * The effective configuration.
     *
     * @return \Thamey\OpenId\OpenIdConfig
     */
    public function getOpenIdConfig(): OpenIdConfig
    {
        return $this->openIdConfig;
    }

    /**
     * @return \Authentication\Identifier\IdentifierInterface
     */
    public function getIdentifier(): IdentifierInterface
    {
        $this->_identifier ??= new OpenIdConnectIdentifier();
        if ($this->_identifier instanceof OpenIdConnectIdentifier) {
            $this->_identifier->setOpenIdConfig($this->openIdConfig);
        }

        return $this->_identifier;
    }

    /**
     * Writes the OpenID session data of a login, or restores it after `clearIdentity()` for the same user.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Message\ResponseInterface $response Response.
     * @param \ArrayAccess<string, mixed>|array<string, mixed> $identity Identity.
     * @return array{request: \Psr\Http\Message\ServerRequestInterface, response: \Psr\Http\Message\ResponseInterface}
     */
    public function persistIdentity(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ArrayAccess|array $identity,
    ): array {
        if ($this->pending !== null) {
            if ($this->pending['user'] === $this->userKey($identity)) {
                $request->getAttribute('session')->write(SessionData::KEY, $this->pending);
            }
            $this->pending = null;
        }

        return ['request' => $request, 'response' => $response];
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Message\ResponseInterface $response Response.
     * @return array{request: \Psr\Http\Message\ServerRequestInterface, response: \Psr\Http\Message\ResponseInterface}
     */
    public function clearIdentity(ServerRequestInterface $request, ResponseInterface $response): array
    {
        /** @var \Cake\Http\Session $session */
        $session = $request->getAttribute('session');
        $this->pending = $session->read(SessionData::KEY) ?? $this->pending;
        $session->delete(SessionData::KEY);

        return ['request' => $request, 'response' => $response];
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

        $metadata = $this->openIdConfig->metadata();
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

        $client = $this->openIdConfig->tokenClient();
        $tokens = $client->exchangeCode(
            $metadata->endpoint('token_endpoint'),
            $code,
            $this->openIdConfig->redirectUri(),
            $entry['verifier'],
        );
        $claims = $this->openIdConfig->tokenValidator($metadata)->validateIdToken($tokens['id_token'], $entry['nonce']);
        $sid = $claims['sid'] ?? null;

        $userInfoEndpoint = $metadata->optionalEndpoint('userinfo_endpoint');
        if ($this->openIdConfig->provider()['useUserInfo'] && $userInfoEndpoint !== null) {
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

        $this->pending = [
            'iss' => $claims['iss'],
            'sub' => $claims['sub'],
            'sid' => is_string($sid) ? $sid : null,
            'user' => $this->userKey($user),
            'login_time' => DateTime::now()->getTimestamp(),
            'id_token' => $tokens['id_token'],
        ];
        $this->target = $entry['target'];

        return new Result($user, ResultInterface::SUCCESS);
    }

    /**
     * Comparable form of the primary key of a user.
     *
     * @param \ArrayAccess<string, mixed>|array<string, mixed> $identity User data.
     * @return string
     */
    private function userKey(ArrayAccess|array $identity): string
    {
        $primaryKey = (array)$this->fetchTable($this->openIdConfig->users()['model'])->getPrimaryKey();

        return (string)json_encode(array_map(
            fn(string $field): string => (string)($identity[$field] ?? ''),
            $primaryKey,
        ));
    }
}
