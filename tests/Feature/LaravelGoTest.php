<?php

use App\Classes\EnvFile;
use App\Classes\LaravelGo;
use App\Classes\Scaffold;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/** Fakes `laravel new <name> --go` creating the app in its working directory; $error makes it fail with that output */
function fakeLaravelGoNew(?string $error = null): void
{
	Process::fake(function (PendingProcess $process) use ($error) {
		$command = (array) $process->command;
		if (($command[1] ?? null) === 'new') {
			if ($error !== null) {
				return Process::result(errorOutput: $error, exitCode: 1);
			}
			laravelGoApp("{$process->path}/{$command[2]}");
		}

		return Process::result();
	});
}

function freshGoApp(string $root): string
{
	$path = "$root/sites/blog";
	laravelGoApp($path);

	return $path;
}

beforeEach(function () {
	$this->root = winuxSandbox();
	$this->sites = "{$this->root}/sites";
	File::ensureDirectoryExists($this->sites);
});

describe('create', function () {
	it('creates the app in a staging directory and moves it into place', function () {
		fakeLaravelGoNew();
		$go = "{$this->root}/go/bin";
		fakeExecutable("$go/laravel");

		expect(LaravelGo::create('blog', $this->sites, [$go, '/opt/node/bin']))->toBeTrue();

		Process::assertRan(fn ($process) => (array) $process->command === ["$go/laravel", 'new', 'blog', '--go']
			&& preg_match('#/sites/\.winux-staging-[0-9a-f]{8}$#', $process->path)
			&& str_starts_with($process->environment['PATH'], "$go:/opt/node/bin:"));

		expect(LaravelGo::isApp("{$this->sites}/blog"))->toBeTrue()
			->and(Scaffold::entries($this->sites))->toBe(['blog'])
			->and(Scaffold::recorded("{$this->sites}/blog"))->toBeNull();
	});

	it('falls back to laravel on PATH when no given directory has it', function () {
		fakeLaravelGoNew();

		expect(LaravelGo::create('blog', $this->sites))->toBeTrue();
		Process::assertRan(fn ($process) => (array) $process->command === ['laravel', 'new', 'blog', '--go']);
	});

	it('replaces an empty target directory', function () {
		fakeLaravelGoNew();
		File::ensureDirectoryExists("{$this->sites}/blog");

		expect(LaravelGo::create('blog', $this->sites))->toBeTrue()
			->and(LaravelGo::isApp("{$this->sites}/blog"))->toBeTrue()
			->and(Scaffold::entries($this->sites))->toBe(['blog']);
	});

	it('adds the app around docs and a README, keeping them and recording what it added', function () {
		fakeLaravelGoNew();
		$project = "{$this->sites}/blog";
		File::ensureDirectoryExists("$project/docs");
		File::put("$project/docs/plan.md", "# Plan\n");
		File::put("$project/README.md", "# Blog\n");
		File::put("$project/.gitignore", ".DS_Store\n");

		$output = captureOutput(fn () => expect(LaravelGo::create('blog', $this->sites))->toBeTrue());

		expect($output)->toContain('Kept your README.md, .gitignore')->toContain("Laravel for Go's ignore rules")
			->and(File::get("$project/README.md"))->toBe("# Blog\n")
			->and(File::get("$project/.gitignore"))->toStartWith(".DS_Store\n\n# Added with the Laravel app\n")->toContain('/node_modules')
			->and(LaravelGo::isApp($project))->toBeTrue();

		$record = Scaffold::recorded($project);
		expect($record['existing'])->toEqualCanonicalizing(['docs', 'README.md', '.gitignore'])
			->and($record['added'])->toContain('go.mod', 'bootstrap', 'AGENTS.md', '.env')
			->and($record['added'])->not->toContain('README.md', 'docs');

		expect(Scaffold::remove($project))->toBe([])
			->and(Scaffold::entries($project))->toEqualCanonicalizing(['docs', 'README.md', '.gitignore']);
	});

	it('stops before changing anything when existing files clash with the app', function () {
		fakeLaravelGoNew();
		$project = "{$this->sites}/blog";
		File::ensureDirectoryExists("$project/bootstrap");
		File::put("$project/bootstrap/app.go", 'mine');

		$output = captureOutput(fn () => expect(LaravelGo::create('blog', $this->sites))->toBeFalse());

		expect($output)->toContain('already has bootstrap, which the Laravel for Go app also needs')
			->and(File::get("$project/bootstrap/app.go"))->toBe('mine')
			->and(Scaffold::entries($this->sites))->toBe(['blog']);
	});

	it('reports a failed `laravel new` with a hint and cleans up the staging directory', function (string $error, string $hint) {
		fakeLaravelGoNew($error);

		$output = captureOutput(fn () => expect(LaravelGo::create('blog', $this->sites))->toBeFalse());

		expect($output)->toContain('Failed to create the Laravel for Go app')->toContain($hint)
			->and(Scaffold::entries($this->sites))->toBe([]);
	})->with([
		'no npm' => ["`npm` isn't installed; install Node.js from https://nodejs.org", 'needs Go 1.27+ (go) and Node.js (npm)'],
		'no go' => ["`go` isn't installed; install Go from https://go.dev", 'needs Go 1.27+ (go) and Node.js (npm)'],
		'old CLI' => ["error: unexpected argument '--go' found", 'curl -fsSL https://laravel.com/install.sh | sh'],
	]);

	it('refuses a missing parent directory or a file in the way', function () {
		fakeLaravelGoNew();
		File::put("{$this->sites}/blog", 'a file');

		captureOutput(function () {
			expect(LaravelGo::create('blog', "{$this->root}/nowhere"))->toBeFalse()
				->and(LaravelGo::create('blog', $this->sites))->toBeFalse();
		});

		Process::assertNothingRan();
	});
});

