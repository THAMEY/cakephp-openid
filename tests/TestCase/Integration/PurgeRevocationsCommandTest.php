<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Integration;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\TestSuite\TestCase;
use TestApp\Application;

class PurgeRevocationsCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    public function testPurgesExpiredRevocationsOnly(): void
    {
        $this->configApplication(Application::class, [dirname(__DIR__, 2) . '/test_app/config']);
        /** @var \Thamey\OpenId\Model\Table\RevocationsTable $revocations */
        $revocations = $this->getTableLocator()->get('Thamey/OpenId.Revocations');
        $revocations->deleteAll([]);
        $revocations->revoke('https://op.test', 'alice', null, 'old', -10);
        $revocations->revoke('https://op.test', 'alice', null, 'new', 60);

        $this->exec('openid purge_revocations');

        $this->assertExitSuccess();
        $this->assertOutputContains('Deleted 1 expired revocations.');
        $this->assertSame(['new'], $revocations->find()->all()->extract('jti')->toList());
    }
}
