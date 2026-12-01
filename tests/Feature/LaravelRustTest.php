<?php

use App\Classes\EnvFile;
use App\Classes\LaravelRust;
use App\Classes\Scaffold;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Lays out a fresh Laravel for Rust app in $path: the fixture files, plus the rest of LISTING.txt as
 * empty files (names with an extension) or directories.
 */
function laravelRustApp(string $path): void
{
	$fixtures = __DIR__ . '/../Fixtures/laravel-rust';
	File::copyDirectory($fixtures, $path);
	@unlink("$path/LISTING.txt");

	foreach (file("$fixtures/LISTING.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $name) {
		if (!file_exists("$path/$name")) {
			str_contains(ltrim($name, '.'), '.') ? File::put("$path/$name", '') : File::ensureDirectoryExists("$path/$name");
		}
	}
}

/** Fakes `laravel new <name> --rust` creating the app in its working directory; $fail makes it fail instead */
function fakeLaravelNew(bool $fail = false): void
{
	Process::fake(function (PendingProcess $process) use ($fail) {
		$command = (array) $process->command;
		if (($command[1] ?? null) === 'new') {
			if ($fail) {
				return Process::result(errorOutput: "`npm` isn't installed; install Node.js from https://nodejs.org", exitCode: 1);
			}
			laravelRustApp("{$process->path}/{$command[2]}");
		}

		return Process::result();
	});
}

function freshApp(string $root): string
{
	$path = "$root/sites/blog";
	laravelRustApp($path);

	return $path;
}

beforeEach(function () {
	$this->root = winuxSandbox();
	$this->sites = "{$this->root}/sites";
	File::ensureDirectoryExists($this->sites);
});

describe('create', function () {
	it('creates the app in a staging directory and moves it into place', function () {
		fakeLaravelNew();
		$cargo = "{$this->root}/cargo/bin";
		File::ensureDirectoryExists($cargo);
		File::put("$cargo/laravel", '');
		chmod("$cargo/laravel", 0755);

		expect(LaravelRust::create('blog', $this->sites, [$cargo, '/opt/node/bin']))->toBeTrue();

		Process::assertRan(fn ($process) => (array) $process->command === ["$cargo/laravel", 'new', 'blog', '--rust']
			&& preg_match('#/sites/\.winux-staging-[0-9a-f]{8}$#', $process->path)
			&& str_starts_with($process->environment['PATH'], "$cargo:/opt/node/bin:"));

		expect(LaravelRust::isApp("{$this->sites}/blog"))->toBeTrue()
			->and(Scaffold::entries($this->sites))->toBe(['blog'])
			->and(Scaffold::recorded("{$this->sites}/blog"))->toBeNull();
	});

	it('falls back to laravel on PATH when no given directory has it', function () {
		fakeLaravelNew();

		expect(LaravelRust::create('blog', $this->sites))->toBeTrue();
		Process::assertRan(fn ($process) => (array) $process->command === ['laravel', 'new', 'blog', '--rust']);
	});

	it('replaces an empty target directory', function () {
		fakeLaravelNew();
		File::ensureDirectoryExists("{$this->sites}/blog");

		expect(LaravelRust::create('blog', $this->sites))->toBeTrue()
			->and(LaravelRust::isApp("{$this->sites}/blog"))->toBeTrue()
			->and(Scaffold::entries($this->sites))->toBe(['blog'])
			->and(Scaffold::recorded("{$this->sites}/blog"))->toBeNull();
	});

	it('adds the app around docs and a README, keeping them and recording what it added', function () {
		fakeLaravelNew();
		$project = "{$this->sites}/blog";
		File::ensureDirectoryExists("$project/docs");
		File::put("$project/docs/plan.md", "# Plan\n");
		File::put("$project/README.md", "# Blog\n");
		File::put("$project/.gitignore", ".DS_Store\n");

		$output = captureOutput(fn () => expect(LaravelRust::create('blog', $this->sites))->toBeTrue());

		expect($output)->toContain('Kept your README.md, .gitignore')->toContain("Laravel for Rust's ignore rules")
			->and(File::get("$project/README.md"))->toBe("# Blog\n")
			->and(File::get("$project/docs/plan.md"))->toBe("# Plan\n")
			->and(File::get("$project/.gitignore"))->toStartWith(".DS_Store\n\n# Added with the Laravel app\n")->toContain('/target')
			->and(LaravelRust::isApp($project))->toBeTrue()
			->and(Scaffold::entries($this->sites))->toBe(['blog']);

		$record = Scaffold::recorded($project);
		expect($record['existing'])->toEqualCanonicalizing(['docs', 'README.md', '.gitignore'])
			->and($record['added'])->toContain('Cargo.toml', 'src', 'target', 'AGENTS.md', '.env')
			->and($record['added'])->not->toContain('README.md', 'docs');

		// project:delete --delete-files takes the app back out, leaving your files
		expect(Scaffold::remove($project))->toBe([])
			->and(Scaffold::entries($project))->toEqualCanonicalizing(['docs', 'README.md', '.gitignore'])
			->and(File::get("$project/.gitignore"))->toBe(".DS_Store\n");
	});

	it('stops before changing anything when existing files clash with the app', function () {
		fakeLaravelNew();
		$project = "{$this->sites}/blog";
		File::ensureDirectoryExists("$project/src");
		File::put("$project/src/main.rs", 'mine');

		$output = captureOutput(fn () => expect(LaravelRust::create('blog', $this->sites))->toBeFalse());

		expect($output)->toContain('already has src, which the Laravel for Rust app also needs')
			->and(Scaffold::entries($project))->toBe(['src'])
			->and(File::get("$project/src/main.rs"))->toBe('mine')
			->and(Scaffold::entries($this->sites))->toBe(['blog'])
			->and(Scaffold::recorded($project))->toBeNull();
	});

	it('reports a failed `laravel new` and cleans up the staging directory', function () {
		fakeLaravelNew(fail: true);

		$output = captureOutput(fn () => expect(LaravelRust::create('blog', $this->sites))->toBeFalse());

		expect($output)->toContain('Failed to create the Laravel for Rust app')->toContain('needs Rust (cargo) and Node.js (npm)')
			->and(Scaffold::entries($this->sites))->toBe([]);
	});

	it('refuses a missing parent directory or a file in the way', function () {
		fakeLaravelNew();
		File::put("{$this->sites}/blog", 'a file');

		captureOutput(function () {
			expect(LaravelRust::create('blog', "{$this->root}/nowhere"))->toBeFalse()
				->and(LaravelRust::create('blog', $this->sites))->toBeFalse();
		});

		Process::assertNothingRan();
		expect(Scaffold::entries($this->sites))->toBe(['blog']);
	});
});

it('recognises a Laravel for Rust app by its Cargo.toml', function () {
	$path = freshApp($this->root);
	File::ensureDirectoryExists("{$this->root}/other");
	File::put("{$this->root}/other/Cargo.toml", "[dependencies]\naxum = \"0.8\"\n");

	expect(LaravelRust::isApp($path))->toBeTrue()
		->and(LaravelRust::isApp("{$this->root}/other"))->toBeFalse()
		->and(LaravelRust::isApp("{$this->root}/missing"))->toBeFalse();
});

it('builds a percent-encoded postgres URL', function () {
	expect(LaravelRust::postgresUrl('blog', 'p@ss/w:rd$ #', 'blog', 5433))->toBe('postgres://blog:p%40ss%2Fw%3Ard%24%20%23@127.0.0.1:5433/blog')
		->and(LaravelRust::postgresUrl('blog', '', 'blog'))->toBe('postgres://blog@127.0.0.1:5432/blog');
});

it('offers PostgreSQL or SQLite, and a database, Redis or Valkey cache', function () {
	expect(LaravelRust::databaseChoices())->toBe(['postgres' => 'PostgreSQL', 'sqlite' => 'SQLite'])
		->and(LaravelRust::cacheChoices())->toBe(['database' => 'Database', 'redis' => 'Redis', 'valkey' => 'Valkey']);
});

describe('configure', function () {
	it('configures every database and cache combination, the same way twice', function (string $database, string $cache) {
		$path = freshApp($this->root);
		$url = LaravelRust::postgresUrl('blog', 'pa$s word', 'blog', 5433);
		$options = ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => $database, 'databaseUrl' => $url, 'cache' => $cache];

		expect(LaravelRust::configure($path, $options))->toBeTrue();
		$files = fn () => [File::get("$path/.env"), File::get("$path/Cargo.toml"), File::get("$path/src/app.rs")];
		$first = $files();

		expect(LaravelRust::configure($path, $options))->toBeTrue()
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
			->and($env->get('APP_KEY'))->toBe('base64:dGVzdC1maXh0dXJlLWtleS1ub3QtYS1zZWNyZXQtMDA=')
			->and($first[0])->toContain("VITE_REVERB_APP_KEY=\"\${REVERB_APP_KEY}\"\n")->toContain("MAIL_FROM_NAME=\"\${APP_NAME}\"\n");

		$cargo = $first[1];
		if ($database === 'sqlite') {
			expect($env->get('DB_CONNECTION'))->toBe('sqlite')
				->and($env->get('DATABASE_URL'))->toBe('sqlite:database/database.sqlite')
				->and(is_file("$path/database/database.sqlite"))->toBeTrue()
				->and($cargo)->toContain('features = ["database-sqlite", "redis", "sqs"]')->not->toContain('database-postgres');
		} else {
			expect($env->get('DB_CONNECTION'))->toBe('postgres')
				->and($env->get('DATABASE_URL'))->toBe($url)
				->and(is_file("$path/database/database.sqlite"))->toBeFalse()
				->and($cargo)->toContain('features = ["database-postgres", "redis", "sqs"]');
		}

		expect($first[2])->toContain("        .with_middleware(|middleware, _| {\n            middleware.trust_proxies([\"127.0.0.1/32\"]);\n            middleware.web(|web| {\n");
	})->with(['postgres', 'sqlite'])->with(['database', 'redis', 'valkey']);

	it('only changes the lines it sets', function () {
		$path = freshApp($this->root);
		$original = File::get("$path/.env");

		LaravelRust::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => 'postgres', 'databaseUrl' => 'postgres://blog:pw@127.0.0.1:5433/blog', 'cache' => 'redis']);

		$expected = str_replace(
			['APP_URL=http://localhost:8000', 'DATABASE_URL=postgres://postgres@127.0.0.1/laravel', 'SESSION_DRIVER=database', 'CACHE_STORE=database'],
			['APP_URL=https://blog.local.winux.io', 'DATABASE_URL=postgres://blog:pw@127.0.0.1:5433/blog', 'SESSION_DRIVER=redis', 'CACHE_STORE=redis'],
			$original
		) . "SERVER_PORT=8123\n";
		expect(File::get("$path/.env"))->toBe($expected);
	});

	it('quotes a postgres URL whose password has a dollar sign', function () {
		$path = freshApp($this->root);

		LaravelRust::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'databaseUrl' => 'postgres://blog:a$b@127.0.0.1/blog']);

		expect(File::get("$path/.env"))->toContain("DATABASE_URL='postgres://blog:a\$b@127.0.0.1/blog'\n");
	});

	it('switches between SQLite and PostgreSQL', function () {
		$path = freshApp($this->root);
		$options = ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'cache' => 'database'];

		LaravelRust::configure($path, $options + ['database' => 'sqlite']);
		LaravelRust::configure($path, $options + ['database' => 'postgres', 'databaseUrl' => 'postgres://blog@127.0.0.1:5433/blog']);

		expect(File::get("$path/Cargo.toml"))->toBe(File::get(__DIR__ . '/../Fixtures/laravel-rust/Cargo.toml'))
			->and(EnvFile::load("$path/.env")->get('DB_CONNECTION'))->toBe('postgres');
	});

	it('refuses missing or unknown options without touching the app', function (array $options, string $message) {
		$path = freshApp($this->root);
		$before = File::get("$path/.env");

		$output = captureOutput(fn () => expect(LaravelRust::configure($path, $options + ['url' => 'https://blog.local.winux.io', 'port' => 8123]))->toBeFalse());

		expect($output)->toContain($message)
			->and(File::get("$path/.env"))->toBe($before);
	})->with([
		'no postgres URL' => [['database' => 'postgres'], 'PostgreSQL connection URL'],
		'unknown database' => [['database' => 'mysql'], "Unknown database 'mysql'"],
		'unknown cache' => [['database' => 'sqlite', 'cache' => 'memcached'], "Unknown cache 'memcached'"],
	]);

	it('says what to change when Cargo.toml has no laravel-rust features list', function () {
		$path = freshApp($this->root);
		File::put("$path/Cargo.toml", "[dependencies.laravel-rust]\nversion = \"0.1\"\n");

		$output = captureOutput(fn () => expect(LaravelRust::configure($path, ['url' => 'https://blog.local.winux.io', 'port' => 8123, 'database' => 'sqlite']))->toBeFalse());

		expect($output)->toContain('add "database-sqlite" to laravel-rust\'s features');
	});
});

