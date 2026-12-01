<?php

namespace App\Classes;

use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\{confirm, error, info, note, warning};

/**
 * What Laravel for Rust needs outside of the project: Rust (via rustup), the Laravel CLI (the Rust
 * one, not Composer's laravel/installer) and Node. None of them live in /usr/bin, and services and
 * non-interactive shells don't load the rc files that put them on PATH, so pathDirs() hands their
 * directories to whatever winux runs.
 */
class Toolchain
{
	public const MIN_RUST = '1.99';

	public const RUSTUP_URL = 'https://sh.rustup.rs';

	public const LARAVEL_CLI_URL = 'https://laravel.com/install.sh';

	public const FNM_URL = 'https://fnm.vercel.app/install';

	/** What rustc needs to build crates like openssl-sys */
	public const BUILD_PACKAGES = ['build-essential', 'pkg-config', 'libssl-dev'];

	protected static array $cache = [];

	/** PATH as a string, for tests; null reads the environment */
	protected static ?string $path = null;

	public static function flush(): void
	{
		static::$cache = [];
	}

	/** For tests: the PATH to search instead of the real one ('' searches nothing) */
	public static function usePath(?string $path): void
	{
		static::$path = $path;
		static::flush();
	}

	public static function home(): string
	{
		return config('winux.paths.home');
	}

	public static function cargoBin(): string
	{
		return static::home() . '/.cargo/bin';
	}

	public static function laravelBin(): string
	{
		return static::home() . '/.laravel/bin';
	}

	public static function fnmDir(): string
	{
		return static::home() . '/.local/share/fnm';
	}

	#region Rust
	/** The rustc version, e.g. '1.100.1'. rustup's ~/.cargo/bin wins, as it does in pathDirs() */
	public static function rustVersion(): ?string
	{
		return static::remember('rust', function () {
			$rustc = static::find('rustc', [static::cargoBin()]);
			if (!$rustc) {
				return null;
			}

			return static::parseRustVersion(Process::run([$rustc, '--version'])->output());
		});
	}

	/** 'rustc 1.100.1 (20ddd0171 2026-11-25)' => '1.100.1' */
	public static function parseRustVersion(string $output): ?string
	{
		return preg_match('/^rustc (\d+\.\d+(?:\.\d+)?)/m', trim($output), $matches) ? $matches[1] : null;
	}

	/** Compares the numeric parts only, so 1.99.0-nightly counts as 1.99.0 */
	public static function isAtLeast(string $version, string $minimum): bool
	{
		$numbers = fn ($v) => array_pad(array_map('intval', explode('.', preg_replace('/[^0-9.].*$/', '', $v))), 3, 0);

		return $numbers($version) >= $numbers($minimum);
	}

	public static function hasRust(): bool
	{
		$version = static::rustVersion();

		return $version !== null && static::isAtLeast($version, static::MIN_RUST);
	}

	/** @return string[] */
	public static function missingBuildPackages(): array
	{
		return static::remember('build', fn () => array_values(array_filter(static::BUILD_PACKAGES, fn ($package) => !Apt::isInstalled($package))));
	}
	#endregion

	#region Laravel CLI
	/** The Rust-era Laravel CLI (prints "Laravel CLI"), wherever it is: on PATH or in ~/.laravel/bin */
	public static function laravelCli(): ?string
	{
		return static::remember('laravel', function () {
			foreach ([...static::findAll('laravel'), static::laravelBin() . '/laravel'] as $candidate) {
				if (is_file($candidate) && is_executable($candidate) && str_contains(static::versionOf($candidate), 'Laravel CLI')) {
					return $candidate;
				}
			}

			return null;
		});
	}

	public static function laravelCliVersion(): ?string
	{
		$cli = static::laravelCli();

		return $cli && preg_match('/Laravel CLI v?(\S+)/', static::versionOf($cli), $matches) ? $matches[1] : null;
	}

