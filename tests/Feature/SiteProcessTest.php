<?php

use App\Classes\HttpCheck;
use App\Classes\Platform;
use App\Classes\Ports;
use App\Classes\ServiceUser;
use App\Classes\Site;
use App\Classes\SiteProcess;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Fakes every process. $state:
 *  - unit: what `systemctl --user is-active` says, or a closure that's asked on each call
 *  - listening: ports `ss` reports
 *  - linger: what loginctl says about lingering
 *  - dev: the app server's output lines and exit code, for site:serve
 */
function fakeSiteProcesses(array $state = []): void
{
	$state += ['unit' => 'active', 'listening' => [], 'linger' => 'yes', 'dev' => [[], 0]];

	Process::fake(function (PendingProcess $process) use ($state) {
		$command = (array) $process->command;

		if (array_slice($command, 0, 3) === ['systemctl', '--user', 'is-active']) {
			$unit = is_callable($state['unit']) ? ($state['unit'])() : $state['unit'];
			return Process::result("$unit\n", exitCode: $unit === 'active' ? 0 : 3);
		}

		if ($command[0] === 'ss') {
			return Process::result(collect($state['listening'])->map(fn ($port) => "LISTEN 0      511          127.0.0.1:$port      0.0.0.0:*")->implode("\n"));
		}

		if ($command[0] === 'loginctl') {
			return Process::result($state['linger'] . "\n");
		}

		if ($command === ['laravel', 'dev']) {
			[$lines, $exitCode] = $state['dev'];
			return Process::describe()->output(implode("\n", $lines) . "\n")->exitCode($exitCode);
		}

		return Process::result();
	});
}

/** A forwarding site for shop on $port, as createAndEnableProxy() writes it */
function proxySite(int $port = 8123, string $name = 'shop'): Site
{
	$project = test()->root . "/sites/$name";
	File::ensureDirectoryExists($project);

	$site = Site::create("$name.local.winux.io", $project);
	expect($site->createAndEnableProxy($port))->toBeTrue();

	return Site::find($name);
}

beforeEach(function () {
	$this->root = winuxSandbox(['8.4']);
	ServiceUser::fake(['name' => 'dev', 'group' => 'dev', 'uid' => 1001]);
	Platform::fakeEnvironment(wsl: false, systemd: true);
	config(['winux.paths.linger' => "{$this->root}/linger", 'winux.apps.poll' => 0.01, 'winux.apps.settle' => 0]);
	HttpCheck::fake(fn () => true);
	fakeSiteProcesses();
});

afterEach(function () {
	HttpCheck::fake(null);
	ServiceUser::fake(null);
	Platform::fakeEnvironment();
});

#region Forwarding sites
it('writes a forwarding site with the same certificate and server names as a PHP site', function () {
	captureOutput(fn () => proxySite(8123));

	$contents = File::get("{$this->root}/.winux/sites/available/shop.local.winux.io");
	$run = "{$this->root}/.winux/run/shop";

	expect($contents)
		->toContain('server_name shop.local.winux.io;')
		->toContain("ssl_certificate {$this->root}/.winux/ssl/certs/shop.local.winux.io/shop.local.winux.io.crt;")
		->toContain('proxy_pass http://127.0.0.1:8123;')
		->toContain('proxy_set_header Connection $winux_connection;')
		->toContain("if (-f \"$run/failed\")")
		->toContain("alias \"$run/down.html\";")
		->not->toContain('fastcgi_pass')
		->not->toContain('{{')
		->and(is_link("{$this->root}/.winux/sites/enabled/shop.local.winux.io"))->toBeTrue()
		// nginx needs the page before the app server has ever run
		->and(File::get("$run/down.html"))->toContain('shop.local.winux.io: stopped');

	Process::assertRan(fn ($process) => $process->command === ['sudo', 'nginx', '-t']);
});

