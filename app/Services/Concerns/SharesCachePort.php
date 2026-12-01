<?php

namespace App\Services\Concerns;

use App\Classes\Settings;
use App\Services\CacheServer;
use App\Services\Redis;
use App\Services\Valkey;

use function Laravel\Prompts\{confirm, error};

/**
 * Redis and Valkey both listen on port 6379, so installing one stops and disables the other (asking first),
 * and remembers which one this machine uses.
 */
trait SharesCachePort
{
	/** 'redis' or 'valkey', as the cache.server setting and `winux service:install` name it */
	abstract public function cacheName(): string;

	/** The other server that wants port 6379 */
	abstract public function rival(): Redis|Valkey;

	protected function preInstall(): bool
	{
		return $this->replaceRival();
	}

	protected function postInstall(): bool
	{
		if (CacheServer::chosen() !== $this->cacheName()) {
			Settings::set('cache.server', $this->cacheName());
		}

		return true;
	}

	protected function replaceRival(): bool
	{
		$rival = $this->rival();
		if (!$rival->isActive() && !$rival->isEnabled()) {
			return true;
		}

		$stop = confirm(
			label: "Stop and disable {$rival->label()}?",
			default: true,
			hint: "{$this->label()} and {$rival->label()} both use port 6379, so only one can run. `winux service:install {$rival->cacheName()}` switches back.",
		);
		if (!$stop) {
			error("{$this->label()} wasn't installed: {$rival->label()} still uses port 6379.");
			return false;
		}

		return $rival->disable();
	}
}