	/**
	 * Composer's laravel/installer when it's what `laravel` runs in your shell (first on PATH), or when
	 * it's the only `laravel` there is. It can't create Rust apps.
	 */
	public static function legacyLaravelInstaller(): ?string
	{
		return static::remember('legacy', function () {
			$first = static::findAll('laravel')[0] ?? null;
			if ($first !== null) {
				return static::isLegacyInstaller($first) ? $first : null;
			}

			if (static::laravelCli() !== null) {
				return null;
			}

			foreach (['.config/composer/vendor/bin/laravel', '.composer/vendor/bin/laravel'] as $relative) {
				$candidate = static::home() . "/$relative";
				if (is_file($candidate) && is_executable($candidate)) {
					return $candidate;
				}
			}

			return null;
		});
	}

	protected static function isLegacyInstaller(string $path): bool
	{
		$version = static::versionOf($path);
		if (str_contains($version, 'Laravel CLI')) {
			return false;
		}

		return str_contains($version, 'Laravel Installer') || str_contains($path, '/vendor/bin/');
	}
	#endregion

	#region Node
	/** The directory with node and npm: from PATH, else fnm's default alias, else nvm's default */
	public static function nodeBinDir(): ?string
	{
		return static::remember('node', function () {
			$hasNode = fn (?string $dir) => $dir !== null && static::isExecutable("$dir/node") && static::isExecutable("$dir/npm");

			foreach (static::pathList() as $dir) {
				if ($hasNode($dir)) {
					return $dir;
				}
			}

			foreach ([static::fnmDir() . '/aliases/default/bin', static::home() . '/.fnm/aliases/default/bin', static::nvmDefaultBin()] as $dir) {
				if ($hasNode($dir)) {
					return $dir;
				}
			}

			return null;
		});
	}

	public static function nodeVersion(): ?string
	{
		$dir = static::nodeBinDir();

		return $dir ? static::remember('nodeVersion', fn () => trim(Process::run(["$dir/node", '--version'])->output()) ?: null) : null;
	}

	/** ~/.nvm/alias/default names a version ('22', 'v22.11.0', 'node') or another alias ('lts/*' -> 'lts/jod' -> 'v22.11.0') */
	protected static function nvmDefaultBin(): ?string
	{
		$nvm = static::home() . '/.nvm';
		$spec = 'default';
		for ($i = 0; $i < 5 && is_file("$nvm/alias/$spec"); $i++) {
			$spec = trim((string) file_get_contents("$nvm/alias/$spec"));
		}

		$spec = ltrim($spec, 'v');
		$versions = collect(glob("$nvm/versions/node/v*", GLOB_ONLYDIR) ?: [])
			->map(fn ($dir) => substr(basename($dir), 1))
			->filter(fn ($version) => in_array($spec, ['node', 'stable'], true) || $version === $spec || str_starts_with($version, "$spec."))
			->sort(fn ($a, $b) => version_compare($a, $b))
			->values();

		return $versions->isEmpty() ? null : "$nvm/versions/node/v{$versions->last()}/bin";
	}
	#endregion

	/**
	 * The directories to put first on PATH for services and processes that build or run Rust apps.
	 *
	 * @return string[]
	 */
	public static function pathDirs(): array
	{
		$laravel = static::laravelCli();

		return collect([static::cargoBin(), $laravel ? dirname($laravel) : static::laravelBin(), static::nodeBinDir()])
			->filter(fn ($dir) => $dir !== null && is_dir($dir))
			->unique()
			->values()
			->all();
	}

	/** A PATH with pathDirs() in front of the current one */
	public static function path(): string
	{
		return collect([...static::pathDirs(), ...static::pathList()])->unique()->implode(':');
	}

