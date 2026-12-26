<?php
declare(strict_types=1);

use Cake\ORM\TableRegistry;
use Migrations\BaseMigration;
use Thamey\OpenId\OpenIdConfig;

class AddOpenidColumnsToUsers extends BaseMigration
{
    /**
     * @return void
     */
    public function change(): void
    {
        $users = (new OpenIdConfig())->users();
        $table = TableRegistry::getTableLocator()->get($users['model'])->getTable();
        $options = ['limit' => 255, 'null' => true, 'default' => null];

        $this->table($table)
            ->addColumn($users['issuerField'], 'string', $options)
            ->addColumn($users['subjectField'], 'string', $options)
            ->addIndex([$users['issuerField'], $users['subjectField']], ['unique' => true])
            ->update();
    }
}
