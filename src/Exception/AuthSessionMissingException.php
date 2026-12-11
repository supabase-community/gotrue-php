<?php

declare(strict_types=1);

namespace Supabase\Auth\Exception;

final class AuthSessionMissingException extends AuthException
{
    public function __construct(
        string $message = 'Auth session is missing',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
