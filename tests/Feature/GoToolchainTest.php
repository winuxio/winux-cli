<?php

use App\Classes\Platform;
use App\Classes\Toolchain;
use App\Services\Postgres;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;

const FAKE_GO_ARCHIVE = 'a go archive';

/** go.dev's list of releases: the newest first, each with a Linux amd64 and arm64 archive */
function goReleases(array $versions = ['go1.27.4' => true, 'go1.26.9' => true], string $archive = FAKE_GO_ARCHIVE): string
{
	return json_encode(collect($versions)->map(fn (bool $stable, string $version) => [
		'version' => $version,
		'stable' => $stable,
		'files' => [
			['filename' => "$version.src.tar.gz", 'os' => '', 'arch' => '', 'kind' => 'source', 'sha256' => hash('sha256', 'source')],
			['filename' => "$version.darwin-arm64.tar.gz", 'os' => 'darwin', 'arch' => 'arm64', 'kind' => 'archive', 'sha256' => hash('sha256', 'mac')],
			['filename' => "$version.linux-amd64.tar.gz", 'os' => 'linux', 'arch' => 'amd64', 'kind' => 'archive', 'sha256' => hash('sha256', $archive)],
			['filename' => "$version.linux-arm64.tar.gz", 'os' => 'linux', 'arch' => 'arm64', 'kind' => 'archive', 'sha256' => hash('sha256', $archive)],
		],
	])->values()->all());
}

/**
 * Fakes every process. `--version` and `go version` print what $versions says for that executable;
 * the installers create what they would install, and $upgrades is what the executables print afterwards.
 * $state: machine (uname -m), releases (go.dev's JSON), download (what curl downloads).
 */
function fakeGoProcesses(string $root, array $versions = [], array $upgrades = [], array $state = []): void
{
	$state += ['machine' => 'x86_64', 'releases' => goReleases(), 'download' => FAKE_GO_ARCHIVE];

	Process::fake(function (PendingProcess $process) use ($root, &$versions, $upgrades, $state) {
		$command = (array) $process->command;

		if (in_array($command[1] ?? null, ['--version', 'version'], true)) {
			return Process::result($versions[$command[0]] ?? '');
		}

		if ($command[0] === 'uname') {
			return Process::result($state['machine'] . "\n");
		}

		if ($command[0] === 'dpkg-query') {
			return Process::result('install ok installed');
		}

		if ($command[0] === 'curl' && end($command) === Toolchain::GO_VERSIONS_URL) {
			return Process::result($state['releases']);
		}

		if ($command[0] === 'curl' && ($output = array_search('-o', $command, true)) !== false) {
			File::put($command[$output + 1], $state['download']);
		} elseif ($command[0] === 'tar') {
			fakeExecutable("$root/.local/go/bin/go");
			$versions = $upgrades + $versions;
		} elseif (str_contains($command[2] ?? '', Toolchain::LARAVEL_CLI_URL)) {
			fakeExecutable("$root/.laravel/bin/laravel");
			$versions = $upgrades + $versions;
		} elseif (($command[1] ?? null) === 'default' && str_ends_with($command[0], '/fnm')) {
			fakeExecutable("$root/.local/share/fnm/aliases/default/bin/node");
			fakeExecutable("$root/.local/share/fnm/aliases/default/bin/npm");
		}

		return Process::result();
	});
}

/** A winux site whose project is a Laravel for Go app (so doctor treats Go as in use) */
function goProject(string $root, string $name = 'gopher'): string
{
	legacySite($root, $name);
	File::put("$root/projects/$name/go.mod", "module example.com/$name\n\ngo 1.27\n\nrequire (\n\tgithub.com/joho/godotenv v1.5.1\n\tgo.laravel.com/framework v0.1.0\n)\n");

	return "$root/projects/$name";
}

/** Node and an up-to-date Laravel CLI, so only Go is missing */
function goReadyExceptGo(string $root): array
{
	fakeExecutable("$root/.local/share/fnm/aliases/default/bin/node");
	fakeExecutable("$root/.local/share/fnm/aliases/default/bin/npm");

	return [fakeExecutable("$root/.laravel/bin/laravel") => 'Laravel CLI 0.5.1'];
}

