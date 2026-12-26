<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Integration;

use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\Http\Client;
use Cake\Http\Exception\MethodNotAllowedException;
use Cake\Http\ServerRequest;
use Cake\Routing\Router;
use RuntimeException;
use Thamey\OpenId\Test\FakeProvider;

class SessionTest extends OpenIdTestCase
{
    public function testMaximumAgeIsAbsolute(): void
    {
        $this->login();
        Chronos::setTestNow(Chronos::now()->addHours(7));
        $this->assertLoggedIn();
        Chronos::setTestNow(Chronos::now()->addHours(1));
        $this->assertLoggedIn(false);
        $this->assertArrayNotHasKey('Auth', $this->_session);
        $this->assertArrayNotHasKey('session', $this->_session['OpenId']);
    }

    public function testRevocationBySid(): void
    {
        $this->login();
        $this->backchannel(['sub' => null, 'sid' => 'other', 'jti' => 'a']);
        $this->assertLoggedIn();
        $this->backchannel(['sub' => null, 'sid' => 's1', 'jti' => 'b']);
        $this->assertLoggedIn(false);
    }

    public function testRevocationBySubjectSparesLaterLogins(): void
    {
        $this->login();
        $this->backchannel(['sub' => 'alice']);
        $this->assertLoggedIn(false);

        Chronos::setTestNow(Chronos::now()->addSeconds(1));
        $this->login();
        $this->assertLoggedIn();
    }

    public function testSessionWithoutOpenIdDataIsUnaffected(): void
    {
        $user = $this->user(['email' => 'form@example.com']);
        $this->_session = ['Auth' => $user];
        Chronos::setTestNow(Chronos::now()->addDays(2));

        $this->assertLoggedIn();
    }

    public function testIncompleteDataEndsTheLogin(): void
    {
        $this->login();
        unset($this->_session['OpenId']['session']['login_time']);

        $this->assertLoggedIn(false);
        $this->assertArrayNotHasKey('Auth', $this->_session);
        $this->assertArrayNotHasKey('session', $this->_session['OpenId']);
    }

    public function testFailedCheckKeepsOtherSessionData(): void
    {
        $this->login();
        $this->_session['language'] = 'de';
        $this->backchannel();

        $this->assertLoggedIn(false);
        $this->assertSame('de', $this->_session['language']);
    }

    public function testMonitorMaxSessionAgeAppliesToChecksAndRevocations(): void
    {
        Configure::write('TestApp.monitorOptions', ['maxSessionAge' => 3600]);
        $this->login();
        $this->backchannel(['sub' => 'bob', 'sid' => 'other']);
        $revocation = $this->getTableLocator()->get('Thamey/OpenId.Revocations')->find()->firstOrFail();
        $this->assertSame(3660, $revocation->expires_at->getTimestamp() - $revocation->revoked_at->getTimestamp());

        Chronos::setTestNow(Chronos::now()->addSeconds(3599));
        $this->assertLoggedIn();
        Chronos::setTestNow(Chronos::now()->addSeconds(1));
        $this->assertLoggedIn(false);
    }

    public function testWithoutMonitorNothingExpiresAndBackchannelIsMissing(): void
    {
        Configure::write('TestApp.monitor', false);
        $this->login();
        Chronos::setTestNow(Chronos::now()->addDays(2));
        $this->backchannel();
        $this->assertResponseCode(404);
        $this->assertLoggedIn();

        $this->send('POST', '/openid/logout');
        $this->assertStringStartsWith(FakeProvider::ISSUER . '/logout?', $this->_response->getHeaderLine('Location'));
        $this->assertArrayNotHasKey('session', $this->_session['OpenId']);
        $this->assertLoggedIn(false);
    }

    public function testPrimaryKeySession(): void
    {
        Configure::write('TestApp.sessionAuthenticator', 'Authentication.PrimaryKeySession');
        $this->login();
        $id = $this->_session['Auth'];
        $this->assertIsInt($id);
        $data = $this->_session['OpenId']['session'];

        $this->send('GET', '/switch/' . $id);
        $this->assertSame($data, $this->_session['OpenId']['session']);
        $this->assertLoggedIn();

        $this->backchannel();
        $this->assertLoggedIn(false);
        $this->assertArrayNotHasKey('Auth', $this->_session);
    }

    public function testInterruptedCallbackLeavesNoData(): void
    {
        EventManager::instance()->on('Controller.initialize', function (EventInterface $event): void {
            if ($event->getSubject()->getRequest()->getParam('action') === 'callback') {
                throw new RuntimeException('interrupted');
            }
        });
        $state = $this->startLogin();
        $this->disableErrorHandlerMiddleware();
        try {
            $this->providerCallback($state);
            $this->fail('The callback was not interrupted.');
        } catch (RuntimeException $e) {
            $this->assertSame('interrupted', $e->getMessage());
        } finally {
            EventManager::instance()->off('Controller.initialize');
        }

        $this->assertArrayNotHasKey('session', $_SESSION['OpenId']);
        $this->assertArrayNotHasKey('Auth', $_SESSION);
    }

