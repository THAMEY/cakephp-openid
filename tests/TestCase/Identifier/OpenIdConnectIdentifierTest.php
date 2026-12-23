<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Identifier;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Event\EventManager;
use Cake\ORM\Table;
use Cake\TestSuite\TestCase;
use Thamey\OpenId\Identifier\OpenIdConnectIdentifier;
use Thamey\OpenId\Test\FakeProvider;

class OpenIdConnectIdentifierTest extends TestCase
{
    private Table $Users;

    protected function setUp(): void
    {
        parent::setUp();
        FakeProvider::configure();
        $this->getTableLocator()->clear();
        $this->Users = $this->getTableLocator()->get('Users', ['className' => UsersTable::class]);
        $this->Users->deleteAll([]);
    }

    protected function tearDown(): void
    {
        EventManager::instance()->off('OpenId.beforeSave');
        parent::tearDown();
    }

    public function testExcludedUserIsNeitherLinkedNorCreated(): void
    {
        Configure::write('OpenId.users.finder', 'active');
        $this->user(['openid_issuer' => FakeProvider::ISSUER, 'openid_subject' => 'alice', 'active' => false]);

        $this->assertFailure('user_excluded');
        $this->assertSame(1, $this->Users->find()->count());
    }

    public function testExcludedUserIsNotLinked(): void
    {
        Configure::write('OpenId.users', ['finder' => 'active', 'linkByEmail' => true]);
        $this->user(['email' => 'alice@example.com', 'active' => false]);

        $this->assertFailure('user_excluded');
    }

    public function testLinkByVerifiedEmailIgnoringCase(): void
    {
        Configure::write('OpenId.users.linkByEmail', true);
        $existing = $this->user(['email' => 'Alice@Example.com']);

        $user = $this->identify();

        $this->assertSame($existing->get('id'), $user->get('id'));
        $this->assertSame('alice', $user->get('openid_subject'));
    }

    public function testNoLinkingWhenUnverifiedOrAmbiguousOrDisabled(): void
    {
        $this->user(['email' => 'alice@example.com']);
        $this->assertFailure('email_taken');

        Configure::write('OpenId.users.linkByEmail', true);
        $this->assertFailure('email_unverified', ['email_verified' => false]);
        $this->user(['email' => 'ALICE@example.com']);
        $this->assertFailure('email_taken');
    }

    public function testUnverifiedEmailAndDisabledAutoCreate(): void
    {
        $this->assertFailure('email_unverified', ['email_verified' => false]);
        $this->assertFailure('email_unverified', ['email' => null]);

        Configure::write('OpenId.users.requireVerifiedEmail', false);
        $this->assertSame('alice@example.com', $this->identify(['email_verified' => false])->get('email'));

        Configure::write('OpenId.users.autoCreate', false);
        $this->assertFailure('identity_not_found', ['sub' => 'bob']);
    }

    public function testSubjectIsCaseSensitive(): void
    {
        $this->identify();
        Configure::write('OpenId.users.autoCreate', false);

        $this->assertFailure('identity_not_found', ['sub' => 'Alice']);
    }

    public function testUpdateKeepsUnverifiedOrUsedEmail(): void
    {
        Configure::write('OpenId.users.requireVerifiedEmail', false);
        $this->identify();
        $this->user(['email' => 'used@example.com']);

        $user = $this->identify(['email' => 'new@example.com', 'email_verified' => false, 'name' => 'New']);
        $this->assertSame(['alice@example.com', 'New'], [$user->get('email'), $user->get('name')]);
        $this->assertSame('alice@example.com', $this->identify(['email' => 'USED@example.com'])->get('email'));
        $this->assertSame('new@example.com', $this->identify(['email' => 'new@example.com'])->get('email'));

        Configure::write('OpenId.users.updateOnLogin', false);
        $this->assertSame('Alice', $this->identify(['name' => 'Ignored'])->get('name'));
    }

    public function testMapperAndEventCanChangeOrReject(): void
    {
        Configure::write('OpenId.users.userMapper', fn(EntityInterface $user) => $user->set('role', 'member'));
        EventManager::instance()->on('OpenId.beforeSave', function (EventInterface $event): void {
            if (in_array('admins', (array)($event->getData('claims')['groups'] ?? []), true)) {
                $event->getData('user')->set('role', 'admin');
            }
        });
        $this->assertSame('member', $this->identify()->get('role'));
        $this->assertSame('admin', $this->identify(['groups' => ['admins']])->get('role'));

        EventManager::instance()->off('OpenId.beforeSave');
        EventManager::instance()->on('OpenId.beforeSave', fn(EventInterface $event) => $event->stopPropagation());
        $this->assertFailure('rejected_by_app');

        Configure::write('OpenId.users.userMapper', fn() => null);
        $this->assertFailure('rejected_by_app');
    }

    public function testNewUserExcludedByFinder(): void
    {
        Configure::write('OpenId.users', [
            'finder' => 'active',
            'userMapper' => fn(EntityInterface $user) => $user->set('active', false),
        ]);

        $this->assertFailure('user_excluded');
    }

    public function testSaveFailure(): void
    {
        Configure::write('OpenId.users.userMapper', fn(EntityInterface $user) => $user->set('active', null));

        $this->assertFailure('user_invalid');
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function identify(array $claims = []): ?EntityInterface
    {
        return (new OpenIdConnectIdentifier())->identify(['claims' => $claims + [
            'iss' => FakeProvider::ISSUER,
            'sub' => 'alice',
            'email' => 'alice@example.com',
            'email_verified' => true,
            'name' => 'Alice',
        ]]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertFailure(string $code, array $claims = []): void
    {
        $identifier = new OpenIdConnectIdentifier();
        $user = $identifier->identify(['claims' => $claims + [
            'iss' => FakeProvider::ISSUER,
            'sub' => 'alice',
            'email' => 'alice@example.com',
            'email_verified' => true,
        ]]);

        $this->assertNull($user);
        $this->assertSame([$code], $identifier->getErrors());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function user(array $data): EntityInterface
    {
        return $this->Users->saveOrFail($this->Users->newEntity($data, ['accessibleFields' => ['*' => true]]));
    }
}