it('removes a forwarding site nginx rejects', function () {
	Process::fake(fn (PendingProcess $process) => in_array('nginx', (array) $process->command, true)
		? Process::result(errorOutput: 'nginx: [emerg] unknown directive', exitCode: 1)
		: Process::result());
	File::ensureDirectoryExists("{$this->root}/sites/shop");

	captureOutput(fn () => expect(Site::create('shop.local.winux.io', "{$this->root}/sites/shop")->createAndEnableProxy(8123))->toBeFalse());

	expect(Site::find('shop'))->toBeNull();
});

it('reads a forwarding site\'s port and has no PHP version', function () {
	$site = captureOutput(fn () => proxySite(8123)) ? Site::find('shop') : null;

	expect($site->port())->toBe(8123)
		->and($site->isProxy())->toBeTrue()
		->and($site->phpVersion())->toBeNull()
		->and($site->name())->toBe('shop')
		->and($site->projectPath())->toBe("{$this->root}/sites/shop")
		->and(Site::findByPath("{$this->root}/sites/shop/src"))->domain->toBe('shop.local.winux.io');

	$php = legacySite($this->root);
	expect(Site::find($php)->port())->toBeNull()->and(Site::find($php)->isProxy())->toBeFalse();
});

it('keeps PHP commands away from forwarding sites', function () {
	captureOutput(fn () => proxySite(8123));

	$this->artisan('site:php', ['version' => '8.4', '--site' => 'shop'])->assertFailed();
	expect(File::get("{$this->root}/.winux/sites/available/shop.local.winux.io"))->not->toContain('php8.4');

	Artisan::call('site:list');
	expect(Artisan::output())->toContain('app on :8123');

	expect(Artisan::call('php:list'))->toBe(0);
	expect(Artisan::call('site:permissions', ['name' => 'shop', '--dry-run' => true]))->toBe(0);
});
#endregion

#region Ports
it('allocates a port no site uses and nothing listens on', function () {
	captureOutput(fn () => proxySite(8100));
	fakeSiteProcesses(['listening' => [80, 443, 8101, 5432]]);

	expect(Ports::inUse())->toBe([80, 443, 5432, 8100, 8101])
		->and(Ports::allocate())->toBe(8102);
});

it('gives up when the whole range is taken', function () {
	config(['winux.apps.ports' => [8100, 8101]]);
	fakeSiteProcesses(['listening' => [8100, 8101]]);

	Ports::allocate();
})->throws(RuntimeException::class);
#endregion

#region The service
it('writes a user unit that runs winux site:serve, with an absolute PATH', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	$process = SiteProcess::make('shop');

	expect($process->install("{$this->root}/sites/shop", ['laravel', 'dev'], ['PORT' => '8123'], ['/home/dev/.cargo/bin', 'relative/bin', '/home/dev/.laravel/bin']))->toBeTrue();

	$unit = File::get("{$this->root}/.config/systemd/user/winux-site-shop.service");
	$php = PHP_BINARY;
	$winux = base_path('winux');

	expect($unit)
		->toContain("WorkingDirectory={$this->root}/sites/shop\n")
		->toContain("ExecStart=\"$php\" \"$winux\" site:serve shop\n")
		->toContain("ExecStopPost=\"$php\" \"$winux\" site:serve shop --stopped\n")
		->toContain("Restart=on-failure\n")
		->toContain("KillMode=control-group\n")
		->toContain("WantedBy=default.target\n")
		->toMatch('#Environment="PATH=/home/dev/\.cargo/bin:/home/dev/\.laravel/bin:[^"]*/usr/bin:/sbin:/bin[^"]*"#')
		->not->toContain('relative/bin')
		->and(json_decode(File::get("{$this->root}/.winux/run/shop/process.json"), true))->toBe([
			'directory' => "{$this->root}/sites/shop",
			'command' => ['laravel', 'dev'],
			'env' => ['PORT' => '8123'],
			'path' => ['/home/dev/.cargo/bin', '/home/dev/.laravel/bin'],
		])
		->and($process->isInstalled())->toBeTrue()
		->and($process->logPath())->toBe("{$this->root}/.winux/logs/shop.log");

	Process::assertRan(fn ($process) => $process->command === ['systemctl', '--user', 'daemon-reload']);
});