it('recognises a Laravel for Go app by its go.mod', function () {
	$path = freshGoApp($this->root);
	File::ensureDirectoryExists("{$this->root}/single");
	File::put("{$this->root}/single/go.mod", "module app\n\ngo 1.27\n\nrequire go.laravel.com v0.2.0\n");
	File::ensureDirectoryExists("{$this->root}/other");
	File::put("{$this->root}/other/go.mod", "module go.laravel.com\n\nrequire github.com/google/uuid v1.6.0\n");

	expect(LaravelGo::isApp($path))->toBeTrue()
		->and(LaravelGo::isApp("{$this->root}/single"))->toBeTrue()
		->and(LaravelGo::isApp("{$this->root}/other"))->toBeFalse()
		->and(LaravelGo::isApp("{$this->root}/missing"))->toBeFalse();
});

it('builds a percent-encoded postgres URL', function () {
	expect(LaravelGo::postgresUrl('blog', 'p@ss/w:rd$ #', 'blog', 5433))->toBe('postgres://blog:p%40ss%2Fw%3Ard%24%20%23@127.0.0.1:5433/blog');
});

it('offers PostgreSQL or SQLite, and a database, Redis or Valkey cache', function () {
	expect(LaravelGo::databaseChoices())->toBe(['postgres' => 'PostgreSQL', 'sqlite' => 'SQLite'])
		->and(LaravelGo::cacheChoices())->toBe(['database' => 'Database', 'redis' => 'Redis', 'valkey' => 'Valkey']);
});

