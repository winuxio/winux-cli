<?php

namespace App\Classes;

use Closure;

/**
 * Whether a local URL answers 200, for health checks like an app server's /up.
 */
class HttpCheck
{
	protected static ?Closure $fake = null;

	public static function ok(string $url, float $timeout = 2): bool
	{
		if (static::$fake !== null) {
			return (bool) (static::$fake)($url);
		}

		$context = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0]]);
		if (@file_get_contents($url, false, $context) === false) {
			return false;
		}

		// PHP 8.4 added the function; 8.5 deprecates the magic variable
		$headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);

		return !empty($headers) && (bool) preg_match('#^HTTP/\S+\s+200\b#', $headers[0]);
	}

	/** For tests: decides each check from its URL. Null goes back to real requests. */
	public static function fake(?Closure $check): void
	{
		static::$fake = $check;
	}
}