    public function testSetIdentityKeepsDataForSameUserOnly(): void
    {
        $this->login();
        $id = $this->_session['Auth']['id'];
        $data = $this->_session['OpenId']['session'];

        $this->send('GET', '/switch/' . $id);
        $this->assertSame($data, $this->_session['OpenId']['session']);

        $other = $this->user(['email' => 'other@example.com']);
        $this->send('GET', '/switch/' . $other->get('id'));
        $this->assertArrayNotHasKey('session', $this->_session['OpenId']);
        $this->assertLoggedIn();
    }

    public function testChecksApplyToRealUserWhileImpersonating(): void
    {
        $this->login();
        $this->_session['AuthImpersonate'] = $this->_session['Auth'];
        $this->_session['Auth'] = $this->user(['email' => 'other@example.com']);
        $this->assertLoggedIn();

        $this->backchannel(['sub' => 'alice']);
        $this->assertLoggedIn(false);
        $this->assertArrayNotHasKey('AuthImpersonate', $this->_session);
    }

    public function testInvalidAndReplayedLogoutTokens(): void
    {
        $this->backchannel(['jti' => 'once']);
        $this->assertResponseCode(200);
        $this->assertHeader('Cache-Control', 'no-store');

        $this->backchannel(['jti' => 'once']);
        $this->assertResponseCode(400);
        $this->assertHeader('Cache-Control', 'no-store');

        $this->send('POST', '/openid/backchannel-logout', ['logout_token' => 'garbage']);
        $this->assertResponseCode(400);
    }

    public function testBackchannelNeedsNoCsrfTokenAndPurges(): void
    {
        $this->backchannel(['jti' => 'old']);
        Chronos::setTestNow(Chronos::now()->addHours(9));
        $this->_csrfToken = false;
        $this->post('/openid/backchannel-logout', ['logout_token' => FakeProvider::logoutToken(['jti' => 'new'])]);

        $this->assertResponseCode(200);
        $revocations = $this->getTableLocator()->get('Thamey/OpenId.Revocations');
        $this->assertSame(['new'], $revocations->find()->all()->extract('jti')->toList());
    }

    public function testRpInitiatedLogout(): void
    {
        $this->login();
        $idToken = $this->_session['OpenId']['session']['id_token'];

        $this->send('POST', '/openid/logout');

        $location = $this->_response->getHeaderLine('Location');
        $this->assertStringStartsWith(FakeProvider::ISSUER . '/logout?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['id_token_hint' => $idToken, 'post_logout_redirect_uri' => 'https://app.test/'], $query);
        $this->assertLoggedIn(false);
    }

    public function testLocalLogout(): void
    {
        $this->login();
        Configure::write('OpenId.rpLogout', false);
        $this->send('POST', '/openid/logout');
        $this->assertRedirectEquals('/');
        $this->assertLoggedIn(false);

        Configure::write('OpenId.rpLogout', true);
        $this->_session = ['Auth' => $this->user(['email' => 'form@example.com'])];
        $this->send('POST', '/openid/logout');
        $this->assertRedirectEquals('/');
        $this->assertLoggedIn(false);
    }

    public function testLogoutWithUnavailableProviderIsLocal(): void
    {
        $this->login();
        Cache::clear('default');
        Client::clearMockResponses();
        FakeProvider::mock('GET', FakeProvider::ISSUER . '/.well-known/openid-configuration', [], 500);

        $this->send('POST', '/openid/logout');

        $this->assertRedirectEquals('/');
        $this->assertArrayNotHasKey('Auth', $this->_session);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function backchannel(array $claims = []): void
    {
        $session = $this->_session;
        $this->_session = [];
        $this->send('POST', '/openid/backchannel-logout', ['logout_token' => FakeProvider::logoutToken($claims)]);
        $this->_session = $session;
    }

    public function testLoginAndLogoutCanBeLinkedFromRequestsOfAnyMethod(): void
    {
        foreach (['GET' => 'logout', 'POST' => 'login'] as $method => $action) {
            $this->send($method, $method === 'GET' ? '/openid/login' : '/openid/backchannel-logout');
            Router::setRequest((new ServerRequest())->withEnv('REQUEST_METHOD', $method));

            $this->assertSame(
                '/openid/' . $action,
                Router::url(['plugin' => 'Thamey/OpenId', 'controller' => 'OpenId', 'action' => $action]),
            );
        }
    }

    public function testLogoutRequiresPost(): void
    {
        $this->disableErrorHandlerMiddleware();
        $this->expectException(MethodNotAllowedException::class);
        $this->send('GET', '/openid/logout');
    }
}
