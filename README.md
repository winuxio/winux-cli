<p align="center">
	<img title="Winux CLI" height="200" src="https://github.com/winuxio/winux-cli/assets/77644584/60f6b48a-1fe5-4350-8b9e-0bdc2ceed64a" />
</p>

<p align="center">
    <a href="https://github.com/winuxio/winux-cli/actions/workflows/laravel-zero-build.yml"><img src="https://github.com/winuxio/winux-cli/actions/workflows/laravel-zero-build.yml/badge.svg" alt="Build Status"></a>
    <img alt="Latest Release" src="https://img.shields.io/github/v/release/winuxio/winux-cli">
	<a href="https://discord.gg/ZWJQ22dX3b"><img alt="Discord" src="https://img.shields.io/discord/1137287672944144385"></a>
</p>

<h4><center><bold>Simplify</bold> local dev ops for Windows/WSL</center></h4>

Winux sets up nginx, PHP-FPM (any version, side by side), Postgres, Redis, and trusted HTTPS for your projects on WSL2, getting you ready to code in 30 seconds. Native Ubuntu and Debian work too.

## Requirements

- **WSL 2** running **Ubuntu** (22.04+) or **Debian** (12+), or a native Ubuntu/Debian machine
- **systemd** enabled. On WSL, add this to `/etc/wsl.conf`, then run `wsl --shutdown` from Windows:
  ```ini
  [boot]
  systemd=true
  ```

## Install

```bash
curl -fsSL https://raw.githubusercontent.com/winuxio/winux-cli/main/install.sh | bash
winux setup
```

