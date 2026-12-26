<?php
declare(strict_types=1);

namespace Thamey\OpenId\Middleware;

use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Authentication\AuthenticationServiceProviderInterface;
use Authentication\Authenticator\SessionAuthenticator;
use Cake\Http\Session;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\SessionData;

/**
 * Ends revoked and too old OpenID sessions and enables the back-channel logout route.
 *
 * Must run directly before `AuthenticationMiddleware`.
 */
class OpenIdMonitorMiddleware implements MiddlewareInterface
{
    use LocatorAwareTrait;

    /**
     * Request attribute of monitored requests, holds the effective `maxSessionAge`.
     */
    public const ATTRIBUTE = 'openIdMonitor';

    private int $maxSessionAge;

    /**
     * @param \Authentication\AuthenticationServiceInterface|\Authentication\AuthenticationServiceProviderInterface $subject Same as for `AuthenticationMiddleware`.
     * @param array{maxSessionAge?: int} $options Overrides of the `OpenId` configuration.
     */
    public function __construct(
        private AuthenticationServiceInterface|AuthenticationServiceProviderInterface $subject,
        array $options = [],
    ) {
        $this->maxSessionAge = (int)(array_key_exists('maxSessionAge', $options)
            ? $options['maxSessionAge']
            : (new OpenIdConfig())->get('maxSessionAge'));
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Psr\Http\Server\RequestHandlerInterface $handler Handler.
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \RuntimeException When running after `AuthenticationMiddleware`.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // In that order the identity would be written back into the cleared session.
        if ($request->getAttribute('authentication') !== null) {
            throw new RuntimeException(
                '`OpenIdMonitorMiddleware` must be added before `AuthenticationMiddleware`.',
            );
        }
        $request = $request->withAttribute(self::ATTRIBUTE, $this->maxSessionAge);

        /** @var \Cake\Http\Session $session */
        $session = $request->getAttribute('session');
        $data = $session->read(SessionData::KEY);
        if ($data !== null && !$this->isValid((array)$data)) {
            $this->endLogin($request, $session);
        }

        return $handler->handle($request);
    }

    /**
     * @param array<string, mixed> $data OpenID session data.
     * @return bool
     */
    private function isValid(array $data): bool
    {
        if (!isset($data['iss'], $data['sub'], $data['user'], $data['login_time'], $data['id_token'])) {
            return false;
        }
        if (DateTime::now()->getTimestamp() - $data['login_time'] >= $this->maxSessionAge) {
            return false;
        }

        /** @var \Thamey\OpenId\Model\Table\RevocationsTable $revocations */
        $revocations = $this->fetchTable('Thamey/OpenId.Revocations');

        return !$revocations->isRevoked($data['iss'], $data['sub'], $data['sid'] ?? null, $data['login_time']);
    }

    /**
     * Removes identity, impersonation and OpenID data; other session data is kept.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param \Cake\Http\Session $session Session.
     * @return void
     */
    private function endLogin(ServerRequestInterface $request, Session $session): void
    {
        $service = $this->subject instanceof AuthenticationServiceProviderInterface
            ? $this->subject->getAuthenticationService($request)
            : $this->subject;

        $found = false;
        foreach ($service instanceof AuthenticationService ? $service->authenticators() : [] as $authenticator) {
            if ($authenticator instanceof SessionAuthenticator) {
                $found = true;
                $session->delete($authenticator->getConfig('sessionKey'));
                $session->delete($authenticator->getConfig('impersonateSessionKey'));
            }
        }

        // The identity keys are unknown, so nothing of the session can be kept.
        if (!$found) {
            $session->destroy();

            return;
        }
        $session->delete(SessionData::KEY);
        $session->renew();
    }
}
