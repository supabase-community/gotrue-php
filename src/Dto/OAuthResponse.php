<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

final readonly class OAuthResponse
{
    public function __construct(
        public string $provider,
        public string $url,
        public ?string $codeVerifier = null,
    ) {}
}
