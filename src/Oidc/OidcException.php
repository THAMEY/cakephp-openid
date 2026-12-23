<?php
declare(strict_types=1);

namespace Thamey\OpenId\Oidc;

use RuntimeException;
use Throwable;

/**
 * Protocol failure. Messages must not contain tokens or secrets.
 */
class OidcException extends RuntimeException
{
    /**
     * @param string $failureCode One of the `LoginFailure` codes.
     * @param string $message Log message.
     * @param \Throwable|null $previous Previous exception.
     */
    public function __construct(
        public readonly string $failureCode,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
