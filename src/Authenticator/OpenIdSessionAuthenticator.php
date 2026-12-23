<?php
declare(strict_types=1);

namespace Thamey\OpenId\Authenticator;

use ArrayAccess;
use Authentication\Authenticator\Result;
use Authentication\Authenticator\ResultInterface;
use Authentication\Authenticator\SessionAuthenticator;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\SessionData;

/**
 * Session authenticator that ends revoked and too old OpenID sessions.
 *
 * Replaces `Authentication.Session`.
 */
class OpenIdSessionAuthenticator extends SessionAuthenticator
{
    use LocatorAwareTrait;

    /**
     * Data removed by `clearIdentity()` in this request, restored by `setIdentity()` for the same user.
     *
     * @var array<string, mixed>|null
     */
    private ?array $cleared = null;

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return \Authentication\Authenticator\ResultInterface
     */
    public function authenticate(ServerRequestInterface $request): ResultInterface
    {
        /** @var \Cake\Http\Session $session */
        $session = $request->getAttribute('session');
        $data = $session->read(SessionData::KEY);
        if ($data !== null) {
            if (!$session->read($this->getConfig('sessionKey'))) {
                $session->delete(SessionData::KEY);
            } elseif (!$this->isValidSession((array)$data)) {
                $session->delete($this->getConfig('sessionKey'));
                $session->delete($this->getConfig('impersonateSessionKey'));
                $session->delete(SessionData::KEY);
                $session->renew();

                return new Result(null, ResultInterface::FAILURE_IDENTITY_NOT_FOUND);
            }
        }

        return parent::authenticate($request);
    }

    /**
     * @inheritDoc
     */
    public function persistIdentity(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ArrayAccess|array $identity,
    ): array {
        $result = parent::persistIdentity($request, $response, $identity);
        if ($this->cleared !== null) {
            if ($this->cleared['user'] === (new SessionData())->userKey($identity)) {
                $request->getAttribute('session')->write(SessionData::KEY, $this->cleared);
            }
            $this->cleared = null;
        }

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function clearIdentity(ServerRequestInterface $request, ResponseInterface $response): array
    {
        /** @var \Cake\Http\Session $session */
        $session = $request->getAttribute('session');
        $this->cleared = $session->read(SessionData::KEY) ?? $this->cleared;
        $session->delete(SessionData::KEY);

        return parent::clearIdentity($request, $response);
    }

    /**
     * @param array<string, mixed> $data OpenID session data.
     * @return bool
     */
    private function isValidSession(array $data): bool
    {
        if (!isset($data['iss'], $data['sub'], $data['login_time'])) {
            return false;
        }
        if (DateTime::now()->getTimestamp() - $data['login_time'] >= (int)OpenIdConfig::get('maxSessionAge')) {
            return false;
        }
        if (!OpenIdConfig::get('backchannelLogout')) {
            return true;
        }

        /** @var \Thamey\OpenId\Model\Table\RevocationsTable $revocations */
        $revocations = $this->fetchTable('Thamey/OpenId.Revocations');

        return !$revocations->isRevoked($data['iss'], $data['sub'], $data['sid'] ?? null, $data['login_time']);
    }
}
