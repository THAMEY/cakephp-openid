<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Integration;

use Cake\Chronos\Chronos;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventManager;
use Cake\Http\Client;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use TestApp\Application;
use Thamey\OpenId\Test\FakeProvider;

abstract class OpenIdTestCase extends TestCase
{
    use IntegrationTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Chronos::setTestNow();
        Chronos::setTestNow(Chronos::now());
        Configure::delete('TestApp');
        FakeProvider::configure();
        FakeProvider::mockMetadata();
        $this->configApplication(Application::class, [dirname(__DIR__, 2) . '/test_app/config']);
        $this->getTableLocator()->get('Users')->deleteAll([]);
        $this->getTableLocator()->get('Thamey/OpenId.Revocations')->deleteAll([]);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        EventManager::instance()->off('OpenId.beforeSave');
        parent::tearDown();
    }

    /**
     * Sends a request and keeps the session for the next one.
     *
     * @param array<mixed> $data
     */
    protected function send(string $method, string $url, array $data = []): void
    {
        $_SESSION = [];
        $this->enableCsrfToken();
        $this->_sendRequest($url, $method, $data);
        $this->_session = $_SESSION;
    }

    protected function startLogin(string $query = ''): string
    {
        $this->send('GET', '/openid/login' . $query);
        $location = $this->_response->getHeaderLine('Location');
        $this->assertStringStartsWith(FakeProvider::ISSUER . '/authorize?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);

        return $params['state'];
    }

    /**
     * @param array<string, mixed> $claims Claims of the ID token.
     * @param array<string, mixed>|null $userInfo UserInfo response.
     */
    protected function providerCallback(string $state, array $claims = [], ?array $userInfo = null): void
    {
        $claims += [
            'sub' => 'alice',
            'email' => 'alice@example.com',
            'email_verified' => true,
            'name' => 'Alice',
            'sid' => 's1',
            'nonce' => $this->_session['OpenId']['states'][$state]['nonce'] ?? 'none',
        ];
        Client::clearMockResponses();
        FakeProvider::mockMetadata();
        FakeProvider::mock('POST', FakeProvider::ISSUER . '/token', [
            'id_token' => FakeProvider::token($claims),
            'access_token' => 'a',
        ]);
        FakeProvider::mock('GET', FakeProvider::ISSUER . '/userinfo', $userInfo ?? ['sub' => $claims['sub']]);
        $this->send('GET', '/openid/callback?' . http_build_query([
            'code' => 'c',
            'state' => $state,
            'iss' => FakeProvider::ISSUER,
        ]));
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected function login(array $claims = []): void
    {
        $this->providerCallback($this->startLogin(), $claims);
        $this->assertNotEmpty($this->_session['Auth'] ?? null, 'Login failed: ' . $this->failure());
    }

    protected function failure(): ?string
    {
        return $this->_session['OpenId']['failure'] ?? null;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function user(array $data): EntityInterface
    {
        $table = $this->getTableLocator()->get('Users');

        return $table->saveOrFail($table->newEntity($data, ['accessibleFields' => ['*' => true]]));
    }

    protected function assertLoggedIn(bool $expected = true): void
    {
        $this->send('GET', '/protected');
        if ($expected) {
            $this->assertResponseContains('user ');
        } else {
            $this->assertRedirectContains('/openid/login');
        }
    }
}
