<?php

use App\Classes\EnvFile;
use App\Classes\HttpCheck;
use App\Classes\Platform;
use App\Classes\ServiceUser;
use App\Classes\Site;
use App\Classes\SiteProcess;
use App\Classes\Toolchain;
use App\Services\Postgres;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Fakes a machine ready for Laravel for Rust: the toolchain answers --version, `laravel new` writes the
 * starter app, and starting a site's service marks it running (as site:serve would).
 */
function fakeRustMachine(string $root): void
{
	$versions = [
		"$root/.cargo/bin/rustc" => 'rustc 1.100.1 (20ddd0171 2026-11-25)',
		"$root/.laravel/bin/laravel" => 'Laravel CLI 0.3.0',
		"$root/.local/share/fnm/aliases/default/bin/node" => 'v26.14.0',
	];
	foreach ([...array_keys($versions), "$root/.local/share/fnm/aliases/default/bin/npm"] as $executable) {
		fakeExecutable($executable);
	}

	Process::fake(function (PendingProcess $process) use ($versions) {
		$command = (array) $process->command;

		if (($command[1] ?? null) === '--version') {
			return Process::result($versions[$command[0]] ?? '');
		}
		if (($command[0] ?? null) === 'dpkg-query') {
			return Process::result('install ok installed');
		}
		if (($command[1] ?? null) === 'new') {
			laravelRustApp("{$process->path}/{$command[2]}");
		}
		if (array_slice($command, 0, 3) === ['systemctl', '--user', 'start']) {
			SiteProcess::make(str_replace(['winux-site-', '.service'], '', end($command)))->writeStatus('running');
		}
		if (array_slice($command, 0, 3) === ['systemctl', '--user', 'is-active']) {
			return Process::result("active\n");
		}
		if (($command[0] ?? null) === 'loginctl') {
			return Process::result("yes\n");
		}

		return Process::result();
	});
}

/** Every command that ran, as strings */
function rustCommands(): array
{
	$commands = [];
	Process::assertRan(function ($process) use (&$commands) {
		$commands[] = implode(' ', (array) $process->command);
		return true;
	});
	return $commands;
}

beforeEach(function () {
	$this->root = winuxSandbox(['8.4']);
	$this->cwd = getcwd();
	File::ensureDirectoryExists("{$this->root}/work");
	chdir("{$this->root}/work");

	ServiceUser::fake(['name' => 'dev', 'group' => 'dev', 'uid' => 1001]);
	Platform::fakeEnvironment(wsl: false, systemd: true);
	Postgres::flushClusterCache();
	Toolchain::usePath('');
	Toolchain::flush();
	config(['winux.paths.linger' => "{$this->root}/linger", 'winux.apps.poll' => 0.01, 'winux.apps.settle' => 0]);
	HttpCheck::fake(fn () => true);
	fakeRustMachine($this->root);
});

afterEach(function () {
	chdir($this->cwd);
	HttpCheck::fake(null);
	ServiceUser::fake(null);
	Platform::fakeEnvironment();
	Toolchain::usePath(null);
	Toolchain::flush();
	Postgres::flushClusterCache();
});

it('creates a Laravel for Rust app behind a forwarding site, and runs its server', function () {
	expect(Artisan::call('project:create', ['projectName' => 'shop', '--rust' => true, '--database' => 'sqlite', '--cache' => 'database', '--no-interaction' => true]))->toBe(0)
		->and(Artisan::output())->toContain('Laravel for Rust, SQLite, Database cache')->toContain('shop is live at https://shop.local.winux.io');

	$project = "{$this->root}/work/shop";
	$site = Site::find('shop');
	$env = EnvFile::load("$project/.env");

	expect($site->isProxy())->toBeTrue()
		->and($site->port())->toBeGreaterThanOrEqual(8100)
		->and($env->get('SERVER_PORT'))->toBe((string) $site->port())
		->and($env->get('APP_URL'))->toBe('https://shop.local.winux.io')
		->and($env->get('DATABASE_URL'))->toBe('sqlite:database/database.sqlite')
		->and(is_file("$project/database/database.sqlite"))->toBeTrue()
		->and(File::get("$project/src/app.rs"))->toContain('trust_proxies(["127.0.0.1/32"])')
		->and(File::get("$project/AGENTS.md"))->toContain('winux site:status shop --wait')
		->and(SiteProcess::make('shop')->isInstalled())->toBeTrue();

	$commands = rustCommands();
	expect(collect($commands)->contains(fn ($c) => str_ends_with($c, 'laravel migrate --no-interaction')))->toBeTrue()
		->and(collect($commands)->contains(fn ($c) => str_contains($c, 'composer')))->toBeFalse()
		// SQLite needs nothing from Postgres
		->and(collect($commands)->contains(fn ($c) => str_contains($c, 'psql')))->toBeFalse();
});

it('only takes Laravel for Rust options with --rust', function (array $options, string $message) {
	expect(Artisan::call('project:create', ['projectName' => 'shop', '--no-interaction' => true, ...$options]))->toBe(1)
		->and(Artisan::output())->toContain($message)
		->and(is_dir("{$this->root}/work/shop"))->toBeFalse();
})->with([
	'database without --rust' => [['--database' => 'sqlite'], '--database and --cache are for Laravel for Rust and Go apps'],
	'unknown database' => [['--rust' => true, '--database' => 'mysql'], "--database must be postgres, sqlite, not 'mysql'"],
	'unknown cache' => [['--rust' => true, '--cache' => 'memcached'], "--cache must be database, redis, valkey, not 'memcached'"],
	'packages' => [['--rust' => true, '--package' => ['filament']], 'The packages are for Laravel (PHP) projects'],
]);

it('stops before creating anything when the toolchain is missing', function () {
	File::delete("{$this->root}/.cargo/bin/rustc");
	Toolchain::flush();

	expect(Artisan::call('project:create', ['projectName' => 'shop', '--rust' => true, '--no-interaction' => true]))->toBe(1)
		->and(Artisan::output())->toContain('winux doctor --fix');

	Process::assertNotRan(fn ($process) => (((array) $process->command)[1] ?? null) === 'new');
});

it('removes the server along with the site, and only the app around your files', function () {
	File::ensureDirectoryExists("{$this->root}/work/shop/docs");
	File::put("{$this->root}/work/shop/docs/plan.md", "# Plan\n");
	chdir("{$this->root}/work/shop");
	Artisan::call('project:create', ['projectName' => '.', '--rust' => true, '--database' => 'sqlite', '--no-interaction' => true]);
	expect(SiteProcess::make('shop')->isInstalled())->toBeTrue();

	expect(Artisan::call('project:delete', ['projectName' => '.', '--force' => true, '--delete-files' => true, '--no-interaction' => true]))->toBe(0);

	expect(SiteProcess::make('shop')->isInstalled())->toBeFalse()
		->and(Site::find('shop'))->toBeNull()
		->and(File::get("{$this->root}/work/shop/docs/plan.md"))->toBe("# Plan\n")
		->and(is_file("{$this->root}/work/shop/Cargo.toml"))->toBeFalse();
});

it('reads a Laravel for Rust DATABASE_URL as the project database', function () {
	$project = "{$this->root}/work/shop";
	laravelRustApp($project);
	EnvFile::load("$project/.env")->set('DATABASE_URL', 'postgres://shop:p%40ss@127.0.0.1:5433/shop_db')->save();

	expect(App\Classes\Project::create('shop', directory: "{$this->root}/work")->envDatabase())->toBe([
		'host' => '127.0.0.1', 'port' => 5433, 'database' => 'shop_db', 'username' => 'shop', 'password' => 'p@ss',
	]);
});
