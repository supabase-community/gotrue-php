<?php

namespace Supabase\Util;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Request
{
	public static function request($method, $url, $headers, $body = null, ?callable $handler = null): ResponseInterface
	{
		try {
			$request = new \GuzzleHttp\Psr7\Request($method, $url, $headers, $body);
			$client = new \GuzzleHttp\Client(['handler' => self::handlerStack($handler)]);
			$promise = $client->sendAsync($request)->then(function ($response) {
				return $response;
			});

			$response = $promise->wait();

			return $response;
		} catch (\Exception $e) {
			throw self::handleError($e);
		}
	}

	/**
	 * The handler stack every request goes through.
	 *
	 * Guzzle follows redirects, and on a redirect to another origin (scheme, host
	 * or port) it drops `Authorization` and `Cookie` but keeps every other header.
	 * That sends the project's `apikey` to the new host, so this stack drops it too.
	 * Redirects on the same origin are unchanged.
	 */
	public static function handlerStack(?callable $handler = null): HandlerStack
	{
		$stack = HandlerStack::create($handler);
		// Runs before the redirect middleware: records the origin of the request as it is first sent.
		$stack->before('allow_redirects', static function (callable $next): callable {
			return static function (RequestInterface $request, array $options) use ($next) {
				return $next($request, $options + ['supabase_origin' => $request->getUri()]);
			};
		}, 'supabase_origin');
		// Pushed after the redirect middleware, so it runs for each request a redirect produces.
		$stack->push(static function (callable $next): callable {
			return static function (RequestInterface $request, array $options) use ($next) {
				$origin = $options['supabase_origin'] ?? null;
				if ($origin !== null && UriComparator::isCrossOrigin($origin, $request->getUri())) {
					$request = Utils::modifyRequest($request, ['remove_headers' => ['apikey', 'Authorization']]);
				}

				return $next($request, $options);
			};
		}, 'supabase_redirect_credentials');

		return $stack;
	}

	public static function handleError($error)
	{
		if (method_exists($error, 'getResponse')) {
			$response = $error->getResponse();
			$data = json_decode($response->getBody(), true);
			fwrite(STDERR, print_r($data, true));
			//$error = new GoTrueApiError($data['error'], $data['error_description'], $data['error'], $data['error_description'], $response);
			$error = new GoTrueApiError($data['code'], $data['msg'], $data['code'], $data['msg'], $response);
		} else {
			$error = new GoTrueUnknownError($error->getMessage(), $error->getCode());
		}

		return $error;
	}
}
