<?php
declare(strict_types=1);

namespace Thamey\OpenId\Model\Table;

use Cake\I18n\DateTime;
use Cake\ORM\Table;
use Throwable;

/**
 * Sessions revoked by back-channel logout.
 */
class RevocationsTable extends Table
{
    /**
     * @param array<string, mixed> $config Configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('openid_revocations');
        $this->setPrimaryKey('id');
    }

    /**
     * Stores a revocation.
     *
     * @param string $issuer Issuer.
     * @param string|null $subject Subject.
     * @param string|null $sid Provider session ID.
     * @param string $jti Token ID.
     * @param int $lifetime Seconds until the row can no longer affect a session.
     * @return bool `false` if the `jti` was used before.
     */
    public function revoke(string $issuer, ?string $subject, ?string $sid, string $jti, int $lifetime): bool
    {
        $used = ['issuer' => $issuer, 'jti' => $jti];
        if ($this->exists($used)) {
            return false;
        }
        $now = DateTime::now();
        $revocation = $this->newEmptyEntity();
        foreach (
            $used + [
                'subject' => $subject,
                'sid' => $sid,
                'revoked_at' => $now,
                'expires_at' => $now->addSeconds($lifetime),
            ] as $field => $value
        ) {
            $revocation->set($field, $value);
        }

        try {
            $this->saveOrFail($revocation);
        } catch (Throwable $e) {
            // A parallel request may have stored the same token.
            if ($this->exists($used)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * A revocation with `sid` ends that provider session, one without ends all earlier logins of the subject.
     *
     * @param string $issuer Issuer.
     * @param string $subject Subject.
     * @param string|null $sid Provider session ID.
     * @param int $loginTime Timestamp of the login.
     * @return bool
     */
    public function isRevoked(string $issuer, string $subject, ?string $sid, int $loginTime): bool
    {
        $matches = [[
            'sid IS' => null,
            'subject' => $subject,
            'revoked_at >=' => DateTime::createFromTimestamp($loginTime, date_default_timezone_get()),
        ]];
        if ($sid !== null) {
            $matches[] = ['sid' => $sid];
        }

        return $this->exists(['issuer' => $issuer, 'OR' => $matches]);
    }

    /**
     * Deletes expired revocations.
     *
     * @return int Number of deleted rows.
     */
    public function purge(): int
    {
        return $this->deleteAll(['expires_at <' => DateTime::now()]);
    }
}
