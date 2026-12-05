<?php

namespace App\Classes;

use function Laravel\Prompts\error;
use function Laravel\Prompts\warning;

/**
 * Creates and configures Laravel for Rust apps (`laravel new <name> --rust`).
 */
class LaravelRust extends LaravelApp
{
	public const TRUST_PROXY_LINE = 'middleware.trust_proxies(["127.0.0.1/32"]);';

	public const SQLITE_FILE = 'database/database.sqlite';

	public static function label(): string
	{
		return 'Laravel for Rust';
	}

	/** Laravel for Rust picks the database with DB_CONNECTION (DATABASE_URL alone doesn't switch it) */
	public static function usesSqlite(string $path): bool
	{
		return EnvFile::load("$path/.env")->get('DB_CONNECTION') === 'sqlite';
	}

	/** Whether $path is a Rust project that depends on laravel-rust */
	public static function isApp(string $path): bool
	{
		$cargo = "$path/Cargo.toml";

		return is_file($cargo) && (bool) preg_match('/^\s*(laravel-rust\s*=|\[dependencies\.laravel-rust\])/m', (string) file_get_contents($cargo));
	}

	/**
	 * Behind nginx's HTTPS the app only builds https:// URLs once it trusts the local proxy's headers.
	 */
	public static function trustLocalProxy(string $path): bool
	{
		$file = "$path/src/app.rs";
		$contents = is_file($file) ? (string) file_get_contents($file) : '';

		if (str_contains($contents, 'trust_proxies(')) {
			return true;
		}

		// The first statement in `.with_middleware(|middleware, _| {`, one level deeper than that line
		if (preg_match('/^([ \t]*)\.with_middleware\(\|\s*(\w+)\s*,\s*\w*\s*\|\s*\{[ \t]*\n/m', $contents, $match, PREG_OFFSET_CAPTURE)) {
			$indent = $match[1][0] . (str_contains($match[1][0], "\t") ? "\t" : '    ');
			$line = $indent . $match[2][0] . '.trust_proxies(["127.0.0.1/32"]);' . "\n";
			$at = $match[0][1] + strlen($match[0][0]);
			if (file_put_contents($file, substr($contents, 0, $at) . $line . substr($contents, $at)) !== false) {
				return true;
			}
		}

		warning('Add `' . static::TRUST_PROXY_LINE . '` inside `.with_middleware(|middleware, _| { ... })` in src/app.rs, so the app builds https:// URLs behind nginx.');
		return false;
	}

	public static function agentGuide(string $name, string $domain): string
	{
		$heading = static::AGENT_GUIDE_HEADING;

		return <<<MD
		$heading

		This app is served at https://$domain by a winux background service that runs `laravel dev`, which rebuilds and restarts it whenever you save.

		- After changing Rust code, run `cargo check` to see compiler errors, or `winux site:status $name --wait`, which waits for the rebuilt site and exits non-zero with the compiler error if the build fails.
		- Logs: `winux site:logs $name`. Restart: `winux site:restart $name`.
		- Don't run `laravel dev` yourself: winux already runs it.
		- Don't run `cargo clean`: it wipes the build cache shared by every Laravel for Rust app.

		MD;
	}

	protected static function newFlag(): string
	{
		return '--rust';
	}

	protected static function setDatabaseEnv(EnvFile $env, string $database, string $url): void
	{
		$env->set('DB_CONNECTION', $database)->set('DATABASE_URL', $url);
	}

	/** @param string[] $pathDirs */
	protected static function switchDatabase(string $path, string $database, array $pathDirs): bool
	{
		if (static::setDatabaseFeature($path, $database)) {
			return true;
		}

		$feature = "database-$database";
		error("Couldn't switch Cargo.toml to the $feature feature: add \"$feature\" to laravel-rust's features (in place of the other database-* one).");
		return false;
	}

	/** @return string[] */
	protected static function failureHints(string $output): array
	{
		return str_contains($output, "`npm` isn't installed") || str_contains($output, "`cargo` isn't installed")
			? ['Laravel for Rust needs Rust (cargo) and Node.js (npm) on your PATH.']
			: [];
	}

	/**
	 * Switch laravel-rust's database-* feature in Cargo.toml to $database. Already set counts as done.
	 */
	protected static function setDatabaseFeature(string $path, string $database): bool
	{
		$file = "$path/Cargo.toml";
		if (!is_file($file)) {
			return false;
		}

		$contents = (string) file_get_contents($file);
		$wanted = "database-$database";

		if (!preg_match('/^(laravel-rust\s*=\s*\{.*?features\s*=\s*\[)([^\]]*)(\].*)$/m', $contents, $match, PREG_OFFSET_CAPTURE)) {
			return false;
		}

		$features = $match[2][0];
		if (preg_match('/"' . preg_quote($wanted, '/') . '"/', $features)) {
			return true;
		}

		$updated = preg_replace('/"database-[a-z]+"/', "\"$wanted\"", $features, 1, $count);
		if (!$count) {
			$updated = trim($features) === '' ? "\"$wanted\"" : "\"$wanted\", " . ltrim($features);
		}

		$at = $match[2][1];
		return file_put_contents($file, substr($contents, 0, $at) . $updated . substr($contents, $at + strlen($features))) !== false;
	}
}
