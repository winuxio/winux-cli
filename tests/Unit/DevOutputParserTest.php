<?php

use App\Classes\DevOutputParser;

/** Feeds every line, returning the parser */
function parseDevOutput(array $lines, ?DevOutputParser $parser = null): DevOutputParser
{
	$parser ??= new DevOutputParser();
	foreach ($lines as $line) {
		$parser->feed($line);
	}

	return $parser;
}

// Real `laravel dev` output (Laravel for Rust 0.1.3)
const DEV_STARTUP = [
	'[server] > nodemon --watch src --watch Cargo.toml --watch Cargo.lock --watch .env --ext rs,toml,lock,env --delay 300ms --signal SIGTERM --exec "cargo run"',
	'[server] [nodemon] 3.1.11',
	'[server] [nodemon] watching path(s): src/**/* Cargo.toml Cargo.lock .env',
	'[queue] [nodemon] starting `cargo run --quiet -- queue:work`',
	'[server] [nodemon] starting `cargo run`',
	'[server]     Blocking waiting for file lock on package cache',
	'[vite]   VITE+ v1.8.0  ready in 258 ms',
	'[server]     Finished `dev` profile [unoptimized + debuginfo] target(s) in 0.40s',
	'[server]      Running `target/debug/shop`',
];

const DEV_READY = '[server] Server running at `http://127.0.0.1:8123`. Press Ctrl+C to stop.';

const DEV_COMPILE_ERROR = [
	'[server] [nodemon] restarting due to changes...',
	'[server] [nodemon] starting `cargo run`',
	'[server]    Compiling shop v0.1.0 (/home/dev/sites/shop)',
	'[server] warning: unused import: `std::fmt`',
	'[server]  --> src/routes/web.rs:1:5',
	'[server] ',
	'[server] error[E0425]: cannot find value `undefined_value_here` in this scope',
	'[server]  --> src/routes/web.rs:7:19',
	'[server]   |',
	'[server] 7 |     let _broken = undefined_value_here;',
	'[server]   |                   ^^^^^^^^^^^^^^^^^^^^ not found in this scope',
	'[server] ',
	'[queue] error[E0425]: cannot find value `undefined_value_here` in this scope',
	'[server] For more information about this error, try `rustc --explain E0425`.',
	'[server] error: could not compile `shop` (lib) due to 1 previous error',
	'[server] [nodemon] app crashed - waiting for file changes before starting...',
];

it('is building until the server says it runs, then records the port', function () {
	$parser = parseDevOutput(DEV_STARTUP);
	expect($parser->state)->toBe('building');

	expect($parser->feed(DEV_READY))->toBeTrue()
		->and($parser->state)->toBe('running')
		->and($parser->port)->toBe(8123);
});

it('fails with the compiler errors, without warnings or the queue worker\'s copy', function () {
	$parser = parseDevOutput([...DEV_STARTUP, DEV_READY, ...DEV_COMPILE_ERROR]);

	expect($parser->state)->toBe('failed')
		->and($parser->port)->toBe(8123)
		->and($parser->error)->toBe(implode("\n", [
			'error[E0425]: cannot find value `undefined_value_here` in this scope',
			' --> src/routes/web.rs:7:19',
			'  |',
			'7 |     let _broken = undefined_value_here;',
			'  |                   ^^^^^^^^^^^^^^^^^^^^ not found in this scope',
			'',
			'For more information about this error, try `rustc --explain E0425`.',
			'error: could not compile `shop` (lib) due to 1 previous error',
		]));
});

it('stays building through the errors until the server has crashed', function () {
	$parser = parseDevOutput([...DEV_STARTUP, ...array_slice(DEV_COMPILE_ERROR, 0, -1)]);

	expect($parser->state)->toBe('building')
		->and($parser->error)->toBeNull();
});

it('goes back to building when a fix is saved, and to running once it is up', function () {
	$parser = parseDevOutput([...DEV_STARTUP, DEV_READY, ...DEV_COMPILE_ERROR]);

	parseDevOutput(['[server] [nodemon] restarting due to changes...'], $parser);
	expect($parser->state)->toBe('building')->and($parser->error)->toBeNull();

	parseDevOutput([
		'[server] [nodemon] starting `cargo run`',
		'[server]    Compiling shop v0.1.0 (/home/dev/sites/shop)',
		'[server]     Finished `dev` profile [unoptimized + debuginfo] target(s) in 1.74s',
		DEV_READY,
	], $parser);
	expect($parser->state)->toBe('running')->and($parser->error)->toBeNull();
});

it('leaves a compiler panic\'s backtrace frames out of the error', function () {
	$parser = parseDevOutput([
		'[server] error: internal compiler error: encountered incremental compilation error with evaluate_obligation(35f3ee0b)',
		'[server] stack backtrace:',
		'[server]    0:     0x7a83abb84286 - <<std[487760b4f280168c]::sys::backtrace::BacktraceLock>::print',
		'[server]   12:     0x7a83acee149f - rustc_middle[13ba55c8f00fecf3]::verify_ich::incremental_verify_ich',
		'[server]                at /rustc/20ddd0171/library/std/src/panicking.rs:697:5',
		'[server] error: could not compile `shop` (lib) due to 2 previous errors',
		'[server] [nodemon] app crashed - waiting for file changes before starting...',
	]);

	expect($parser->error)->toBe("error: internal compiler error: encountered incremental compilation error with evaluate_obligation(35f3ee0b)\nstack backtrace:\nerror: could not compile `shop` (lib) due to 2 previous errors");
});

it('shows the last output when the app crashes without a compiler error', function () {
	$parser = parseDevOutput([
		...DEV_STARTUP,
		"[server] thread 'main' panicked at src/main.rs:5:10:",
		'[server] Address already in use (os error 98)',
		'[server] [nodemon] app crashed - waiting for file changes before starting...',
	]);

	expect($parser->state)->toBe('failed')
		->and($parser->error)->toStartWith('The app exited. Its last output:')
		->toContain('Address already in use')
		->not->toContain('app crashed');
});

it('ignores colors and works without concurrently\'s prefixes', function () {
	$parser = parseDevOutput([
		"\e[34m[server]\e[39m Server running at `http://127.0.0.1:8200`. Press Ctrl+C to stop.",
	]);
	expect($parser->state)->toBe('running')->and($parser->port)->toBe(8200);

	parseDevOutput(['[nodemon] restarting due to changes...'], $parser);
	expect($parser->state)->toBe('building');
});

it('reports a change only when something changed', function () {
	$parser = new DevOutputParser();

	expect($parser->feed('[server] [nodemon] starting `cargo run`'))->toBeFalse()
		->and($parser->feed('[server]    Compiling shop v0.1.0'))->toBeFalse()
		->and($parser->feed(DEV_READY))->toBeTrue()
		->and($parser->feed('[server] GET     200  /  85.4ms'))->toBeFalse();
});
