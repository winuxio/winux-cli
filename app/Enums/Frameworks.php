<?php

namespace App\Enums;

use App\Classes\LaravelApp;
use App\Classes\LaravelGo;
use App\Classes\LaravelRust;

enum Frameworks
{
	case Laravel;
	/** Laravel for Rust and Laravel for Go run their own HTTP server, so nginx forwards to it instead of PHP-FPM */
	case LaravelRust;
	case LaravelGo;

	public function label(): string
	{
		return match ($this) {
			self::Laravel => 'Laravel',
			self::LaravelRust => 'Laravel for Rust',
			self::LaravelGo => 'Laravel for Go',
		};
	}

	public function usesPhp(): bool
	{
		return $this === self::Laravel;
	}

	/**
	 * The class that creates and configures a compiled (Rust or Go) app; null for PHP.
	 *
	 * @return class-string<LaravelApp>|null
	 */
	public function app(): ?string
	{
		return match ($this) {
			self::Laravel => null,
			self::LaravelRust => LaravelRust::class,
			self::LaravelGo => LaravelGo::class,
		};
	}

	/** project:create's flag for it: --rust or --go */
	public function option(): ?string
	{
		return match ($this) {
			self::Laravel => null,
			self::LaravelRust => 'rust',
			self::LaravelGo => 'go',
		};
	}

	/** The compiled Laravel app in $path, if it is one */
	public static function detect(string $path): ?self
	{
		foreach ([self::LaravelRust, self::LaravelGo] as $framework) {
			if ($framework->app()::isApp($path)) {
				return $framework;
			}
		}

		return null;
	}
}
