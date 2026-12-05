<?php

namespace App\Commands\Concerns;

use App\Classes\Site;
use App\Classes\SiteProcess;

use function Laravel\Prompts\error;

trait ResolvesSiteProcess
{
	/**
	 * The app server for a site, by its short name or domain, or null (with an error) when the
	 * site has none.
	 */
	protected function resolveSiteProcess(string $name): ?SiteProcess
	{
		$name = (Site::find($name) ?? Site::make($name))->name();

		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) || !($process = SiteProcess::make($name))->isInstalled()) {
			error("'$name' has no app server. Only sites that forward to one (Laravel for Rust and Go apps) do.");
			return null;
		}

		return $process;
	}

	protected function siteUrl(SiteProcess $process): string
	{
		$site = Site::find($process->name);

		return 'https://' . ($site->domain ?? $process->name . '.' . config('winux.nginx.domain'));
	}
}
