<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use ArrayAccess;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Data marking a session as an OpenID session.
 *
 * Keys: `iss`, `sub`, `sid`, `user`, `login_time`, `id_token`.
 */
class SessionData
{
    use LocatorAwareTrait;

    public const KEY = 'OpenId.session';

    /**
     * Comparable form of the primary key of a user.
     *
     * @param \ArrayAccess<string, mixed>|array<string, mixed> $identity User data.
     * @return string
     */
    public function userKey(ArrayAccess|array $identity): string
    {
        $primaryKey = (array)$this->fetchTable(OpenIdConfig::users()['model'])->getPrimaryKey();

        return (string)json_encode(array_map(
            fn(string $field): string => (string)($identity[$field] ?? ''),
            $primaryKey,
        ));
    }
}
