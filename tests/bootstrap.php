<?php
declare(strict_types=1);

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Core\Plugin;
use Cake\Database\Schema\TableSchema;
use Cake\Datasource\ConnectionManager;
use Migrations\Migrations;
use Migrations\MigrationsPlugin;
use Thamey\OpenId\OpenIdPlugin;

$root = dirname(__DIR__);
chdir($root);
require_once $root . '/vendor/autoload.php';
require_once $root . '/vendor/cakephp/cakephp/tests/bootstrap.php';

Configure::write('App.namespace', 'TestApp');
Cache::setConfig('default', ['className' => 'Array']);
foreach (['_cake_model_', '_cake_translations_'] as $config) {
    Cache::drop($config);
    Cache::setConfig($config, ['className' => 'Array']);
}
ConnectionManager::alias('test', 'default');

$connection = ConnectionManager::get('test');
$users = (new TableSchema('users'))
    ->addColumn('id', ['type' => 'integer', 'autoIncrement' => true])
    ->addColumn('email', ['type' => 'string', 'null' => true])
    ->addColumn('name', ['type' => 'string', 'null' => true])
    ->addColumn('active', ['type' => 'boolean', 'null' => false, 'default' => true])
    ->addColumn('role', ['type' => 'string', 'null' => true])
    ->addConstraint('primary', ['type' => 'primary', 'columns' => ['id']]);
foreach ($users->createSql($connection) as $sql) {
    $connection->execute($sql);
}

Plugin::getCollection()->add(new MigrationsPlugin());
Plugin::getCollection()->add(new OpenIdPlugin(['path' => $root . '/']));
// Not the test Migrator: it drops all tables, including the application's `users` table.
foreach (['Migrations', 'UsersMigrations'] as $source) {
    (new Migrations())->migrate(['connection' => 'test', 'plugin' => 'Thamey/OpenId', 'source' => $source]);
}
