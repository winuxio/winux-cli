<?php

namespace App\Services;

use App\Classes\Settings;

/**
 * Redis or Valkey: this machine runs one of them on port 6379. The cache.server setting remembers which
 * (installing either sets it), and stack-wide commands and doctor act on that one.
 */
class CacheServer
{
	public const NAMES = ['redis', 'valkey'];

	public static function chosen(): string
	{
		$name = Settings::get('cache.server', 'redis');

		return in_array($name, static::NAMES, true) ? $name : 'redis';
	}

	public static function make(?string $name = null): Redis|Valkey
	{
		return ($name ?? static::chosen()) === 'valkey' ? Valkey::make() : Redis::make();
	}

	/** Whichever one is running, checking the chosen one first */
	public static function running(): Redis|Valkey|null
	{
		$chosen = static::make();
		foreach ([$chosen, $chosen->rival()] as $server) {
			if ($server->isActive()) {
				return $server;
			}
		}

		return null;
	}
}
