<?php

declare(strict_types=1);

namespace Supabase\Auth\Tests\Unit;

use Http\Mock\Client as MockClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Supabase\Auth\AuthClient;
use Supabase\Auth\Dto\AuthResponse;
use Supabase\Auth\Exception\AuthApiException;
use Supabase\Auth\Exception\AuthRetryableFetchException;
use Supabase\Auth\Exception\AuthSessionMissingException;
use Supabase\Auth\Exception\InvalidOptionsException;
use Supabase\Auth\Storage\InMemorySessionStorage;

final class AuthClientTest extends TestCase
{
    private Psr17Factory $factory;

    private MockClient $httpClient;

    private InMemorySessionStorage $storage;

    private AuthClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new Psr17Factory;
        $this->httpClient = new MockClient;
        $this->storage = new InMemorySessionStorage;
        $this->client = $this->createClient();
    }

    public function test_invalid_url_throws_invalid_options_exception(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new AuthClient(
            'ftp://example.supabase.co/auth/v1',
            [],
            $this->httpClient,
            $this->factory,
            $this->factory,
            $this->storage,
        );
    }

    public function test_empty_url_throws_invalid_options_exception(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new AuthClient(
            '   ',
            [],
            $this->httpClient,
            $this->factory,
            $this->factory,
            $this->storage,
        );
    }

    public function test_sign_up_sends_credentials_persists_session_and_trims_url(): void
    {
        $session = $this->sessionData();
        $this->httpClient->addResponse($this->jsonResponse([
            'user' => $this->userData(),
            'session' => $session,
        ]));

        $response = $this->client->signUp([
            'email' => 'user@example.com',
            'password' => 'secret-password',
        ]);
        $request = $this->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/auth/v1/signup', (string) $request->getUri());
        self::assertSame('test-api-key', $request->getHeaderLine('apikey'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame([
            'email' => 'user@example.com',
            'password' => 'secret-password',
        ], $this->jsonBody($request));
        self::assertInstanceOf(AuthResponse::class, $response);
        self::assertSame('user-1', $response->user?->id);
        self::assertSame('access-token', $response->session?->accessToken);
        self::assertSame('access-token', $this->client->getAccessToken());
        self::assertSame('access-token', $this->client->getSession()?->accessToken);
    }

    public function test_sign_up_with_options_and_without_session(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'user' => $this->userData(),
        ]));

        $response = $this->client->signUp([
            'email' => 'user@example.com',
            'password' => 'secret-password',
            'options' => [
                'data' => ['display_name' => 'Supabase User'],
                'emailRedirectTo' => 'https://example.com/welcome',
                'captchaToken' => 'captcha-token',
            ],
        ]);

        self::assertSame([
            'email' => 'user@example.com',
            'password' => 'secret-password',
            'data' => ['display_name' => 'Supabase User'],
            'email_redirect_to' => 'https://example.com/welcome',
            'captcha_token' => 'captcha-token',
        ], $this->jsonBody($this->lastRequest()));
        self::assertNull($response->session);
        self::assertNull($this->client->getSession());
    }

    public function test_sign_in_with_password_uses_password_grant_and_persists_session(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->sessionData('password-access-token')));

        $response = $this->client->signInWithPassword([
            'email' => 'user@example.com',
            'password' => 'secret-password',
        ]);
        $request = $this->lastRequest();

        self::assertSame(
            'https://example.supabase.co/auth/v1/token?grant_type=password',
            (string) $request->getUri(),
        );
        self::assertSame('password-access-token', $response->session?->accessToken);
        self::assertSame('password-access-token', $this->client->getAccessToken());
    }

    public function test_sign_in_with_otp_sends_mapped_options(): void
    {
        $this->httpClient->addResponse(new Response(200, [], '{}'));

        $this->client->signInWithOtp([
            'email' => 'user@example.com',
            'options' => [
                'emailRedirectTo' => 'https://example.com/callback',
                'captchaToken' => 'captcha-token',
                'shouldCreateUser' => false,
            ],
        ]);
        $request = $this->lastRequest();

        self::assertSame('/auth/v1/otp', $request->getUri()->getPath());
        self::assertSame([
            'email' => 'user@example.com',
            'email_redirect_to' => 'https://example.com/callback',
            'captcha_token' => 'captcha-token',
            'create_user' => false,
        ], $this->jsonBody($request));
    }

    public function test_verify_otp_persists_returned_session(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->sessionData('otp-access-token')));

        $response = $this->client->verifyOtp([
            'type' => 'email',
            'email' => 'user@example.com',
            'token' => '123456',
        ]);
        $request = $this->lastRequest();

        self::assertSame('/auth/v1/verify', $request->getUri()->getPath());
        self::assertSame('otp-access-token', $response->session?->accessToken);
        self::assertSame('otp-access-token', $this->client->getAccessToken());
    }

    public function test_sign_in_with_oauth_builds_pkce_authorize_url_and_stores_verifier(): void
    {
        $response = $this->client->signInWithOAuth('google', [
            'redirectTo' => 'https://example.com/callback',
            'scopes' => ['email', 'profile'],
            'queryParams' => ['prompt' => 'consent'],
        ]);

        self::assertSame('google', $response->provider);
        self::assertSame('https://example.com/callback', $this->oauthQuery($response->url)['redirect_to'] ?? null);
        self::assertSame('email profile', $this->oauthQuery($response->url)['scopes'] ?? null);
        self::assertSame('consent', $this->oauthQuery($response->url)['prompt'] ?? null);
        self::assertSame('S256', $this->oauthQuery($response->url)['code_challenge_method'] ?? null);

        $verifier = $response->codeVerifier;

        if ($verifier === null) {
            self::fail('Expected a PKCE code verifier.');
        }

        self::assertSame(
            $verifier,
            $this->storage->get('supabase.auth.token-code-verifier'),
        );
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $this->oauthQuery($response->url)['code_challenge'] ?? null,
        );
    }

    public function test_exchange_code_for_session_uses_and_deletes_stored_verifier(): void
    {
        $oauth = $this->client->signInWithOAuth('github');
        $verifier = $oauth->codeVerifier;

        if ($verifier === null) {
            self::fail('Expected a PKCE code verifier.');
        }

        $this->httpClient->addResponse($this->jsonResponse($this->sessionData('pkce-access-token')));

        $response = $this->client->exchangeCodeForSession('auth-code');
        $request = $this->lastRequest();

        self::assertSame(
            'https://example.supabase.co/auth/v1/token?grant_type=pkce',
            (string) $request->getUri(),
        );
        self::assertSame([
            'auth_code' => 'auth-code',
            'code_verifier' => $verifier,
        ], $this->jsonBody($request));
        self::assertSame('pkce-access-token', $response->session?->accessToken);
        self::assertSame('pkce-access-token', $this->client->getAccessToken());
        self::assertNull($this->storage->get('supabase.auth.token-code-verifier'));
    }

    public function test_exchange_code_for_session_accepts_explicit_verifier(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->sessionData()));

        $this->client->exchangeCodeForSession('auth-code', 'explicit-verifier');

        self::assertSame([
            'auth_code' => 'auth-code',
            'code_verifier' => 'explicit-verifier',
        ], $this->jsonBody($this->lastRequest()));
    }

    public function test_refresh_session_uses_stored_refresh_token_and_persists_new_session(): void
    {
        $this->storeSession(['access_token' => 'old-access-token', 'refresh_token' => 'stored-refresh-token']);
        $this->httpClient->addResponse($this->jsonResponse($this->sessionData('new-access-token', 'new-refresh-token')));

        $response = $this->client->refreshSession();
        $request = $this->lastRequest();

        self::assertSame(
            'https://example.supabase.co/auth/v1/token?grant_type=refresh_token',
            (string) $request->getUri(),
        );
        self::assertSame(['refresh_token' => 'stored-refresh-token'], $this->jsonBody($request));
        $stored = $this->client->getSession();
        self::assertNotNull($stored);
        self::assertSame('new-access-token', $response->session?->accessToken);
        self::assertSame('new-access-token', $stored->accessToken);
        self::assertSame('new-refresh-token', $stored->refreshToken);
    }

    public function test_refresh_session_without_a_token_throws_session_missing_exception(): void
    {
        $this->expectException(AuthSessionMissingException::class);

        $this->client->refreshSession();
    }

    public function test_get_session_returns_null_for_missing_or_invalid_json(): void
    {
        self::assertNull($this->client->getSession());

        $this->storage->set('supabase.auth.token', 'not-json');

        self::assertNull($this->client->getSession());

        $this->storage->set('supabase.auth.token', '{}');

        self::assertNull($this->client->getSession());
    }

    public function test_set_session_with_access_token_fetches_user_and_persists_session(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->userData()));

        $response = $this->client->setSession('access-token', 'refresh-token');
        $request = $this->lastRequest();

        self::assertSame('GET', $request->getMethod());
        self::assertSame('/auth/v1/user', $request->getUri()->getPath());
        self::assertSame('Bearer access-token', $request->getHeaderLine('Authorization'));
        $session = $response->session;
        self::assertNotNull($session);
        self::assertSame('access-token', $session->accessToken);
        self::assertSame('refresh-token', $session->refreshToken);
        self::assertSame('access-token', $this->client->getAccessToken());
    }

    public function test_set_session_with_empty_access_token_refreshes_the_session(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->sessionData('refreshed-access-token')));

        $response = $this->client->setSession('', 'supplied-refresh-token');
        $request = $this->lastRequest();

        self::assertSame('grant_type=refresh_token', $request->getUri()->getQuery());
        self::assertSame(['refresh_token' => 'supplied-refresh-token'], $this->jsonBody($request));
        self::assertSame('refreshed-access-token', $response->session?->accessToken);
    }

    public function test_get_user_requires_a_token(): void
    {
        $this->expectException(AuthSessionMissingException::class);

        $this->client->getUser();
    }

    public function test_get_user_uses_explicit_jwt(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->userData()));

        $user = $this->client->getUser('explicit-jwt');
        $request = $this->lastRequest();

        self::assertSame('user-1', $user->id);
        self::assertSame('Bearer explicit-jwt', $request->getHeaderLine('Authorization'));
    }

    public function test_update_user_updates_the_stored_session_user(): void
    {
        $this->storeSession();
        $this->httpClient->addResponse($this->jsonResponse($this->userData('user-1', 'updated@example.com')));

        $user = $this->client->updateUser(['email' => 'updated@example.com']);
        $request = $this->lastRequest();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame('Bearer access-token', $request->getHeaderLine('Authorization'));
        self::assertSame(['email' => 'updated@example.com'], $this->jsonBody($request));
        self::assertSame('updated@example.com', $user->email);
        self::assertSame('updated@example.com', $this->client->getSession()?->user->email);
    }

    public function test_reset_password_for_email_sends_redirect_and_captcha_options(): void
    {
        $this->httpClient->addResponse(new Response(200, [], '{}'));

        $this->client->resetPasswordForEmail('user@example.com', [
            'redirectTo' => 'https://example.com/reset',
            'captchaToken' => 'captcha-token',
        ]);
        $request = $this->lastRequest();

        self::assertSame('/auth/v1/recover', $request->getUri()->getPath());
        self::assertSame([
            'email' => 'user@example.com',
            'redirect_to' => 'https://example.com/reset',
            'captcha_token' => 'captcha-token',
        ], $this->jsonBody($request));
    }

    public function test_sign_out_sends_scope_and_clears_session(): void
    {
        $this->storeSession();
        $this->httpClient->addResponse(new Response(204));

        $this->client->signOut('global');
        $request = $this->lastRequest();

        self::assertSame('/auth/v1/logout', $request->getUri()->getPath());
        self::assertSame('scope=global', $request->getUri()->getQuery());
        self::assertSame('Bearer access-token', $request->getHeaderLine('Authorization'));
        self::assertNull($this->client->getSession());
    }

    public function test_sign_out_clears_session_even_when_the_request_fails(): void
    {
        $this->storeSession();
        $this->httpClient->addResponse($this->jsonResponse([
            'error_code' => 'unexpected_failure',
            'msg' => 'Logout failed',
        ], 400));

        try {
            $this->client->signOut();
            self::fail('Expected AuthApiException to be thrown.');
        } catch (AuthApiException $exception) {
            self::assertSame(400, $exception->statusCode);
        }

        self::assertNull($this->client->getSession());
    }

    public function test_sign_out_rejects_invalid_scope(): void
    {
        $this->expectException(InvalidOptionsException::class);

        $this->client->signOut('invalid');
    }

    public function test_admin_returns_a_configured_admin_client(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'users' => [$this->userData()],
        ]));

        $users = $this->client->admin()->listUsers();
        $request = $this->lastRequest();

        self::assertCount(1, $users);
        self::assertSame('test-api-key', $request->getHeaderLine('apikey'));
        self::assertSame('/auth/v1/admin/users', $request->getUri()->getPath());
        self::assertSame('page=1&per_page=50', $request->getUri()->getQuery());
    }

    public function test_api_error_parses_json_error_code_and_message(): void
    {
        $psrResponse = $this->jsonResponse([
            'error_code' => 'invalid_credentials',
            'msg' => 'Invalid login credentials',
        ], 400);
        $this->httpClient->addResponse($psrResponse);

        try {
            $this->client->signInWithPassword([
                'email' => 'user@example.com',
                'password' => 'wrong-password',
            ]);
            self::fail('Expected AuthApiException to be thrown.');
        } catch (AuthApiException $exception) {
            self::assertSame('Invalid login credentials', $exception->getMessage());
            self::assertSame(400, $exception->statusCode);
            self::assertSame('invalid_credentials', $exception->errorCode);
            self::assertSame($psrResponse, $exception->response);
            self::assertSame(400, $exception->getCode());
        }
    }

    public function test_api_error_falls_back_to_message_and_message_field(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'message' => 'User not found',
        ], 404));

        try {
            $this->client->getUser('jwt');
            self::fail('Expected AuthApiException to be thrown.');
        } catch (AuthApiException $exception) {
            self::assertSame('User not found', $exception->getMessage());
            self::assertSame(404, $exception->statusCode);
        }
    }

    public function test_retryable_status_codes_throw_auth_retryable_fetch_exception(): void
    {
        foreach ([429, 503] as $status) {
            $this->httpClient->addResponse($this->jsonResponse([
                'msg' => 'Try again later',
            ], $status));

            try {
                $this->client->signInWithPassword([
                    'email' => 'user@example.com',
                    'password' => 'secret-password',
                ]);
                self::fail('Expected AuthRetryableFetchException to be thrown.');
            } catch (AuthRetryableFetchException $exception) {
                self::assertSame($status, $exception->statusCode);
                self::assertSame('Try again later', $exception->getMessage());
            }
        }
    }

    public function test_network_failure_is_wrapped_in_auth_retryable_fetch_exception(): void
    {
        $clientException = new class('network down') extends \RuntimeException implements ClientExceptionInterface {};
        $failingClient = new class($clientException) implements ClientInterface
        {
            public function __construct(private readonly ClientExceptionInterface $exception) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };

        $client = new AuthClient(
            'https://example.supabase.co/auth/v1',
            [],
            $failingClient,
            $this->factory,
            $this->factory,
            $this->storage,
        );

        try {
            $client->signInWithPassword([
                'email' => 'user@example.com',
                'password' => 'secret-password',
            ]);
            self::fail('Expected AuthRetryableFetchException to be thrown.');
        } catch (AuthRetryableFetchException $exception) {
            self::assertStringContainsString('network down', $exception->getMessage());
            self::assertNull($exception->statusCode);
            self::assertSame($clientException, $exception->getPrevious());
        }
    }

    private function createClient(): AuthClient
    {
        return new AuthClient(
            'https://example.supabase.co/auth/v1/',
            ['apikey' => 'test-api-key'],
            $this->httpClient,
            $this->factory,
            $this->factory,
            $this->storage,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonResponse(array $data, int $status = 200): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    private function lastRequest(): RequestInterface
    {
        $request = $this->httpClient->getLastRequest();

        if (! $request instanceof RequestInterface) {
            throw new \RuntimeException('No request was sent.');
        }

        return $request;
    }

    private function bodyOf(RequestInterface $request): string
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return (string) $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(RequestInterface $request): array
    {
        $decoded = json_decode($this->bodyOf($request), true, 512, JSON_THROW_ON_ERROR);
        $result = [];

        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function oauthQuery(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query)) {
            return [];
        }

        parse_str($query, $result);

        $normalized = [];

        foreach ($result as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function userData(string $id = 'user-1', string $email = 'user@example.com'): array
    {
        return [
            'id' => $id,
            'email' => $email,
            'phone' => null,
            'aud' => 'authenticated',
            'role' => 'authenticated',
            'app_metadata' => ['provider' => 'email'],
            'user_metadata' => ['display_name' => 'Supabase User'],
            'identities' => [
                [
                    'id' => 'identity-1',
                    'user_id' => $id,
                    'provider' => 'email',
                    'identity_id' => 'identity-1',
                    'identity_data' => ['email' => $email],
                    'created_at' => '2026-01-01T00:00:00Z',
                    'updated_at' => '2026-01-01T00:00:00Z',
                    'last_sign_in_at' => '2026-01-01T00:00:00Z',
                ],
            ],
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-02T00:00:00Z',
            'confirmed_at' => '2026-01-01T00:00:00Z',
            'last_sign_in_at' => '2026-01-02T00:00:00Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionData(
        string $accessToken = 'access-token',
        string $refreshToken = 'refresh-token',
    ): array {
        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'bearer',
            'expires_in' => 3600,
            'expires_at' => time() + 3600,
            'provider_token' => null,
            'provider_refresh_token' => null,
            'user' => $this->userData(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function storeSession(array $overrides = []): array
    {
        $session = array_replace($this->sessionData(), $overrides);
        $this->storage->set('supabase.auth.token', json_encode($session, JSON_THROW_ON_ERROR));

        return $session;
    }
}
