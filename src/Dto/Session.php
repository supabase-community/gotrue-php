<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

final readonly class Session
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public string $tokenType,
        public int $expiresIn,
        public ?int $expiresAt,
        public ?string $providerToken,
        public ?string $providerRefreshToken,
        public User $user,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $userData = Support::arrayValue($data['user'] ?? null);

        return new self(
            accessToken: Support::requiredString($data, 'access_token'),
            refreshToken: Support::requiredString($data, 'refresh_token'),
            tokenType: Support::stringOrNull($data['token_type'] ?? null) ?? 'bearer',
            expiresIn: Support::intValue($data['expires_in'] ?? null),
            expiresAt: Support::intOrNull($data['expires_at'] ?? null),
            providerToken: Support::stringOrNull($data['provider_token'] ?? null),
            providerRefreshToken: Support::stringOrNull($data['provider_refresh_token'] ?? null),
            user: User::fromArray($userData === [] ? ['id' => ''] : $userData),
        );
    }

    public function isExpired(int $leewaySeconds = 30): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return $this->expiresAt <= time() + $leewaySeconds;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'token_type' => $this->tokenType,
            'expires_in' => $this->expiresIn,
            'expires_at' => $this->expiresAt,
            'provider_token' => $this->providerToken,
            'provider_refresh_token' => $this->providerRefreshToken,
            'user' => $this->user->raw,
        ];
    }
}
