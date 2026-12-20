# Changelog

All notable changes to this project are documented in this file.

## 0.1.0 - 2026-12-11

### Added

- `Supabase\Auth\AuthClient` with password, OTP, OAuth/PKCE, session, user, password recovery, and sign-out flows.
- `Supabase\Auth\AuthAdminClient` with user listing, lookup, create, update, delete, and link generation.
- PSR-18 HTTP client and PSR-17 request/stream factory support through `php-http/discovery`.
- Immutable DTOs: `User`, `UserIdentity`, `Session`, `AuthResponse`, and `OAuthResponse`.
- Pluggable `SessionStorageInterface` with an `InMemorySessionStorage` default.
- Typed exceptions: `AuthException`, `AuthApiException`, `AuthRetryableFetchException`, `AuthSessionMissingException`, and `InvalidOptionsException`.
- PHPStan level `max`, Laravel Pint, and PHPUnit 11.5 tooling.

### Changed

- Requires PHP 8.3 or newer.
- The constructor accepts the Auth base URL and optional headers, HTTP client, PSR-17 factories, session storage, and storage key.
- `signInWithOAuth()` now uses PKCE and returns an `OAuthResponse`.
- Sessions are persisted as immutable JSON DTOs and can be refreshed from stored refresh tokens.

### Removed

- The legacy `Supabase\GoTrue\` and `Supabase\Util\` namespaces, Guzzle request layer, environment helpers, and old test suites.
- The `.env.example`, `.styleci.yml`, and integration test workflow.