describe('configure', function () {
	it('configures every database and cache combination, the same way twice', function (string $database, string $cache) {
		Process::fake();
		$path = freshGoApp($this->root);
		$url = LaravelGo::postgresUrl('blog', 'pa$s word', 'blog', 5433);
		$options = ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => $database, 'databaseUrl' => $url, 'cache' => $cache, 'pathDirs' => ['/opt/go/bin']];

		captureOutput(fn () => expect(LaravelGo::configure($path, $options))->toBeTrue());
		$files = fn () => [File::get("$path/.env"), File::get("$path/bootstrap/app.go")];
		$first = $files();

		expect(LaravelGo::configure($path, $options))->toBeTrue()
			->and($files())->toBe($first);

		$env = EnvFile::load("$path/.env");
		$store = $cache === 'database' ? 'database' : 'redis';
		expect($env->get('APP_URL'))->toBe('https://blog.local.winux.io')
			->and($env->get('APP_ENV'))->toBe('local')
			->and($env->get('SERVER_PORT'))->toBe('8123')
			->and($env->get('CACHE_STORE'))->toBe($store)
			->and($env->get('SESSION_DRIVER'))->toBe($store)
			->and($env->get('QUEUE_CONNECTION'))->toBe('database')
			->and($env->get('REDIS_URL'))->toBe('redis://127.0.0.1:6379')
			->and($env->has('DB_CONNECTION'))->toBeFalse()
			->and($env->get('APP_KEY'))->toBe('base64:dGVzdC1maXh0dXJlLWtleS1ub3QtYS1zZWNyZXQtMDA=');

		$app = $first[1];
		if ($database === 'sqlite') {
			expect($env->get('DATABASE_URL'))->toBe('sqlite:storage/database.sqlite')
				->and(LaravelGo::usesSqlite($path))->toBeTrue()
				->and(is_file("$path/storage/database.sqlite"))->toBeTrue()
				->and($app)->toContain("\t\"go.laravel.com/db/sqlite\"\n")->toContain('[]db.Driver{sqlite.Driver}')->not->toContain('postgres');
			// go mod tidy only when the driver changed: once
			Process::assertRanTimes(fn ($process) => (array) $process->command === ['go', 'mod', 'tidy']
				&& $process->path === $path
				&& str_starts_with($process->environment['PATH'], '/opt/go/bin:'), 1);
		} else {
			expect($env->get('DATABASE_URL'))->toBe($url)
				->and(LaravelGo::usesSqlite($path))->toBeFalse()
				->and(is_file("$path/storage/database.sqlite"))->toBeFalse()
				->and($app)->toContain("\t\"go.laravel.com/db/postgres\"\n")->toContain('[]db.Driver{postgres.Driver}');
			Process::assertNothingRan();
		}

		expect($app)->toContain("\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n\t\t\tm.Proxies = []string{\"127.0.0.1/32\"}\n\t\t\tm.Web.Append(");
	})->with(['postgres', 'sqlite'])->with(['database', 'redis', 'valkey']);

	it('only changes the lines it sets', function () {
		$path = freshGoApp($this->root);
		$original = File::get("$path/.env");

		LaravelGo::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => 'postgres', 'databaseUrl' => 'postgres://blog:pw@127.0.0.1:5433/blog', 'cache' => 'redis']);

		$expected = str_replace(
			['APP_URL=http://localhost:8000', 'DATABASE_URL=postgres://postgres@127.0.0.1/laravel', 'SESSION_DRIVER=database', 'CACHE_STORE=database'],
			['APP_URL=https://blog.local.winux.io', 'DATABASE_URL=postgres://blog:pw@127.0.0.1:5433/blog', 'SESSION_DRIVER=redis', 'CACHE_STORE=redis'],
			$original
		) . "SERVER_PORT=8123\n";
		expect(File::get("$path/.env"))->toBe($expected);
	});

	it('switches between SQLite and PostgreSQL', function () {
		Process::fake();
		$path = freshGoApp($this->root);
		$options = ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'cache' => 'database'];

		captureOutput(function () use ($path, $options) {
			LaravelGo::configure($path, $options + ['database' => 'sqlite']);
			LaravelGo::configure($path, $options + ['database' => 'postgres', 'databaseUrl' => 'postgres://blog@127.0.0.1:5433/blog']);
		});

		expect(File::get("$path/bootstrap/app.go"))->toBe(str_replace(
			"\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n",
			"\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n\t\t\tm.Proxies = []string{\"127.0.0.1/32\"}\n",
			File::get(__DIR__ . '/../Fixtures/laravel-go/bootstrap/app.go')
		))
			->and(EnvFile::load("$path/.env")->get('DATABASE_URL'))->toBe('postgres://blog@127.0.0.1:5433/blog');
		Process::assertRanTimes(fn ($process) => (array) $process->command === ['go', 'mod', 'tidy'], 2);
	});

	it('reports a failed go mod tidy', function () {
		Process::fake(['*' => Process::result(errorOutput: 'no network', exitCode: 1)]);
		$path = freshGoApp($this->root);

		$output = captureOutput(fn () => expect(LaravelGo::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => 'sqlite']))->toBeFalse());

		expect($output)->toContain('`go mod tidy` failed');
	});

	it('refuses missing or unknown options without touching the app', function (array $options, string $message) {
		$path = freshGoApp($this->root);
		$before = File::get("$path/.env");

		$output = captureOutput(fn () => expect(LaravelGo::configure($path, $options + ['url' => 'https://blog.local.winux.io', 'port' => 8123]))->toBeFalse());

		expect($output)->toContain($message)
			->and(File::get("$path/.env"))->toBe($before);
	})->with([
		'no postgres URL' => [['database' => 'postgres'], 'PostgreSQL connection URL'],
		'unknown database' => [['database' => 'mysql'], "Unknown database 'mysql' for Laravel for Go"],
		'unknown cache' => [['database' => 'sqlite', 'cache' => 'memcached'], "Unknown cache 'memcached'"],
	]);

	it('says what to change when bootstrap/app.go has no database driver', function () {
		Process::fake();
		$path = freshGoApp($this->root);
		File::put("$path/bootstrap/app.go", "package bootstrap\n");

		$output = captureOutput(fn () => expect(LaravelGo::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => 'sqlite']))->toBeFalse());

		expect($output)->toContain('"go.laravel.com/db/sqlite"')->toContain('sqlite.Driver')->toContain('go mod tidy');
		Process::assertNothingRan();
	});
});

