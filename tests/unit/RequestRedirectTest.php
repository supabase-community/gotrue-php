<?php

declare(strict_types=1);
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Supabase\Util\Request;

final class RequestRedirectTest extends TestCase
{
	private const ORIGIN = 'https://some_reference_id.supabase.co/auth/v1/user';

	/**
	 * Sends a request that is redirected once to $location and returns the two requests sent.
	 */
	private function sendThroughRedirect(string $location): array
	{
		$sent = [];
		$mock = new MockHandler([
			new Response(307, ['Location' => $location]),
			new Response(200, [], '[]'),
		]);
		// Records each request as it reaches the wire, after every middleware has run.
		$handler = static function ($request, array $options) use (&$sent, $mock) {
			$sent[] = $request;

			return $mock($request, $options);
		};

		Request::request('GET', self::ORIGIN, [
			'Authorization' => 'Bearer some_api_key',
			'apikey'        => 'some_api_key',
			'X-Client-Info' => 'gotrue-php',
		], null, $handler);

		$this->assertCount(2, $sent);

		return $sent;
	}

	/**
	 * @dataProvider crossOriginLocations
	 */
	public function testCrossOriginRedirectDropsCredentials(string $location): void
	{
		[$first, $second] = $this->sendThroughRedirect($location);

		$this->assertSame('some_api_key', $first->getHeaderLine('apikey'));
		$this->assertSame('Bearer some_api_key', $first->getHeaderLine('Authorization'));

		$this->assertSame($location, (string) $second->getUri());
		$this->assertFalse($second->hasHeader('apikey'));
		$this->assertFalse($second->hasHeader('Authorization'));
		$this->assertSame('gotrue-php', $second->getHeaderLine('X-Client-Info'));
	}

	public static function crossOriginLocations(): array
	{
		return [
			'another host'   => ['https://example.com/auth/v1/user'],
			'another port'   => ['https://some_reference_id.supabase.co:8443/auth/v1/user'],
			'another scheme' => ['http://some_reference_id.supabase.co/auth/v1/user'],
		];
	}

	public function testSameOriginRedirectKeepsCredentials(): void
	{
		[, $second] = $this->sendThroughRedirect('https://some_reference_id.supabase.co/auth/v1/settings');

		$this->assertSame('some_api_key', $second->getHeaderLine('apikey'));
		$this->assertSame('Bearer some_api_key', $second->getHeaderLine('Authorization'));
	}
}
