<?php

namespace App\Enums;

enum Frameworks
{
	case Laravel;
	/** Laravel for Rust: its own HTTP server, so nginx forwards to it instead of PHP-FPM */
	case LaravelRust;

	public function label(): string
	{
		return match ($this) {
			self::Laravel => 'Laravel',
			self::LaravelRust => 'Laravel for Rust',
		};
	}

	public function usesPhp(): bool
	{
		return $this === self::Laravel;
	}
}
