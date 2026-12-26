<?php
declare(strict_types=1);

namespace TestApp;

use Authentication\AuthenticationService;
use Authentication\AuthenticationServiceInterface;
use Authentication\AuthenticationServiceProviderInterface;
use Authentication\Middleware\AuthenticationMiddleware;
use Cake\Core\Configure;
use Cake\Http\BaseApplication;
use Cake\Http\Middleware\BodyParserMiddleware;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Http\MiddlewareQueue;
use Cake\Routing\Middleware\RoutingMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Thamey\OpenId\Middleware\OpenIdMonitorMiddleware;

class Application extends BaseApplication implements AuthenticationServiceProviderInterface
{
    public function bootstrap(): void
    {
        $this->addPlugin('Thamey/OpenId');
    }

    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        $csrf = new CsrfProtectionMiddleware();
        $csrf->skipCheckCallback(
            fn(ServerRequestInterface $request): bool => $request->getParam('plugin') === 'Thamey/OpenId'
                && $request->getParam('action') === 'backchannelLogout',
        );

        $middlewareQueue
            ->add(new RoutingMiddleware($this))
            ->add(new BodyParserMiddleware())
            ->add($csrf);
        if (Configure::read('TestApp.monitor', true)) {
            $middlewareQueue->add(new OpenIdMonitorMiddleware(
                $this,
                (array)Configure::read('TestApp.monitorOptions'),
            ));
        }

        return $middlewareQueue->add(new AuthenticationMiddleware($this));
    }

    public function getAuthenticationService(ServerRequestInterface $request): AuthenticationServiceInterface
    {
        $service = new AuthenticationService([
            'unauthenticatedRedirect' => '/openid/login',
            'queryParam' => 'redirect',
        ]);
        $service->loadAuthenticator(Configure::read('TestApp.sessionAuthenticator', 'Authentication.Session'));
        $service->loadAuthenticator('Thamey/OpenId.OpenIdConnect', (array)Configure::read('TestApp.parameters'));

        return $service;
    }
}
