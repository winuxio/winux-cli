<?php

namespace App\Commands\Site;

use App\Commands\Concerns\ResolvesSiteProcess;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\{info, note};

class RestartSite extends Command
{
	use ResolvesSiteProcess;

	protected $signature = 'site:restart {name : Site name or domain}';

	protected $description = "Restart a site's app server";

	public function handle(): int
	{
		$process = $this->resolveSiteProcess($this->argument('name'));
		if (!$process || !$process->restart()) {
			return self::FAILURE;
		}

		info("Restarted {$process->name}'s app server.");
		note("Run `winux site:status {$process->name} --wait` to wait until it's up.");

		return self::SUCCESS;
	}
}
