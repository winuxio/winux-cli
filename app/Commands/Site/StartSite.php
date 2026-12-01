<?php

namespace App\Commands\Site;

use App\Classes\Platform;
use App\Commands\Concerns\ResolvesSiteProcess;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\{error, info, note, warning};

class StartSite extends Command
{
	use ResolvesSiteProcess;

	protected $signature = 'site:start {name : Site name or domain}';

	protected $description = "Start a site's app server in the background (and whenever your services start)";

	public function handle(): int
	{
		$process = $this->resolveSiteProcess($this->argument('name'));
		if (!$process) {
			return self::FAILURE;
		}

		if (!Platform::hasSystemd()) {
			error('App servers run as systemd user services, and systemd isn\'t running.');
			if (Platform::isWsl()) {
				note('Add [boot] systemd=true to /etc/wsl.conf, then run `wsl --shutdown` from Windows.');
			}
			return self::FAILURE;
		}

		if (!Platform::lingerEnabled()) {
			note('Letting your services run without a login session (loginctl enable-linger), so app servers keep running when no terminal is open.');
			if (!Platform::enableLinger()) {
				warning('Couldn\'t enable lingering; the app server will stop when your last session ends.');
			}
		}

		if (!$process->enable() || !$process->start()) {
			return self::FAILURE;
		}

		info("Started {$process->name}'s app server.");
		note("Run `winux site:status {$process->name} --wait` to wait until it's up, or `winux site:logs {$process->name}` to watch it.");

		return self::SUCCESS;
	}
}
