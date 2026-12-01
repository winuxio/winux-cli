<?php

namespace App\Classes;

/**
 * Follows an app server's dev output (`laravel dev`: concurrently's [server], [queue], and [vite]
 * lines, the server being `nodemon --exec "cargo run"`) and works out whether it's building, running,
 * or failed. Pure: feed it lines, read the state back.
 */
class DevOutputParser
{
	/** The most error output kept, so a cascade of errors can't make status.json huge */
	protected const MAX_ERROR_LINES = 200;

	/** Recent server lines, shown when the app crashes without a compiler error */
	protected const TAIL_LINES = 20;

	/** @var 'building'|'running'|'failed' */
	public string $state = 'building';

	public ?string $error = null;

	public ?int $port = null;

	/** @var string[] */
	protected array $errorLines = [];

	/** Whether the lines being read belong to an error (rather than a warning or progress) */
	protected bool $inError = false;

	/** @var string[] */
	protected array $tail = [];

	/**
	 * Reads one line of output. Returns true when the state, error, or port changed.
	 */
	public function feed(string $line): bool
	{
		$before = [$this->state, $this->error, $this->port];

		$line = static::stripAnsi(rtrim($line, "\r\n"));

		// The queue worker builds the same code and vite has its own output; only the server decides
		if (preg_match('/^\[(queue|vite)\] /', $line)) {
			return false;
		}
		$line = preg_replace('/^\[server\] /', '', $line);

		$this->tail[] = $line;
		if (count($this->tail) > static::TAIL_LINES) {
			array_shift($this->tail);
		}

		match (true) {
			(bool) preg_match('/Server running at `?https?:\/\/[^\s`]*:(\d+)/', $line, $matches) => $this->running((int) $matches[1]),
			(bool) preg_match('/^\[nodemon\] (restarting due to changes|starting `)/', $line) => $this->building(),
			(bool) preg_match('/^\[nodemon\] (app crashed|clean exit)/', $line) => $this->crashed(),
			(bool) preg_match('/^error(\[\w+\])?:/', $line) => $this->errorLine($line),
			(bool) preg_match('/^warning(\[\w+\])?:/', $line) => $this->inError = false,
			// cargo's progress lines; a rebuild after a failure starts with these
			(bool) preg_match('/^\s*(Compiling|Checking|Building) /', $line) => $this->compiling(),
			$this->inError => $this->errorLine($line),
			default => null,
		};

		return $before !== [$this->state, $this->error, $this->port];
	}

	public static function stripAnsi(string $line): string
	{
		return preg_replace('/\e\[[0-9;?]*[A-Za-z]|\e\][^\a]*\a/', '', $line);
	}

	protected function running(int $port): void
	{
		$this->state = 'running';
		$this->port = $port;
		$this->error = null;
		$this->resetErrors();
	}

	protected function building(): void
	{
		$this->state = 'building';
		$this->error = null;
		$this->resetErrors();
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
	}
}
