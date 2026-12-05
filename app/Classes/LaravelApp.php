<?php

namespace App\Classes;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

/**
 * What Laravel for Rust and Laravel for Go apps (`laravel new <name> --rust|--go`) share: creating them
 * beside an existing directory, pointing their .env at winux, the agent guide and migrations.
 * Subclasses define TRUST_PROXY_LINE and SQLITE_FILE, and the language-specific steps below.
 */
abstract class LaravelApp
{
	public const AGENT_GUIDE_HEADING = '## Local development (winux)';

	/** The framework's name, e.g. "Laravel for Rust" */
	abstract public static function label(): string;

	/** Whether $path is an app of this framework */
	abstract public static function isApp(string $path): bool;

	/**
	 * Behind nginx's HTTPS the app only builds https:// URLs once it trusts the local proxy's headers.
	 */
	abstract public static function trustLocalProxy(string $path): bool;

	abstract public static function agentGuide(string $name, string $domain): string;

	/** The `laravel new` flag that picks this framework, e.g. --rust */
	abstract protected static function newFlag(): string;

	/**
	 * Point the app's code (not its .env) at $database, saying what to change by hand when it can't.
	 *
	 * @param string[] $pathDirs
	 */
	abstract protected static function switchDatabase(string $path, string $database, array $pathDirs): bool;

	/**
	 * Notes explaining a failed `laravel new` from its output.
	 *
	 * @return string[]
	 */
	abstract protected static function failureHints(string $output): array;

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

	/** Whether the app's .env points it at SQLite */
	public static function usesSqlite(string $path): bool
	{
		return str_starts_with((string) EnvFile::load("$path/.env")->get('DATABASE_URL'), 'sqlite:');
	}

	/**
	 * Create the app in $directory/$name. `laravel new` refuses any existing directory (even an empty one)
	 * and names the app after the directory, so it runs in a staging directory beside it and the app is
	 * moved in afterwards, around any files (a README, docs) already there.
	 *
	 * @param string[] $pathDirs prepended to PATH for `laravel` (it needs the language's toolchain and npm)
	 */
	public static function create(string $name, string $directory, array $pathDirs = []): bool
	{
		$directory = rtrim($directory, '/');
		$target = "$directory/$name";
		$label = static::label();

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
			$app = "$staging/$name";
			$attempts = max(1, (int) config('winux.apps.create_attempts', 3));
			for ($attempt = 1; ; $attempt++) {
				$process = Process::path($staging)->env(static::environment($pathDirs))->forever()->run(
					[static::binary('laravel', $pathDirs), 'new', $name, static::newFlag()],
					function ($type, $buffer) {
						echo $buffer;
					}
				);

				$output = $process->errorOutput() . "\n" . $process->output();
				if (($process->successful() && is_dir($app)) || $attempt >= $attempts || !static::isNetworkFailure($output)) {
					break;
				}

				// What was already downloaded stays in the shared cache, so the next try picks up from there
				warning("A download failed on the network; trying again (attempt " . ($attempt + 1) . " of $attempts)...");
				File::deleteDirectory($app);
				usleep((int) (config('winux.apps.retry_delay', 3) * 1_000_000));
			}

			if ($process->failed() || !is_dir($app)) {
				error("Failed to create the $label app.");
				if (static::isNetworkFailure($output)) {
					note("A download kept failing on the network. Check your connection, then run the same command again: what was downloaded is kept.");
				}
				foreach (static::failureHints(trim($output)) as $hint) {
					note($hint);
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

			return Scaffold::moveInto($app, $target, $name, $label);
		} finally {
			File::deleteDirectory($staging);
		}
	}

	/**
	 * Whether `laravel new` failed fetching something over the network (a dropped HTTP/2 stream from
	 * proxy.golang.org, a reset connection, a timeout), rather than for a reason another try won't fix.
	 */
	public static function isNetworkFailure(string $output): bool
	{
		return (bool) preg_match('/stream error: stream ID \d+|INTERNAL_ERROR; received from peer|connection reset by peer|unexpected EOF|i\/o timeout|TLS handshake timeout|net\/http: request canceled|(read|dial) tcp[^\n]*: (timeout|connection refused)|\b(502 Bad Gateway|503 Service Unavailable|504 Gateway Time-?out)\b|spurious network error|failed to download from|E(CONNRESET|TIMEDOUT|AI_AGAIN)\b/i', $output);
	}

	/**
	 * Point the app at winux: its URL and port, the database and cache it uses, and nginx as a trusted proxy.
	 *
	 * @param array{url: string, port: int, database?: string, databaseUrl?: string, cache?: string, pathDirs?: string[]} $options
	 */
	public static function configure(string $path, array $options): bool
	{
		$database = $options['database'] ?? 'postgres';
		$cache = $options['cache'] ?? 'database';
		$label = static::label();

		if (!isset(static::databaseChoices()[$database])) {
			error("Unknown database '$database' for $label; pick " . implode(' or ', array_keys(static::databaseChoices())) . '.');
			return false;
		}
		if (!isset(static::cacheChoices()[$cache])) {
			error("Unknown cache '$cache' for $label; pick " . implode(', ', array_keys(static::cacheChoices())) . '.');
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

		static::setDatabaseEnv($env, $database, $database === 'sqlite' ? 'sqlite:' . static::SQLITE_FILE : $options['databaseUrl']);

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

		if (!static::switchDatabase($path, $database, $options['pathDirs'] ?? [])) {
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

	/**
	 * `laravel migrate`, which compiles the app first (so it can take a while after a dependency change).
	 *
	 * @param string[] $pathDirs prepended to PATH for `laravel`
	 */
	public static function migrate(string $path, array $pathDirs = []): bool
	{
		if (static::usesSqlite($path) && !static::ensureSqliteFile($path)) {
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

	/** Set the .env keys that pick the database: DATABASE_URL, whose scheme picks the driver */
	protected static function setDatabaseEnv(EnvFile $env, string $database, string $url): void
	{
		$env->set('DATABASE_URL', $url);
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
