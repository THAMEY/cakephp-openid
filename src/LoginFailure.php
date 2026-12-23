<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Failure codes of an OpenID login.
 */
class LoginFailure
{
    public const STATE_INVALID = 'state_invalid';
    public const OP_ERROR = 'op_error';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const TOKEN_INVALID = 'token_invalid';
    public const USERINFO_MISMATCH = 'userinfo_mismatch';
    public const ALREADY_AUTHENTICATED = 'already_authenticated';
    public const IDENTITY_NOT_FOUND = 'identity_not_found';
    public const USER_EXCLUDED = 'user_excluded';
    public const EMAIL_UNVERIFIED = 'email_unverified';
    public const EMAIL_TAKEN = 'email_taken';
    public const REJECTED_BY_APP = 'rejected_by_app';
    public const USER_INVALID = 'user_invalid';

    private const SESSION_KEY = 'OpenId.failure';

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @param string $code Failure code.
     * @return void
     */
    public static function record(ServerRequestInterface $request, string $code): void
    {
        $request->getAttribute('session')->write(self::SESSION_KEY, $code);
    }

    /**
     * Returns the last failure code once.
     *
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return string|null
     */
    public static function consume(ServerRequestInterface $request): ?string
    {
        return $request->getAttribute('session')->consume(self::SESSION_KEY);
    }

    /**
     * @param \Psr\Http\Message\ServerRequestInterface $request Request.
     * @return void
     */
    public static function clear(ServerRequestInterface $request): void
    {
        $request->getAttribute('session')->delete(self::SESSION_KEY);
    }
}
