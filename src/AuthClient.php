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
use Supabase\Auth\Dto\AuthResponse;
use Supabase\Auth\Dto\OAuthResponse;
use Supabase\Auth\Dto\Session;
use Supabase\Auth\Dto\Support;
use Supabase\Auth\Dto\User;
use Supabase\Auth\Exception\AuthApiException;
use Supabase\Auth\Exception\AuthException;
use Supabase\Auth\Exception\AuthRetryableFetchException;
use Supabase\Auth\Exception\AuthSessionMissingException;
use Supabase\Auth\Exception\InvalidOptionsException;
use Supabase\Auth\Storage\InMemorySessionStorage;
use Supabase\Auth\Storage\SessionStorageInterface;

final class AuthClient
{
    private readonly string $url;

    /** @var array<string, string> */
    private readonly array $headers;

    private readonly ClientInterface $httpClient;

    private readonly RequestFactoryInterface $requestFactory;

    private readonly StreamFactoryInterface $streamFactory;

    private readonly SessionStorageInterface $storage;

    private readonly string $storageKey;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $url,
        array $headers = [],
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?SessionStorageInterface $storage = null,
        string $storageKey = 'supabase.auth.token',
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
        $this->storage = $storage ?? new InMemorySessionStorage;
        $this->storageKey = $storageKey;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function signUp(array $credentials): AuthResponse
    {
        $options = Support::arrayValue($credentials['options'] ?? null);
        $payload = $this->withoutOptions($credentials);

        $data = $options['data'] ?? null;

        if (is_array($data)) {
            $payload['data'] = Support::stringKeyedArray($data);
        }

        $emailRedirectTo = Support::stringOrNull($options['emailRedirectTo'] ?? null);

        if ($emailRedirectTo !== null) {
            $payload['email_redirect_to'] = $emailRedirectTo;
        }

        $captchaToken = Support::stringOrNull($options['captchaToken'] ?? null);

        if ($captchaToken !== null) {
            $payload['captcha_token'] = $captchaToken;
        }

        $response = $this->sendRequest('POST', '/signup', $payload);
        $authResponse = $this->toAuthResponse($response);

        if ($authResponse->session !== null) {
            $this->persistSession($authResponse->session);
        }

        return $authResponse;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function signInWithPassword(array $credentials): AuthResponse
    {
        $response = $this->sendRequest('POST', '/token?grant_type=password', $this->withoutOptions($credentials));
        $authResponse = $this->toAuthResponse($response);

        if ($authResponse->session !== null) {
            $this->persistSession($authResponse->session);
        }

        return $authResponse;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function signInWithOtp(array $credentials): void
    {
        $this->sendRequest('POST', '/otp', $this->withMappedOptions($credentials));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function verifyOtp(array $params): AuthResponse
    {
        $response = $this->sendRequest('POST', '/verify', $params);
        $authResponse = $this->toAuthResponse($response);

        if ($authResponse->session !== null) {
            $this->persistSession($authResponse->session);
        }

        return $authResponse;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function signInWithOAuth(string $provider, array $options = []): OAuthResponse
    {
        $codeVerifier = self::base64UrlEncode(random_bytes(32));
        $codeChallenge = self::base64UrlEncode(hash('sha256', $codeVerifier, true));
        $this->storage->set($this->storageKey.'-code-verifier', $codeVerifier);

        $query = [
            'provider' => $provider,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        $redirectTo = Support::stringOrNull($options['redirectTo'] ?? null);

        if ($redirectTo !== null) {
            $query['redirect_to'] = $redirectTo;
        }

        $scopes = self::normalizeScopes($options['scopes'] ?? null);

        if ($scopes !== null) {
            $query['scopes'] = $scopes;
        }

        $queryParams = $options['queryParams'] ?? null;

        if (is_array($queryParams)) {
            foreach ($queryParams as $key => $value) {
                if (is_string($key)) {
                    $query[$key] = $value;
                }
            }
        }

        $url = $this->url.'/authorize?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return new OAuthResponse($provider, $url, $codeVerifier);
    }

    public function exchangeCodeForSession(string $authCode, ?string $codeVerifier = null): AuthResponse
    {
        $storageKey = $this->storageKey.'-code-verifier';
        $verifier = $codeVerifier ?? $this->storage->get($storageKey);
        $payload = ['auth_code' => $authCode];

        if ($verifier !== null) {
            $payload['code_verifier'] = $verifier;
        }

        try {
            $response = $this->sendRequest('POST', '/token?grant_type=pkce', $payload);
        } finally {
            $this->storage->delete($storageKey);
        }

        $authResponse = $this->toAuthResponse($response);

        if ($authResponse->session !== null) {
            $this->persistSession($authResponse->session);
        }

        return $authResponse;
    }

    public function refreshSession(?string $refreshToken = null): AuthResponse
    {
        $token = $refreshToken ?? $this->getSession()?->refreshToken;

        if ($token === null || $token === '') {
            throw new AuthSessionMissingException('No refresh token is available');
        }

        $response = $this->sendRequest('POST', '/token?grant_type=refresh_token', [
            'refresh_token' => $token,
        ]);
        $authResponse = $this->toAuthResponse($response);

        if ($authResponse->session !== null) {
            $this->persistSession($authResponse->session);
        }

        return $authResponse;
    }

    public function getSession(): ?Session
    {
        $raw = $this->storage->get($this->storageKey);

        if ($raw === null) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        try {
            return Session::fromArray(Support::stringKeyedArray($decoded));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function getAccessToken(): ?string
    {
        return $this->getSession()?->accessToken;
    }

    public function setSession(string $accessToken, string $refreshToken): AuthResponse
    {
        if ($accessToken === '') {
            return $this->refreshSession($refreshToken);
        }

        $user = $this->getUser($accessToken);
        $session = new Session(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            tokenType: 'bearer',
            expiresIn: 0,
            expiresAt: null,
            providerToken: null,
            providerRefreshToken: null,
            user: $user,
        );

        $this->persistSession($session);

        return new AuthResponse($user, $session, $session->toArray());
    }

    public function getUser(?string $jwt = null): User
    {
        $token = $jwt ?? $this->getAccessToken();

        if ($token === null || $token === '') {
            throw new AuthSessionMissingException('An access token is required to fetch the user');
        }

        return $this->toUser($this->sendRequest('GET', '/user', null, $token));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateUser(array $attributes, ?string $jwt = null): User
    {
        $token = $jwt ?? $this->getAccessToken();

        if ($token === null || $token === '') {
            throw new AuthSessionMissingException('An access token is required to update the user');
        }

        $user = $this->toUser($this->sendRequest('PUT', '/user', $attributes, $token));
        $session = $this->getSession();

        if ($session !== null) {
            $this->persistSession(new Session(
                accessToken: $session->accessToken,
                refreshToken: $session->refreshToken,
                tokenType: $session->tokenType,
                expiresIn: $session->expiresIn,
                expiresAt: $session->expiresAt,
                providerToken: $session->providerToken,
                providerRefreshToken: $session->providerRefreshToken,
                user: $user,
            ));
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function resetPasswordForEmail(string $email, array $options = []): void
    {
        $payload = ['email' => $email];
        $redirectTo = Support::stringOrNull($options['redirectTo'] ?? null);

        if ($redirectTo !== null) {
            $payload['redirect_to'] = $redirectTo;
        }

        $captchaToken = Support::stringOrNull($options['captchaToken'] ?? null);

        if ($captchaToken !== null) {
            $payload['captcha_token'] = $captchaToken;
        }

        $this->sendRequest('POST', '/recover', $payload);
    }

    public function signOut(?string $scope = null, ?string $jwt = null): void
    {
        if ($scope !== null && ! in_array($scope, ['global', 'local', 'others'], true)) {
            throw new InvalidOptionsException('Sign-out scope must be one of: global, local, others');
        }

        $token = $jwt ?? $this->getAccessToken();
        $path = '/logout';

        if ($scope !== null && $token !== null) {
            $path .= '?scope='.rawurlencode($scope);
        }

        try {
            $this->sendRequest('POST', $path, null, $token);
        } finally {
            $this->storage->delete($this->storageKey);
        }
    }

    public function admin(): AuthAdminClient
    {
        return new AuthAdminClient(
            $this->url,
            $this->headers,
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory,
        );
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function withMappedOptions(array $credentials): array
    {
        $options = Support::arrayValue($credentials['options'] ?? null);
        $payload = $this->withoutOptions($credentials);
        $mapping = [
            'emailRedirectTo' => 'email_redirect_to',
            'captchaToken' => 'captcha_token',
            'shouldCreateUser' => 'create_user',
            'channel' => 'channel',
        ];

        foreach ($mapping as $optionKey => $payloadKey) {
            $value = $options[$optionKey] ?? null;

            if (is_bool($value)) {
                $payload[$payloadKey] = $value;
            } elseif (is_array($value)) {
                $payload[$payloadKey] = Support::stringKeyedArray($value);
            } else {
                $stringValue = Support::stringOrNull($value);

                if ($stringValue !== null) {
                    $payload[$payloadKey] = $stringValue;
                }
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function withoutOptions(array $credentials): array
    {
        unset($credentials['options']);

        return $credentials;
    }

    private static function normalizeScopes(mixed $scopes): ?string
    {
        if (is_string($scopes)) {
            return $scopes === '' ? null : $scopes;
        }

        if (! is_array($scopes)) {
            return null;
        }

        $normalized = [];

        foreach ($scopes as $scope) {
            $stringScope = Support::stringOrNull($scope);

            if ($stringScope !== null && $stringScope !== '') {
                $normalized[] = $stringScope;
            }
        }

        return $normalized === [] ? null : implode(' ', $normalized);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $extraHeaders
     *
     * @throws AuthException
     */
    private function sendRequest(
        string $method,
        string $path,
        ?array $body = null,
        ?string $bearerToken = null,
        array $extraHeaders = [],
    ): ResponseInterface {
        $headers = $this->headers;
        $headers = $this->withHeader($headers, 'Accept', 'application/json');

        foreach ($extraHeaders as $name => $value) {
            $headers = $this->withHeader($headers, $name, $value);
        }

        if ($bearerToken !== null && $bearerToken !== '') {
            $headers = $this->withHeader($headers, 'Authorization', "Bearer {$bearerToken}");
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
            $message = $this->errorMessage($errorPayload, $status);

            throw new AuthRetryableFetchException($message, $status);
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

    private function toAuthResponse(ResponseInterface $response): AuthResponse
    {
        $data = $this->decodeJson($response);

        try {
            return AuthResponse::fromArray($data);
        } catch (\InvalidArgumentException $exception) {
            throw new AuthApiException(
                'Invalid auth response: '.$exception->getMessage(),
                $response->getStatusCode(),
                null,
                $response,
                $exception,
            );
        }
    }

    private function toUser(ResponseInterface $response): User
    {
        $data = $this->decodeJson($response);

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
            ?? "Supabase Auth request failed with status code {$status}";
    }

    private function persistSession(Session $session): void
    {
        try {
            $value = json_encode($session->toArray(), JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new AuthException('Failed to encode session as JSON: '.$exception->getMessage(), 0, $exception);
        }

        $this->storage->set($this->storageKey, $value);
    }
}