describe('trustLocalProxy', function () {
	it('adds the trusted proxy once, as the first statement of Middleware', function () {
		$path = freshGoApp($this->root);

		expect(LaravelGo::trustLocalProxy($path))->toBeTrue();
		$once = File::get("$path/bootstrap/app.go");
		expect(LaravelGo::trustLocalProxy($path))->toBeTrue()
			->and(File::get("$path/bootstrap/app.go"))->toBe($once)
			->and(substr_count($once, '.Proxies'))->toBe(1);
	});

	it('uses the middleware variable the app names', function () {
		$path = freshGoApp($this->root);
		File::put("$path/bootstrap/app.go", str_replace(['func(m *laravel', 'm.Web'], ['func(mw *laravel', 'mw.Web'], File::get("$path/bootstrap/app.go")));

		LaravelGo::trustLocalProxy($path);

		expect(File::get("$path/bootstrap/app.go"))->toContain("cfg *config.Config) {\n\t\t\tmw.Proxies = []string{\"127.0.0.1/32\"}\n");
	});

	it('says which line to add when app.go has no Middleware func', function () {
		$path = freshGoApp($this->root);
		File::put("$path/bootstrap/app.go", "package bootstrap\n");

		$output = captureOutput(fn () => expect(LaravelGo::trustLocalProxy($path))->toBeFalse());

		expect($output)->toContain('m.Proxies = []string{"127.0.0.1/32"}')->toContain('bootstrap/app.go')
			->and(File::get("$path/bootstrap/app.go"))->toBe("package bootstrap\n");
	});

	it('leaves an app that already trusts proxies alone', function () {
		$path = freshGoApp($this->root);
		$contents = str_replace("\t\t\tm.Web.Append(auth", "\t\t\tm.Proxies = []string{\"10.0.0.0/8\"}\n\t\t\tm.Web.Append(auth", File::get("$path/bootstrap/app.go"));
		File::put("$path/bootstrap/app.go", $contents);

		expect(LaravelGo::trustLocalProxy($path))->toBeTrue()
			->and(File::get("$path/bootstrap/app.go"))->toBe($contents);
	});
});

