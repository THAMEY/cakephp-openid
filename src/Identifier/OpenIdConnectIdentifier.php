<?php
declare(strict_types=1);

namespace Thamey\OpenId\Identifier;

use Authentication\Identifier\AbstractIdentifier;
use Cake\Database\Expression\FunctionExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use PDOException;
use Thamey\OpenId\LoginFailure;
use Thamey\OpenId\OpenIdConfig;

/**
 * Finds, links, creates and updates the local user for a set of validated claims.
 *
 * On failure `getErrors()` contains one `LoginFailure` code.
 */
class OpenIdConnectIdentifier extends AbstractIdentifier
{
    use LocatorAwareTrait;

    public const EVENT_BEFORE_SAVE = 'OpenId.beforeSave';

    private ?OpenIdConfig $openIdConfig = null;

    /**
     * @var array<string, mixed>
     */
    private array $users = [];

    /**
     * Set by the authenticator. Without it only `Configure` applies.
     *
     * @param \Thamey\OpenId\OpenIdConfig $config Effective configuration.
     * @return void
     */
    public function setOpenIdConfig(OpenIdConfig $config): void
    {
        $this->openIdConfig = $config;
    }

    /**
     * @param array<mixed> $credentials `['claims' => [...]]` with at least `iss` and `sub`.
     * @return \Cake\Datasource\EntityInterface|null
     */
    public function identify(array $credentials): ?EntityInterface
    {
        $this->_errors = [];
        $claims = $credentials['claims'] ?? null;
        if (!is_array($claims) || empty($claims['iss']) || empty($claims['sub'])) {
            return $this->fail(LoginFailure::IDENTITY_NOT_FOUND);
        }
        $this->openIdConfig ??= new OpenIdConfig();
        $this->users = $this->openIdConfig->users();
        $table = $this->fetchTable($this->users['model']);

        $user = $this->findBySubject($table, (string)$claims['iss'], (string)$claims['sub']);
        $linked = $user === null && $this->users['linkByEmail'] ? $this->findLinkable($table, $claims) : null;
        $isNew = false;
        if ($user !== null || $linked !== null) {
            $user = $this->applyFinder($table, $user ?? $linked);
            if ($user === null) {
                return $this->fail(LoginFailure::USER_EXCLUDED);
            }
            if ($linked !== null) {
                $user->set($this->users['issuerField'], $claims['iss']);
                $user->set($this->users['subjectField'], $claims['sub']);
            }
        } elseif ($this->users['autoCreate']) {
            $user = $this->create($table, $claims);
            if ($user === null) {
                return null;
            }
            $isNew = true;
        } else {
            return $this->fail(LoginFailure::IDENTITY_NOT_FOUND);
        }

        if (!$isNew && $this->users['updateOnLogin']) {
            $this->update($table, $user, $claims);
        }

        return $this->finish($table, $user, $claims);
    }

    /**
     * Calls the mapper and the event, then saves.
     *
     * @param \Cake\ORM\Table $table Users table.
     * @param \Cake\Datasource\EntityInterface $user User.
     * @param array<string, mixed> $claims Claims.
     * @return \Cake\Datasource\EntityInterface|null
     */
    private function finish(Table $table, EntityInterface $user, array $claims): ?EntityInterface
    {
        if ($this->users['userMapper'] !== null) {
            $user = ($this->users['userMapper'])($user, $claims, $this->openIdConfig->provider());
            if (!$user instanceof EntityInterface) {
                return $this->fail(LoginFailure::REJECTED_BY_APP);
            }
        }

        $event = new Event(self::EVENT_BEFORE_SAVE, $this, ['user' => $user, 'claims' => $claims]);
        EventManager::instance()->dispatch($event);
        if ($event->isStopped()) {
            return $this->fail(LoginFailure::REJECTED_BY_APP);
        }

        if (!$user->isNew() && !$user->isDirty()) {
            return $user;
        }

        try {
            if (!$table->save($user)) {
                Log::warning('OpenID: saving the user failed, invalid fields: ' . implode(', ', array_keys(
                    $user->getErrors(),
                )));

                return $this->fail(LoginFailure::USER_INVALID);
            }
        } catch (PDOException $e) {
            // The message may contain claim values, so only the error codes are logged.
            // CakePHP's `QueryException` has no code itself, the driver's exception is the previous one.
            $cause = $e->getPrevious() instanceof PDOException ? $e->getPrevious() : $e;
            Log::error(sprintf(
                'OpenID: saving the user failed with SQLSTATE %s, driver code %s',
                $cause->getCode(),
                $cause->errorInfo[1] ?? 'unknown',
            ));

            return $this->fail(LoginFailure::USER_INVALID);
        }

        // Reload for database defaults and associations; the change may also exclude the user.
        return $this->applyFinder($table, $user) ?? $this->fail(LoginFailure::USER_EXCLUDED);
    }

    /**
     * @param \Cake\ORM\Table $table Users table.
     * @param string $issuer Issuer.
     * @param string $subject Subject.
     * @return \Cake\Datasource\EntityInterface|null
     */
    private function findBySubject(Table $table, string $issuer, string $subject): ?EntityInterface
    {
        /** @var \Cake\Datasource\EntityInterface|null $user */
        $user = $table->find()->where([
            $table->aliasField($this->users['issuerField']) => $issuer,
            $table->aliasField($this->users['subjectField']) => $subject,
        ])->first();

        // Subjects are case-sensitive, database collations are not necessarily.
        return $user?->get($this->users['subjectField']) === $subject ? $user : null;
    }

