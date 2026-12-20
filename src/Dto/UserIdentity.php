<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

final readonly class UserIdentity
{
    /**
     * @param  array<string, mixed>  $identityData
     */
    public function __construct(
        public string $id,
        public string $userId,
        public string $provider,
        public ?string $identityId,
        public array $identityData,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $lastSignInAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Support::requiredString($data, 'id'),
            userId: Support::stringOrNull($data['user_id'] ?? null) ?? '',
            provider: Support::stringOrNull($data['provider'] ?? null) ?? '',
            identityId: Support::stringOrNull($data['identity_id'] ?? null),
            identityData: Support::arrayValue($data['identity_data'] ?? null),
            createdAt: Support::stringOrNull($data['created_at'] ?? null),
            updatedAt: Support::stringOrNull($data['updated_at'] ?? null),
            lastSignInAt: Support::stringOrNull($data['last_sign_in_at'] ?? null),
        );
    }
}
