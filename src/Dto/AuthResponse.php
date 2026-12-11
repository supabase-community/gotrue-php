<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

final readonly class AuthResponse
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ?User $user,
        public ?Session $session,
        public array $raw,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $user = null;
        $userData = $data['user'] ?? null;

        if (is_array($userData)) {
            $user = User::fromArray(Support::stringKeyedArray($userData));
        }

        $session = null;
        $sessionData = $data['session'] ?? null;

        if (is_array($sessionData)) {
            $session = Session::fromArray(Support::stringKeyedArray($sessionData));
        } elseif (is_string($data['access_token'] ?? null)) {
            $session = Session::fromArray($data);
        }

        return new self($user, $session, $data);
    }
}