	/**
	 * What's missing before you can create a Rust app, for people to read. Empty when ready.
	 *
	 * @return string[]
	 */
	public static function rustProblems(): array
	{
		$problems = [];

		$version = static::rustVersion();
		if ($version === null) {
			$problems[] = 'Rust ' . static::MIN_RUST . ' or newer isn\'t installed (https://rustup.rs).';
		} elseif (!static::hasRust()) {
			$problems[] = "Rust $version is too old: Laravel for Rust needs " . static::MIN_RUST . ' or newer (run `rustup update stable`).';
		}

		if ($missing = static::missingBuildPackages()) {
			$problems[] = 'Rust needs these packages to build apps: ' . implode(' ', $missing) . '.';
		}

		if (static::laravelCli() === null) {
			$legacy = static::legacyLaravelInstaller();
			$problems[] = 'The Laravel CLI isn\'t installed' . ($legacy ? " (`$legacy` is Composer's laravel/installer, which can't create Rust apps)" : '') . '.';
		}

		if (static::nodeBinDir() === null) {
			$problems[] = 'Node.js and npm aren\'t installed.';
		}

		return $problems;
	}

	#region Installing
	/**
	 * Installs the build packages with apt, then Rust with rustup (or updates rustup's Rust when it's too old).
	 *
	 * @param bool $force Don't ask first (the caller already has your go-ahead)
	 */
	public static function installRust(bool $force = false): bool
	{
		$packages = static::missingBuildPackages();
		$rustup = static::cargoBin() . '/rustup';
		$command = match (true) {
			static::hasRust() => null,
			static::isExecutable($rustup) => [$rustup, 'update', 'stable'],
			default => ['sh', '-c', "curl --proto '=https' --tlsv1.2 -sSf " . static::RUSTUP_URL . ' | sh -s -- -y'],
		};

		if (!$packages && !$command) {
			return true;
		}

		$plan = [];
		if ($packages) {
			$plan[] = 'sudo apt-get install ' . implode(' ', $packages);
		}
		if ($command) {
			$plan[] = static::display($command);
		}

		$question = $command && $command[0] === 'sh'
			? 'Run the Rust installer from ' . static::host(static::RUSTUP_URL) . '?'
			: 'Install what Rust needs?';
		if (!static::approve($question, $plan, $force)) {
			return false;
		}

		if ($packages && !(Apt::update() && Apt::install($packages))) {
			return false;
		}

		if ($command && !static::run($command, 'Rust')) {
			return false;
		}

		static::flush();
		if (!static::hasRust()) {
			error('Rust ' . (static::rustVersion() ?? '') . ' still isn\'t ' . static::MIN_RUST . ' or newer. Run `rustup update stable` and check `rustup default`.');
			return false;
		}

		info('Rust ' . static::rustVersion() . ' is ready.');
		return true;
	}

	/**
	 * Runs the Laravel CLI's installer, which puts it in ~/.laravel/bin and adds that to your shell's PATH.
	 *
	 * @param bool $force Don't ask first (the caller already has your go-ahead)
	 */
	public static function installLaravelCli(bool $force = false): bool
	{
		if (static::laravelCli() !== null) {
			static::warnAboutLegacyInstaller();
			return true;
		}

		$command = ['sh', '-c', 'curl -fsSL ' . static::LARAVEL_CLI_URL . ' | sh'];
		if (!static::approve('Run the Laravel CLI installer from ' . static::host(static::LARAVEL_CLI_URL) . '?', [static::display($command)], $force)) {
			return false;
		}

		if (!static::ensurePackages(['curl']) || !static::run($command, 'the Laravel CLI')) {
			return false;
		}

		static::flush();
		if (static::laravelCli() === null) {
			error('The Laravel CLI installer finished, but ' . static::laravelBin() . '/laravel doesn\'t run.');
			return false;
		}

		info('Laravel CLI ' . static::laravelCliVersion() . ' is ready.');
		static::warnAboutLegacyInstaller();
		return true;
	}

