<?php

use App\Classes\EnvFile;
use App\Classes\HttpCheck;
use App\Classes\Platform;
use App\Classes\ServiceUser;
use App\Classes\Site;
use App\Classes\SiteProcess;
use App\Classes\Toolchain;
use App\Enums\Frameworks;
use App\Services\Postgres;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Fakes a machine ready for Laravel for Go: Go, the Laravel CLI and Node answer their version
 * checks, `laravel new` writes the starter app, and starting a site's service marks it running.
 */
function fakeGoMachine(string $root, string $cliVersion = 'Laravel CLI 0.5.1'): void
{
	$versions = [
		"$root/.laravel/bin/laravel" => $cliVersion,
		"$root/.local/share/fnm/aliases/default/bin/node" => 'v26.14.0',
	];
	foreach (["$root/.local/go/bin/go", ...array_keys($versions), "$root/.local/share/fnm/aliases/default/bin/npm"] as $executable) {
		fakeExecutable($executable);
	}

	Process::fake(function (PendingProcess $process) use ($versions) {
		$command = (array) $process->command;

		if (($command[1] ?? null) === '--version') {
			return Process::result($versions[$command[0]] ?? '');
		}
		if (str_ends_with($command[0] ?? '', '/go') && ($command[1] ?? null) === 'version') {
			return Process::result('go version go1.27.4 linux/amd64');
		}
		if (($command[1] ?? null) === 'new') {
			laravelGoApp("{$process->path}/{$command[2]}");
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
function goCommands(): array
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
	fakeGoMachine($this->root);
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

it('creates a Laravel for Go app with SQLite behind a forwarding site, and runs its server', function () {
	expect(Artisan::call('project:create', ['projectName' => 'shop', '--go' => true, '--database' => 'sqlite', '--cache' => 'database', '--no-interaction' => true]))->toBe(0)
		->and(Artisan::output())->toContain('Laravel for Go, SQLite, Database cache')->toContain('shop is live at https://shop.local.winux.io');

	$project = "{$this->root}/work/shop";
	$site = Site::find('shop');
	$env = EnvFile::load("$project/.env");
	$bootstrap = File::get("$project/bootstrap/app.go");

	expect($site->isProxy())->toBeTrue()
		->and($env->get('SERVER_PORT'))->toBe((string) $site->port())
		->and($env->get('APP_URL'))->toBe('https://shop.local.winux.io')
		->and($env->get('DATABASE_URL'))->toBe('sqlite:storage/database.sqlite')
		->and($env->has('DB_CONNECTION'))->toBeFalse()
		->and($bootstrap)->toContain('"go.laravel.com/db/sqlite"')->toContain('sqlite.Driver')->not->toContain('postgres.Driver')
		->and($bootstrap)->toContain('m.Proxies = []string{"127.0.0.1/32"}')
		->and(File::get("$project/AGENTS.md"))->toContain('winux site:status shop --wait')
		->and(SiteProcess::make('shop')->isInstalled())->toBeTrue();

	$commands = goCommands();
	expect(collect($commands)->contains(fn ($c) => str_ends_with($c, 'laravel new shop --go')))->toBeTrue()
		->and(collect($commands)->contains(fn ($c) => str_ends_with($c, 'go mod tidy')))->toBeTrue()
		->and(collect($commands)->contains(fn ($c) => str_ends_with($c, 'laravel migrate --no-interaction')))->toBeTrue()
		->and(collect($commands)->contains(fn ($c) => str_contains($c, 'composer')))->toBeFalse()
		->and(collect($commands)->contains(fn ($c) => str_contains($c, 'psql')))->toBeFalse();
});

it('refuses --rust and --go together', function () {
	expect(Artisan::call('project:create', ['projectName' => 'shop', '--rust' => true, '--go' => true, '--no-interaction' => true]))->toBe(1)
		->and(Artisan::output())->toContain('Pick one of --rust and --go');
});

it('stops before creating anything when the Laravel CLI is too old for Go', function () {
	fakeGoMachine($this->root, 'Laravel CLI 0.3.0');
	Toolchain::flush();

	expect(Artisan::call('project:create', ['projectName' => 'shop', '--go' => true, '--no-interaction' => true]))->toBe(1)
		->and(Artisan::output())->toContain('winux doctor --fix');

	Process::assertNotRan(fn ($process) => (((array) $process->command)[1] ?? null) === 'new');
});

it('detects a Laravel for Go app, and reads its DATABASE_URL as the project database', function () {
	$project = "{$this->root}/work/shop";
	laravelGoApp($project);
	EnvFile::load("$project/.env")->set('DATABASE_URL', 'postgres://shop:p%40ss@127.0.0.1:5433/shop_db')->save();

	$created = App\Classes\Project::create('shop', directory: "{$this->root}/work");
	expect($created->framework)->toBe(Frameworks::LaravelGo)
		->and($created->database)->toBe('postgres')
		->and($created->envDatabase())->toBe([
			'host' => '127.0.0.1', 'port' => 5433, 'database' => 'shop_db', 'username' => 'shop', 'password' => 'p@ss',
		]);
});

it('removes the server along with the site, and only the app around your files', function () {
	File::ensureDirectoryExists("{$this->root}/work/shop/docs");
	File::put("{$this->root}/work/shop/docs/plan.md", "# Plan\n");
	chdir("{$this->root}/work/shop");
	Artisan::call('project:create', ['projectName' => '.', '--go' => true, '--database' => 'sqlite', '--no-interaction' => true]);
	expect(SiteProcess::make('shop')->isInstalled())->toBeTrue();

	expect(Artisan::call('project:delete', ['projectName' => '.', '--force' => true, '--delete-files' => true, '--no-interaction' => true]))->toBe(0);

	expect(SiteProcess::make('shop')->isInstalled())->toBeFalse()
		->and(Site::find('shop'))->toBeNull()
		->and(File::get("{$this->root}/work/shop/docs/plan.md"))->toBe("# Plan\n")
		->and(is_file("{$this->root}/work/shop/go.mod"))->toBeFalse();
});
