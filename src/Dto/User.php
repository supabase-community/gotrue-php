<?php

declare(strict_types=1);

namespace Supabase\Auth\Dto;

final readonly class User
{
    /**
     * @param  array<string, mixed>  $appMetadata
     * @param  array<string, mixed>  $userMetadata
     * @param  list<UserIdentity>  $identities
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $id,
        public ?string $email,
        public ?string $phone,
        public ?string $aud,
        public ?string $role,
        public array $appMetadata,
        public array $userMetadata,
        public array $identities,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $confirmedAt,
        public ?string $lastSignInAt,
        public array $raw,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $identities = [];

        foreach (Support::listOfArrays($data['identities'] ?? null) as $identity) {
            $identities[] = UserIdentity::fromArray($identity);
        }

        return new self(
            id: Support::requiredString($data, 'id'),
            email: Support::stringOrNull($data['email'] ?? null),
            phone: Support::stringOrNull($data['phone'] ?? null),
            aud: Support::stringOrNull($data['aud'] ?? null),
            role: Support::stringOrNull($data['role'] ?? null),
            appMetadata: Support::arrayValue($data['app_metadata'] ?? null),
            userMetadata: Support::arrayValue($data['user_metadata'] ?? null),
            identities: $identities,
            createdAt: Support::stringOrNull($data['created_at'] ?? null),
            updatedAt: Support::stringOrNull($data['updated_at'] ?? null),
            confirmedAt: Support::stringOrNull($data['confirmed_at'] ?? null),
            lastSignInAt: Support::stringOrNull($data['last_sign_in_at'] ?? null),
            raw: $data,
        );
    }
}
