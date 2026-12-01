<?php

use App\Classes\Platform;
use App\Classes\Settings;
use App\Classes\Toolchain;
use App\Services\Postgres;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;

/** An executable that does nothing (the faked processes decide what it prints) */
function fakeExecutable(string $path): string
{
	File::ensureDirectoryExists(dirname($path));
	File::put($path, '');
	chmod($path, 0755);

	return $path;
}

/**
 * Fakes every process. `--version` prints what $versions says for that executable; the installers
 * create the executables they would install. $state['installed'] lists the apt packages that are.
 */
function fakeToolchainProcesses(string $root, array $versions = [], array $state = []): void
{
	$state += ['installed' => Toolchain::BUILD_PACKAGES];

	Process::fake(function (PendingProcess $process) use ($root, $versions, $state) {
		$command = (array) $process->command;

		if (($command[1] ?? null) === '--version') {
			return Process::result($versions[$command[0]] ?? '');
		}

		if (($command[0] ?? null) === 'dpkg-query') {
			return Process::result(in_array(end($command), $state['installed'], true) ? 'install ok installed' : '');
		}

		$script = $command[2] ?? '';
		if (str_contains($script, Toolchain::RUSTUP_URL)) {
			fakeExecutable("$root/.cargo/bin/rustc");
		} elseif (str_contains($script, Toolchain::LARAVEL_CLI_URL)) {
			fakeExecutable("$root/.laravel/bin/laravel");
		} elseif (str_contains($script, Toolchain::FNM_URL)) {
			fakeExecutable("$root/.local/share/fnm/fnm");
		} elseif (($command[1] ?? null) === 'default' && str_ends_with($command[0], '/fnm')) {
			fakeExecutable("$root/.local/share/fnm/aliases/default/bin/node");
			fakeExecutable("$root/.local/share/fnm/aliases/default/bin/npm");
		}

		return Process::result();
	});
}

beforeEach(function () {
	$this->root = winuxSandbox(['8.4']);
	Platform::fakeEnvironment(wsl: false, systemd: true);
	Postgres::flushClusterCache();
	Toolchain::usePath('');
});

afterEach(function () {
	Postgres::flushClusterCache();
});

#region Rust
it('reads the rustc version', function (string $output, ?string $version) {
	expect(Toolchain::parseRustVersion($output))->toBe($version);
})->with([
	'stable' => ['rustc 1.100.1 (20ddd0171 2026-11-25)', '1.100.1'],
	'nightly' => ['rustc 1.101.0-nightly (abcdef012 2026-11-30)', '1.101.0'],
	'nothing' => ['', null],
	'something else' => ['error: no default toolchain configured', null],
]);

it('compares versions by their numbers', function (string $version, bool $ok) {
	expect(Toolchain::isAtLeast($version, Toolchain::MIN_RUST))->toBe($ok);
})->with([
	['1.100.1', true],
	['1.99', true],
	['1.99.0', true],
	['1.99.0-nightly', true],
	['2.0.0', true],
	['1.98.2', false],
	['1.9', false],
	['0.100', false],
]);

it('finds rustup\'s rustc before one on PATH', function () {
	fakeExecutable("{$this->root}/usr/bin/rustc");
	fakeExecutable("{$this->root}/.cargo/bin/rustc");
	Toolchain::usePath("{$this->root}/usr/bin");
	fakeToolchainProcesses($this->root, [
		"{$this->root}/usr/bin/rustc" => 'rustc 1.75.0 (82e1608df 2023-12-21)',
		"{$this->root}/.cargo/bin/rustc" => 'rustc 1.100.1 (20ddd0171 2026-11-25)',
	]);

	expect(Toolchain::rustVersion())->toBe('1.100.1')
		->and(Toolchain::hasRust())->toBeTrue();
});

it('says rust is too old', function () {
	fakeExecutable("{$this->root}/.cargo/bin/rustc");
	fakeToolchainProcesses($this->root, ["{$this->root}/.cargo/bin/rustc" => 'rustc 1.98.0 (aaaaaaaaa 2026-07-01)']);

	expect(Toolchain::hasRust())->toBeFalse()
		->and(Toolchain::rustProblems()[0])->toContain('Rust 1.98.0 is too old');
});
#endregion

#region Laravel CLI
it('finds the Laravel CLI in ~/.laravel/bin when it is not on PATH yet', function () {
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	fakeToolchainProcesses($this->root, [$cli => 'Laravel CLI 0.3.0']);

	expect(Toolchain::laravelCli())->toBe($cli)
		->and(Toolchain::laravelCliVersion())->toBe('0.3.0')
		->and(Toolchain::legacyLaravelInstaller())->toBeNull();
});

it('spots Composer\'s installer ahead of the Laravel CLI on PATH', function () {
	$legacy = fakeExecutable("{$this->root}/.config/composer/vendor/bin/laravel");
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	Toolchain::usePath(dirname($legacy) . ':' . dirname($cli) . ':/usr/bin');
	fakeToolchainProcesses($this->root, [$legacy => 'Laravel Installer 5.11.2', $cli => 'Laravel CLI 0.3.0']);

	expect(Toolchain::laravelCli())->toBe($cli)
		->and(Toolchain::legacyLaravelInstaller())->toBe($legacy);
});