it('escapes systemd specifiers and quotes in the unit', function () {
	$dir = "{$this->root}/sites/100%";
	File::ensureDirectoryExists($dir);

	SiteProcess::make('shop')->install($dir, ['laravel', 'dev'], [], ['/opt/50% "off"/bin']);

	expect(File::get("{$this->root}/.config/systemd/user/winux-site-shop.service"))
		->toContain("WorkingDirectory={$this->root}/sites/100%%\n")
		->toContain('Environment="PATH=/opt/50%% \"off\"/bin:');
});

it('refuses names that would escape the unit and run directories', function () {
	SiteProcess::make('../evil');
})->throws(InvalidArgumentException::class);

it('finds the user manager from a shell without XDG_RUNTIME_DIR', function () {
	$previous = getenv('XDG_RUNTIME_DIR');
	putenv('XDG_RUNTIME_DIR');

	try {
		SiteProcess::make('shop')->start();
	} finally {
		$previous === false ? putenv('XDG_RUNTIME_DIR') : putenv("XDG_RUNTIME_DIR=$previous");
	}

	Process::assertRan(fn ($process) => $process->command === ['systemctl', '--user', 'start', 'winux-site-shop.service']
		&& ($process->environment['XDG_RUNTIME_DIR'] ?? null) === '/run/user/1001');
});

it('stops, disables, and deletes the unit and run directory on remove', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	$process = SiteProcess::make('shop');
	$process->install("{$this->root}/sites/shop", ['laravel', 'dev']);

	expect($process->remove())->toBeTrue()
		->and(is_file($process->unitPath()))->toBeFalse()
		->and(is_dir($process->runPath()))->toBeFalse();

	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'stop', 'winux-site-shop.service']);
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'disable', 'winux-site-shop.service']);
});

it('is stopped whenever the unit is not active, whatever status.json says', function () {
	$process = SiteProcess::make('shop');
	$process->writeStatus('running', port: 8123);

	expect($process->status())->toMatchArray(['state' => 'running', 'port' => 8123]);

	fakeSiteProcesses(['unit' => 'inactive']);
	expect($process->status())->toMatchArray(['state' => 'stopped', 'error' => null, 'port' => 8123]);

	// systemd gave up restarting it
	$process->writeStatus('failed', 'error: boom');
	fakeSiteProcesses(['unit' => 'failed']);
	expect($process->status())->toMatchArray(['state' => 'failed', 'error' => 'error: boom']);
});
#endregion

#region The down page
it('shows the escaped compiler error, with a 502 marker, when the build failed', function () {
	$process = SiteProcess::make('shop');
	$process->writeStatus('failed', "error[E0425]: cannot find value `x` in this scope\n --> src/routes/web.rs:7:19\n<script>alert(1)</script>");

	$page = File::get("{$this->root}/.winux/run/shop/down.html");

	expect($page)
		->toContain('<title>shop.local.winux.io: the build failed</title>')
		->toContain("error[E0425]: cannot find value `x` in this scope\n --&gt; src/routes/web.rs:7:19")
		->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
		->not->toContain('<script>')
		->toContain('winux site:status shop --wait')
		->toContain('winux site:logs shop')
		->toContain('cargo check')
		->not->toContain('http-equiv="refresh"')
		->and(is_file("{$this->root}/.winux/run/shop/failed"))->toBeTrue();

	$process->writeStatus('building');
	$page = File::get("{$this->root}/.winux/run/shop/down.html");

	expect($page)
		->toContain('<meta http-equiv="refresh" content="3">')
		->toContain('shop.local.winux.io: building')
		->not->toContain('cannot find value')
		->and(is_file("{$this->root}/.winux/run/shop/failed"))->toBeFalse();
});

