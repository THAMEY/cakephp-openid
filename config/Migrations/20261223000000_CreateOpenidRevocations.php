<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateOpenidRevocations extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $this->table('openid_revocations')
            ->addColumn('issuer', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('subject', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('sid', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('jti', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('revoked_at', 'datetime', ['null' => false])
            ->addColumn('expires_at', 'datetime', ['null' => false])
            ->addIndex(['issuer', 'jti'], ['unique' => true])
            ->addIndex(['issuer', 'subject'])
            ->addIndex(['issuer', 'sid'])
            ->addIndex(['expires_at'])
            ->create();
    }
}
