<?php

declare(strict_types=1);

namespace Supabase\Auth\Tests\Unit;

use Http\Mock\Client as MockClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Supabase\Auth\AuthAdminClient;
use Supabase\Auth\Exception\AuthApiException;
use Supabase\Auth\Exception\InvalidOptionsException;

final class AuthAdminClientTest extends TestCase
{
    private Psr17Factory $factory;

    private MockClient $httpClient;

    private AuthAdminClient $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new Psr17Factory;
        $this->httpClient = new MockClient;
        $this->admin = new AuthAdminClient(
            'https://example.supabase.co/auth/v1/',
            [
                'apikey' => 'service-role-key',
                'Authorization' => 'Bearer service-role-key',
            ],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    public function test_invalid_url_throws_invalid_options_exception(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new AuthAdminClient(
            'not-a-url',
            [],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    public function test_list_users_returns_users_and_sends_pagination(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'users' => [
                $this->userData('user-1'),
                $this->userData('user-2'),
            ],
            'aud' => 'authenticated',
            'next_page' => 2,
        ]));

        $users = $this->admin->listUsers(2, 25);
        $request = $this->lastRequest();

        self::assertCount(2, $users);
        self::assertSame(['user-1', 'user-2'], array_map(static fn ($user): string => $user->id, $users));
        self::assertSame('/auth/v1/admin/users', $request->getUri()->getPath());
        self::assertSame('page=2&per_page=25', $request->getUri()->getQuery());
        self::assertSame('service-role-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer service-role-key', $request->getHeaderLine('Authorization'));
    }

    public function test_get_user_by_id_encodes_the_uid(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->userData('user/one')));

        $user = $this->admin->getUserById('user/one');
        $request = $this->lastRequest();

        self::assertSame('user/one', $user->id);
        self::assertSame('/auth/v1/admin/users/user%2Fone', $request->getUri()->getPath());
    }

    public function test_create_user_posts_attributes_and_returns_user(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->userData('created-user', 'created@example.com')));

        $user = $this->admin->createUser([
            'email' => 'created@example.com',
            'password' => 'secret-password',
            'email_confirm' => true,
        ]);
        $request = $this->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('/auth/v1/admin/users', $request->getUri()->getPath());
        self::assertSame([
            'email' => 'created@example.com',
            'password' => 'secret-password',
            'email_confirm' => true,
        ], $this->jsonBody($request));
        self::assertSame('created-user', $user->id);
    }

    public function test_update_user_by_id_puts_attributes(): void
    {
        $this->httpClient->addResponse($this->jsonResponse($this->userData('user-1', 'updated@example.com')));

        $user = $this->admin->updateUserById('user-1', ['email' => 'updated@example.com']);
        $request = $this->lastRequest();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/auth/v1/admin/users/user-1', $request->getUri()->getPath());
        self::assertSame(['email' => 'updated@example.com'], $this->jsonBody($request));
        self::assertSame('updated@example.com', $user->email);
    }

    public function test_delete_user_sends_soft_delete_flag(): void
    {
        $this->httpClient->addResponse(new Response(204));

        $this->admin->deleteUser('user-1', true);
        $request = $this->lastRequest();

        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('/auth/v1/admin/users/user-1', $request->getUri()->getPath());
        self::assertSame(['should_soft_delete' => true], $this->jsonBody($request));
    }

    public function test_generate_link_returns_decoded_array(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'action_link' => 'https://example.supabase.co/verify?token=abc',
            'email' => 'user@example.com',
            'type' => 'magiclink',
        ]));

        $result = $this->admin->generateLink([
            'type' => 'magiclink',
            'email' => 'user@example.com',
        ]);
        $request = $this->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('/auth/v1/admin/generate_link', $request->getUri()->getPath());
        self::assertSame([
            'type' => 'magiclink',
            'email' => 'user@example.com',
        ], $this->jsonBody($request));
        self::assertSame('https://example.supabase.co/verify?token=abc', $result['action_link'] ?? null);
    }

    public function test_api_error_parses_error_code_and_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'error_code' => 'user_not_found',
            'message' => 'User not found',
        ], 404));

        try {
            $this->admin->getUserById('missing');
            self::fail('Expected AuthApiException to be thrown.');
        } catch (AuthApiException $exception) {
            self::assertSame('User not found', $exception->getMessage());
            self::assertSame(404, $exception->statusCode);
            self::assertSame('user_not_found', $exception->errorCode);
        }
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
    private function userData(string $id = 'user-1', string $email = 'user@example.com'): array
    {
        return [
            'id' => $id,
            'email' => $email,
            'phone' => null,
            'aud' => 'authenticated',
            'role' => 'authenticated',
            'app_metadata' => ['provider' => 'email'],
            'user_metadata' => [],
            'identities' => [],
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-02T00:00:00Z',
            'confirmed_at' => '2026-01-01T00:00:00Z',
            'last_sign_in_at' => '2026-01-02T00:00:00Z',
        ];
    }
}
