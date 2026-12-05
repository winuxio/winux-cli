<?php

namespace App\Classes;

/**
 * Follows an app server's dev output (`laravel dev`: concurrently's [server], [queue], and [vite]
 * lines) and works out whether it's building, running, or failed. Pure: feed it lines, read the
 * state back. The server is either Laravel for Rust's `nodemon --exec "cargo run"` or Laravel for
 * Go's `air`, which keeps the previous binary running when a build fails (so after a failed Go build
 * the state stays failed, and $stale says the old build is still answering).
 */
class DevOutputParser
{
	/** The most error output kept, so a cascade of errors can't make status.json huge */
	protected const MAX_ERROR_LINES = 200;

	/** How much of a Go panic is kept: the panic line and the start of its goroutine trace */
	protected const PANIC_LINES = 10;

	/** Recent server lines, shown when the app crashes without a compiler error */
	protected const TAIL_LINES = 20;

	/** @var 'building'|'running'|'failed' */
	public string $state = 'building';

	public ?string $error = null;

	public ?int $port = null;

	/** Failed, but the previous build is still serving requests (air restarts it after a failed build) */
	public bool $stale = false;

	/** @var string[] */
	protected array $errorLines = [];

	/** Whether the lines being read belong to an error (rather than a warning or progress) */
	protected bool $inError = false;

	/** @var string[] */
	protected array $tail = [];

	/** Go compiler errors since the last change was saved: while there are any, the build failed */
	protected array $goErrorLines = [];

	/** Whether the lines being read continue a Go error (tab-indented lines, "too many errors") */
	protected bool $inGoError = false;

	/** A Go panic's lines so far, while its trace is still being read */
	protected array $panicLines = [];

	/**
	 * Reads one line of output. Returns true when the state, error, or port changed.
	 */
	public function feed(string $line): bool
	{
		$before = [$this->state, $this->error, $this->port, $this->stale];

		$line = static::stripAnsi(rtrim($line, "\r\n"));

		// The queue worker builds the same code and vite has its own output; only the server decides
		if (preg_match('/^\[(queue|vite)\]( |$)/', $line)) {
			return false;
		}
		// An empty line comes through as "[server]", without the space
		$line = preg_replace('/^\[server\]( |$)/', '', $line);

		$this->tail[] = $line;
		if (count($this->tail) > static::TAIL_LINES) {
			array_shift($this->tail);
		}

		// A Go error's continuation lines ("\thave (int)") and its closing "too many errors"
		if ($this->inGoError && (str_starts_with($line, "\t") || $line === 'too many errors')) {
			$this->goErrorLine($line);
			return $before !== [$this->state, $this->error, $this->port, $this->stale];
		}
		$this->inGoError = false;

		match (true) {
			(bool) preg_match('/Server running at `?https?:\/\/[^\s`]*:(\d+)/', $line, $matches) => $this->running((int) $matches[1]),
			(bool) preg_match('/^\[nodemon\] (restarting due to changes|starting `)/', $line) => $this->building(),
			(bool) preg_match('/^\[nodemon\] (app crashed|clean exit)/', $line) => $this->crashed(),
			// air: a saved change starts a new Go build
			(bool) preg_match('/^\S+ has changed$/', $line) => $this->building(),
			// go build: "# app/routes" heads a package's errors, then "routes/web.go:20:17: undefined: x"
			(bool) preg_match('/^(# \S+|\S+\.go:\d+(:\d+)?: .+)$/', $line) => $this->goErrorLine($line),
			// The Go app built but crashed starting up: nothing serves until a fix is saved
			(bool) preg_match('/^(panic|fatal error): /', $line) => $this->panicLine($line, first: true),
			(bool) $this->panicLines => $this->panicLine($line),
			(bool) preg_match('/^error(\[\w+\])?:/', $line) => $this->errorLine($line),
			(bool) preg_match('/^warning(\[\w+\])?:/', $line) => $this->inError = false,
			// cargo's progress lines; a rebuild after a failure starts with these
			(bool) preg_match('/^\s*(Compiling|Checking|Building) /', $line) => $this->compiling(),
			$this->inError => $this->errorLine($line),
			default => null,
		};

		return $before !== [$this->state, $this->error, $this->port, $this->stale];
	}

	public static function stripAnsi(string $line): string
	{
		return preg_replace('/\e\[[0-9;?]*[A-Za-z]|\e\][^\a]*\a/', '', $line);
	}

	protected function running(int $port): void
	{
		$this->port = $port;

		// air started the previous binary again after a failed build: still failed, but answering
		if ($this->goErrorLines) {
			$this->state = 'failed';
			$this->stale = true;
			return;
		}

		$this->state = 'running';
		$this->error = null;
		$this->stale = false;
		$this->resetErrors();
	}

	protected function building(): void
	{
		$this->state = 'building';
		$this->error = null;
		$this->stale = false;
		$this->resetErrors();
	}

	/**
	 * Go prints its errors only when the build failed (there are no warnings), so the first one
	 * fails it, with no need to wait for air: the error grows as more lines arrive.
	 */
	protected function panicLine(string $line, bool $first = false): void
	{
		if ($first) {
			$this->resetErrors();
		}
		if (count($this->panicLines) >= static::PANIC_LINES) {
			return;
		}

		$this->panicLines[] = $line;
		$this->state = 'failed';
		$this->stale = false;
		$this->error = rtrim(implode("\n", $this->panicLines));
	}

	protected function goErrorLine(string $line): void
	{
		$this->inGoError = true;
		$this->inError = false;

		if (count($this->goErrorLines) < static::MAX_ERROR_LINES) {
			$this->goErrorLines[] = $line;
		}

		$this->state = 'failed';
		$this->error = implode("\n", $this->goErrorLines);
	}

	protected function compiling(): void
	{
		$this->inError = false;
		if ($this->state !== 'building' && !$this->errorLines) {
			$this->building();
		}
	}

	protected function errorLine(string $line): void
	{
		$this->inError = true;

		// A compiler panic's backtrace frames ("  12:     0x7a83… - rustc_…" and "at /rustc/…") say nothing useful here
		if (preg_match('/^\s*(\d+:\s+0x[0-9a-f]+ - |at \S+:\d+)/', $line)) {
			return;
		}

		if (count($this->errorLines) < static::MAX_ERROR_LINES) {
			$this->errorLines[] = $line;
		}
	}

	/**
	 * The server stopped: with the compiler's errors when there were any, else with its last lines.
	 */
	protected function crashed(): void
	{
		$this->state = 'failed';
		$this->error = $this->errorLines
			? rtrim(implode("\n", $this->errorLines))
			: "The app exited. Its last output:\n" . implode("\n", array_slice($this->tail, 0, -1));
		$this->resetErrors();
	}

	protected function resetErrors(): void
	{
		$this->errorLines = [];
		$this->inError = false;
		$this->goErrorLines = [];
		$this->inGoError = false;
		$this->panicLines = [];
	}
}