beforeEach(function () {
	$this->root = winuxSandbox(['8.4']);
	$this->go = "{$this->root}/.local/go/bin/go";
	Platform::fakeEnvironment(wsl: false, systemd: true);
	Postgres::flushClusterCache();
	Toolchain::usePath('');
});

afterEach(function () {
	Postgres::flushClusterCache();
});

#region Go
it('reads the go version', function (string $output, ?string $version) {
	expect(Toolchain::parseGoVersion($output))->toBe($version);
})->with([
	'patch' => ['go version go1.27.4 linux/amd64', '1.27.4'],
	'first release' => ['go version go1.27 linux/amd64', '1.27'],
	'release candidate' => ['go version go1.28rc1 linux/arm64', '1.28'],
	'nothing' => ['', null],
	'something else' => ['go: downloading go1.27.4 (linux/amd64)', null],
]);

it('finds winux\'s go before a system-wide one, and that before PATH', function () {
	$path = fakeExecutable("{$this->root}/usr/bin/go");
	$system = fakeExecutable("{$this->root}/usr/local/go/bin/go");
	Toolchain::usePath(dirname($path));
	$versions = [$path => 'go version go1.22.2 linux/amd64', $system => 'go version go1.26.1 linux/amd64', $this->go => 'go version go1.27.4 linux/amd64'];
	fakeGoProcesses($this->root, $versions);

	expect(Toolchain::go())->toBe($system)
		->and(Toolchain::goVersion())->toBe('1.26.1')
		->and(Toolchain::hasGo())->toBeFalse();

	fakeExecutable($this->go);
	Toolchain::flush();

	expect(Toolchain::go())->toBe($this->go)
		->and(Toolchain::hasGo())->toBeTrue();
});

it('knows a Laravel for Go app by its go.mod', function (?string $mod, bool $isApp) {
	$path = "{$this->root}/app";
	File::ensureDirectoryExists($path);
	if ($mod !== null) {
		File::put("$path/go.mod", $mod);
	}

	expect(Toolchain::isGoApp($path))->toBe($isApp);
})->with([
	'require block' => ["module example.com/app\n\nrequire (\n\tgo.laravel.com/framework v0.1.0\n)\n", true],
	'single require' => ["module example.com/app\n\nrequire go.laravel.com/framework v0.1.0\n", true],
	'other modules' => ["module example.com/app\n\nrequire github.com/gin-gonic/gin v1.10.0\n", false],
	'the framework itself' => ["module go.laravel.com/framework\n\ngo 1.27\n", false],
	'no go.mod' => [null, false],
]);
#endregion

#region Problems
it('lists everything Go apps need, pointing at doctor --fix', function () {
	fakeGoProcesses($this->root);

	$problems = Toolchain::goProblems();

	expect($problems)->toHaveCount(3)
		->and($problems[0])->toBe("Go 1.27 or newer isn't installed (run `winux doctor --fix`).")
		->and($problems[1])->toBe("The Laravel CLI isn't installed (run `winux doctor --fix`).")
		->and($problems[2])->toBe("Node.js and npm aren't installed (run `winux doctor --fix`).");
});

it('says go and the Laravel CLI are too old', function () {
	fakeExecutable($this->go);
	$versions = goReadyExceptGo($this->root);
	$cli = array_key_first($versions);
	fakeGoProcesses($this->root, [$this->go => 'go version go1.26.9 linux/amd64', $cli => 'Laravel CLI 0.3.0']);

	expect(Toolchain::laravelCliSupportsGo())->toBeFalse()
		->and(Toolchain::goProblems())->toBe([
			'Go 1.26.9 is too old: Laravel for Go needs 1.27 or newer (run `winux doctor --fix`).',
			"Laravel CLI 0.3.0 can't create Go apps: Laravel for Go needs 0.5.0 or newer (run `winux doctor --fix`).",
		]);
});

