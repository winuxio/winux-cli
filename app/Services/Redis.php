<?php

namespace App\Services;

use App\Services\Concerns\SharesCachePort;

class Redis extends Service
{
	use SharesCachePort;

	protected static ?string $serviceName = 'redis-server';

	public function label(): string
	{
		return 'Redis';
	}

	public function cacheName(): string
	{
		return 'redis';
	}

	public function rival(): Valkey
	{
		return Valkey::make();
	}
}
