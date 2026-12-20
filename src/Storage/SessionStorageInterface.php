<?php

declare(strict_types=1);

namespace Supabase\Auth\Storage;

interface SessionStorageInterface
{
    public function get(string $key): ?string;

    public function set(string $key, string $value): void;

    public function delete(string $key): void;
}