it('suggests starting a stopped app, and cargo only for Rust projects', function () {
	File::ensureDirectoryExists("{$this->root}/sites/nuxt");
	$process = SiteProcess::make('nuxt');
	$process->install("{$this->root}/sites/nuxt", ['npm', 'run', 'dev']);

	$page = File::get("{$this->root}/.winux/run/nuxt/down.html");
	expect($page)->toContain('winux site:start nuxt')->not->toContain('cargo check');
});

it('suggests go build for Go projects', function () {
	File::ensureDirectoryExists("{$this->root}/sites/blog");
	File::put("{$this->root}/sites/blog/go.mod", "module app\n");
	$process = SiteProcess::make('blog');
	$process->install("{$this->root}/sites/blog", ['laravel', 'dev']);

	expect(File::get("{$this->root}/.winux/run/blog/down.html"))->toContain('go build ./...')->not->toContain('cargo check');

	// Compiling won't explain a panic
	$process->writeStatus('failed', "panic: boom\n\ngoroutine 1 [running]:");
	expect(File::get("{$this->root}/.winux/run/blog/down.html"))->toContain('panic: boom')->not->toContain('go build ./...');
});

it('keeps the time a state started while it repeats', function () {
	$process = SiteProcess::make('shop');
	$process->writeStatus('failed', 'first');
	$since = $process->savedStatus()['since'];
	sleep(1);
	$process->writeStatus('failed', 'second');

	expect($process->savedStatus())->toMatchArray(['state' => 'failed', 'error' => 'second', 'since' => $since]);
});
#endregion

#region site:serve
it('runs the dev command, logs its output, and records each state', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop/src");
	File::put("{$this->root}/sites/shop/Cargo.toml", '');
	$process = SiteProcess::make('shop');
	$process->install("{$this->root}/sites/shop", ['laravel', 'dev'], ['PORT' => '8123'], ['/home/dev/.cargo/bin']);

	fakeSiteProcesses(['dev' => [[
		'[server] [nodemon] starting `cargo run`',
		'[server] Server running at `http://127.0.0.1:8123`. Press Ctrl+C to stop.',
		'[server] [nodemon] restarting due to changes...',
		'[server] error[E0425]: cannot find value `x` in this scope',
		'[server] error: could not compile `shop` (lib) due to 1 previous error',
		'[server] [nodemon] app crashed - waiting for file changes before starting...',
	], 0]]);

	expect(Artisan::call('site:serve', ['name' => 'shop']))->toBe(0);

	Process::assertRan(fn ($p) => $p->command === ['laravel', 'dev']
		&& $p->path === "{$this->root}/sites/shop"
		&& $p->environment['PORT'] === '8123'
		&& str_starts_with($p->environment['PATH'], '/home/dev/.cargo/bin:'));

	expect(File::get($process->logPath()))->toContain("[server] error[E0425]: cannot find value `x` in this scope\n")
		// It exited cleanly, so it's stopped now; the failure was recorded on the way
		->and($process->savedStatus())->toMatchArray(['state' => 'stopped', 'port' => 8123]);
});

it('records a failure when the dev command exits with an error', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	$process = SiteProcess::make('shop');
	$process->install("{$this->root}/sites/shop", ['laravel', 'dev']);
	fakeSiteProcesses(['dev' => [['sh: 1: laravel: not found'], 127]]);

	expect(Artisan::call('site:serve', ['name' => 'shop']))->toBe(127)
		->and($process->savedStatus()['state'])->toBe('failed')
		->and($process->savedStatus()['error'])->toContain('exited with code 127')->toContain('laravel: not found');
});

it('rotates the log past its size limit, keeping one old file', function () {
	config(['winux.apps.log_size' => 100]);
	$log = new App\Classes\SiteLog("{$this->root}/logs/app.log");

	foreach (range(1, 30) as $i) {
		$log->write("line $i");
	}
	$log->close();

	expect(filesize("{$this->root}/logs/app.log"))->toBeLessThan(110)
		->and(is_file("{$this->root}/logs/app.log.1"))->toBeTrue()
		->and(App\Classes\SiteLog::tail("{$this->root}/logs/app.log", 3))->toBe(['line 28', 'line 29', 'line 30']);
});

