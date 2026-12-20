<?php

declare(strict_types=1);

namespace Supabase\Auth\Exception;

final class AuthRetryableFetchException extends AuthException
{
    public function __construct(
        string $message = 'The request could not be completed and may be retried',
        public readonly ?int $statusCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
