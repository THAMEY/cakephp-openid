<?php
declare(strict_types=1);

namespace Thamey\OpenId;

/**
 * Data marking a session as an OpenID session.
 *
 * Keys: `iss`, `sub`, `sid`, `user`, `login_time`, `id_token`.
 */
class SessionData
{
    public const KEY = 'OpenId.session';
}