	/**
	 * Installs fnm and the current LTS Node as its default. fnm's installer is told to leave your shell
	 * rc files alone; nodeBinDir() finds fnm's default without them.
	 *
	 * @param bool $force Don't ask first (the caller already has your go-ahead)
	 */
	public static function installNode(bool $force = false): bool
	{
		if (static::nodeBinDir() !== null) {
			return true;
		}

		$fnmDir = static::fnmDir();
		$fnm = "$fnmDir/fnm";
		$commands = [
			...(static::isExecutable($fnm) ? [] : [['bash', '-c', 'curl -fsSL ' . static::FNM_URL . ' | bash -s -- --skip-shell --install-dir ' . escapeshellarg($fnmDir)]]),
			[$fnm, 'install', '--lts'],
			[$fnm, 'default', 'lts-latest'],
		];

		$question = count($commands) === 3
			? 'Run the fnm installer from ' . static::host(static::FNM_URL) . ' and install Node LTS?'
			: 'Install Node LTS with fnm?';
		if (!static::approve($question, array_map(fn ($command) => static::display($command), $commands), $force)) {
			return false;
		}

		// fnm's installer unzips its download
		if (!static::ensurePackages(['curl', 'unzip'])) {
			return false;
		}

		foreach ($commands as $command) {
			if (!static::run($command, 'Node', ['FNM_DIR' => $fnmDir])) {
				return false;
			}
		}

		static::flush();
		if (static::nodeBinDir() === null) {
			error("fnm finished, but there's no node in $fnmDir/aliases/default/bin.");
			return false;
		}

		info('Node ' . static::nodeVersion() . ' is ready.');
		note("To use it in your shell, add this to ~/.bashrc (or your shell's rc file):\n  export PATH=\"$fnmDir:\$PATH\"\n  eval \"\$(fnm env --use-on-cd)\"");
		return true;
	}

	protected static function approve(string $question, array $plan, bool $force): bool
	{
		info("winux will run:\n  " . implode("\n  ", $plan));

		if ($force) {
			return true;
		}

		if (!confirm($question, false)) {
			warning('Skipped. Run the commands above yourself, or answer yes next time.');
			return false;
		}

		return true;
	}

	protected static function ensurePackages(array $packages): bool
	{
		$missing = array_values(array_filter($packages, fn ($package) => !Platform::commandExists($package)));

		return !$missing || (Apt::update() && Apt::install($missing));
	}

	protected static function run(array $command, string $what, array $env = []): bool
	{
		$process = Process::forever()->env($env)->run($command, function ($type, $buffer) {
			echo $buffer;
		});

		if ($process->failed()) {
			error("Installing $what failed: " . static::display($command));
			return false;
		}

		return true;
	}

	protected static function warnAboutLegacyInstaller(): void
	{
		if ($legacy = static::legacyLaravelInstaller()) {
			warning("`laravel` in your shell runs Composer's laravel/installer ($legacy), which can't create Rust apps. Remove it with `composer global remove laravel/installer`.");
		}
	}

	/** 'https://laravel.com/install.sh' => 'laravel.com/install.sh', short enough for a prompt's label */
	protected static function host(string $url): string
	{
		return preg_replace('#^https://#', '', $url);
	}

	protected static function display(array $command): string
	{
		return $command[0] === 'sh' || $command[0] === 'bash' ? $command[2] : implode(' ', $command);
	}
	#endregion

	/** @return string[] PATH's directories, in order */
	protected static function pathList(): array
	{
		$path = static::$path ?? (string) getenv('PATH');

		return array_values(array_unique(array_filter(explode(':', $path))));
	}

	/** Every executable called $name on PATH, in order */
	protected static function findAll(string $name): array
	{
		return array_values(array_filter(array_map(fn ($dir) => "$dir/$name", static::pathList()), fn ($file) => static::isExecutable($file)));
	}

	/** The first executable called $name in $preferred, then on PATH */
	protected static function find(string $name, array $preferred = []): ?string
	{
		foreach ($preferred as $dir) {
			if (static::isExecutable("$dir/$name")) {
				return "$dir/$name";
			}
		}

		return static::findAll($name)[0] ?? null;
	}

	protected static function isExecutable(string $file): bool
	{
		return is_file($file) && is_executable($file);
	}

	protected static function versionOf(string $executable): string
	{
		return static::remember("version:$executable", function () use ($executable) {
			$process = Process::timeout(15)->run([$executable, '--version']);
			return trim($process->output() . "\n" . $process->errorOutput());
		});
	}

	protected static function remember(string $key, \Closure $callback): mixed
	{
		if (!array_key_exists($key, static::$cache)) {
			static::$cache[$key] = $callback();
		}

		return static::$cache[$key];
	}
}
