<?php

namespace App\Services;

use App\Classes\Apt;
use App\Classes\Platform;
use App\Services\Concerns\SharesCachePort;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\alert;

/**
 * The open-source fork of Redis, wire-compatible with it on the same port. Ubuntu 24.04+ and Debian 13+
 * ship it in their own repositories.
 */
class Valkey extends Service
{
	use SharesCachePort {
		preInstall as replaceRivalBeforeInstall;
	}

	protected static ?string $serviceName = 'valkey-server';

	public function label(): string
	{
		return 'Valkey';
	}

	public function cacheName(): string
	{
		return 'valkey';
	}

	public function rival(): Redis
	{
		return Redis::make();
	}

	/** Whether apt can install valkey-server here (it has a candidate version) */
	public static function isAvailable(): bool
	{
		$process = Process::run(['apt-cache', 'policy', 'valkey-server']);

		return $process->successful() && preg_match('/Candidate:\s*(?!\(none\))\S+/', $process->output()) === 1;
	}

	protected function preInstall(): bool
	{
		// The package lists may not have been fetched yet on a fresh machine
		if (!static::isAvailable() && !(Apt::update() && static::isAvailable())) {
			alert(Platform::prettyName() . " doesn't have valkey-server in its repositories (Ubuntu 24.04+ and Debian 13+ do). Use Redis instead.");
			return false;
		}

		return $this->replaceRivalBeforeInstall();
	}
}
