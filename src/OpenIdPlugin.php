<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use Cake\Console\CommandCollection;
use Cake\Core\BasePlugin;
use Cake\Routing\RouteBuilder;
use Thamey\OpenId\Command\PurgeRevocationsCommand;

/**
 * Plugin for OpenID Connect login.
 */
class OpenIdPlugin extends BasePlugin
{
    protected bool $middlewareEnabled = false;

    protected bool $servicesEnabled = false;

    /**
     * @param \Cake\Routing\RouteBuilder $routes Route builder.
     * @return void
     */
    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin(
            'Thamey/OpenId',
            ['path' => OpenIdConfig::routesPath()],
            function (RouteBuilder $builder): void {
                // Not restricted by method: a restricted route cannot be linked from a request using another
                // method, e.g. a logout button on a GET page. The actions check the method themselves.
                $builder->connect('/login', ['controller' => 'OpenId', 'action' => 'login']);
                $builder->get('/callback', ['controller' => 'OpenId', 'action' => 'callback']);
                $builder->connect('/logout', ['controller' => 'OpenId', 'action' => 'logout']);
                $builder->post('/backchannel-logout', ['controller' => 'OpenId', 'action' => 'backchannelLogout']);
            },
        );
    }

    /**
     * @param \Cake\Console\CommandCollection $commands Commands.
     * @return \Cake\Console\CommandCollection
     */
    public function console(CommandCollection $commands): CommandCollection
    {
        return $commands->add(PurgeRevocationsCommand::defaultName(), PurgeRevocationsCommand::class);
    }
}
