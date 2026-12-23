<?php
declare(strict_types=1);

use Cake\Routing\RouteBuilder;

return function (RouteBuilder $routes): void {
    $routes->connect('/', ['controller' => 'Pages', 'action' => 'home']);
    $routes->connect('/protected', ['controller' => 'Pages', 'action' => 'secret']);
    $routes->connect('/switch/{id}', ['controller' => 'Pages', 'action' => 'switchUser'], ['pass' => ['id']]);
};