it('has no problems once everything is there', function () {
	fakeExecutable($this->go);
	fakeGoProcesses($this->root, [$this->go => 'go version go1.27.4 linux/amd64', ...goReadyExceptGo($this->root)]);

	expect(Toolchain::laravelCliSupportsGo())->toBeTrue()
		->and(Toolchain::goProblems())->toBe([]);
});

it('spots Composer\'s installer ahead of the Laravel CLI', function () {
	fakeExecutable($this->go);
	$legacy = fakeExecutable("{$this->root}/.config/composer/vendor/bin/laravel");
	$versions = goReadyExceptGo($this->root);
	Toolchain::usePath(dirname($legacy));
	fakeGoProcesses($this->root, [$this->go => 'go version go1.27.4 linux/amd64', $legacy => 'Laravel Installer 5.11.2', ...$versions]);

	expect(Toolchain::goProblems())->toBe(["`laravel` in your shell runs Composer's laravel/installer ($legacy), which can't create Go apps. Remove it with `composer global remove laravel/installer`."]);
});
#endregion

it('hands services go\'s directories', function () {
	fakeExecutable($this->go);
	File::ensureDirectoryExists("{$this->root}/go/bin");
	fakeExecutable("{$this->root}/.cargo/bin/rustc");
	Toolchain::usePath('/usr/bin:/bin');

	expect(Toolchain::pathDirs())->toBe(["{$this->root}/.cargo/bin", "{$this->root}/.local/go/bin", "{$this->root}/go/bin"]);
});

it('hands services a system-wide go\'s directory when that is the go', function () {
	fakeExecutable("{$this->root}/usr/local/go/bin/go");
	Toolchain::usePath('/usr/bin:/bin');

	expect(Toolchain::pathDirs())->toBe(["{$this->root}/usr/local/go/bin"]);
});

#region Installing Go
it('names the download and where it goes, and runs nothing when you decline', function () {
	fakeGoProcesses($this->root);
	Prompt::fake([Key::ENTER]);

	expect(Toolchain::installGo())->toBeFalse();

	Prompt::assertOutputContains('https://go.dev/dl/go1.27.4.linux-amd64.tar.gz');
	Prompt::assertOutputContains("tar -C {$this->root}/.local -xzf");
	Prompt::assertOutputContains(hash('sha256', FAKE_GO_ARCHIVE));
	Process::assertNotRan(fn ($process) => in_array('-o', (array) $process->command, true));
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'tar');
});

it('installs the newest stable go in ~/.local/go, in place of an old one', function () {
	fakeExecutable($this->go);
	File::put("{$this->root}/.local/go/VERSION", 'go1.26.9');
	fakeGoProcesses($this->root, [$this->go => 'go version go1.26.9 linux/amd64'], [$this->go => 'go version go1.27.4 linux/amd64'], [
		'releases' => goReleases(['go1.28rc1' => false, 'go1.27.4' => true, 'go1.26.9' => true]),
	]);

	expect(Toolchain::installGo(force: true))->toBeTrue()
		->and(Toolchain::goVersion())->toBe('1.27.4')
		->and("{$this->root}/.local/go/VERSION")->not->toBeFile();

	Process::assertRan(fn ($process) => ($process->command[0] ?? null) === 'curl' && end($process->command) === 'https://go.dev/dl/go1.27.4.linux-amd64.tar.gz');
	Process::assertRan(fn ($process) => array_slice($process->command, 0, 4) === ['tar', '-C', "{$this->root}/.local", '-xzf']);
	Process::assertNotRan(fn ($process) => ($process->command[0] ?? null) === 'sudo');
});

it('downloads the archive for this machine', function () {
	fakeGoProcesses($this->root, upgrades: [$this->go => 'go version go1.27.4 linux/arm64'], state: ['machine' => 'aarch64']);

	expect(Toolchain::installGo(force: true))->toBeTrue();

	Process::assertRan(fn ($process) => ($process->command[0] ?? null) === 'curl' && end($process->command) === 'https://go.dev/dl/go1.27.4.linux-arm64.tar.gz');
});