    /**
     * @param \Cake\ORM\Table $table Users table.
     * @param \Cake\Datasource\EntityInterface $user User.
     * @return \Cake\Datasource\EntityInterface|null The user as returned by the finder.
     */
    private function applyFinder(Table $table, EntityInterface $user): ?EntityInterface
    {
        $conditions = [];
        foreach ((array)$table->getPrimaryKey() as $field) {
            $conditions[$table->aliasField($field)] = $user->get($field);
        }

        /** @var \Cake\Datasource\EntityInterface|null */
        return $table->find($this->users['finder'])->where($conditions)->first();
    }

    /**
     * Users having the address, compared case-insensitively.
     *
     * @param \Cake\ORM\Table $table Users table.
     * @param string $email Address.
     * @return array<\Cake\Datasource\EntityInterface>
     */
    private function findByEmail(Table $table, string $email): array
    {
        $field = $this->users['emailField'];
        if (!$table->getSchema()->hasColumn($field)) {
            return [];
        }
        $email = mb_strtolower($email);

        /** @var array<\Cake\Datasource\EntityInterface> $users */
        $users = $table->find()
            ->where(fn(QueryExpression $exp) => $exp->eq(
                new FunctionExpression('LOWER', [$table->aliasField($field) => 'identifier']),
                $email,
                'string',
            ))
            ->all()
            ->toList();

        // Some collations also ignore accents.
        return array_values(array_filter(
            $users,
            fn(EntityInterface $user): bool => mb_strtolower((string)$user->get($field)) === $email,
        ));
    }

    /**
     * The only user without a subject having the verified address.
     *
     * @param \Cake\ORM\Table $table Users table.
     * @param array<string, mixed> $claims Claims.
     * @return \Cake\Datasource\EntityInterface|null
     */
    private function findLinkable(Table $table, array $claims): ?EntityInterface
    {
        [$email, $verified] = $this->email($claims);
        if ($email === null || !$verified) {
            return null;
        }
        $users = array_values(array_filter(
            $this->findByEmail($table, $email),
            fn(EntityInterface $user): bool => (string)$user->get($this->users['subjectField']) === '',
        ));

        return count($users) === 1 ? $users[0] : null;
    }

    /**
     * @param \Cake\ORM\Table $table Users table.
     * @param array<string, mixed> $claims Claims.
     * @return \Cake\Datasource\EntityInterface|null Unsaved entity.
     */
    private function create(Table $table, array $claims): ?EntityInterface
    {
        [$email, $verified] = $this->email($claims);
        if ($this->users['requireVerifiedEmail'] && ($email === null || !$verified)) {
            return $this->fail(LoginFailure::EMAIL_UNVERIFIED);
        }
        if ($email !== null && $this->findByEmail($table, $email) !== []) {
            return $this->fail(LoginFailure::EMAIL_TAKEN);
        }

        $user = $table->newEmptyEntity();
        foreach ($this->mappedClaims($table, $claims) as $field => $value) {
            $user->set($field, $value);
        }
        $user->set($this->users['issuerField'], $claims['iss']);
        $user->set($this->users['subjectField'], $claims['sub']);

        return $user;
    }

    /**
     * @param \Cake\ORM\Table $table Users table.
     * @param \Cake\Datasource\EntityInterface $user Existing user.
     * @param array<string, mixed> $claims Claims.
     * @return void
     */
    private function update(Table $table, EntityInterface $user, array $claims): void
    {
        foreach ($this->mappedClaims($table, $claims) as $field => $value) {
            if ($field === $this->users['emailField'] && $value !== $user->get($field)) {
                [, $verified] = $this->email($claims);
                $others = array_filter(
                    $this->findByEmail($table, (string)$value),
                    fn(EntityInterface $other): bool => $other->extract((array)$table->getPrimaryKey())
                        != $user->extract((array)$table->getPrimaryKey()),
                );
                if (!$verified || $others !== []) {
                    Log::warning('OpenID: e-mail change ignored, the new address is unverified or in use.');
                    continue;
                }
            }
            $user->set($field, $value);
        }
    }

    /**
     * Claim values for existing columns, as configured in `claimsMap`.
     *
     * @param \Cake\ORM\Table $table Users table.
     * @param array<string, mixed> $claims Claims.
     * @return array<string, mixed>
     */
    private function mappedClaims(Table $table, array $claims): array
    {
        $schema = $table->getSchema();
        $protected = [
            ...(array)$table->getPrimaryKey(),
            $this->users['issuerField'],
            $this->users['subjectField'],
        ];
        $values = [];
        foreach ($this->users['claimsMap'] as $field => $claim) {
            $value = $claims[$claim] ?? null;
            if (
                $value === null ||
                in_array($field, $protected, true) ||
                !$schema->hasColumn($field) ||
                (!is_scalar($value) && $schema->getColumnType($field) !== 'json')
            ) {
                continue;
            }
            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $claims Claims.
     * @return array{string|null, bool} Address and whether the provider verified it.
     */
    private function email(array $claims): array
    {
        $claim = $this->users['claimsMap'][$this->users['emailField']] ?? 'email';
        $email = $claims[$claim] ?? null;
        if (!is_string($email) || $email === '') {
            return [null, false];
        }

        // `email_verified` only describes the standard `email` claim.
        return [$email, $claim === 'email' && ($claims['email_verified'] ?? null) === true];
    }

    /**
     * @param string $code Failure code.
     * @return null
     */
    private function fail(string $code): null
    {
        $this->_errors = [$code];

        return null;
    }
}
