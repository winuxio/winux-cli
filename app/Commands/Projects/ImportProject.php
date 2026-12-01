<?php

namespace App\Commands\Projects;

use App\Classes\Winux;
use App\Commands\Concerns\PreparesProject;
use App\Enums\Editors;
use App\Enums\Frameworks;
use LaravelZero\Framework\Commands\Command;

use function Laravel\Prompts\{alert, confirm, error, info, select, warning};

class ImportProject extends Command
{
	use PreparesProject;

	protected $signature = 'project:import
		{projectName? : The project to configure: a directory in the current one, a path, or . (the default) for the current directory}
		{--php= : PHP version (defaults to `winux php:default`)}
		{--pg= : Postgres version (defaults to the one matching DB_PORT in .env, then `winux postgres:default`)}
		{--domain=* : Extra domains the site should also answer to}
		{--migrate : Run migrations without asking (with --no-interaction they are skipped otherwise)}';

	protected $description = 'Configure nginx, SSL, a database, and .env for an existing project (reusing its database when .env already works)';

	public function handle(): int
	{
		$target = $this->resolveTarget($this->argument('projectName') ?? '.', mustExist: true);
		if (!$target) {
			return self::FAILURE;
		}

		Winux::SetupEnvironment();

		$project = $this->prepareProject(...$target);
		if (!$project) {
			return self::FAILURE;
		}

		if (!is_dir($project->path)) {
			error("No project directory at {$project->path}.");
			return self::FAILURE;
		}

		// .env is configured from .env.example when it's missing; with neither, this isn't a Laravel app to import
		if (!is_file("{$project->path}/.env") && !is_file("{$project->path}/.env.example")) {
			error("{$project->path} has no .env or .env.example. Is it a Laravel project?");
			return self::FAILURE;
		}

		$rust = $project->framework === Frameworks::LaravelRust;
		$stack = $rust ? $project->framework->label() . ($project->usesSqlite() ? ', SQLite' : ", Postgres {$project->postgresVersion}") : "PHP {$project->phpVersion}, Postgres {$project->postgresVersion}";
		info("Importing project '{$project->name}' at '{$project->path}' ($stack)");

		if (!$project->setupNginx()) {
			alert('Failed to create the nginx site.');
			return self::FAILURE;
		}

		if (!$this->reloadNginx()) {
			return self::FAILURE;
		}

		if (!$project->usesSqlite() && !$project->setupImportedDatabase()) {
			alert('Failed to create all required postgres resources.');
			return self::FAILURE;
		}

		if (!$project->configureEnv()) {
			alert('Failed to update the .env file.');
			return self::FAILURE;
		}

		info("{$project->name}'s .env file updated successfully!");

		// A fresh checkout has no vendor/ and (from .env.example) no APP_KEY; without them every request fails
		if (!$project->installDependencies()) {
			alert("The site is configured, but the app can't run until its Composer dependencies are installed.");
			return self::FAILURE;
		}

		if (!$project->ensureAppKey()) {
			alert("The site is configured, but the app can't run without an APP_KEY. Run `php artisan key:generate` in {$project->path}.");
			return self::FAILURE;
		}

		$migrated = $this->offerMigrations($project, $this->option('migrate') ? true : null);

		$serving = true;
		if ($rust) {
			info('Starting the app server in the background (the first build can take a few minutes)...');
			$serving = $project->startApp() && $this->call('site:status', ['name' => $project->site->name(), '--wait' => true, '--timeout' => 900]) === 0;
		}

		$this->title('Project imported successfully!');

		if ($this->input->isInteractive() && confirm('Do you want to open the project in your IDE?', true)) {
			$ide = select(
				'Which IDE do you want to use?',
				collect(Editors::cases())->mapWithKeys(fn ($editor) => [$editor->value => $editor->getLabel()])->all()
			);
			$project->openEditor(Editors::from($ide));
		}

		if ($this->input->isInteractive() && confirm('Do you want to open the project in your browser?', true)) {
			$project->openBrowser();
		}

		$problems = array_filter([$migrated ? null : 'its migrations failed', $serving ? null : "its server isn't running"]);
		if (!$problems) {
			info("{$project->name} is live at https://{$project->getDomain()}");
		} else {
			warning("{$project->name} is served at https://{$project->getDomain()}, but " . implode(' and ', $problems) . ' (see above).');
		}
		$this->reportExtraDomains($project);

		return self::SUCCESS;
	}

}