describe('addAgentGuide', function () {
	it('appends the winux section to AGENTS.md once, leaving a CLAUDE.md that imports it', function () {
		$path = freshGoApp($this->root);
		$agents = File::get("$path/AGENTS.md");

		expect(LaravelGo::addAgentGuide($path, 'blog', 'blog.local.winux.io'))->toBeTrue()
			->and(LaravelGo::addAgentGuide($path, 'blog', 'blog.local.winux.io'))->toBeTrue();

		$updated = File::get("$path/AGENTS.md");
		expect($updated)->toBe($agents . "\n" . LaravelGo::agentGuide('blog', 'blog.local.winux.io'))
			->and(substr_count($updated, '## Local development (winux)'))->toBe(1)
			->and($updated)->toContain('https://blog.local.winux.io')->toContain('`winux site:status blog --wait`')
			->toContain('`winux site:logs blog`')->toContain('`winux site:restart blog`')->toContain('`go build ./...`')
			->toContain('the previous build keeps serving')->toContain("Don't run `laravel dev`")->not->toContain('cargo')
			->and(File::get("$path/CLAUDE.md"))->toBe("@AGENTS.md\n");
	});

	it('adds the section to a CLAUDE.md with its own content too', function () {
		$path = freshGoApp($this->root);
		File::put("$path/CLAUDE.md", "# Notes\nBe nice.");

		LaravelGo::addAgentGuide($path, 'blog', 'blog.local.winux.io');

		expect(File::get("$path/CLAUDE.md"))->toBe("# Notes\nBe nice.\n\n" . LaravelGo::agentGuide('blog', 'blog.local.winux.io'));
	});
});

describe('migrate', function () {
	it('runs laravel migrate in the app, creating the SQLite file first', function () {
		Process::fake();
		$path = freshGoApp($this->root);
		EnvFile::load("$path/.env")->set('DATABASE_URL', 'sqlite:storage/database.sqlite')->save();

		captureOutput(fn () => expect(LaravelGo::migrate($path, ['/opt/go/bin']))->toBeTrue());

		Process::assertRan(fn ($process) => (array) $process->command === ['laravel', 'migrate', '--no-interaction']
			&& $process->path === $path
			&& str_starts_with($process->environment['PATH'], '/opt/go/bin:'));
		expect(is_file("$path/storage/database.sqlite"))->toBeTrue();
	});

	it('reports failed migrations', function () {
		Process::fake(['*' => Process::result(errorOutput: 'connection refused', exitCode: 1)]);
		$path = freshGoApp($this->root);

		$output = captureOutput(fn () => expect(LaravelGo::migrate($path))->toBeFalse());

		expect($output)->toContain('The migrations failed')
			->and(is_file("$path/storage/database.sqlite"))->toBeFalse();
	});
});

describe('when a download fails on the network', function () {
	$dropped = "go: go.laravel.com imports\n\tgolang.org/x/net/http2: golang.org/x/net@v0.62.0: read \"https://proxy.golang.org/golang.org/x/net/@v/v0.62.0.zip\": stream error: stream ID 105; INTERNAL_ERROR; received from peer";

	beforeEach(fn () => config(['winux.apps.retry_delay' => 0]));

	it('runs `laravel new` again, and creates the app once a try gets through', function () use ($dropped) {
		$tries = 0;
		Process::fake(function (PendingProcess $process) use (&$tries, $dropped) {
			$command = (array) $process->command;
			if (($command[1] ?? null) === 'new' && ++$tries === 1) {
				File::ensureDirectoryExists("{$process->path}/{$command[2]}");  // a half-made app is cleared before the next try
				return Process::result(errorOutput: $dropped, exitCode: 1);
			}
			if (($command[1] ?? null) === 'new') {
				laravelGoApp("{$process->path}/{$command[2]}");
			}
			return Process::result();
		});

		$output = captureOutput(fn () => expect(LaravelGo::create('blog', $this->sites))->toBeTrue());

		expect($tries)->toBe(2)
			->and($output)->toContain('trying again (attempt 2 of 3)')
			->and(is_file("{$this->sites}/blog/go.mod"))->toBeTrue();
	});

	it('gives up after three tries, saying it was the network', function () use ($dropped) {
		fakeLaravelGoNew($dropped);

		$output = captureOutput(fn () => expect(LaravelGo::create('blog', $this->sites))->toBeFalse());

		Process::assertRanTimes(fn ($process) => (((array) $process->command)[1] ?? null) === 'new', 3);
		expect($output)->toContain('A download kept failing on the network')
			->and(glob("{$this->sites}/.winux-staging-*"))->toBe([]);
	});

	it("doesn't retry a failure another try won't fix", function () {
		fakeLaravelGoNew("error: unexpected argument '--go' found");

		captureOutput(fn () => LaravelGo::create('blog', $this->sites));

		Process::assertRanTimes(fn ($process) => (((array) $process->command)[1] ?? null) === 'new', 1);
	});
});