it('refuses a download whose sha256 isn\'t go.dev\'s', function () {
	fakeExecutable($this->go);
	File::put("{$this->root}/.local/go/VERSION", 'go1.26.9');
	fakeGoProcesses($this->root, [$this->go => 'go version go1.26.9 linux/amd64'], state: ['download' => 'something else']);

	$output = captureOutput(fn () => expect(Toolchain::installGo(force: true))->toBeFalse());

	expect($output)->toContain('Nothing was installed')
		->and("{$this->root}/.local/go/VERSION")->toBeFile();
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'tar');
});

it('doesn\'t install go on a machine go.dev has no archive for', function () {
	fakeGoProcesses($this->root, state: ['machine' => 'riscv64']);

	expect(Toolchain::installGo(force: true))->toBeFalse();
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'curl');
});

it('leaves a new enough go alone', function () {
	fakeExecutable("{$this->root}/usr/local/go/bin/go");
	fakeGoProcesses($this->root, ["{$this->root}/usr/local/go/bin/go" => 'go version go1.27.0 linux/amd64']);

	expect(Toolchain::installGo())->toBeTrue();
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'curl');
});
#endregion

#region Laravel CLI for Go
it('updates a Laravel CLI too old for Go by running its installer again', function () {
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	fakeGoProcesses($this->root, [$cli => 'Laravel CLI 0.3.0'], [$cli => 'Laravel CLI 0.5.1']);

	// Old is fine for Rust
	expect(Toolchain::installLaravelCli(force: true))->toBeTrue();
	Process::assertNotRan(fn ($process) => str_contains(((array) $process->command)[2] ?? '', Toolchain::LARAVEL_CLI_URL));

	Prompt::fake(['y', Key::ENTER]);
	expect(Toolchain::installLaravelCli(minimum: Toolchain::MIN_LARAVEL_CLI_GO))->toBeTrue()
		->and(Toolchain::laravelCliSupportsGo())->toBeTrue();
	Prompt::assertOutputContains('Update the Laravel CLI (0.3.0) to 0.5.0 or newer');
	Process::assertRan(fn ($process) => str_contains(((array) $process->command)[2] ?? '', Toolchain::LARAVEL_CLI_URL));
});

it('fails when the Laravel CLI is still too old after its installer', function () {
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	fakeGoProcesses($this->root, [$cli => 'Laravel CLI 0.3.0']);

	$output = captureOutput(fn () => expect(Toolchain::installLaravelCli(true, Toolchain::MIN_LARAVEL_CLI_GO))->toBeFalse());

	expect($output)->toContain('is still 0.3.0');
});
#endregion

#region doctor
it('shows the Laravel for Go checks without failing on them until you use Go', function () {
	fakeGoProcesses($this->root);

	Artisan::call('doctor', ['--fix' => true, '--no-interaction' => true]);

	expect(Artisan::output())->toContain('Laravel for Go')->toContain('only needed for Go apps')->toContain('Go 1.27+')
		->not->toContain('Fixing Go');
	Process::assertNotRan(fn ($process) => ((array) $process->command)[0] === 'curl');
});

it('fails and fixes the Laravel for Go checks once you use Go', function () {
	goProject($this->root);
	$cli = fakeExecutable("{$this->root}/.laravel/bin/laravel");
	fakeGoProcesses($this->root, [$cli => 'Laravel CLI 0.3.0'], [$this->go => 'go version go1.27.4 linux/amd64', $cli => 'Laravel CLI 0.5.1']);

	Artisan::call('doctor');
	expect(Artisan::output())->toContain('Go 1.27+: Run `winux doctor --fix`')
		->toContain("0.3.0 ($cli) can't create Go apps")
		->not->toContain('Rust 1.99+: Run');

	Artisan::call('doctor', ['--fix' => true, '--no-interaction' => true]);
	expect(Artisan::output())->toContain('Fixing Go 1.27+')->toContain('Fixing Laravel CLI 0.5.0+')->toContain('Fixing Node.js')
		->and(Toolchain::goProblems())->toBe([]);
	Process::assertRan(fn ($process) => ($process->command[0] ?? null) === 'curl' && end($process->command) === 'https://go.dev/dl/go1.27.4.linux-amd64.tar.gz');
});
#endregion
