# Supabase `gotrue-php`

PSR-18 compatible PHP client for [Supabase Auth](https://supabase.com/docs/guides/auth) (GoTrue).

## Requirements

- PHP 8.3 or newer.
- A PSR-18 HTTP client and PSR-17 request/stream factories. [`php-http/discovery`](https://packagist.org/packages/php-http/discovery) discovers installed implementations automatically.

## Installation

```bash
composer require supabase/gotrue-php
```

## Quickstart

Create a client with the Auth base URL and the headers required by your project:

```php
<?php

declare(strict_types=1);

use Supabase\Auth\AuthClient;

$client = new AuthClient(
    url: 'https://<project-ref>.supabase.co/auth/v1',
    headers: [
        'apikey' => '<anon-key>',
    ],
);
```

Sign up and sign in with email and password:

```php
$response = $client->signUp([
    'email' => 'user@example.com',
    'password' => 'secret-password',
    'options' => [
        'data' => ['display_name' => 'Supabase User'],
        'emailRedirectTo' => 'https://example.com/welcome',
    ],
]);

$response = $client->signInWithPassword([
    'email' => 'user@example.com',
    'password' => 'secret-password',
]);

$session = $client->getSession();
$accessToken = $client->getAccessToken();
```

Passwordless and verification flows are supported through `signInWithOtp()` and `verifyOtp()`, and password recovery through `resetPasswordForEmail()`.

### Session storage

Returned sessions are persisted through a `SessionStorageInterface`. The default is an in-memory store, which is useful for tests and short-lived processes. Provide your own implementation when sessions must survive between processes or requests:

```php
use Supabase\Auth\AuthClient;
use Supabase\Auth\Storage\SessionStorageInterface;

final class RedisSessionStorage implements SessionStorageInterface
{
    public function get(string $key): ?string
    {
        // Return the stored value or null.
    }

    public function set(string $key, string $value): void
    {
        // Persist the value.
    }

    public function delete(string $key): void
    {
        // Remove the value.
    }
}

$client = new AuthClient(
    'https://<project-ref>.supabase.co/auth/v1',
    ['apikey' => '<anon-key>'],
    storage: new RedisSessionStorage,
);
```

Use `setSession()` to inject an existing access and refresh token pair, `refreshSession()` to rotate the session, and `signOut()` to clear it.

## PKCE flow

`signInWithOAuth()` generates a cryptographically random PKCE verifier, stores it under `<storageKey>-code-verifier`, and returns the provider authorization URL with an S256 challenge:

```php
$oauth = $client->signInWithOAuth('github', [
    'redirectTo' => 'https://example.com/auth/callback',
    'scopes' => ['email', 'profile'],
]);

header('Location: '.$oauth->url);
exit;
```

When the provider redirects back with an `auth_code`, exchange it for a session:

```php
$response = $client->exchangeCodeForSession($_GET['code']);
```

The stored verifier is read automatically and deleted after the exchange. A verifier can also be supplied explicitly as the second argument.

## Admin API

Use a `service_role` key for trusted server-side operations:

```php
$adminClient = new AuthClient(
    'https://<project-ref>.supabase.co/auth/v1',
    [
        'apikey' => '<service-role-key>',
        'Authorization' => 'Bearer <service-role-key>',
    ],
);

$admin = $adminClient->admin();

$users = $admin->listUsers(page: 1, perPage: 100);
$user = $admin->getUserById('<user-id>');
$user = $admin->createUser([
    'email' => 'user@example.com',
    'password' => 'secret-password',
    'email_confirm' => true,
]);
$user = $admin->updateUserById('<user-id>', ['email' => 'updated@example.com']);
$admin->deleteUser('<user-id>', shouldSoftDelete: false);
$link = $admin->generateLink([
    'type' => 'magiclink',
    'email' => 'user@example.com',
]);
```

## Errors

All failures throw a subclass of `Supabase\Auth\Exception\AuthException`:

- `AuthApiException` for non-2xx API responses, with `statusCode`, `errorCode`, and the raw PSR-7 `response`.
- `AuthRetryableFetchException` for PSR-18 transport failures and 429/5xx responses, with an optional `statusCode`.
- `AuthSessionMissingException` when an operation requires a session that is not available.
- `InvalidOptionsException` for invalid constructor options or arguments.

## Migrating from `0.0.x`

`0.1.0` is a rewrite. The namespace moved from `Supabase\GoTrue\` and `Supabase\Util\` to `Supabase\Auth\`, the client is now `Supabase\Auth\AuthClient`, and PHP 8.3 or newer is required. The old Guzzle request layer, MFA client, environment helpers, and untyped error classes were removed. Replace `GoTrueClient` usage with `AuthClient`, pass the Auth base URL directly, and catch the typed exceptions above.