it('marks a cleanly stopped service as stopped, but keeps a crash\'s failure', function () {
	$process = SiteProcess::make('shop');
	$process->writeStatus('failed', 'boom');

	putenv('SERVICE_RESULT=exit-code');
	Artisan::call('site:serve', ['name' => 'shop', '--stopped' => true]);
	expect($process->savedStatus()['state'])->toBe('failed');

	putenv('SERVICE_RESULT=success');
	Artisan::call('site:serve', ['name' => 'shop', '--stopped' => true]);
	putenv('SERVICE_RESULT');
	expect($process->savedStatus()['state'])->toBe('stopped');
});
#endregion

#region Commands
it('turns on lingering before starting, once', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	SiteProcess::make('shop')->install("{$this->root}/sites/shop", ['laravel', 'dev']);
	fakeSiteProcesses(['linger' => 'no', 'unit' => 'inactive']);

	$this->artisan('site:start', ['name' => 'shop'])->assertSuccessful();

	Process::assertRan(fn ($p) => $p->command === ['sudo', 'loginctl', 'enable-linger', 'dev']);
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'enable', 'winux-site-shop.service']);
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'start', 'winux-site-shop.service']);
	expect(SiteProcess::make('shop')->savedStatus()['state'])->toBe('building');

	File::ensureDirectoryExists("{$this->root}/linger");
	File::put("{$this->root}/linger/dev", '');
	fakeSiteProcesses(['linger' => 'no']);
	$this->artisan('site:start', ['name' => 'shop.local.winux.io'])->assertSuccessful();
	// Still only the first start's
	Process::assertRanTimes(fn ($p) => in_array('enable-linger', (array) $p->command, true), 1);
});

it('refuses to start without systemd, or for a site without an app server', function () {
	$this->artisan('site:start', ['name' => 'nothing'])->assertFailed();

	File::ensureDirectoryExists("{$this->root}/sites/shop");
	SiteProcess::make('shop')->install("{$this->root}/sites/shop", ['laravel', 'dev']);
	Platform::fakeEnvironment(wsl: true, systemd: false);
	$this->artisan('site:start', ['name' => 'shop'])->assertFailed();
});

it('stops and disables with site:stop, and restarts with site:restart', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	SiteProcess::make('shop')->install("{$this->root}/sites/shop", ['laravel', 'dev']);

	$this->artisan('site:stop', ['name' => 'shop'])->assertSuccessful();
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'disable', 'winux-site-shop.service']);
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'stop', 'winux-site-shop.service']);

	$this->artisan('site:restart', ['name' => 'shop'])->assertSuccessful();
	Process::assertRan(fn ($p) => $p->command === ['systemctl', '--user', 'restart', 'winux-site-shop.service']);
});

it('prints the latest log lines', function () {
	File::ensureDirectoryExists("{$this->root}/sites/shop");
	$process = SiteProcess::make('shop');
	$process->install("{$this->root}/sites/shop", ['laravel', 'dev']);
	File::ensureDirectoryExists(dirname($process->logPath()));
	File::put($process->logPath(), implode("\n", array_map(fn ($i) => "[server] line $i", range(1, 50))) . "\n");

	Artisan::call('site:logs', ['name' => 'shop', '--lines' => 2]);

	expect(Artisan::output())->toBe("[server] line 49\n[server] line 50\n");
});
#endregion

#region site:status
function installedShop(): SiteProcess
{
	captureOutput(fn () => proxySite(8123));
	$process = SiteProcess::make('shop');
	$process->install(test()->root . '/sites/shop', ['laravel', 'dev']);

	return $process;
}

it('reports the state, URL, port, and log, exiting 0 only when running', function () {
	$process = installedShop();
	$process->writeStatus('running', port: 8123);

	expect(Artisan::call('site:status', ['name' => 'shop']))->toBe(0)
		->and(Artisan::output())
		->toContain('shop: running')
		->toContain('URL:  https://shop.local.winux.io')
		->toContain('Port: 8123')
		->toContain("Log:  {$this->root}/.winux/logs/shop.log");

	$process->writeStatus('building');
	expect(Artisan::call('site:status', ['name' => 'shop']))->toBe(1);
});

