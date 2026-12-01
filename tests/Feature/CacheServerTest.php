<?php

use App\Classes\Platform;
use App\Classes\Settings;
use App\Enums\ServiceType;
use App\Services\CacheServer;
use App\Services\Postgres;
use App\Services\Redis;
use App\Services\Valkey;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

/**
 * Fakes every process. $state['active'] lists the units that are running (and enabled); disabling one
 * stops it and `enable --now` starts it. $state['candidate'] is what apt-cache policy offers for Valkey.
 */
function fakeCacheProcesses(array $state = []): void
{
	$state += ['active' => [], 'candidate' => '7.2.4+dfsg1-1ubuntu1'];

	Process::fake(function (PendingProcess $process) use (&$state) {
		$command = (array) $process->command;

		if (($command[0] ?? null) === 'systemctl' && in_array($command[1] ?? null, ['is-active', 'is-enabled'], true)) {
			return Process::result(exitCode: in_array(end($command), $state['active'], true) ? 0 : 3);
		}

		if (array_slice($command, 0, 4) === ['sudo', 'systemctl', 'disable', '--now']) {
			$state['active'] = array_values(array_diff($state['active'], [end($command)]));
		}

		if (array_slice($command, 0, 4) === ['sudo', 'systemctl', 'enable', '--now']) {
			$state['active'][] = end($command);
		}

		if ($command === ['apt-cache', 'policy', 'valkey-server']) {
			return Process::result("valkey-server:\n  Installed: (none)\n  Candidate: {$state['candidate']}\n");
		}

		if (($command[0] ?? null) === 'dpkg-query') {
			return Process::result('install ok installed');
		}

		return Process::result();
	});
}

$disabled = fn (string $unit) => fn ($process) => $process->command === ['sudo', 'systemctl', 'disable', '--now', $unit];
$installed = fn (string $package) => fn ($process) => array_slice((array) $process->command, 2) === ['apt-get', 'install', '-y', $package];

beforeEach(function () {
	$this->root = winuxSandbox(['8.4']);
	Platform::fakeEnvironment(wsl: false, systemd: true);
	Postgres::flushClusterCache();
});

afterEach(function () {
	Postgres::flushClusterCache();
});

it('defaults to Redis', function () {
	expect(CacheServer::chosen())->toBe('redis')
		->and(CacheServer::make())->toBeInstanceOf(Redis::class)
		->and(ServiceType::defaultStack())->toContain(ServiceType::REDIS)->not->toContain(ServiceType::VALKEY);
});

it('replaces Redis with Valkey, and remembers it', function () use ($disabled, $installed) {
	fakeCacheProcesses(['active' => ['redis-server']]);

	expect(Artisan::call('service:install', ['service' => 'valkey', '--no-interaction' => true]))->toBe(0);

	Process::assertRan($disabled('redis-server'));
	Process::assertRan($installed('valkey-server'));
	Process::assertRan(fn ($process) => $process->command === ['sudo', 'systemctl', 'enable', '--now', 'valkey-server']);
	expect(Settings::get('cache.server'))->toBe('valkey')
		->and(CacheServer::make())->toBeInstanceOf(Valkey::class)
		->and(ServiceType::defaultStack())->toContain(ServiceType::VALKEY)->not->toContain(ServiceType::REDIS);
});

it('asks before stopping Redis, and installs nothing when you say no', function () use ($disabled, $installed) {
	fakeCacheProcesses(['active' => ['redis-server']]);

	$this->artisan('service:install', ['service' => 'valkey'])
		->expectsConfirmation('Stop and disable Redis?', 'no')
		->assertFailed();

	Process::assertNotRan($disabled('redis-server'));
	Process::assertNotRan($installed('valkey-server'));
	expect(Settings::get('cache.server'))->toBeNull();
});

it('switches back to Redis', function () use ($disabled, $installed) {
	Settings::set('cache.server', 'valkey');
	fakeCacheProcesses(['active' => ['valkey-server']]);

	$this->artisan('service:install', ['service' => 'redis'])
		->expectsConfirmation('Stop and disable Valkey?', 'yes')
		->assertSuccessful();

	Process::assertRan($disabled('valkey-server'));
	Process::assertRan($installed('redis-server'));
	expect(Settings::get('cache.server'))->toBe('redis');
});

it('installs Redis as before when Valkey is not around', function () use ($disabled) {
	fakeCacheProcesses();

	expect(Redis::make()->install())->toBeTrue();

	Process::assertNotRan($disabled('valkey-server'));
	expect(Settings::get('cache.server'))->toBeNull();
});

it('refuses Valkey where the distro does not have it', function () use ($disabled, $installed) {
	fakeCacheProcesses(['active' => ['redis-server'], 'candidate' => '(none)']);

	expect(Valkey::make()->install())->toBeFalse();

	Process::assertNotRan($disabled('redis-server'));
	Process::assertNotRan($installed('valkey-server'));
});

it('starts and stops only the chosen cache server with the whole stack', function (string $command) {
	Settings::set('cache.server', 'valkey');
	fakeCacheProcesses();

	Artisan::call("service:$command");

	Process::assertRan(fn ($process) => $process->command === ['sudo', 'systemctl', $command, 'valkey-server']);
	Process::assertNotRan(fn ($process) => in_array('redis-server', (array) $process->command, true));
})->with(['start', 'stop', 'restart']);

it('accepts either cache server running in doctor', function (?string $chosen, array $active, string $details) {
	if ($chosen) {
		Settings::set('cache.server', $chosen);
	}
	fakeCacheProcesses(['active' => $active]);

	Artisan::call('doctor');

	expect(Artisan::output())->toMatch("/Cache server\s+│\s+✓\s+│\s+$details/u");
})->with([
	'redis' => [null, ['redis-server'], 'Redis running'],
	'valkey chosen' => ['valkey', ['valkey-server'], 'Valkey running'],
	'valkey instead' => [null, ['valkey-server'], 'Valkey running'],
]);

it('tells you to start the chosen cache server when neither runs', function () {
	Settings::set('cache.server', 'valkey');
	fakeCacheProcesses();

	Artisan::call('doctor');

	expect(Artisan::output())->toContain('Valkey stopped')->toContain('Cache server: Run `winux service:install valkey`.');
});
