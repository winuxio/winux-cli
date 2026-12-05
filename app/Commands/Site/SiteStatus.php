<?php

namespace App\Commands\Site;

use App\Classes\HttpCheck;
use App\Classes\Site;
use App\Classes\SiteProcess;
use App\Commands\Concerns\ResolvesSiteProcess;
use LaravelZero\Framework\Commands\Command;

class SiteStatus extends Command
{
	use ResolvesSiteProcess;

	protected $signature = 'site:status
		{name : Site name or domain}
		{--wait : Wait until the app is up (exit 0) or its build fails (exit 1)}
		{--timeout=300 : Seconds --wait waits before giving up (exit 1)}';

	protected $description = "Show whether a site's app server is building, running, failed, or stopped (exits 0 only when it's running)";

	public function handle(): int
	{
		$process = $this->resolveSiteProcess($this->argument('name'));
		if (!$process) {
			return self::FAILURE;
		}

		if ($this->option('wait')) {
			return $this->wait($process);
		}

		$status = $process->status();
		$this->report($process, $status);

		return $status['state'] === 'running' ? self::SUCCESS : self::FAILURE;
	}

	/**
	 * Polls until the app server is running and its /up answers 200, the build fails, or time runs out.
	 * A failed build wins over /up answering: Laravel for Go keeps serving the previous build.
	 */
	protected function wait(SiteProcess $process): int
	{
		$timeout = (float) $this->option('timeout');
		$poll = (float) config('winux.apps.poll', 0.5);
		$deadline = microtime(true) + $timeout;
		$status = $process->status();

		// An edit saved just before this ran hasn't restarted the server yet, so a settled state (the
		// last build's) is only trusted once it has held for a moment
		if (in_array($status['state'], ['running', 'failed'], true)) {
			$settle = min(microtime(true) + (float) config('winux.apps.settle', 2), $deadline);
			while (microtime(true) < $settle && $process->status() == $status) {
				usleep((int) ($poll * 1_000_000));
			}
			$status = $process->status();
		}

		$announced = null;
		while (true) {
			if ($status['state'] === 'failed') {
				$this->report($process, $status);
				return self::FAILURE;
			}

			if ($status['state'] === 'stopped') {
				$this->report($process, $status);
				$this->line("Start it with `winux site:start {$process->name}`.");
				return self::FAILURE;
			}

			if ($status['state'] === 'running' && ($port = $this->port($process, $status)) && HttpCheck::ok("http://127.0.0.1:$port/up")) {
				$this->report($process, $status);
				return self::SUCCESS;
			}

			if (microtime(true) >= $deadline) {
				$this->report($process, $status);
				$this->line(sprintf('Gave up waiting after %ss.', $this->option('timeout')));
				return self::FAILURE;
			}

			if ($announced !== $status['state']) {
				$this->line("Waiting for {$process->name}: {$status['state']}…");
				$announced = $status['state'];
			}

			usleep((int) ($poll * 1_000_000));
			$status = $process->status();
		}
	}

	protected function report(SiteProcess $process, array $status): void
	{
		$port = $this->port($process, $status);

		$this->line("{$process->name}: {$status['state']}" . ($status['since'] ? " (since {$status['since']})" : ''));
		$this->line('URL:  ' . $this->siteUrl($process));
		$this->line('Port: ' . ($port ?? '-'));
		$this->line('Log:  ' . $process->logPath());

		if ($status['state'] === 'failed' && $status['stale']) {
			$this->line('The previous build is still serving requests.');
		}

		if ($status['state'] === 'failed' && $status['error']) {
			$this->newLine();
			$this->line('Error:');
			$this->line($status['error']);
		}
	}

	/** The port the server said it runs on, else the one its site forwards to */
	protected function port(SiteProcess $process, array $status): ?int
	{
		return $status['port'] ?? Site::find($process->name)?->port();
	}
}
