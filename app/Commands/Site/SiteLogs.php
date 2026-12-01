<?php

namespace App\Commands\Site;

use App\Classes\SiteLog;
use App\Commands\Concerns\ResolvesSiteProcess;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\info;

class SiteLogs extends Command
{
	use ResolvesSiteProcess;

	protected $signature = 'site:logs
		{name : Site name or domain}
		{--lines=100 : How many of the latest lines to show}
		{--follow : Keep printing new lines as they arrive (Ctrl+C to stop)}';

	protected $description = "Show a site's app server output";

	public function handle(): int
	{
		$process = $this->resolveSiteProcess($this->argument('name'));
		if (!$process) {
			return self::FAILURE;
		}

		$path = $process->logPath();
		if (!is_file($path) && !$this->option('follow')) {
			info("{$process->name}'s app server hasn't written anything yet ($path).");
			return self::SUCCESS;
		}

		foreach (SiteLog::tail($path, max(0, (int) $this->option('lines'))) as $line) {
			$this->output->writeln($line, OutputInterface::OUTPUT_RAW);
		}

		if ($this->option('follow')) {
			$this->follow($path);
		}

		return self::SUCCESS;
	}

	/** Like `tail -F`: prints what's appended, starting over when the log is rotated */
	protected function follow(string $path): void
	{
		clearstatcache();
		$offset = is_file($path) ? (int) filesize($path) : 0;

		while (true) {
			clearstatcache();
			$size = is_file($path) ? (int) filesize($path) : 0;
			if ($size < $offset) {
				$offset = 0;
			}

			if ($size > $offset && ($handle = @fopen($path, 'r'))) {
				fseek($handle, $offset);
				$chunk = (string) stream_get_contents($handle);
				fclose($handle);
				// Hold back a partial last line until it's finished
				$end = strrpos($chunk, "\n");
				if ($end !== false) {
					$this->output->write(substr($chunk, 0, $end + 1), false, OutputInterface::OUTPUT_RAW);
					$offset += $end + 1;
				}
			}

			usleep(250_000);
		}
	}
}
