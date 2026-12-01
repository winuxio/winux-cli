<?php

namespace App\Classes;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

/**
 * Creates and configures Laravel for Rust apps (`laravel new <name> --rust`).
 */
class LaravelRust
{
	public const AGENT_GUIDE_HEADING = '## Local development (winux)';

	public const TRUST_PROXY_LINE = 'middleware.trust_proxies(["127.0.0.1/32"]);';

	public const SQLITE_FILE = 'database/database.sqlite';

	/** @return array<string, string> */
	public static function databaseChoices(): array
	{
		return ['postgres' => 'PostgreSQL', 'sqlite' => 'SQLite'];
	}

	/** @return array<string, string> */
	public static function cacheChoices(): array
	{
		return ['database' => 'Database', 'redis' => 'Redis', 'valkey' => 'Valkey'];
	}

	/** Whether $path is a Rust project that depends on laravel-rust */
	public static function isApp(string $path): bool
	{
		$cargo = "$path/Cargo.toml";

		return is_file($cargo) && (bool) preg_match('/^\s*(laravel-rust\s*=|\[dependencies\.laravel-rust\])/m', (string) file_get_contents($cargo));
	}

	/**
	 * Create the app in $directory/$name. `laravel new` refuses any existing directory (even an empty one)
	 * and names the Cargo package after the directory, so it runs in a staging directory beside it and
	 * the app is moved in afterwards, around any files (a README, docs) already there.
	 *
	 * @param string[] $pathDirs prepended to PATH for `laravel` (it needs cargo and npm)
	 */
	public static function create(string $name, string $directory, array $pathDirs = []): bool
	{
		$directory = rtrim($directory, '/');
		$target = "$directory/$name";

		if (!is_dir($directory)) {
			error("$directory doesn't exist.");
			return false;
		}
		if (file_exists($target) && !is_dir($target)) {
			error("$target already exists and isn't a directory.");
			return false;
		}

		// Same parent directory, so moving the app in is a rename on one filesystem
		$staging = "$directory/.winux-staging-" . bin2hex(random_bytes(4));
		if (!@mkdir($staging, 0755)) {
			error("Couldn't create a staging directory in $directory.");
			return false;
		}

		try {
			$process = Process::path($staging)->env(static::environment($pathDirs))->forever()->run(
				[static::binary('laravel', $pathDirs), 'new', $name, '--rust'],
				function ($type, $buffer) {
					echo $buffer;
				}
			);

			$app = "$staging/$name";
			if ($process->failed() || !is_dir($app)) {
				error('Failed to create the Laravel for Rust app.');
				$output = trim($process->errorOutput() ?: $process->output());
				if (str_contains($output, "`npm` isn't installed") || str_contains($output, "`cargo` isn't installed")) {
					note('Laravel for Rust needs Rust (cargo) and Node.js (npm) on your PATH.');
				}
				return false;
			}

			// Nothing there yet (or an empty directory): just put the app in place
			if (!file_exists($target) || (!Scaffold::entries($target) && @rmdir($target))) {
				if (!@rename($app, $target)) {
					error("Couldn't move the app from $app into $target.");
					return false;
				}
				return true;
			}

			return Scaffold::moveInto($app, $target, $name, 'Laravel for Rust');
		} finally {
			File::deleteDirectory($staging);
		}
	}

	/**
	 * Point the app at winux: its URL and port, the database and cache it uses, and nginx as a trusted proxy.
	 *
	 * @param array{url: string, port: int, database?: string, databaseUrl?: string, cache?: string} $options
	 */
	public static function configure(string $path, array $options): bool
	{
		$database = $options['database'] ?? 'postgres';
		$cache = $options['cache'] ?? 'database';

		if (!isset(static::databaseChoices()[$database])) {
			error("Unknown database '$database' for Laravel for Rust; pick " . implode(' or ', array_keys(static::databaseChoices())) . '.');
			return false;
		}
		if (!isset(static::cacheChoices()[$cache])) {
			error("Unknown cache '$cache' for Laravel for Rust; pick " . implode(', ', array_keys(static::cacheChoices())) . '.');
			return false;
		}
		if ($database === 'postgres' && empty($options['databaseUrl'])) {
			error('A PostgreSQL connection URL is needed to configure the app.');
			return false;
		}
		if (empty($options['url']) || empty($options['port'])) {
			error('The app needs a URL and a port.');
			return false;
		}

		$envPath = "$path/.env";
		if (!is_file($envPath) && is_file("$path/.env.example") && !@copy("$path/.env.example", $envPath)) {
			error("Couldn't copy .env.example to .env in $path.");
			return false;
		}

		$env = EnvFile::load($envPath)
			->set('APP_URL', $options['url'])
			->set('APP_ENV', 'local')
			->set('SERVER_PORT', (string) $options['port']);

		if ($database === 'sqlite') {
			$env->set('DB_CONNECTION', 'sqlite')->set('DATABASE_URL', 'sqlite:' . static::SQLITE_FILE);
		} else {
			$env->set('DB_CONNECTION', 'postgres')->set('DATABASE_URL', $options['databaseUrl']);
		}

		// Sessions follow the cache; Valkey speaks Redis's protocol on the same port
		$store = $cache === 'database' ? 'database' : 'redis';
		$env->set('CACHE_STORE', $store)->set('SESSION_DRIVER', $store);
		if ($store === 'redis' && !$env->get('REDIS_URL')) {
			$env->set('REDIS_URL', 'redis://127.0.0.1:6379');
		}

		if (!$env->save()) {
			error("Couldn't write $envPath.");
			return false;
		}

		if (!static::setDatabaseFeature($path, $database)) {
			$feature = "database-$database";
			error("Couldn't switch Cargo.toml to the $feature feature: add \"$feature\" to laravel-rust's features (in place of the other database-* one).");
			return false;
		}

		if ($database === 'sqlite' && !static::ensureSqliteFile($path)) {
			return false;
		}

		static::trustLocalProxy($path);

		return true;
	}