describe('trustLocalProxy', function () {
	it('adds the trusted proxy once, as the first statement of with_middleware', function () {
		$path = freshApp($this->root);

		expect(LaravelRust::trustLocalProxy($path))->toBeTrue();
		$once = File::get("$path/src/app.rs");
		expect(LaravelRust::trustLocalProxy($path))->toBeTrue()
			->and(File::get("$path/src/app.rs"))->toBe($once)
			->and(substr_count($once, 'trust_proxies'))->toBe(1)
			->and($once)->toBe(str_replace(
				".with_middleware(|middleware, _| {\n",
				".with_middleware(|middleware, _| {\n            middleware.trust_proxies([\"127.0.0.1/32\"]);\n",
				File::get(__DIR__ . '/../Fixtures/laravel-rust/src/app.rs')
			));
	});

	it('says which line to add when app.rs has no with_middleware closure', function () {
		$path = freshApp($this->root);
		File::put("$path/src/app.rs", "pub fn configure() -> ApplicationBuilder {\n    Application::configure()\n}\n");

		$output = captureOutput(fn () => expect(LaravelRust::trustLocalProxy($path))->toBeFalse());

		expect($output)->toContain('middleware.trust_proxies(["127.0.0.1/32"]);')->toContain('src/app.rs')
			->and(File::get("$path/src/app.rs"))->not->toContain('trust_proxies');
	});

	it('leaves an app that already trusts proxies alone', function () {
		$path = freshApp($this->root);
		$contents = str_replace('middleware.web(', "middleware.trust_proxies([\"10.0.0.0/8\"]);\n            middleware.web(", File::get("$path/src/app.rs"));
		File::put("$path/src/app.rs", $contents);

		expect(LaravelRust::trustLocalProxy($path))->toBeTrue()
			->and(File::get("$path/src/app.rs"))->toBe($contents);
	});
});