it('--wait exits 0 once the app runs and /up answers', function () {
	$process = installedShop();
	$process->writeStatus('building');

	$checks = 0;
	$calls = 0;
	fakeSiteProcesses(['unit' => function () use (&$calls, $process) {
		// The server comes up a few polls later
		if (++$calls === 5) {
			$process->writeStatus('running', port: 8123);
		}
		return 'active';
	}]);
	HttpCheck::fake(function ($url) use (&$checks) {
		expect($url)->toBe('http://127.0.0.1:8123/up');
		return ++$checks >= 3;
	});

	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 10]))->toBe(0)
		->and($checks)->toBe(3)
		->and(Artisan::output())->toContain('Waiting for shop: building')->toContain('shop: running');
});

it('--wait exits 1 with the error when the build fails', function () {
	$process = installedShop();
	$process->writeStatus('failed', "error[E0425]: cannot find value `x` in this scope");

	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 10]))->toBe(1)
		->and(Artisan::output())->toContain('shop: failed')->toContain("Error:\nerror[E0425]: cannot find value `x` in this scope");
});

it('--wait follows a rebuild a just-saved edit starts, instead of the last build\'s failure', function () {
	config(['winux.apps.settle' => 5]);
	$process = installedShop();
	$process->writeStatus('failed', 'error: old');

	$calls = 0;
	fakeSiteProcesses(['unit' => function () use (&$calls, $process) {
		match (++$calls) {
			3 => $process->writeStatus('building'),
			6 => $process->writeStatus('running', port: 8123),
			default => null,
		};
		return 'active';
	}]);

	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 10]))->toBe(0);
});

it('reports a failed Go build as failed though the previous build still answers /up', function () {
	$process = installedShop();
	$process->writeStatus('running', port: 8123);
	$process->writeStatus('failed', "# app/routes\nroutes/web.go:20:17: undefined: undefinedThing", stale: true);
	HttpCheck::fake(fn () => true);

	expect($process->savedStatus())->toMatchArray(['state' => 'failed', 'port' => 8123, 'stale' => true])
		->and(json_decode(File::get("{$this->root}/.winux/run/shop/status.json"), true)['stale'])->toBeTrue()
		->and(File::get("{$this->root}/.winux/run/shop/down.html"))->toContain('The previous build is still serving requests')
		->and(Artisan::call('site:status', ['name' => 'shop']))->toBe(1)
		->and(Artisan::output())->toContain('shop: failed')->toContain('The previous build is still serving requests.');

	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 10]))->toBe(1)
		->and(Artisan::output())->toContain('shop: failed')
		->toContain('The previous build is still serving requests.')
		->toContain("Error:\n# app/routes\nroutes/web.go:20:17: undefined: undefinedThing");

	// A fixed build that runs again isn't stale
	$process->writeStatus('running', port: 8123);
	expect($process->savedStatus()['stale'])->toBeFalse();
});

it('--wait exits 1 at the timeout', function (string $state, bool $up) {
	$process = installedShop();
	$process->writeStatus($state, port: 8123);
	HttpCheck::fake(fn () => $up);

	$started = microtime(true);
	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 0.2]))->toBe(1)
		->and(Artisan::output())->toContain('Gave up waiting after 0.2s')
		->and(microtime(true) - $started)->toBeLessThan(2);
})->with([
	'still building' => ['building', true],
	'running but /up not answering' => ['running', false],
]);

it('--wait exits 1 straight away when the app server is stopped', function () {
	installedShop();
	fakeSiteProcesses(['unit' => 'inactive']);

	expect(Artisan::call('site:status', ['name' => 'shop', '--wait' => true, '--timeout' => 60]))->toBe(1)
		->and(Artisan::output())->toContain('shop: stopped')->toContain('winux site:start shop');
});
#endregion
