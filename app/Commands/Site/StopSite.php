<?php

namespace App\Commands\Site;

use App\Commands\Concerns\ResolvesSiteProcess;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\info;

class StopSite extends Command
{
	use ResolvesSiteProcess;

	protected $signature = 'site:stop {name : Site name or domain}';

	protected $description = "Stop a site's app server (it stays stopped until `site:start`)";

	public function handle(): int
	{
		$process = $this->resolveSiteProcess($this->argument('name'));
		if (!$process || !$process->disable() || !$process->stop()) {
			return self::FAILURE;
		}

		info("Stopped {$process->name}'s app server.");
		return self::SUCCESS;
	}
}
