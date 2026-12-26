<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Middleware;

use Authentication\AuthenticationService;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\Http\Session;
use Cake\TestSuite\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Thamey\OpenId\Middleware\OpenIdMonitorMiddleware;
use Thamey\OpenId\Test\FakeProvider;

class OpenIdMonitorMiddlewareTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        FakeProvider::configure();
        $this->session = new class () extends Session {
            public int $renewed = 0;

            public function renew(): void
            {
                $this->renewed++;
            }
        };
        // Incomplete data fails the check without a database query.
        $this->session->write([
            'OpenId.session' => ['sub' => 'alice'],
            'Login' => 'user',
            'Impersonator' => 'admin',
            'Auth' => 'unrelated',
            'language' => 'de',
        ]);
    }

    protected function tearDown(): void
    {
        $this->session->destroy();
        parent::tearDown();
    }

    public function testRunningAfterAuthenticationThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->process(new AuthenticationService(), ['authentication' => new AuthenticationService()]);
    }

    public function testRemovesConfiguredKeysAndRenews(): void
    {
        $service = new AuthenticationService();
        $service->loadAuthenticator('Authentication.Session', [
            'sessionKey' => 'Login',
            'impersonateSessionKey' => 'Impersonator',
        ]);

        $this->process($service);

        $this->assertNull($this->session->read('OpenId.session'));
        $this->assertNull($this->session->read('Login'));
        $this->assertNull($this->session->read('Impersonator'));
        $this->assertSame('unrelated', $this->session->read('Auth'));
        $this->assertSame('de', $this->session->read('language'));
        $this->assertSame(1, $this->session->renewed);
    }

    public function testDestroysSessionWithoutSessionAuthenticator(): void
    {
        $this->process(new AuthenticationService());

        $this->assertNull($this->session->read('Login'));
        $this->assertNull($this->session->read('language'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function process(AuthenticationService $service, array $attributes = []): void
    {
        $request = new ServerRequest(['session' => $this->session]);
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(fn(): ResponseInterface => new Response());

        (new OpenIdMonitorMiddleware($service))->process($request, $handler);
    }
}
