<?php

$home = $_SERVER['HOME'] ?? getenv('HOME') ?: '/root';

return [
	'paths' => [
		'home' => $home,
		'winux' => '.winux',
		'base' => $home . DIRECTORY_SEPARATOR . '.winux',
		'sites' => [
			'available' => 'sites/available',
			'enabled' => 'sites/enabled',
		],
		// App servers' state (status.json, down.html, process.json) and output, relative to base
		'run' => 'run',
		'logs' => 'logs',
		// Where app servers' systemd user units go, relative to home
		'systemd' => '.config/systemd/user',
		// systemd's record of users whose services run without a login session
		'linger' => '/var/lib/systemd/linger',
		// Rules that let winux check and reload nginx/PHP-FPM without a password (`winux sudoers`)
		'sudoers' => '/etc/sudoers.d/winux',
	],

	'go' => [
		// Where the official tarball puts Go when it's installed system-wide (winux installs it in ~/.local/go)
		'system_bin' => '/usr/local/go/bin',
	],

	'nginx' => [
		'config' => '/etc/nginx/nginx.conf',
		'domain' => 'local.winux.io',
		'pid' => '/run/nginx.pid',
		// Where the placeholder page (storage/default-site/www) is installed
		'default_root' => '/var/www/html',
	],

	// App servers (Laravel for Rust, Nuxt, ...) behind a forwarding nginx site
	'apps' => [
		// Ports handed out to app servers
		'ports' => [8100, 8999],
		// The log is rotated (one old file kept) once it grows past this many bytes
		'log_size' => 5 * 1024 * 1024,
		// How often `site:status --wait` checks, and how long it watches a settled state for a rebuild
		// that a just-saved edit is about to start (nodemon waits 300ms before restarting)
		'poll' => 0.5,
		'settle' => 2,
		// `laravel new` tries again after a download that failed on the network (Go's module proxy, crates.io, npm)
		'create_attempts' => 3,
		'retry_delay' => 3,
	],

	'php' => [
		// Used when nothing has been chosen via `winux php:default`
		'default' => '8.4',
		'root' => '/etc/php',
		// Where the versioned CLIs live (php8.4, ...)
		'bin' => '/usr/bin',
		// Older versions are hidden from php:list / php:install prompts
		'minimum' => '8.1',
		// Extensions installed alongside each php{version}-fpm package
		'extensions' => [
			'cli', 'common', 'bcmath', 'curl', 'gd', 'intl', 'mbstring', 'mysql',
			'pgsql', 'readline', 'redis', 'sqlite3', 'xml', 'zip',
		],
	],

	'postgres' => [
		// Installed by `winux setup` / `service:install postgres` when no version is given.
		// Projects use `winux postgres:default`, else the newest installed version.
		'default' => '16',
		'supported' => ['14', '15', '16', '17', '18'],
	],

	'ssl' => [
		// mkcert's CAROOT. The legacy winux_root.* files are adopted as rootCA*.pem
		'root' => [
			'cert' => 'rootCA.pem',
			'key' => 'rootCA-key.pem',
			'legacy_cert' => 'winux_root.crt',
			'legacy_key' => 'winux_root.key',
		],
	],

	'github' => [
		'repository' => 'winuxio/winux-cli',
		'asset' => 'winux',
	],

	// The binary self-update replaces; null means the running PHAR
	'binary' => null,
];
