<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Integration;

use Cake\Chronos\Chronos;
use Cake\Http\Client;
use Thamey\OpenId\Test\FakeProvider;

class LoginTest extends OpenIdTestCase
{
    public function testLoginCreatesUserAndRedirectsToTarget(): void
    {
        $state = $this->startLogin('?redirect=%2Fprotected%3Fa%3D1');
        $this->providerCallback($state);

        $this->assertRedirectEquals('/protected?a=1');
        $this->assertSame('alice', $this->_session['OpenId']['session']['sub']);
        $this->assertSame('s1', $this->_session['OpenId']['session']['sid']);
        $user = $this->getTableLocator()->get('Users')->find()->firstOrFail();
        $this->assertSame(['alice@example.com', 'Alice', 'alice'], [$user->email, $user->name, $user->openid_subject]);
        $this->assertLoggedIn();
    }

    public function testForeignRedirectIsIgnored(): void
    {
        $this->providerCallback($this->startLogin('?redirect=https%3A%2F%2Fevil.test%2F'));

        $this->assertRedirectEquals('/');
    }

    public function testLoginWithIdentityDoesNotContactProvider(): void
    {
        $this->login();
        Client::clearMockResponses();

        $this->send('GET', '/openid/login?redirect=%2Fprotected');

        $this->assertRedirectEquals('/protected');
    }

    public function testParallelLoginsAndSingleUseState(): void
    {
        $first = $this->startLogin();
        $second = $this->startLogin();
        $this->providerCallback($first, [], ['sub' => 'mallory']);
        $this->assertSame('userinfo_mismatch', $this->failure());

        $this->providerCallback($first);
        $this->assertSame('state_invalid', $this->failure());

        $this->providerCallback($second);
        $this->assertNull($this->failure());
        $this->assertLoggedIn();
    }

    public function testExpiredState(): void
    {
        $state = $this->startLogin();
        Chronos::setTestNow(Chronos::now()->addSeconds(601));
        $this->providerCallback($state);

        $this->assertSame('state_invalid', $this->failure());
        $this->assertRedirectEquals('/');
    }

    public function testOldestStateIsDropped(): void
    {
        $first = $this->startLogin();
        for ($i = 0; $i < 10; $i++) {
            $this->startLogin();
        }

        $this->assertCount(10, $this->_session['OpenId']['states']);
        $this->assertArrayNotHasKey($first, $this->_session['OpenId']['states']);
    }

    public function testProviderErrorConsumesState(): void
    {
        $state = $this->startLogin();
        $this->send('GET', '/openid/callback?error=access_denied&state=' . $state
            . '&iss=' . urlencode(FakeProvider::ISSUER));

        $this->assertSame('op_error', $this->failure());
        $this->assertSame([], $this->_session['OpenId']['states']);
    }

    public function testIssuerParameterIsRequired(): void
    {
        $state = $this->startLogin();
        $this->send('GET', '/openid/callback?code=c&state=' . $state);

        $this->assertSame('state_invalid', $this->failure());
    }

    public function testCallbackWhileLoggedInKeepsIdentity(): void
    {
        $state = $this->startLogin();
        $this->login();
        $id = $this->_session['Auth']['id'];

        $this->providerCallback($state, ['sub' => 'bob', 'email' => 'bob@example.com']);

        $this->assertSame('already_authenticated', $this->failure());
        $this->assertSame($id, $this->_session['Auth']['id']);
        $this->assertArrayNotHasKey($state, $this->_session['OpenId']['states']);
    }

    public function testUnavailableProvider(): void
    {
        Client::clearMockResponses();
        FakeProvider::mock('GET', FakeProvider::ISSUER . '/.well-known/openid-configuration', [], 500);

        $this->send('GET', '/openid/login');

        $this->assertRedirectEquals('/');
        $this->assertSame('provider_unavailable', $this->failure());
    }

    public function testUnverifiedUserInfoEmailDoesNotInheritVerification(): void
    {
        $this->providerCallback($this->startLogin(), [], ['sub' => 'alice', 'email' => 'other@example.com']);

        $this->assertSame('email_unverified', $this->failure());
    }
}