describe('addAgentGuide', function () {
	it('appends the winux section to AGENTS.md once, leaving a CLAUDE.md that imports it', function () {
		$path = freshApp($this->root);
		$agents = File::get("$path/AGENTS.md");

		expect(LaravelRust::addAgentGuide($path, 'blog', 'blog.local.winux.io'))->toBeTrue()
			->and(LaravelRust::addAgentGuide($path, 'blog', 'blog.local.winux.io'))->toBeTrue();

		$updated = File::get("$path/AGENTS.md");
		expect($updated)->toBe($agents . "\n" . LaravelRust::agentGuide('blog', 'blog.local.winux.io'))
			->and(substr_count($updated, '## Local development (winux)'))->toBe(1)
			->and($updated)->toContain('https://blog.local.winux.io')->toContain('`winux site:status blog --wait`')
			->toContain('`winux site:logs blog`')->toContain('`winux site:restart blog`')->toContain('`cargo check`')
			->toContain("Don't run `laravel dev`")->toContain("Don't run `cargo clean`")
			->and(File::get("$path/CLAUDE.md"))->toBe("@AGENTS.md\n");
	});

	it('adds the section to a CLAUDE.md with its own content too', function () {
		$path = freshApp($this->root);
		File::put("$path/CLAUDE.md", "# Notes\nBe nice.");

		LaravelRust::addAgentGuide($path, 'blog', 'blog.local.winux.io');
		LaravelRust::addAgentGuide($path, 'blog', 'blog.local.winux.io');

		expect(File::get("$path/CLAUDE.md"))->toBe("# Notes\nBe nice.\n\n" . LaravelRust::agentGuide('blog', 'blog.local.winux.io'));
	});

	it('writes AGENTS.md when the app has none', function () {
		$path = freshApp($this->root);
		unlink("$path/AGENTS.md");

		expect(LaravelRust::addAgentGuide($path, 'blog', 'blog.local.winux.io'))->toBeTrue()
			->and(File::get("$path/AGENTS.md"))->toBe(LaravelRust::agentGuide('blog', 'blog.local.winux.io'));
	});
});

describe('migrate', function () {
	it('runs laravel migrate in the app, creating the SQLite file first', function () {
		Process::fake();
		$path = freshApp($this->root);
		EnvFile::load("$path/.env")->set('DB_CONNECTION', 'sqlite')->save();

		captureOutput(fn () => expect(LaravelRust::migrate($path, ['/opt/cargo/bin']))->toBeTrue());

		Process::assertRan(fn ($process) => (array) $process->command === ['laravel', 'migrate', '--no-interaction']
			&& $process->path === $path
			&& str_starts_with($process->environment['PATH'], '/opt/cargo/bin:'));
		expect(is_file("$path/database/database.sqlite"))->toBeTrue();
	});

	it('reports failed migrations', function () {
		Process::fake(['*' => Process::result(errorOutput: 'connection refused', exitCode: 1)]);
		$path = freshApp($this->root);

		$output = captureOutput(fn () => expect(LaravelRust::migrate($path))->toBeFalse());

		expect($output)->toContain('The migrations failed')
			->and(is_file("$path/database/database.sqlite"))->toBeFalse();
	});
});
