<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Integration;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Thamey\OpenId\Authenticator\OpenIdConnectAuthenticator;
use Thamey\OpenId\Test\FakeProvider;

class ConfigurationTest extends OpenIdTestCase
{
    public function testParametersWinInAuthenticatorControllerAndIdentifier(): void
    {
        Configure::write('OpenId.loginRedirect', '/configured');
        Configure::write('OpenId.users.userMapper', fn(EntityInterface $user) => $user->set('role', 'configured'));
        Configure::write('TestApp.parameters', [
            'providers' => ['default' => ['scopes' => ['openid', 'groups']]],
            'users' => ['userMapper' => fn(EntityInterface $user) => $user->set('role', 'parameter')],
            'loginRedirect' => '/parameter',
        ]);

        $state = $this->startLogin();
        parse_str((string)parse_url($this->_response->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('openid groups', $query['scope']);

        $this->providerCallback($state);
        $this->assertRedirectEquals('/parameter');
        $this->assertSame('parameter', $this->getTableLocator()->get('Users')->find()->firstOrFail()->role);
    }

    public function testListsAndMapsAreReplacedAndPresentKeysWin(): void
    {
        Configure::write('OpenId.providers.default.scopes', ['openid', 'email']);
        Configure::write('OpenId.users.linkByEmail', true);
        $config = (new OpenIdConnectAuthenticator(null, [
            'providers' => ['default' => ['scopes' => ['openid']]],
            'users' => ['claimsMap' => ['email' => 'mail'], 'linkByEmail' => false],
            'logoutRedirect' => null,
        ]))->getOpenIdConfig();

        $this->assertSame(['openid'], $config->provider()['scopes']);
        $this->assertSame(FakeProvider::CLIENT_ID, $config->provider()['clientId']);
        $this->assertSame(['email' => 'mail'], $config->users()['claimsMap']);
        $this->assertFalse($config->users()['linkByEmail']);
        $this->assertNull($config->get('logoutRedirect'));
        $this->assertSame('/', $config->get('failureRedirect'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('rejectedProvider')]
    public function testRejectedParameters(array $parameters, string $name): void
    {
        try {
            new OpenIdConnectAuthenticator(null, $parameters);
            $this->fail('Parameter was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($name, $e->getMessage());
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    /**
     * @return array<array{array<string, mixed>, string}>
     */
    public static function rejectedProvider(): array
    {
        return [
            [['providers' => ['default' => ['clientId' => 's3cret']]], 'providers.default.clientId'],
            [['providers' => ['default' => ['clientSecret' => 's3cret']]], 'providers.default.clientSecret'],
            [['maxSessionAge' => null], 'maxSessionAge'],
            [['routes' => ['path' => '/s3cret']], 'routes.path'],
        ];
    }
}
