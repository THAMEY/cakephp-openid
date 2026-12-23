<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Identifier;

use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;

class UsersTable extends Table
{
    public function initialize(array $config): void
    {
        $this->setTable('users');
    }

    public function findActive(SelectQuery $query): SelectQuery
    {
        return $query->where(['active' => true]);
    }
}
