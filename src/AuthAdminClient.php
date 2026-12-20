<?php

declare(strict_types=1);

namespace Supabase\Auth;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Supabase\Auth\Dto\Support;
use Supabase\Auth\Dto\User;
use Supabase\Auth\Exception\AuthApiException;
use Supabase\Auth\Exception\AuthException;
use Supabase\Auth\Exception\AuthRetryableFetchException;
use Supabase\Auth\Exception\InvalidOptionsException;

final class AuthAdminClient
{
    private readonly string $url;

    /** @var array<string, string> */
    private readonly array $headers;

    private readonly ClientInterface $httpClient;

    private readonly RequestFactoryInterface $requestFactory;

    private readonly StreamFactoryInterface $streamFactory;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $url,
        array $headers = [],
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $url = trim($url);

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidOptionsException('Auth URL must be a valid http or https URL');
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : '';

        if (! in_array($scheme, ['http', 'https'], true) || ! isset($parts['host']) || $parts['host'] === '') {
            throw new InvalidOptionsException('Auth URL must be a valid http or https URL');
        }

        $this->url = rtrim($url, '/');
        $this->headers = $headers;
        $this->httpClient = $httpClient ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    /**
     * @return list<User>
     */
    public function listUsers(int $page = 1, int $perPage = 50): array
    {
        $response = $this->sendRequest('GET', "/admin/users?page={$page}&per_page={$perPage}");
        $data = $this->decodeJson($response);
        $users = [];

        foreach (Support::listOfArrays($data['users'] ?? null) as $userData) {
            $users[] = $this->toUserFromArray($userData, $response);
        }

        return $users;
    }

    public function getUserById(string $uid): User
    {
        $response = $this->sendRequest('GET', '/admin/users/'.rawurlencode($uid));

        return $this->toUser($response);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createUser(array $attributes): User
    {
        return $this->toUser($this->sendRequest('POST', '/admin/users', $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateUserById(string $uid, array $attributes): User
    {
        return $this->toUser($this->sendRequest('PUT', '/admin/users/'.rawurlencode($uid), $attributes));
    }

    public function deleteUser(string $uid, bool $shouldSoftDelete = false): void
    {
        $this->sendRequest('DELETE', '/admin/users/'.rawurlencode($uid), [
            'should_soft_delete' => $shouldSoftDelete,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function generateLink(array $params): array
    {
        return $this->decodeJson($this->sendRequest('POST', '/admin/generate_link', $params));
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $extraHeaders
     *
     * @throws AuthException
     */
    private function sendRequest(string $method, string $path, ?array $body = null, array $extraHeaders = []): ResponseInterface
    {
        $headers = $this->headers;
        $headers = $this->withHeader($headers, 'Accept', 'application/json');

        foreach ($extraHeaders as $name => $value) {
            $headers = $this->withHeader($headers, $name, $value);
        }

        $payload = null;

        if ($body !== null) {
            try {
                $payload = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new AuthException('Failed to encode request body as JSON: '.$exception->getMessage(), 0, $exception);
            }

            $headers = $this->withHeader($headers, 'Content-Type', 'application/json');
        }

        $request = $this->createRequest($method, $this->url.$path, $headers, $payload);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new AuthRetryableFetchException(
                'Network error while contacting Supabase Auth: '.$exception->getMessage(),
                null,
                $exception,
            );
        }

        $status = $response->getStatusCode();

        if ($status === 429 || $status >= 500) {
            $errorPayload = $this->tryDecodeJson(self::responseBody($response));

            throw new AuthRetryableFetchException($this->errorMessage($errorPayload, $status), $status);
        }

        if ($status < 200 || $status >= 300) {
            $errorPayload = $this->tryDecodeJson(self::responseBody($response));

            throw new AuthApiException(
                $this->errorMessage($errorPayload, $status),
                $status,
                Support::firstString($errorPayload, ['error_code', 'code', 'error']),
                $response,
            );
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function createRequest(string $method, string $url, array $headers, ?string $body): RequestInterface
    {
        $request = $this->requestFactory->createRequest($method, $url);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $request = $request->withBody($this->streamFactory->createStream($body));
        }

        return $request;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function withHeader(array $headers, string $name, string $value): array
    {
        $normalized = strtolower($name);
        $result = [];

        foreach ($headers as $headerName => $headerValue) {
            if (strtolower($headerName) !== $normalized) {
                $result[$headerName] = $headerValue;
            }
        }

        $result[$name] = $value;

        return $result;
    }

    private function toUser(ResponseInterface $response): User
    {
        return $this->toUserFromArray($this->decodeJson($response), $response);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toUserFromArray(array $data, ResponseInterface $response): User
    {
        try {
            return User::fromArray($data);
        } catch (\InvalidArgumentException $exception) {
            throw new AuthApiException(
                'Invalid user response: '.$exception->getMessage(),
                $response->getStatusCode(),
                null,
                $response,
                $exception,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(ResponseInterface $response): array
    {
        $raw = self::responseBody($response);

        if (trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new AuthApiException(
                'Failed to decode auth response as JSON: '.$exception->getMessage(),
                $response->getStatusCode(),
                null,
                $response,
                $exception,
            );
        }

        if (! is_array($decoded)) {
            throw new AuthApiException(
                'Expected the auth response to be a JSON object',
                $response->getStatusCode(),
                null,
                $response,
            );
        }

        return Support::stringKeyedArray($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    private function tryDecodeJson(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? Support::stringKeyedArray($decoded) : [];
    }

    private static function responseBody(ResponseInterface $response): string
    {
        $stream = $response->getBody();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = (string) $stream;

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function errorMessage(array $payload, int $status): string
    {
        return Support::firstString($payload, ['msg', 'message', 'error_description', 'error'])
            ?? "Supabase Auth admin request failed with status code {$status}";
    }
}