`install.sh` adds the PHP repository ([ondrej/php](https://launchpad.net/~ondrej/+archive/ubuntu/php) on Ubuntu, [sury](https://packages.sury.org/php/) on Debian), installs a PHP CLI and Composer, and puts the `winux` binary in `/usr/local/bin` after checking its checksum. Set `WINUX_PHP=8.3` (winux itself needs PHP 8.3 or newer; sites can use older versions) or `WINUX_VERSION=v0.2.0` to override the defaults.

`winux setup` then asks which PHP versions and which Postgres version you want, and installs:

- the [PGDG](https://www.postgresql.org/download/linux/ubuntu/) Postgres repository and your chosen Postgres version (match production)
- nginx, Redis, and the chosen PHP-FPM versions with common extensions, set up to [run as you](#nginx-and-php-fpm-run-as-you)
- [mkcert](https://github.com/FiloSottile/mkcert), with its root CA trusted by Linux and by Windows (Chrome/Edge/Firefox on Windows)

If Windows can't be reached (or you decline its prompt), setup still finishes and tells you how to trust the CA in Windows later. Use `winux setup --skip-windows` to only trust it inside Linux/WSL. `--php=8.4 --php=8.3` and `--pg=16` skip the questions.

Run `winux doctor` at any time to check that everything is healthy, and `winux doctor --fix` to have winux fix what it can itself: start stopped services, run them as you, create your Postgres role, install the passwordless rules below, and set up the root CA.

Doctor also has a **Laravel for Rust** group: Rust 1.99 or newer (via [rustup](https://rustup.rs), in `~/.cargo/bin`) with the packages it builds with (`build-essential pkg-config libssl-dev`), the [Laravel CLI](https://laravel.com/install.sh) (in `~/.laravel/bin`), and Node.js with npm (found on your PATH, else fnm's or nvm's default version). Until you use Laravel for Rust these rows are for information only (marked `–`) and `--fix` leaves them alone. Once you do, they count, and `--fix` installs what's missing: it shows the commands and the URL of each vendor install script and asks before running it (with `--no-interaction`, `--fix` is your go-ahead). Node is installed with [fnm](https://github.com/Schniz/fnm), without touching your shell's rc files. If `laravel` in your shell is Composer's old `laravel/installer`, which can't create Rust apps, doctor says so: remove it with `composer global remove laravel/installer`.

### No password prompts for projects

Creating, importing and deleting projects doesn't ask for your password:

- **Postgres:** setup creates a superuser role named after your Linux user, and winux connects as it over the local socket. Ubuntu's and Debian's Postgres let a Linux user in as the matching role without a password, the same way Homebrew's Postgres works on a Mac. That's the same access `sudo -u postgres` gives you, minus the password. A cluster without the role falls back to `sudo -u postgres`.
- **nginx and PHP-FPM:** `/etc/sudoers.d/winux` lets you run the exact commands winux uses to check and reload them without a password (`nginx -t`, `systemctl reload|restart|start nginx`, and the same for each `php<version>-fpm`). The arguments are fixed, so the rule can't run anything else, and `visudo` checks the file before it's installed. Setup asks first. Installing another PHP version adds its commands.

```bash
winux sudoers            # install (or refresh) the rules
winux sudoers --remove   # remove them; winux asks for your password again, and doctor stops suggesting them
```

Setting up a new machine, installing packages, and editing `/etc/hosts` for custom domains still ask for your password.

### nginx and PHP-FPM run as you

Like [Valet](https://laravel.com/docs/valet), winux runs nginx and PHP-FPM as your user instead of `www-data`. Ubuntu 24.04 creates home directories that other users can't enter (`0750`), so a `www-data` nginx can't read a project in your home (404) and a `www-data` PHP can't write to `storage/` (500). Running as you means no `chmod`/`chown` on your projects, and files the app writes (logs, cache, uploads) belong to you.

winux sets the `user` directive in `/etc/nginx/nginx.conf` and `user`, `group`, `listen.owner` and `listen.group` in each PHP version's `/etc/php/<version>/fpm/pool.d/www.conf` (nothing else in those files changes). Each file is backed up to `~/.winux/backups/` first, checked with `nginx -t` / `php-fpm<version> -t`, and restored if the check fails. This happens during `winux setup`, `winux php:install` (and `service:install php`), and `winux service:install nginx`.

On a machine set up by an older winux, `winux doctor` shows "nginx/PHP-FPM run as &lt;you&gt;" failing. Fix it (for nginx and every installed PHP version at once) with:

```bash
winux service:configure
```

It's safe to run again at any time. Projects may already contain files written by `www-data` (logs and cache in `storage/`, uploads, ...). Hand them back once:

```bash
winux site:permissions                # the project in the current directory (or --site=<name>)
winux site:permissions --all          # every site
winux site:permissions --dry-run      # just list the files that aren't yours
```

It changes the owner of every file in the project that isn't yours to you (symlinks themselves, never what they point to), and makes `storage/` and `bootstrap/cache` writable. Use it any time a site fails with "Permission denied" in `storage/logs`.

## Updating

winux checks for a new release once a day, in the background, and mentions it after your next command:

```
  winux 1.2.0 is available (you have 1.1.0). Run winux self-update to update.
```

```bash
winux self-update                 # update to the latest release, showing what's new
winux self-update --check         # just show what an update would bring
winux self-update 1.1.0           # install a specific version (older ones too)
winux self-update --rollback      # go back to the version you had before the last update
winux self-update --channel=beta  # opt into prereleases (--channel=stable to go back)
```

Run `winux self-update` as yourself, not with `sudo`: winux asks for your password itself when the binary's directory needs it, and running it as root would keep the rollback copy and your update channel in `/root/.winux` instead of `~/.winux`.

Every download, by `self-update` and by `install.sh`, is checked against the release's SHA-256 checksum, and is refused if the checksum is missing or can't be fetched. The only exception is pinning a release older than 0.2.0, which predates checksums and installs with a warning. A download must also run and report the expected version before it replaces the installed binary, and if replacing it fails, the installed binary and the rollback copy are left as they were. Releases also carry [build provenance](https://docs.github.com/en/actions/security-for-github-actions/using-artifact-attestations), so you can confirm a binary was built by this repository's CI:

```bash
gh attestation verify "$(command -v winux)" --repo winuxio/winux-cli
```

When an update changes how winux sets up your machine (like 0.3.4's passwordless projects), `self-update` shows what changed and offers to apply it right away. If you skip it, or updated from a version older than 0.3.4, every command reminds you until you run:

```bash
winux doctor --fix
```

To turn off the daily check, run with `WINUX_NO_UPDATE_CHECK=1` or set `"update": {"check": false}` in `~/.winux/config.json`. It's also skipped in CI and when output isn't a terminal.

## Projects

```bash
winux project:create my-app                       # new Laravel app, served at https://my-app.local.winux.io
winux project:create .                            # ...in the current directory, even one that already has docs or a README
winux project:create my-app --php=8.3 --pg=16     # pick versions per project
winux project:create my-app --domain=my-app.test  # also answer to extra domains
winux project:import my-app                       # wire up an existing checkout in ./my-app
winux project:import                              # ...or the project you're in (same as `.`); paths like ../my-app work too
winux project:delete my-app                       # remove its site and certificate (asks about the database and files; . works too)
winux project:delete my-app --force --delete-database --delete-files  # no prompts, everything
```

**Project names** are the name of a directory in the current directory. They may contain letters, digits, hyphens and underscores, and must start and end with a letter or digit. The directory keeps the name exactly as you typed it, while the domain and database use a lowercase form with underscores turned into hyphens: `My_App` lives in `./My_App`, is served at `https://my-app.local.winux.io`, and gets the database `my_app`. If a site already serves that directory (for example `My_App.local.winux.io` from an older winux), it's kept. Paths with spaces (like `/mnt/c/Users/John Doe/code`) are fine, but nginx can't serve from a path containing `"`, `;`, `{`, `}`, `$` or `\`, so those are refused.

Creating or importing a project:

- generates an nginx site and a certificate, checks the result with `nginx -t`, and removes the new site again if nginx rejects it
- creates a Postgres database and user
- updates `.env`
- offers to run migrations, and to open your editor and browser

`project:create` also offers to create a git repository (and a GitHub repository with [`gh`](https://cli.github.com/)) and to install extra packages. Every question has an option, so it can run unattended:

```bash
winux project:create my-app --git                  # git init + initial commit
winux project:create my-app --github=private       # ...and a private GitHub repo (implies --git; or public)
winux project:create my-app --filament             # install Filament (same as --package=filament)
winux project:create my-app --package=boost --package=horizon  # any of the packages below
winux project:create my-app --migrate              # run migrations without asking
winux project:create my-app -n                     # no questions: migrations run; no git, GitHub, packages, editor or browser
```

The packages, each the newest version compatible with the app (`--package=<name>`):

| Name | Installs |
| --- | --- |
| `filament` | Filament, with an admin panel |
| `boost` | Laravel Boost: AI guidelines, skills and MCP config (dev) |
| `pao` | Laravel Pao: agent-friendly test output (dev) |
| `larastan` | Larastan (dev), with a `phpstan.neon` at level 5 if there isn't one |
| `telescope` | Telescope |
| `horizon` | Horizon |
| `pulse` | Pulse, with its config and migrations |
| `sentry` | Sentry, hooked into `bootstrap/app.php` (set `SENTRY_LARAVEL_DSN`) |
| `reverb` | Reverb via `install:broadcasting`, plus Echo's npm packages when `npm` is available (Reverb needs Guzzle 7, so Composer may downgrade Guzzle 8) |
| `sanctum` | Sanctum and `routes/api.php` via `install:api`, with `HasApiTokens` on the User model |
| `passport` | Passport via `install:api --passport`, with `HasApiTokens` and `OAuthenticatable` on the User model and an `api` guard in `config/auth.php` (pick Passport or Sanctum, not both) |
| `saloon` | Saloon and its Laravel plugin |
| `socialment` | Socialment, added to the Filament panel with a custom theme that includes its styles, built with `npm` (installs Filament too) |
| `fontawesome` | Blade Font Awesome |
| `s3` | The S3 filesystem driver |
| `activitylog` | spatie/laravel-activitylog, with its migration |

Each package is committed separately when the project has a repository, and migrations the packages add are run afterwards. The wiring each one needs (traits on the User model, guards, panel plugins, themes) is added for you; when a file isn't in the shape winux expects, it's left alone and you get the instructions instead.

`project:create` accepts a name (created in the current directory), a path, or `.`, and asks for a name when you leave it out. The directory can already have files, say a README, some docs, and a `.git`. In that case, Laravel is installed beside it first and then moved in around your files, and nothing of yours is overwritten. Your `README.md`, `AGENTS.md`, `CLAUDE.md`, `.gitattributes` and `.editorconfig` are kept, and `.gitignore` gains Laravel's missing rules. If anything else clashes (say your own `public/`), it stops before changing anything. An existing repository gets the app as a new commit rather than a `git init`, and one that already has a remote skips creating a GitHub repository. Typing the name of the directory you're in asks whether you meant that directory, and a directory that's already a Laravel app is pointed at `project:import`. winux remembers what it added, so deleting the project's files later (`project:delete` with `--delete-files`) takes out only the app and puts `.gitignore` back, leaving your docs and README; anything you added afterwards is left and listed.

If git doesn't know your name and email yet (`git config --global user.name` / `user.email`), the repository is created without a commit, and GitHub is skipped, with a note on how to set them.

`project:import` doesn't create repositories or install packages. For a fresh checkout it runs `composer install` (with the site's PHP version) when `vendor/` is missing, and `php artisan key:generate` when `APP_KEY` is empty; if either fails, it stops and says so rather than reporting the site as live. With `--no-interaction` it doesn't run migrations unless you pass `--migrate`, since an imported database may hold data.

When a project's database or user already exists, `project:create` and `project:import` check whether another winux project's `.env` uses it:

- **Another project uses it:** they stop. Since `my-app` and `my_app` both map to the database `my_app`, creating or importing the second one won't share (and reset the password of) the first one's database.
- **Nothing uses it:** it was left behind by a deleted project with the same name (`project:delete` keeps the database unless you ask). They offer to pick it back up, data included, and give the user a new password; this is the default answer, including with `--no-interaction`.

Only projects with a winux site are checked, so a database used by something else entirely isn't detected. `postgres:create` always refuses an existing database or user.

Import is safe to run on a project that's already set up, or one that's half set up:

- **Database:** if the credentials in `.env` already work, they're used as they are and the database isn't touched. If the database named in `.env` exists but the login fails, winux keeps that database. It then creates the user, or offers to reset the user's password. Only when nothing exists does it create a database and user named after the project. winux never changes the `postgres` user or any other superuser, so if `.env` uses one and its login fails, import stops and asks you to fix `DB_PASSWORD` or switch to an app-specific user. A database already owned by another user keeps its owner; the app's user is granted access to it.
- **`.env`:** import always updates `APP_URL` and any `DB_*` values it changed. Other settings (`APP_NAME`, cache, session, queue) are only filled in when they're missing.
- **nginx:** an existing site config is kept. Its PHP version only changes if you pass `--php`.

`project:delete` lists exactly what it will remove before asking: the site (and hosts entries for its extra domains) and the certificate. It then asks separately whether to drop the database and user, and whether to delete the project directory; both default to no, and `--delete-database` / `--delete-files` say yes up front. The database and user are the ones in the project's `.env` (or the ones named after the project when there's no `.env`). The `postgres` and `template*` databases and superuser roles are never dropped, and a database that isn't on a winux Postgres cluster is left alone. It still cleans up if the project directory is already gone. Use `--force` to skip the confirmations (it's required with `--no-interaction`, which keeps the database and files unless you pass the flags).

`*.local.winux.io` resolves to `127.0.0.1` through public DNS, so no hosts file edits are needed.

### Laravel for Rust

```bash
winux project:create shop --rust                                    # asks for the database and cache
winux project:create shop --rust --database=sqlite --cache=valkey   # or say up front
winux project:import shop                                           # an existing Laravel for Rust checkout is recognized by its Cargo.toml
```

`project:create` asks **Which Laravel?** when you don't pass `--rust` (or `--php`/`--package`, which mean PHP). A [Laravel for Rust](https://laravel.com/rust/docs) app is its own HTTP server, so instead of PHP-FPM:

- **Server:** the app gets a port of its own (8100–8999, `SERVER_PORT` in `.env`), and its site forwards `https://shop.local.winux.io` to it (WebSockets included). Its `laravel dev` runs as a background service (see [App servers](#app-servers)) that rebuilds and restarts on save, with Vite for hot reload. While a build fails or the server is stopped, the site shows a page with the compiler error and what to run.
- **Database:** PostgreSQL (a database and user of its own, as for PHP projects, in `DATABASE_URL`) or SQLite (`database/database.sqlite`; winux switches the `database-sqlite` Cargo feature on).
- **Cache:** database, Redis or Valkey. Sessions use the same store; the queue stays on the database. Redis and Valkey are interchangeable to the app, and winux installs or starts the one you pick when neither is running.
- **HTTPS:** winux adds `middleware.trust_proxies(["127.0.0.1/32"])` to `src/app.rs`, so the app sees requests as `https://` and builds its URLs that way.
- **Agents:** winux adds a **Local development (winux)** section to `AGENTS.md`: run `cargo check`, or `winux site:status shop --wait`, which waits for the rebuilt site and exits non-zero with the compiler error when the build fails; never `laravel dev` (it's already running) or `cargo clean` (it wipes the build cache every Laravel for Rust app shares).
- **Delete:** `project:delete` also removes the app's background service.
- **Not needed:** PHP versions, `site:php`, Composer and the package checklist are PHP only.

It needs Rust 1.99+, the [Laravel CLI](https://laravel.com/rust/docs/installation) (not Composer's older `laravel/installer`) and Node.js. `project:create --rust` offers to install whichever is missing, showing each installer's URL first, and `winux doctor` checks them once you have a Rust project.

### Laravel for Go

```bash
winux project:create shop --go                                      # asks for the database and cache
winux project:create shop --go --database=sqlite --cache=redis      # or say up front
winux project:import shop                                           # an existing Laravel for Go checkout is recognized by its go.mod
```

A [Laravel for Go](https://laravel.com/go/docs) app (beta) is set up the same way as a Laravel for Rust app: its own port and forwarding site, `laravel dev` as a background service, PostgreSQL or SQLite, and a database, Redis or Valkey cache that sessions follow. The differences:

- **SQLite:** winux switches `bootstrap/app.go` to the `go.laravel.com/db/sqlite` driver and runs `go mod tidy`. The database is `storage/database.sqlite`.
- **HTTPS:** winux adds `m.Proxies = []string{"127.0.0.1/32"}` to the middleware in `bootstrap/app.go`.
- **Failed builds:** when a rebuild fails, Go's dev server keeps the previous build running, so the site still loads. `winux site:status shop` reports the build as failed with the compiler error, and says the previous build is still being served. A panic at startup takes the site down and shows the panic on the site's error page.
- **Agents:** new apps ship their own `AGENTS.md` and skills; winux adds the same **Local development (winux)** section, pointing at `go build ./...` and `winux site:status shop --wait`.

It needs Go 1.27+, the Laravel CLI 0.5+ (older versions have no `--go`; reinstall with `curl -fsSL https://laravel.com/install.sh | sh`) and Node.js. `project:create --go` offers to install what's missing (Go goes in `~/.local/go`, from go.dev, checked against its published sha256), and `winux doctor` has a **Laravel for Go** group.

## Sites

The `site:*` commands work on any site, including ones created by older versions of winux or edited by hand. Only the lines winux owns (`server_name` and the php-fpm socket) are changed. Each edit is backed up to `~/.winux/backups/`, validated with `nginx -t`, and rolled back if validation fails. Run inside a project directory, they act on that project's site; otherwise pass `--site=<name>`.

```bash
winux site:list                                   # sites, PHP versions, extra domains, paths
winux site:php 8.3                                # switch the current project's site to PHP 8.3
winux site:php 8.5 --site=my-app                  # ...or name the site

winux site:domain:add api.my-app.local.winux.io   # extra names; the certificate is reissued to cover them
winux site:domain:add my-app.test                 # non-winux.io names get hosts entries (Windows + WSL)
winux site:domain:remove my-app.test

winux site:secure --site=my-app                   # reissue a site's certificate
winux site:secure --all                           # reissue every site's certificate
winux site:permissions                            # hand files (e.g. written by www-data) back to you
```

The `nginx:enable`, `nginx:disable` and `nginx:delete` commands take `--site=<name>` too (or the name as an argument, as before).

Before `site:php` switches versions, it runs the project's `vendor/composer/platform_check.php` with the new PHP version. If the locked dependencies need a different PHP (a project created on 8.4 typically needs 8.4 or newer), every request would fail with "Composer detected issues in your platform", so it shows the problem and asks first (the default is no). Pass `--force` to switch anyway, then run `composer update` with the new version.

### App servers

Some sites aren't served by PHP-FPM: a Laravel for Rust or Go app is its own long-running HTTP server. For those, the site forwards requests to the app on a local port (8100-8999), and winux runs the app's dev command (`laravel dev`) in the background as a systemd user service, `winux-site-<name>`. It rebuilds on save, as it would in a terminal.

```bash
winux site:start my-app                  # start it now and whenever your services start
winux site:status my-app                 # building, running, failed, or stopped; port, URL, log
winux site:status my-app --wait          # wait until it's up (exit 0) or the build fails (exit 1, with the error)
winux site:logs my-app --follow          # its output (--lines=100 by default)
winux site:restart my-app
winux site:stop my-app                   # stays stopped until site:start
```

`site:status` exits 0 only when the app is running, so scripts and coding agents can save an edit and run `winux site:status my-app --wait`: it waits for the rebuild the edit starts, then for `GET /up` to answer 200 (`--timeout=300` seconds by default).

While the app is down, its URL shows a status page instead of nginx's bare error: 502 with the compiler's error while the build has failed, and 503 while it builds (the page reloads itself every 3 seconds) or is stopped. The page is plain enough to read with `curl`.

The service needs systemd (on WSL, `[boot] systemd=true` in `/etc/wsl.conf`). The first `site:start` runs `sudo loginctl enable-linger <you>` once, so app servers keep running when no terminal is open.

## PHP & Postgres versions

```bash
winux php:list                    # installed / available versions, FPM status, sites per version
winux php:install 8.3 8.5
winux php:default 8.4             # version new sites use
winux php:default 8.4 --cli       # ...and switch the `php` CLI too

winux postgres:list               # installed versions and their ports
winux postgres:default 16         # version new projects use
winux service:install postgres 17 # add another version alongside
```

## Services

```bash
winux service:status
winux service:install [nginx|php|postgres|redis|valkey|mysql] [version]
winux service:start|stop|restart [service] [version]
winux service:configure           # run nginx and all PHP-FPM versions as you (see above)
winux sudoers [--remove]          # check and reload nginx/PHP-FPM without a password (see above)
winux nginx:restart | php:restart [version] | postgres:restart [version] | redis:restart
```

Services are managed with `systemctl`. If systemd isn't running, winux falls back to `service` (and to `pg_ctlcluster` for Postgres clusters), and starts services right after installing them, since nothing starts them at boot.

### Redis or Valkey

[Valkey](https://valkey.io) is the open-source fork of Redis. It speaks the same protocol on the same port (6379), so projects keep `REDIS_HOST`/`CACHE_STORE=redis` and the phpredis extension as they are. Ubuntu 24.04+ and Debian 13+ have it in their own repositories (winux checks with `apt-cache policy valkey-server` and says so when yours doesn't).

```bash
winux service:install valkey   # stops and disables Redis (asking first), then installs and starts Valkey
winux service:install redis    # and back again
winux setup --cache=valkey     # a new machine with Valkey instead of Redis
```

Only one of them can run, so installing one stops and disables the other. winux remembers your choice (`cache.server` in `~/.winux/config.json`, Redis unless you install Valkey), and `service:start|stop|restart|status` without a service name and `winux doctor` use it. Doctor's **Cache server** check passes when either one is running.

## SSL

Certificates are issued by mkcert using the CA in `~/.winux/ssl/root`. If you used an older version of winux, its existing `winux_root` CA is adopted automatically, so browsers that already trust it keep working.

```bash
winux ssl:root:install                  # (re)trust the root CA in Linux and Windows
winux ssl:root:install --skip-windows   # only inside Linux/WSL
```

If trusting the CA in Windows fails (Windows isn't reachable, or its prompt is declined), you get a warning and the next step instead of an error: sites still work inside WSL, and only browsers on Windows warn until you run `winux ssl:root:install` again. winux only talks to Windows inside a real WSL distro (one with Windows interop), not in, say, a Docker container on a WSL kernel.

## Files

```
~/.winux/
├── config.json       # php.default, postgres.default, update.channel, update.check
├── update-check.json # result of the last daily update check
├── winux.previous    # the binary before the last self-update (for --rollback)
├── sites/
│   ├── available/    # nginx site configs, named after the primary domain
│   └── enabled/      # symlinks to enabled sites (included from /etc/nginx/nginx.conf)
├── run/<name>/       # app servers: process.json (what runs), status.json, down.html (shown while it's down)
├── logs/<name>.log   # app server output (rotated at 5 MB, one old file kept)
├── ssl/
│   ├── root/         # mkcert CAROOT (rootCA.pem, rootCA-key.pem)
│   └── certs/        # per-site certificates
└── backups/          # configs saved before winux edits them
```

## Upgrading from 0.1

- Your sites, certificates, and root CA are all kept. Run `winux doctor` to check everything.
- nginx and PHP-FPM now run as you rather than `www-data`. Run `winux service:configure` once (see [above](#nginx-and-php-fpm-run-as-you)).
- 0.1 can't update itself: install the latest release once with `install.sh` (above), then use `winux self-update` from then on.
- Older versions installed to `/usr/sbin/winux`. Remove that copy with `sudo rm /usr/sbin/winux`.
- The default site template now redirects HTTP to `https://$host`, so extra domains redirect to themselves. Older sites are updated the first time you add a domain to them.

## Development

```bash
composer install
php winux                  # run from source
composer test              # Pest
php winux app:build        # build the PHAR into builds/winux
php winux app:install:local
```

### Releasing

Releases are automated with [release-please](https://github.com/googleapis/release-please):

1. PRs are squash-merged, and their titles must be [conventional commits](https://www.conventionalcommits.org/) (checked by CI): `feat: ...` for features, `fix: ...` for bug fixes, `feat!: ...` for breaking changes (a minor bump while winux is 0.x). `docs:`, `chore:`, `refactor:`, `test:` and `ci:` don't trigger a release.
2. release-please keeps a `chore(main): release x.y.z` PR open with the version bump and `CHANGELOG.md`, updated as PRs land.
3. Merging that PR tags the release and creates it as a draft. CI then runs the tests, builds the PHAR, attaches `winux`, `winux.sha256` and a provenance attestation, and only then publishes the release, so the latest release always has a binary. Users get the update notice within a day.

If that publish run fails, fix the cause and re-run it. If more commits have landed on `main` since, run the **Release** workflow by hand (Actions → Release → Run workflow) with the release's tag, e.g. `v1.2.0`; it builds and publishes that tag, and also works for prerelease tags.

release-please opens its PR with the `RELEASE_PLEASE_TOKEN` repository secret: a [fine-grained token](https://github.com/settings/personal-access-tokens/new) whose resource owner is `winuxio`, limited to this repository, with **Contents** and **Pull requests** set to read and write. It falls back to the built-in token, which only works if the org allows Actions to create pull requests (and CI won't run on the release PR).

Prereleases (the beta channel) are cut by hand from any commit:

```bash
git tag v1.2.0-beta.1 && git push origin v1.2.0-beta.1
```

## Support the development

- GitHub: [Sponsor](https://github.com/sponsors/chrisreedio)

## Credits

- [Chris Reed](https://github.com/chrisreedio)
- [All Contributors](../../contributors)

## License

Winux CLI is licensed under the [GNU Affero General Public License v3.0 or later](LICENSE).
