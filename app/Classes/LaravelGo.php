<?php

namespace App\Classes;

use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

/**
 * Creates and configures Laravel for Go apps (`laravel new <name> --go`).
 */
class LaravelGo extends LaravelApp
{
	public const TRUST_PROXY_LINE = 'm.Proxies = []string{"127.0.0.1/32"}';

	public const SQLITE_FILE = 'storage/database.sqlite';

	/** The database drivers the app can import, by database choice */
	protected const DRIVERS = ['postgres' => 'postgres', 'sqlite' => 'sqlite'];

	public static function label(): string
	{
		return 'Laravel for Go';
	}

	/** Whether $path is a Go module that requires go.laravel.com */
	public static function isApp(string $path): bool
	{
		$mod = "$path/go.mod";

		return is_file($mod) && (bool) preg_match('/^\s*(require\s+)?go\.laravel\.com\s+v/m', (string) file_get_contents($mod));
	}

	/**
	 * Behind nginx's HTTPS the app only builds https:// URLs once it trusts the local proxy's headers.
	 */
	public static function trustLocalProxy(string $path): bool
	{
		$file = "$path/bootstrap/app.go";
		$contents = is_file($file) ? (string) file_get_contents($file) : '';

		if (preg_match('/\.Proxies\s*=/', $contents)) {
			return true;
		}

		// The first statement in `Middleware: func(m *laravel.Middleware, cfg *config.Config) {`, one level deeper
		if (preg_match('/^([ \t]*)Middleware:\s*func\(\s*(\w+)\s+\*laravel\.Middleware\b[^)]*\)\s*\{[ \t]*\n/m', $contents, $match, PREG_OFFSET_CAPTURE)) {
			$indent = $match[1][0] . (str_contains($match[1][0], ' ') && !str_contains($match[1][0], "\t") ? '    ' : "\t");
			$line = $indent . $match[2][0] . '.Proxies = []string{"127.0.0.1/32"}' . "\n";
			$at = $match[0][1] + strlen($match[0][0]);
			if (file_put_contents($file, substr($contents, 0, $at) . $line . substr($contents, $at)) !== false) {
				return true;
			}
		}

		warning('Add `' . static::TRUST_PROXY_LINE . '` as the first line of `Middleware: func(m *laravel.Middleware, cfg *config.Config) { ... }` in bootstrap/app.go, so the app builds https:// URLs behind nginx.');
		return false;
	}

	public static function agentGuide(string $name, string $domain): string
	{
		$heading = static::AGENT_GUIDE_HEADING;

		return <<<MD
		$heading

		This app is served at https://$domain by a winux background service that runs `laravel dev`, which rebuilds and restarts it whenever you save.

		- After changing Go code, run `go build ./...` (or `go vet ./...`) to see compiler errors, or `winux site:status $name --wait`, which waits for the rebuilt site and exits non-zero with the compiler error if the build fails.
		- When a rebuild fails, the previous build keeps serving: the site still loading doesn't mean your change compiled, so check `winux site:status $name`.
		- Logs: `winux site:logs $name`. Restart: `winux site:restart $name`.
		- Don't run `laravel dev` yourself: winux already runs it.

		MD;
	}

	protected static function newFlag(): string
	{
		return '--go';
	}

	/**
	 * Swap the database driver bootstrap/app.go imports and registers, then `go mod tidy` for its
	 * dependencies. Already using $database counts as done.
	 *
	 * @param string[] $pathDirs prepended to PATH for `go`
	 */
	protected static function switchDatabase(string $path, string $database, array $pathDirs): bool
	{
		$file = "$path/bootstrap/app.go";
		$wanted = static::DRIVERS[$database];
		$others = array_diff(static::DRIVERS, [$wanted]);
		$contents = is_file($file) ? (string) file_get_contents($file) : '';
		$import = fn (string $driver) => '"go.laravel.com/db/' . $driver . '"';

		$updated = $contents;
		foreach ($others as $other) {
			$updated = str_replace($import($other), $import($wanted), $updated);
			$updated = preg_replace('/(?<![\w.])' . preg_quote($other, '/') . '\.Driver\b/', "$wanted.Driver", $updated);
		}

		if (!str_contains($updated, $import($wanted)) || !preg_match('/(?<![\w.])' . preg_quote($wanted, '/') . '\.Driver\b/', $updated)) {
			error("Couldn't switch bootstrap/app.go to the $wanted driver: import " . $import($wanted) . " and use $wanted.Driver in Drivers (in place of the other database driver), then run `go mod tidy`.");
			return false;
		}

		if ($updated === $contents) {
			return true;
		}

		if (file_put_contents($file, $updated) === false) {
			error("Couldn't write $file.");
			return false;
		}

		info('Updating Go modules for the ' . static::databaseChoices()[$database] . ' driver...');
		$process = Process::path($path)->env(static::environment($pathDirs))->timeout(600)->run(
			[static::binary('go', $pathDirs), 'mod', 'tidy'],
			function ($type, $buffer) {
				echo $buffer;
			}
		);

		if ($process->failed()) {
			error("`go mod tidy` failed; run it in $path once it's fixed.");
			return false;
		}

		return true;
	}

	/** @return string[] */
	protected static function failureHints(string $output): array
	{
		$hints = [];

		if (preg_match('/`(go|npm)` isn\'t installed|\b(go|npm)\b[^\n]*not (installed|found)/i', $output)) {
			$hints[] = 'Laravel for Go needs Go 1.27+ (go) and Node.js (npm) on your PATH.';
		}
		if (preg_match('/unexpected argument \'--go\'|(unknown|unrecognized|invalid) (option|flag|argument)[^\n]*--go\b|--go[^\n]*(does not exist|not (recognized|supported))/i', $output)) {
			$hints[] = 'Your Laravel CLI is too old for --go; reinstall it with `curl -fsSL https://laravel.com/install.sh | sh`.';
		}

		return $hints;
	}
}
