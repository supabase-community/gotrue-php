<?php

declare(strict_types=1);

namespace Supabase\Auth\Exception;

use Psr\Http\Message\ResponseInterface;

final class AuthApiException extends AuthException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly ?string $errorCode = null,
        public readonly ?ResponseInterface $response = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
