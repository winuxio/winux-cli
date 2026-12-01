<?php

namespace App\Classes;

/**
 * Reads and edits a .env file line by line: set() changes only the line it's given (keeping its quote
 * style and any trailing comment where it can) and appends keys that aren't there yet. Comments,
 * order and every other line stay as they were.
 */
class EnvFile
{
	protected function __construct(protected string $contents, protected ?string $path = null)
	{
	}

	public static function load(string $path): static
	{
		return new static(is_file($path) ? (string) file_get_contents($path) : '', $path);
	}

	public static function fromString(string $contents): static
	{
		return new static($contents);
	}

	public function contents(): string
	{
		return $this->contents;
	}

	public function save(?string $path = null): bool
	{
		$path ??= $this->path;

		return $path !== null && file_put_contents($path, $this->contents) !== false;
	}

	public function has(string $key): bool
	{
		return $this->line($key) !== null;
	}

	/** The value of $key with its quotes and trailing comment removed; null when it isn't set */
	public function get(string $key): ?string
	{
		$line = $this->line($key);

		return $line ? static::parse($line['value'])['value'] : null;
	}

	public function set(string $key, string $value): static
	{
		$line = $this->line($key);

		if ($line === null) {
			$separator = $this->contents === '' || str_ends_with($this->contents, "\n") ? '' : "\n";
			$this->contents .= $separator . $key . '=' . static::quote($value) . "\n";
			return $this;
		}

		$current = static::parse($line['value']);
		$replacement = $line['prefix'] . static::quote($value, $current['quote']) . $current['comment'];
		$this->contents = substr_replace($this->contents, $replacement, $line['offset'], strlen($line['text']));

		return $this;
	}

	/**
	 * $value as it should be written after the `=`. Plain values stay bare; `$` means single quotes
	 * (so nothing is interpolated), and spaces, `#` or quotes mean double quotes. A `${VAR}` reference
	 * keeps the bare or double-quoted style it had, since it's there to be interpolated.
	 *
	 * @param string|null $previous the quote the line used before: '', "'" or '"'
	 */
	public static function quote(string $value, ?string $previous = null): string
	{
		if ($value === '') {
			return $previous ? $previous . $previous : '';
		}

		$plain = (bool) preg_match('/^[A-Za-z0-9_.,:\/@+\-=%~]*$/', $value);
		$reference = (bool) preg_match('/\$\{[A-Za-z_][A-Za-z0-9_]*\}/', $value);

		if ($reference && $previous === '' && preg_match('/^[^\s#"\'\\\\]*$/', $value)) {
			return $value;
		}
		if ($reference && $previous === '"') {
			return static::doubleQuote($value, escapeDollar: false);
		}
		if (str_contains($value, '$')) {
			return str_contains($value, "'") || str_contains($value, "\n") ? static::doubleQuote($value) : "'$value'";
		}
		if ($plain && !$previous) {
			return $value;
		}
		if ($previous === "'" && !str_contains($value, "'") && !str_contains($value, "\n")) {
			return "'$value'";
		}

		return static::doubleQuote($value);
	}

	protected static function doubleQuote(string $value, bool $escapeDollar = true): string
	{
		$escaped = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);

		return '"' . ($escapeDollar ? str_replace('$', '\\$', $escaped) : $escaped) . '"';
	}

	/**
	 * What follows a line's `=`, split into its value, the quote it used, and any trailing comment.
	 *
	 * @return array{value: string, quote: string, comment: string}
	 */
	protected static function parse(string $raw): array
	{
		$trimmed = ltrim($raw);
		$quote = $trimmed[0] ?? '';

		if ($quote === "'" && ($end = strpos($trimmed, "'", 1)) !== false) {
			return ['value' => substr($trimmed, 1, $end - 1), 'quote' => "'", 'comment' => substr($trimmed, $end + 1)];
		}

		if ($quote === '"' && preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(.*)$/s', $trimmed, $match)) {
			$value = preg_replace_callback('/\\\\(.)/s', fn ($m) => match ($m[1]) {
				'n' => "\n",
				default => $m[1],
			}, $match[1]);

			return ['value' => $value, 'quote' => '"', 'comment' => $match[2]];
		}

		// Unquoted: a ` #` starts a comment
		if (preg_match('/^(.*?)(\s+#.*)?$/', $raw, $match)) {
			return ['value' => trim($match[1]), 'quote' => '', 'comment' => $match[2] ?? ''];
		}

		return ['value' => trim($raw), 'quote' => '', 'comment' => ''];
	}

	/**
	 * The first line that sets $key (optionally with `export`), or null.
	 *
	 * @return array{text: string, offset: int, prefix: string, value: string}|null
	 */
	protected function line(string $key): ?array
	{
		$pattern = '/^((?:export\s+)?' . preg_quote($key, '/') . '\s*=)([^\n]*)$/m';
		if (!preg_match($pattern, $this->contents, $match, PREG_OFFSET_CAPTURE)) {
			return null;
		}

		return ['text' => $match[0][0], 'offset' => $match[0][1], 'prefix' => $match[1][0], 'value' => $match[2][0]];
	}
}
