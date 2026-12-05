<?php

namespace App\Classes;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\{confirm, error, info, note, warning};

/**
 * What Laravel for Rust and Laravel for Go need outside of the project: Rust (via rustup) or Go (in
 * ~/.local/go), the Laravel CLI (the Rust one, not Composer's laravel/installer) and Node. None of
 * them live in /usr/bin, and services and non-interactive shells don't load the rc files that put
 * them on PATH, so pathDirs() hands their directories to whatever winux runs.
 */
class Toolchain
{
	public const MIN_RUST = '1.99';

	public const RUSTUP_URL = 'https://sh.rustup.rs';

	public const LARAVEL_CLI_URL = 'https://laravel.com/install.sh';

	public const FNM_URL = 'https://fnm.vercel.app/install';

	public const MIN_GO = '1.27';

	/** Where Go's archives are, by filename */
	public const GO_DOWNLOAD_URL = 'https://go.dev/dl/';

	/** Go's releases, newest first, with each archive's sha256 */
	public const GO_VERSIONS_URL = 'https://go.dev/dl/?mode=json';

	/** The first Laravel CLI with `laravel new --go` */
	public const MIN_LARAVEL_CLI_GO = '0.5.0';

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

	/** Where winux installs Go (its GOROOT) */
	public static function goRoot(): string
	{
		return static::home() . '/.local/go';
	}

	public static function goBin(): string
	{
		return static::goRoot() . '/bin';
	}

	/** Where a system-wide Go lives (/usr/local/go/bin) */
	public static function systemGoBin(): string
	{
		return config('winux.go.system_bin', '/usr/local/go/bin');
	}

