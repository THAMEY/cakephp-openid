<?php
declare(strict_types=1);

namespace Thamey\OpenId\Controller;

use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Cake\Controller\Controller;
use Cake\Http\Response;
use Cake\Log\Log;
use RuntimeException;
use Thamey\OpenId\Authenticator\OpenIdConnectAuthenticator;
use Thamey\OpenId\LoginFailure;
use Thamey\OpenId\Middleware\OpenIdMonitorMiddleware;
use Thamey\OpenId\Oidc\AuthorizationRequest;
use Thamey\OpenId\Oidc\OidcException;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\SessionData;
use Thamey\OpenId\StateStore;

/**
 * Login, callback and logout endpoints.
 */
class OpenIdController extends Controller
{
    /**
     * Starts the login.
     *
     * @return \Cake\Http\Response|null
     */
    public function login(): ?Response
    {
        $this->request->allowMethod('get');
        $service = $this->service();
        $config = $this->config($service);
        $target = $service->getLoginRedirect($this->request) ?? $config->get('loginRedirect');
        if ($this->request->getAttribute($service->getIdentityAttribute()) !== null) {
            return $this->redirect($target);
        }

        $provider = $config->provider();
        try {
            $authorization = new AuthorizationRequest(
                $config->metadata()->endpoint('authorization_endpoint'),
                (string)$provider['clientId'],
                $config->redirectUri(),
                (array)$provider['scopes'],
            );
        } catch (OidcException $e) {
            return $this->loginFailed($e->failureCode, $e->getMessage());
        }

        (new StateStore($this->request->getSession()))->add($authorization->state, [
            'nonce' => $authorization->nonce,
            'verifier' => $authorization->verifier,
            'target' => $target,
        ], (int)$config->get('stateTtl'));

        return $this->redirect($authorization->url);
    }

    /**
     * Evaluates the outcome of `OpenIdConnectAuthenticator`.
     *
     * @return \Cake\Http\Response|null
     */
    public function callback(): ?Response
    {
        $this->request->allowMethod('get');
        $service = $this->service();
        $authenticator = $this->connectAuthenticator($service);

        if ($this->request->getAttribute($service->getIdentityAttribute()) !== null) {
            $provider = $service->getAuthenticationProvider();
            if ($provider instanceof OpenIdConnectAuthenticator) {
                LoginFailure::clear($this->request);

                return $this->redirect($provider->getTarget() ?? $this->config($service)->get('loginRedirect'));
            }
            (new StateStore($this->request->getSession()))->consume($this->request->getQuery('state'));

            return $this->loginFailed(LoginFailure::ALREADY_AUTHENTICATED, 'A user is already logged in.');
        }

        $result = $authenticator->getLastResult();

        return $this->loginFailed(
            $result?->getStatus() ?? LoginFailure::STATE_INVALID,
            implode(' ', $result?->getErrors() ?? []),
        );
    }

    /**
     * Local and provider logout.
     *
     * @return \Cake\Http\Response|null
     */
    public function logout(): ?Response
    {
        $this->request->allowMethod('post');
        $service = $this->service();
        $config = $this->config($service);
        $data = $this->request->getSession()->read(SessionData::KEY);

        $result = $service->clearIdentity($this->request, $this->response);
        /** @var \Cake\Http\ServerRequest $request */
        $request = $result['request'];
        /** @var \Cake\Http\Response $response */
        $response = $result['response'];
        $this->setRequest($request);
        $this->setResponse($response);

        $target = $config->get('logoutRedirect');
        if (!empty($data['id_token']) && $config->get('rpLogout')) {
            try {
                $endpoint = $config->metadata()->optionalEndpoint('end_session_endpoint');
            } catch (OidcException $e) {
                Log::warning('OpenID: logout at the provider skipped. ' . $e->getMessage());
                $endpoint = null;
            }
            if ($endpoint !== null) {
                $target = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
                    'id_token_hint' => $data['id_token'],
                    'post_logout_redirect_uri' => OpenIdConfig::absoluteUrl($target),
                ]);
            }
        }

        return $this->redirect($target);
    }

    /**
     * Receives a logout token from the provider.
     *
     * @return \Cake\Http\Response
     */
    public function backchannelLogout(): Response
    {
        $config = $this->config($this->service());
        // Without the monitor revocations would have no effect.
        $maxSessionAge = $this->request->getAttribute(OpenIdMonitorMiddleware::ATTRIBUTE);
        if ($maxSessionAge === null) {
            return $this->response->withStatus(404);
        }
        $this->request->allowMethod('post');
        $response = $this->response->withHeader('Cache-Control', 'no-store');

        /** @var \Thamey\OpenId\Model\Table\RevocationsTable $revocations */
        $revocations = $this->fetchTable('Thamey/OpenId.Revocations');
        try {
            $token = $this->request->getData('logout_token');
            if (!is_string($token) || $token === '') {
                throw new OidcException(LoginFailure::TOKEN_INVALID, 'No logout token.');
            }
            $metadata = $config->metadata();
            $claims = $config->tokenValidator($metadata)->validateLogoutToken($token);
            $stored = $revocations->revoke(
                $metadata->issuer,
                $claims['sub'],
                $claims['sid'],
                $claims['jti'],
                (int)$maxSessionAge + (int)$config->get('leeway'),
            );
            if (!$stored) {
                throw new OidcException(LoginFailure::TOKEN_INVALID, 'Logout token was used before.');
            }
        } catch (OidcException $e) {
            Log::warning('OpenID: back-channel logout rejected. ' . $e->getMessage());

            return $response
                ->withStatus(400)
                ->withType('json')
                ->withStringBody((string)json_encode(['error' => 'invalid_request']));
        }

        $revocations->purge();

        return $response->withStatus(200);
    }

    /**
     * @param string $code Failure code.
     * @param string $message Log message without tokens or secrets.
     * @return \Cake\Http\Response|null
     */
    private function loginFailed(string $code, string $message): ?Response
    {
        Log::warning(sprintf('OpenID: login failed with `%s`. %s', $code, $message));
        LoginFailure::record($this->request, $code);

        return $this->redirect($this->config($this->service())->get('failureRedirect'));
    }

    /**
     * @return \Authentication\AuthenticationServiceInterface
     */
    private function service(): AuthenticationServiceInterface
    {
        $service = $this->request->getAttribute('authentication');
        if (!$service instanceof AuthenticationServiceInterface) {
            throw new RuntimeException('The `AuthenticationMiddleware` is not active for this route.');
        }

        return $service;
    }

    /**
     * @param \Authentication\AuthenticationServiceInterface $service Service.
     * @return \Thamey\OpenId\OpenIdConfig The configuration held by the authenticator.
     */
    private function config(AuthenticationServiceInterface $service): OpenIdConfig
    {
        return $this->connectAuthenticator($service)->getOpenIdConfig();
    }

    /**
     * @param \Authentication\AuthenticationServiceInterface $service Service.
     * @return \Thamey\OpenId\Authenticator\OpenIdConnectAuthenticator
     */
    private function connectAuthenticator(AuthenticationServiceInterface $service): OpenIdConnectAuthenticator
    {
        if ($service instanceof AuthenticationService) {
            foreach ($service->authenticators() as $authenticator) {
                if ($authenticator instanceof OpenIdConnectAuthenticator) {
                    return $authenticator;
                }
            }
        }

        throw new RuntimeException('The `Thamey/OpenId.OpenIdConnect` authenticator is not loaded.');
    }
}