it('ignores Composer\'s installer behind the Laravel CLI on PATH', function () {
	$legacy = fakeExecutable("{$this->root}/.config/composer/vendor/bin/laravel");
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	Toolchain::usePath(dirname($cli) . ':' . dirname($legacy));
	fakeToolchainProcesses($this->root, [$legacy => 'Laravel Installer 5.11.2', $cli => 'Laravel CLI 0.3.0']);

	expect(Toolchain::laravelCli())->toBe($cli)
		->and(Toolchain::legacyLaravelInstaller())->toBeNull();
});

it('reports Composer\'s installer when it is the only laravel', function (bool $onPath) {
	$legacy = fakeExecutable("{$this->root}/.composer/vendor/bin/laravel");
	if ($onPath) {
		Toolchain::usePath(dirname($legacy));
	}
	fakeToolchainProcesses($this->root, [$legacy => 'Laravel Installer 5.11.2']);

	expect(Toolchain::laravelCli())->toBeNull()
		->and(Toolchain::legacyLaravelInstaller())->toBe($legacy)
		->and(implode("\n", Toolchain::rustProblems()))->toContain("The Laravel CLI isn't installed (`$legacy` is Composer's laravel/installer");
})->with(['on PATH' => true, 'off PATH' => false]);
#endregion

#region Node
it('finds node and npm on PATH first', function () {
	fakeExecutable("{$this->root}/only-node/node");
	fakeExecutable("{$this->root}/node/bin/node");
	fakeExecutable("{$this->root}/node/bin/npm");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/node");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/npm");
	Toolchain::usePath("{$this->root}/only-node:{$this->root}/node/bin");

	expect(Toolchain::nodeBinDir())->toBe("{$this->root}/node/bin");
});

it('falls back to fnm\'s default node', function () {
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/node");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/npm");
	fakeExecutable("{$this->root}/.nvm/versions/node/v22.11.0/bin/node");
	fakeExecutable("{$this->root}/.nvm/versions/node/v22.11.0/bin/npm");
	File::ensureDirectoryExists("{$this->root}/.nvm/alias");
	File::put("{$this->root}/.nvm/alias/default", "22\n");

	expect(Toolchain::nodeBinDir())->toBe("{$this->root}/.local/share/fnm/aliases/default/bin");
});

it('follows nvm\'s default alias to a version', function (array $aliases, string $expected) {
	foreach (['v20.18.0', 'v22.9.0', 'v22.11.0'] as $version) {
		fakeExecutable("{$this->root}/.nvm/versions/node/$version/bin/node");
		fakeExecutable("{$this->root}/.nvm/versions/node/$version/bin/npm");
	}
	foreach ($aliases as $name => $target) {
		File::ensureDirectoryExists(dirname("{$this->root}/.nvm/alias/$name"));
		File::put("{$this->root}/.nvm/alias/$name", "$target\n");
	}

	expect(Toolchain::nodeBinDir())->toBe("{$this->root}/.nvm/versions/node/$expected/bin");
})->with([
	'major' => [['default' => '22'], 'v22.11.0'],
	'exact' => [['default' => 'v22.9.0'], 'v22.9.0'],
	'lts' => [['default' => 'lts/*', 'lts/*' => 'lts/iron', 'lts/iron' => 'v20.18.0'], 'v20.18.0'],
	'newest' => [['default' => 'node'], 'v22.11.0'],
]);

it('has no node without node and npm', function () {
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/node");

	expect(Toolchain::nodeBinDir())->toBeNull();
});
#endregion

it('hands services only the directories that exist', function () {
	fakeExecutable("{$this->root}/.cargo/bin/rustc");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/node");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/npm");
	Toolchain::usePath('/usr/bin:/bin');

	expect(Toolchain::pathDirs())->toBe(["{$this->root}/.cargo/bin", "{$this->root}/.local/share/fnm/aliases/default/bin"])
		->and(Toolchain::path())->toBe("{$this->root}/.cargo/bin:{$this->root}/.local/share/fnm/aliases/default/bin:/usr/bin:/bin");
});

#region Installing
it('runs nothing when you decline an installer, after naming its URL', function (string $method, string $url) {
	fakeToolchainProcesses($this->root, state: ['installed' => []]);
	Prompt::fake([Key::ENTER]);

	expect(Toolchain::$method())->toBeFalse();

	Prompt::assertOutputContains($url);
	Process::assertNotRan(fn ($process) => in_array(((array) $process->command)[0], ['sh', 'bash', 'sudo'], true));
})->with([
	'rust' => ['installRust', Toolchain::RUSTUP_URL],
	'laravel' => ['installLaravelCli', Toolchain::LARAVEL_CLI_URL],
	'node' => ['installNode', Toolchain::FNM_URL],
]);