	/** Where `go install` puts binaries (GOPATH/bin) */
	public static function goPathBin(): string
	{
		return static::home() . '/go/bin';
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

	#region Go
	/** The go binary: winux's ~/.local/go wins, then a system-wide /usr/local/go, then PATH */
	public static function go(): ?string
	{
		return static::remember('go', fn () => static::find('go', [static::goBin(), static::systemGoBin()]));
	}

	/** The Go version, e.g. '1.27.4' */
	public static function goVersion(): ?string
	{
		return static::remember('goVersion', function () {
			$go = static::go();

			return $go ? static::parseGoVersion(Process::timeout(15)->run([$go, 'version'])->output()) : null;
		});
	}

	/** 'go version go1.27.4 linux/amd64' => '1.27.4' ('go1.27rc1' => '1.27') */
	public static function parseGoVersion(string $output): ?string
	{
		return preg_match('/^go version go(\d+\.\d+(?:\.\d+)?)/m', trim($output), $matches) ? $matches[1] : null;
	}

	public static function hasGo(): bool
	{
		$version = static::goVersion();

		return $version !== null && static::isAtLeast($version, static::MIN_GO);
	}

	/** Whether $path is a Laravel for Go app: its go.mod requires a go.laravel.com module */
	public static function isGoApp(string $path): bool
	{
		$mod = "$path/go.mod";

		return is_file($mod) && (bool) preg_match('#^\s*(?:require\s+)?go\.laravel\.com(?:/\S*)?\s+v\d#m', (string) file_get_contents($mod));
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

	/** Whether the Laravel CLI can create Go apps (`laravel new --go`) */
	public static function laravelCliSupportsGo(): bool
	{
		$version = static::laravelCliVersion();

		return $version !== null && static::isAtLeast($version, static::MIN_LARAVEL_CLI_GO);
	}

	/**
	 * Composer's laravel/installer when it's what `laravel` runs in your shell (first on PATH), or when
	 * it's the only `laravel` there is. It can't create Rust or Go apps.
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
	 * The directories to put first on PATH for services and processes that build or run Rust or Go apps.
	 *
	 * @return string[]
	 */
	public static function pathDirs(): array
	{
		$laravel = static::laravelCli();

		// A go found elsewhere on PATH is on it already (and /usr/bin mustn't jump ahead of the rest)
		$go = static::go();
		$goDir = $go !== null && dirname($go) === static::systemGoBin() ? static::systemGoBin() : static::goBin();

		return collect([static::cargoBin(), $goDir, static::goPathBin(), $laravel ? dirname($laravel) : static::laravelBin(), static::nodeBinDir()])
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
			$problems[] = 'The Laravel CLI isn\'t installed' . ($legacy ? " (`$legacy` is Composer's laravel/installer, which can't create Rust or Go apps)" : '') . '.';
		}

		if (static::nodeBinDir() === null) {
			$problems[] = 'Node.js and npm aren\'t installed.';
		}

		return $problems;
	}

	/**
	 * What's missing before you can create a Go app, for people to read. Empty when ready.
	 *
	 * @return string[]
	 */
	public static function goProblems(): array
	{
		$problems = [];
		$fix = ' (run `winux doctor --fix`)';

		$version = static::goVersion();
		if ($version === null) {
			$problems[] = 'Go ' . static::MIN_GO . " or newer isn't installed$fix.";
		} elseif (!static::hasGo()) {
			$problems[] = "Go $version is too old: Laravel for Go needs " . static::MIN_GO . " or newer$fix.";
		}

		$legacy = static::legacyLaravelInstaller();
		if (static::laravelCli() === null) {
			$problems[] = 'The Laravel CLI isn\'t installed' . ($legacy ? " (`$legacy` is Composer's laravel/installer, which can't create Go apps)" : '') . "$fix.";
		} else {
			if (!static::laravelCliSupportsGo()) {
				$problems[] = 'Laravel CLI ' . static::laravelCliVersion() . " can't create Go apps: Laravel for Go needs " . static::MIN_LARAVEL_CLI_GO . " or newer$fix.";
			}
			if ($legacy) {
				$problems[] = "`laravel` in your shell runs Composer's laravel/installer ($legacy), which can't create Go apps. Remove it with `composer global remove laravel/installer`.";
			}
		}

		if (static::nodeBinDir() === null) {
			$problems[] = "Node.js and npm aren't installed$fix.";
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
	 * The CLI can't update itself: running the installer again replaces an older one.
	 *
	 * @param bool $force Don't ask first (the caller already has your go-ahead)
	 * @param string|null $minimum The oldest version that will do (MIN_LARAVEL_CLI_GO for Go apps)
	 */
	public static function installLaravelCli(bool $force = false, ?string $minimum = null): bool
	{
		$isEnough = fn () => static::laravelCli() !== null
			&& ($minimum === null || static::isAtLeast(static::laravelCliVersion() ?? '0', $minimum));
		if ($isEnough()) {
			static::warnAboutLegacyInstaller();
			return true;
		}

		$current = static::laravelCli() !== null ? static::laravelCliVersion() ?? 'unknown version' : null;
		$command = ['sh', '-c', 'curl -fsSL ' . static::LARAVEL_CLI_URL . ' | sh'];
		$question = $current !== null
			? "Update the Laravel CLI ($current) to $minimum or newer with its installer from " . static::host(static::LARAVEL_CLI_URL) . '?'
			: 'Run the Laravel CLI installer from ' . static::host(static::LARAVEL_CLI_URL) . '?';
		if (!static::approve($question, [static::display($command)], $force)) {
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

		if (!$isEnough()) {
			error('The Laravel CLI installer finished, but ' . static::laravelCli() . ' is still ' . (static::laravelCliVersion() ?? 'an unknown version') . " and $minimum or newer is needed. If that isn't " . static::laravelBin() . '/laravel, remove it.');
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

	/**
	 * Installs the newest stable Go from go.dev in ~/.local/go (no sudo): downloads the archive for this
	 * machine, checks its sha256 against go.dev's list, and unpacks it in place of any older ~/.local/go.
	 *
	 * @param bool $force Don't ask first (the caller already has your go-ahead)
	 */
	public static function installGo(bool $force = false): bool
	{
		if (static::hasGo()) {
			return true;
		}

		$machine = trim(Process::run(['uname', '-m'])->output());
		$arch = match ($machine) {
			'x86_64', 'amd64' => 'amd64',
			'aarch64', 'arm64' => 'arm64',
			default => null,
		};
		if ($arch === null) {
			error("winux can't install Go on this machine ($machine). Install Go " . static::MIN_GO . ' or newer from ' . static::GO_DOWNLOAD_URL . ' yourself.');
			return false;
		}

		// curl fetches go.dev's list of releases, so it comes before the plan
		if (!Platform::commandExists('curl')
			&& (!static::approve('Install curl to download Go?', ['sudo apt-get install curl'], $force) || !static::ensurePackages(['curl']))) {
			return false;
		}

		$archive = static::goArchive($arch);
		if ($archive === null) {
			return false;
		}

		$url = static::GO_DOWNLOAD_URL . $archive['filename'];
		$root = static::goRoot();
		$plan = [
			"curl -fsSL -o {$archive['filename']} $url",
			"(sha256 must be {$archive['sha256']})",
			...(file_exists($root) ? ["rm -rf $root"] : []),
			'tar -C ' . dirname($root) . " -xzf {$archive['filename']}",
		];
		if (!static::approve("Install Go {$archive['version']} from go.dev in ~/.local/go?", $plan, $force)) {
			return false;
		}

		$temp = tempnam(sys_get_temp_dir(), 'winux-go-');
		try {
			if (!static::run(['curl', '-fsSL', '--proto', '=https', '-o', $temp, $url], 'Go')) {
				return false;
			}

			$sha = (string) hash_file('sha256', $temp);
			if (!hash_equals(strtolower($archive['sha256']), $sha)) {
				error("The Go download's sha256 is $sha, but go.dev lists {$archive['sha256']}. Nothing was installed.");
				return false;
			}

			if (is_dir($root) && !File::deleteDirectory($root)) {
				error("Couldn't remove the old Go in $root.");
				return false;
			}
			File::ensureDirectoryExists(dirname($root));

			if (!static::run(['tar', '-C', dirname($root), '-xzf', $temp], 'Go')) {
				return false;
			}
		} finally {
			@unlink($temp);
		}

		static::flush();
		if (!static::hasGo()) {
			error("Go was unpacked in $root, but `" . (static::go() ?? static::goBin() . '/go') . ' version` doesn\'t report ' . static::MIN_GO . ' or newer.');
			return false;
		}

		info('Go ' . static::goVersion() . ' is ready.');
		note("To use it in your shell, add this to ~/.bashrc (or your shell's rc file):\n  export PATH=\"\$HOME/.local/go/bin:\$HOME/go/bin:\$PATH\"");
		return true;
	}

	/**
	 * The newest stable Go's Linux archive for $arch ('amd64', 'arm64'), from go.dev's list of releases.
	 *
	 * @return array{version: string, filename: string, sha256: string}|null
	 */
	protected static function goArchive(string $arch): ?array
	{
		$process = Process::timeout(30)->run(['curl', '-fsSL', '--proto', '=https', static::GO_VERSIONS_URL]);
		$releases = $process->successful() ? json_decode($process->output(), true) : null;
		if (!is_array($releases)) {
			error("Couldn't get the list of Go releases from " . static::GO_VERSIONS_URL . '.');
			return null;
		}

		foreach ($releases as $release) {
			if (!is_array($release) || ($release['stable'] ?? false) !== true) {
				continue;
			}

			foreach ($release['files'] ?? [] as $file) {
				$matches = ($file['os'] ?? null) === 'linux' && ($file['arch'] ?? null) === $arch && ($file['kind'] ?? null) === 'archive'
					&& preg_match('/^go[\w.-]+\.tar\.gz$/', (string) ($file['filename'] ?? ''))
					&& preg_match('/^[0-9a-f]{64}$/i', (string) ($file['sha256'] ?? ''));
				if (!$matches) {
					continue;
				}

				$version = static::parseGoVersion('go version ' . ($release['version'] ?? '')) ?? '0';
				if (!static::isAtLeast($version, static::MIN_GO)) {
					error("The newest Go on go.dev is $version, but Laravel for Go needs " . static::MIN_GO . ' or newer.');
					return null;
				}

				return ['version' => $version, 'filename' => $file['filename'], 'sha256' => $file['sha256']];
			}
		}

		error("go.dev doesn't list a stable Go for linux-$arch.");
		return null;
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
			warning("`laravel` in your shell runs Composer's laravel/installer ($legacy), which can't create Rust or Go apps. Remove it with `composer global remove laravel/installer`.");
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
