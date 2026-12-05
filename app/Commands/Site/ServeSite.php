<?php

namespace App\Commands\Site;

use App\Classes\DevOutputParser;
use App\Classes\SiteLog;
use App\Classes\SiteProcess;
use Illuminate\Support\Facades\Process;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\error;

/**
 * What a site's systemd service runs: the app server's dev command, with its output logged and
 * followed so status.json and the down page say whether it's building, running, or failed.
 */
class ServeSite extends Command
{
	protected $signature = 'site:serve
		{name : The site\'s short name}
		{--stopped : Record that the service stopped (systemd\'s ExecStopPost)}';

	protected $description = "Run a site's app server in the foreground (what its background service runs)";

	protected $hidden = true;

	public function handle(): int
	{
		$process = SiteProcess::make($this->argument('name'));

		if ($this->option('stopped')) {
			// After a crash site:serve has already recorded why; only a clean stop is 'stopped'
			$result = getenv('SERVICE_RESULT');
			if ($result === false || $result === '' || $result === 'success') {
				$process->writeStatus('stopped');
			}
			return self::SUCCESS;
		}

		$definition = $process->definition();
		if ($definition === null) {
			error("{$process->name} has no app server set up (no " . $process->runPath() . '/process.json).');
			return self::FAILURE;
		}

		$log = new SiteLog($process->logPath());
		$parser = new DevOutputParser();
		$command = $definition['command'];

		$process->writeStatus('building');
		$log->write('[winux] ' . date(DATE_ATOM) . ' Starting `' . implode(' ', $command) . "` in {$definition['directory']}");

		$path = implode(':', array_filter([...$definition['path'], getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin']));
		$env = ['PATH' => $path, ...array_map('strval', $definition['env'])];

		// Output arrives in chunks; a line is only parsed once it's complete
		$buffers = ['out' => '', 'err' => ''];
		$handleLine = function (string $line) use ($log, $parser, $process) {
			$line = DevOutputParser::stripAnsi($line);
			$log->write($line);
			if ($parser->feed($line)) {
				$process->writeStatus($parser->state, $parser->error, $parser->port, $parser->stale);
			}
		};

		$result = Process::forever()
			->path($definition['directory'])
			->env($env)
			->start($command, function (string $type, string $chunk) use (&$buffers, $handleLine) {
				$buffers[$type] .= $chunk;
				while (($newline = strpos($buffers[$type], "\n")) !== false) {
					$handleLine(substr($buffers[$type], 0, $newline));
					$buffers[$type] = substr($buffers[$type], $newline + 1);
				}
			})
			->wait();

		foreach ($buffers as $rest) {
			if ($rest !== '') {
				$handleLine($rest);
			}
		}

		$code = $result->exitCode() ?? 1;
		$log->write('[winux] ' . date(DATE_ATOM) . " `" . implode(' ', $command) . "` exited with code $code");
		$log->close();

		if ($code !== 0) {
			$tail = implode("\n", array_slice(SiteLog::tail($process->logPath(), 21), 0, -1));
			$process->writeStatus('failed', $parser->error ?? "`" . implode(' ', $command) . "` exited with code $code. Its last output:\n$tail");
		} else {
			$process->writeStatus('stopped');
		}

		return min(max($code, 0), 255);
	}
}