	/**
	 * A postgres:// URL for the app's DATABASE_URL, with each part percent-encoded.
	 */
	public static function postgresUrl(string $user, string $password, string $database, int $port = 5432, string $host = '127.0.0.1'): string
	{
		$credentials = rawurlencode($user) . ($password !== '' ? ':' . rawurlencode($password) : '');

		return "postgres://$credentials@$host:$port/" . rawurlencode($database);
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

	/**
	 * Tell coding agents how the app runs under winux, once, at the end of AGENTS.md (and CLAUDE.md
	 * when it has its own content rather than just pointing at AGENTS.md).
	 */
	public static function addAgentGuide(string $path, string $name, string $domain): bool
	{
		$section = static::agentGuide($name, $domain);
		$success = static::appendSection("$path/AGENTS.md", $section, create: true);

		$claude = "$path/CLAUDE.md";
		if (is_file($claude) && !str_contains((string) file_get_contents($claude), '@AGENTS.md')) {
			$success = static::appendSection($claude, $section) && $success;
		}

		return $success;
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

	/**
	 * `laravel migrate`, which compiles the app first (so it can take a while after a Cargo change).
	 *
	 * @param string[] $pathDirs prepended to PATH for `laravel`
	 */
	public static function migrate(string $path, array $pathDirs = []): bool
	{
		if (EnvFile::load("$path/.env")->get('DB_CONNECTION') === 'sqlite' && !static::ensureSqliteFile($path)) {
			return false;
		}

		info('Running the migrations (this compiles the app first)...');
		$process = Process::path($path)->env(static::environment($pathDirs))->forever()->run(
			[static::binary('laravel', $pathDirs), 'migrate', '--no-interaction'],
			function ($type, $buffer) {
				echo $buffer;
			}
		);

		if ($process->failed()) {
			error("The migrations failed; run `laravel migrate` in $path once it's fixed.");
			return false;
		}

		return true;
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

	/** SQLite migrations fail with "unable to open database file" until the file exists */
	protected static function ensureSqliteFile(string $path): bool
	{
		$file = $path . '/' . static::SQLITE_FILE;
		File::ensureDirectoryExists(dirname($file));

		if (!is_file($file) && !@touch($file)) {
			error("Couldn't create $file.");
			return false;
		}

		return true;
	}

	protected static function appendSection(string $file, string $section, bool $create = false): bool
	{
		if (!is_file($file) && !$create) {
			return false;
		}

		$contents = is_file($file) ? (string) file_get_contents($file) : '';
		if (str_contains($contents, static::AGENT_GUIDE_HEADING)) {
			return true;
		}

		$separator = match (true) {
			$contents === '' => '',
			str_ends_with($contents, "\n\n") => '',
			str_ends_with($contents, "\n") => "\n",
			default => "\n\n",
		};

		return file_put_contents($file, $contents . $separator . $section) !== false;
	}

	/**
	 * @param string[] $pathDirs
	 * @return array<string, string>
	 */
	protected static function environment(array $pathDirs): array
	{
		return ['PATH' => implode(':', [...array_filter($pathDirs), getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'])];
	}

	/**
	 * $name's full path when it's in one of $pathDirs (a child process only searches the parent's PATH), else $name.
	 *
	 * @param string[] $pathDirs
	 */
	protected static function binary(string $name, array $pathDirs): string
	{
		foreach ($pathDirs as $dir) {
			if ($dir && is_file("$dir/$name") && is_executable("$dir/$name")) {
				return "$dir/$name";
			}
		}

		return $name;
	}
}