it('declines by default without a terminal unless forced', function () {
	fakeToolchainProcesses($this->root);

	expect(Toolchain::installLaravelCli())->toBeFalse();
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'sh');

	fakeToolchainProcesses($this->root, ["{$this->root}/.laravel/bin/laravel" => 'Laravel CLI 0.3.0']);
	expect(Toolchain::installLaravelCli(force: true))->toBeTrue()
		->and(Toolchain::laravelCli())->toBe("{$this->root}/.laravel/bin/laravel");
});

it('installs the build packages and rust once you agree', function () {
	fakeToolchainProcesses($this->root, ["{$this->root}/.cargo/bin/rustc" => 'rustc 1.100.1 (20ddd0171 2026-11-25)'], ['installed' => ['build-essential']]);
	Prompt::fake(['y', Key::ENTER]);

	expect(Toolchain::installRust())->toBeTrue()
		->and(Toolchain::rustVersion())->toBe('1.100.1');

	Process::assertRan(fn ($process) => $process->command === ['sudo', 'DEBIAN_FRONTEND=noninteractive', 'apt-get', 'install', '-y', 'pkg-config', 'libssl-dev']);
	Process::assertRan(fn ($process) => $process->command === ['sh', '-c', "curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y"]);
});

it('updates rustup\'s rust when it is too old', function () {
	fakeExecutable("{$this->root}/.cargo/bin/rustc");
	$rustup = fakeExecutable("{$this->root}/.cargo/bin/rustup");
	fakeToolchainProcesses($this->root, ["{$this->root}/.cargo/bin/rustc" => 'rustc 1.98.0 (aaaaaaaaa 2026-07-01)']);

	// Still old afterwards
	expect(Toolchain::installRust(force: true))->toBeFalse();

	Process::assertRan(fn ($process) => $process->command === [$rustup, 'update', 'stable']);
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'sh');
});

it('installs node with fnm, in its default directory', function () {
	$fnm = "{$this->root}/.local/share/fnm/fnm";
	fakeToolchainProcesses($this->root);

	expect(Toolchain::installNode(force: true))->toBeTrue()
		->and(Toolchain::nodeBinDir())->toBe("{$this->root}/.local/share/fnm/aliases/default/bin");

	Process::assertRan(fn ($process) => ($process->command[2] ?? '') === 'curl -fsSL https://fnm.vercel.app/install | bash -s -- --skip-shell --install-dir ' . escapeshellarg(dirname($fnm)));
	Process::assertRan(fn ($process) => $process->command === [$fnm, 'install', '--lts'] && $process->environment['FNM_DIR'] === dirname($fnm));
	Process::assertRan(fn ($process) => $process->command === [$fnm, 'default', 'lts-latest']);
});

it('leaves an installed tool alone', function () {
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/node");
	fakeExecutable("{$this->root}/.local/share/fnm/aliases/default/bin/npm");
	fakeToolchainProcesses($this->root);

	expect(Toolchain::installNode())->toBeTrue();
	Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'fnm'));
});
#endregion

#region doctor
it('shows the Laravel for Rust checks without failing on them until you use Rust', function () {
	fakeToolchainProcesses($this->root, state: ['installed' => []]);

	Artisan::call('doctor', ['--fix' => true, '--no-interaction' => true]);

	expect(Artisan::output())->toContain('Laravel for Rust')->toContain('only needed for Rust apps')
		->not->toContain('install it from https://rustup.rs')
		->not->toContain('Fixing Rust');
	Process::assertNotRan(fn ($process) => str_contains(((array) $process->command)[2] ?? '', 'curl'));
});

it('fails and fixes the Laravel for Rust checks once you use Rust', function () {
	Settings::set('rust.enabled', true);
	fakeToolchainProcesses($this->root, [
		"{$this->root}/.cargo/bin/rustc" => 'rustc 1.100.1 (20ddd0171 2026-11-25)',
		"{$this->root}/.laravel/bin/laravel" => 'Laravel CLI 0.3.0',
	]);

	Artisan::call('doctor');
	expect(Artisan::output())->toContain('Rust 1.99+: Run `winux doctor --fix`');

	Artisan::call('doctor', ['--fix' => true, '--no-interaction' => true]);
	expect(Artisan::output())->toContain('Fixing Rust 1.99+')->toContain('Fixing Laravel CLI')->toContain('Fixing Node.js')
		->and(Toolchain::rustProblems())->toBe([]);
	Process::assertRan(fn ($process) => str_contains($process->command[2] ?? '', Toolchain::RUSTUP_URL));
});

it('warns when Composer\'s installer is what `laravel` runs', function () {
	Settings::set('rust.enabled', true);
	$legacy = fakeExecutable("{$this->root}/.config/composer/vendor/bin/laravel");
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	Toolchain::usePath(dirname($legacy));
	fakeToolchainProcesses($this->root, [$legacy => 'Laravel Installer 5.11.2', $cli => 'Laravel CLI 0.3.0']);

	Artisan::call('doctor');

	expect(Artisan::output())->toContain("$legacy is Composer's laravel/installer and comes first on your PATH")
		->toContain('composer global remove laravel/installer');
});
#endregion
