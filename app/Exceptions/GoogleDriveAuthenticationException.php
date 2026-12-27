<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class GoogleDriveAuthenticationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Google Drive authentication failed. Check the OAuth configuration and restart the sync.', 401);
    }

    public static function check(Throwable $error): void
    {
        do {
            if ($error instanceof self) {
                throw $error;
            }

            if ((int) $error->getCode() === 401 || preg_match('/\b(invalid_grant|invalid_client|CREDENTIALS_MISSING|UNAUTHENTICATED)\b/i', $error->getMessage())) {
                throw new self;
            }
        } while ($error = $error->getPrevious());
    }
}
