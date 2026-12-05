<?php

namespace App\Classes;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

use function Laravel\Prompts\error;

/**
 * An app server (e.g. `laravel dev`) that winux runs in the background for a forwarding site, as the
 * systemd user service winux-site-<name>. The service runs `winux site:serve <name>`, which runs the
 * stored command and keeps ~/.winux/run/<name> (status.json, down.html) up to date from its output.
 */
class SiteProcess
{
	/** Where the service looks for programs, after the directories install() was given */
	protected const SYSTEM_PATH = ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin'];

	public function __construct(public string $name)
	{
		// The name becomes a unit name and a directory
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
			throw new InvalidArgumentException("'$name' can't be used as a site process name.");
		}
	}

	public static function make(string $name): static
	{
		return new static($name);
	}

	#region Paths
	public function unitName(): string
	{
		return "winux-site-{$this->name}.service";
	}

	public function unitPath(): string
	{
		return config('winux.paths.home') . '/' . config('winux.paths.systemd', '.config/systemd/user') . '/' . $this->unitName();
	}

	public function runPath(): string
	{
		return config('winux.paths.base') . '/' . config('winux.paths.run', 'run') . '/' . $this->name;
	}

	public function logPath(): string
	{
		return config('winux.paths.base') . '/' . config('winux.paths.logs', 'logs') . "/{$this->name}.log";
	}

	protected function definitionPath(): string
	{
		return $this->runPath() . '/process.json';
	}

	protected function statusPath(): string
	{
		return $this->runPath() . '/status.json';
	}

	/** Its presence makes nginx answer 502 (build failed) rather than 503 */
	protected function failedMarkerPath(): string
	{
		return $this->runPath() . '/failed';
	}
	#endregion

	#region Install
	/**
	 * Writes the service and remembers what it runs. $pathDirs go ahead of the system's PATH (services
	 * don't get your shell's, so node from fnm/nvm, ~/.cargo/bin, ... must be given).
	 *
	 * @param string[] $command e.g. ['laravel', 'dev']
	 * @param array<string, string> $env
	 * @param string[] $pathDirs absolute directories
	 */
	public function install(string $directory, array $command, array $env = [], array $pathDirs = []): bool
	{
		if (!is_dir($directory)) {
			error("$directory doesn't exist.");
			return false;
		}

		if (empty($command)) {
			error('No command was given for the app server.');
			return false;
		}

		$pathDirs = array_values(array_filter($pathDirs, fn ($dir) => str_starts_with($dir, '/')));

		File::ensureDirectoryExists($this->runPath());
		File::ensureDirectoryExists(dirname($this->logPath()));
		File::ensureDirectoryExists(dirname($this->unitPath()));

		$definition = [
			'directory' => rtrim($directory, '/'),
			'command' => array_values($command),
			'env' => (object) $env,
			'path' => $pathDirs,
		];

		if (!static::writeAtomically($this->definitionPath(), json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n")
			|| !static::writeAtomically($this->unitPath(), $this->unit($definition['directory'], $pathDirs))) {
			error("Couldn't write the service for {$this->name}.");
			return false;
		}

		$this->ensureDownPage();

		$reload = static::systemctl(['daemon-reload']);
		if ($reload->failed()) {
			error('systemctl --user daemon-reload failed: ' . trim($reload->errorOutput()));
			return false;
		}

		return true;
	}

	/**
	 * The unit file's contents.
	 *
	 * @param string[] $pathDirs
	 */
	public function unit(string $directory, array $pathDirs = []): string
	{
		$winux = implode(' ', array_map(static::quote(...), static::winuxCommand()));
		$path = implode(':', array_unique([...$pathDirs, ...static::SYSTEM_PATH, dirname(PHP_BINARY)]));
		// Unquoted (systemd doesn't unquote it), so only specifiers need escaping
		$workingDirectory = str_replace('%', '%%', $directory);

		return <<<UNIT
		# Managed by winux: the app server for {$this->name} (`winux site:status {$this->name}`)
		[Unit]
		Description=winux app server for {$this->name}

		[Service]
		Type=simple
		WorkingDirectory=$workingDirectory
		Environment={$this->quote("PATH=$path", variables: false)}
		ExecStart=$winux site:serve {$this->name}
		ExecStopPost=$winux site:serve {$this->name} --stopped
		Restart=on-failure
		RestartSec=3
		KillMode=control-group
		TimeoutStopSec=15

		[Install]
		WantedBy=default.target

		UNIT;
	}

	/**
	 * How the service runs winux: the PHAR itself, or `php winux` from a source checkout.
	 *
	 * @return string[]
	 */
	public static function winuxCommand(): array
	{
		if ($phar = \Phar::running(false)) {
			return [$phar];
		}

		return [PHP_BINARY, base_path('winux')];
	}

	/**
	 * A quoted word for a unit file, with specifiers (%) escaped, and variables ($) too in Exec lines
	 */
	protected static function quote(string $value, bool $variables = true): string
	{
		$value = str_replace(['\\', '"', '%'], ['\\\\', '\\"', '%%'], $value);

		return '"' . ($variables ? str_replace('$', '$$', $value) : $value) . '"';
	}

	/**
	 * What install() stored: directory, command, env, and path (extra PATH directories).
	 *
	 * @return array{directory: string, command: string[], env: array<string, string>, path: string[]}|null
	 */
	public function definition(): ?array
	{
		$definition = is_file($this->definitionPath()) ? json_decode((string) File::get($this->definitionPath()), true) : null;

		return is_array($definition) ? $definition + ['env' => [], 'path' => []] : null;
	}

	public function isInstalled(): bool
	{
		return is_file($this->unitPath()) && $this->definition() !== null;
	}
	#endregion

	#region Control
	public function start(): bool
	{
		// Status from the last run would answer `site:status --wait` before the new run writes its own
		if (!$this->isActive()) {
			$this->writeStatus('building');
		}

		return $this->control('start');
	}

	public function stop(): bool
	{
		if (!$this->control('stop')) {
			return false;
		}

		$this->writeStatus('stopped');
		return true;
	}

	public function restart(): bool
	{
		$this->writeStatus('building');

		return $this->control('restart');
	}

	/** Start the app server whenever your user's services start (at login, or boot with linger) */
	public function enable(): bool
	{
		return $this->control('enable');
	}

	public function disable(): bool
	{
		return $this->control('disable');
	}

	/**
	 * Stops and deletes the service and its run directory. The log is kept.
	 */
	public function remove(): bool
	{
		if (is_file($this->unitPath())) {
			static::systemctl(['stop', $this->unitName()]);
			static::systemctl(['disable', $this->unitName()]);
			if (!@unlink($this->unitPath())) {
				error("Couldn't delete {$this->unitPath()}.");
				return false;
			}
			static::systemctl(['daemon-reload']);
		}

		File::deleteDirectory($this->runPath());
		return true;
	}

	/** Running, or about to be (systemd restarting it after a crash) */
	public function isActive(): bool
	{
		return in_array($this->unitState(), ['active', 'activating', 'reloading'], true);
	}

	/** systemd's view: active, activating, inactive, failed, ... */
	public function unitState(): string
	{
		return trim(static::systemctl(['is-active', $this->unitName()])->output()) ?: 'unknown';
	}

	protected function control(string $action): bool
	{
		$process = static::systemctl([$action, $this->unitName()]);
		if ($process->failed()) {
			error("systemctl --user $action {$this->unitName()} failed: " . trim($process->errorOutput() ?: $process->output()));
			return false;
		}

		return true;
	}

	/**
	 * Runs `systemctl --user`. A non-login shell (sudo, cron, some agents) may lack XDG_RUNTIME_DIR,
	 * without which systemctl can't find your user manager.
	 */
	public static function systemctl(array $arguments): ProcessResult
	{
		$env = [];
		if (!getenv('XDG_RUNTIME_DIR') && ($uid = ServiceUser::current()['uid'] ?? null) !== null) {
			$env['XDG_RUNTIME_DIR'] = "/run/user/$uid";
		}

		return Process::env($env)->run(['systemctl', '--user', ...$arguments]);
	}
	#endregion

	#region Status
	/**
	 * What the app server is doing. 'stopped' whenever its service isn't running; 'failed' also when
	 * systemd gave up restarting it. stale: failed, but the previous build still answers requests.
	 *
	 * @return array{state: 'stopped'|'building'|'running'|'failed', error: ?string, port: ?int, since: ?string, stale: bool}
	 */
	public function status(): array
	{
		$saved = $this->savedStatus();

		$unit = $this->unitState();
		if (!in_array($unit, ['active', 'activating', 'reloading'], true)) {
			$failed = $unit === 'failed';

			return [
				'state' => $failed ? 'failed' : 'stopped',
				'error' => $failed ? ($saved['error'] ?? "The service failed. See `winux site:logs {$this->name}`.") : null,
				'port' => $saved['port'],
				'since' => $saved['state'] === ($failed ? 'failed' : 'stopped') ? $saved['since'] : null,
				'stale' => false,
			];
		}

		return $saved['state'] === 'stopped' ? ['state' => 'building', 'error' => null, 'port' => $saved['port'], 'since' => null, 'stale' => false] : $saved;
	}

	/**
	 * status.json as site:serve last wrote it, regardless of whether the service still runs.
	 *
	 * @return array{state: string, error: ?string, port: ?int, since: ?string, stale: bool}
	 */
	public function savedStatus(): array
	{
		$status = is_file($this->statusPath()) ? json_decode((string) File::get($this->statusPath()), true) : null;
		$status = is_array($status) ? $status : [];

		return [
			'state' => in_array($status['state'] ?? null, ['stopped', 'building', 'running', 'failed'], true) ? $status['state'] : 'stopped',
			'error' => isset($status['error']) ? (string) $status['error'] : null,
			'port' => isset($status['port']) ? (int) $status['port'] : null,
			'since' => $status['since'] ?? null,
			'stale' => ($status['state'] ?? null) === 'failed' && !empty($status['stale']),
		];
	}

	/**
	 * Records a new state, and rewrites the page nginx shows while the app is down to match.
	 * A port that isn't given is kept from before. $stale: the build failed, but the previous one is
	 * still serving requests (Laravel for Go's air), so nginx won't show the down page.
	 */
	public function writeStatus(string $state, ?string $error = null, ?int $port = null, bool $stale = false): void
	{
		$previous = $this->savedStatus();
		$status = [
			'state' => $state,
			'error' => $error,
			'port' => $port ?? $previous['port'],
			// The same state reported again (e.g. a second error) keeps its start time
			'since' => $previous['state'] === $state && $previous['since'] ? $previous['since'] : date(DATE_ATOM),
			'stale' => $state === 'failed' && $stale,
		];

		File::ensureDirectoryExists($this->runPath());
		static::writeAtomically($this->statusPath(), json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
		static::writeAtomically($this->runPath() . '/down.html', $this->downPage($status));

		if ($state === 'failed') {
			@touch($this->failedMarkerPath());
		} elseif (is_file($this->failedMarkerPath())) {
			@unlink($this->failedMarkerPath());
		}
	}

	/** Writes a 'stopped' page unless there's one already, so nginx always has something to show */
	public function ensureDownPage(): void
	{
		if (!is_file($this->runPath() . '/down.html')) {
			$this->writeStatus('stopped');
		}
	}

	/**
	 * The page nginx serves (with 502 when failed, else 503) while the app server isn't answering.
	 * Readable as plain text too, for agents that curl the site.
	 */
	public function downPage(array $status): string
	{
		$state = $status['state'];
		$domain = $this->name . '.' . config('winux.nginx.domain');
		$directory = $this->definition()['directory'] ?? null;

		[$headline, $explanation] = match ($state) {
			'building' => ['building', 'The app server is starting or rebuilding; this page reloads every 3 seconds until it answers.'],
			'failed' => !empty($status['stale'])
				? ['the build failed', 'The previous build is still serving requests until the error below is fixed. Saving a fix rebuilds it automatically.']
				: ['the build failed', 'The app server is down until the error below is fixed. Saving a fix rebuilds it automatically.'],
			'running' => ['not answering', 'The app server reported that it started, but it isn\'t answering. Check its log.'],
			default => ['stopped', "The app server isn't running. Start it with `winux site:start {$this->name}`."],
		};

		$commands = [
			"winux site:status {$this->name} --wait" => 'wait until it is up (exit 0) or the build fails (exit 1)',
			"winux site:logs {$this->name}" => "the app server's output",
		];
		if ($state === 'stopped') {
			$commands = ["winux site:start {$this->name}" => 'start the app server'] + $commands;
		}
		if ($directory === null || is_file("$directory/Cargo.toml")) {
			$commands['cargo check'] = 'compile without running' . ($directory ? " (in $directory)" : '');
		}
		// Compiling won't find what made a Go app panic
		$panicked = $state === 'failed' && preg_match('/^(panic|fatal error): /', (string) $status['error']);
		if ($directory !== null && is_file("$directory/go.mod") && !$panicked) {
			$commands['go build ./...'] = "compile without running (in $directory)";
		}
		$width = max(array_map('strlen', array_keys($commands)));
		$commandLines = collect($commands)->map(fn ($what, $command) => str_pad($command, $width + 2) . "# $what")->implode("\n");

		$error = $state === 'failed' && $status['error']
			? "<h2>Error</h2>\n<pre>\n" . static::escape($status['error']) . "\n</pre>"
			: '';

		return str_replace(
			['{{REFRESH}}', '{{DOMAIN}}', '{{HEADLINE}}', '{{STATE}}', '{{SINCE}}', '{{EXPLANATION}}', '{{ERROR}}', '{{COMMANDS}}'],
			[
				$state === 'building' ? '<meta http-equiv="refresh" content="3">' : '',
				static::escape($domain),
				$headline,
				$state,
				$status['since'] ? ' since ' . static::escape($status['since']) : '',
				static::escape($explanation),
				$error,
				static::escape($commandLines),
			],
			File::get(storage_path('templates/down-page.html'))
		);
	}

	protected static function escape(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/** Readers (nginx, site:status) never see a half-written file */
	protected static function writeAtomically(string $path, string $contents): bool
	{
		$temp = $path . '.' . getmypid() . '.tmp';
		if (@file_put_contents($temp, $contents) === false) {
			return false;
		}

		return @rename($temp, $path);
	}
	#endregion
}
