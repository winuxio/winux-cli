<?php

namespace App\Classes;

use Illuminate\Support\Facades\File;

/**
 * An app server's log (~/.winux/logs/<name>.log). Past the size limit it's moved to <name>.log.1
 * (replacing the previous one) and started afresh.
 */
class SiteLog
{
	/** @var resource|null */
	protected $handle = null;

	protected int $size = 0;

	public function __construct(public string $path, protected ?int $limit = null)
	{
		$this->limit ??= (int) config('winux.apps.log_size', 5 * 1024 * 1024);
	}

	public function write(string $line): void
	{
		if ($this->handle === null) {
			$this->open();
		}

		if ($this->size >= $this->limit) {
			$this->rotate();
		}

		$line = rtrim($line, "\r\n") . "\n";
		if ($this->handle && fwrite($this->handle, $line) !== false) {
			$this->size += strlen($line);
		}
	}

	public function close(): void
	{
		if ($this->handle) {
			fclose($this->handle);
		}
		$this->handle = null;
	}

	/**
	 * The last $count lines (of both files, if the log was just rotated).
	 *
	 * @return string[]
	 */
	public static function tail(string $path, int $count): array
	{
		$lines = [];
		foreach (["$path.1", $path] as $file) {
			if (is_file($file)) {
				$lines = [...$lines, ...static::lastLines($file, $count)];
			}
		}

		return array_slice($lines, -$count);
	}

	/** @return string[] */
	protected static function lastLines(string $file, int $count): array
	{
		if ($count <= 0 || !($handle = @fopen($file, 'r'))) {
			return [];
		}

		// Read backwards in blocks until there are enough lines
		fseek($handle, 0, SEEK_END);
		$position = ftell($handle);
		$buffer = '';
		while ($position > 0 && substr_count($buffer, "\n") <= $count) {
			$read = min(65536, $position);
			$position -= $read;
			fseek($handle, $position);
			$buffer = fread($handle, $read) . $buffer;
		}
		fclose($handle);

		$lines = explode("\n", rtrim($buffer, "\n"));
		return $buffer === '' ? [] : array_slice($lines, -$count);
	}

	protected function open(): void
	{
		File::ensureDirectoryExists(dirname($this->path));
		$this->handle = @fopen($this->path, 'a') ?: null;
		$this->size = is_file($this->path) ? (int) filesize($this->path) : 0;
	}

	protected function rotate(): void
	{
		$this->close();
		@rename($this->path, "{$this->path}.1");
		$this->open();
	}
}
