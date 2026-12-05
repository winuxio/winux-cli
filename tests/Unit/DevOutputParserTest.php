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

// Real `laravel dev` output (Laravel for Go): the server and the queue worker are both air
const GO_STARTUP = [
	'[server] go: downloading github.com/fatih/color v1.18.0',
	'[queue] go: downloading github.com/fatih/color v1.18.0',
	'[server] [warning] build.bin is deprecated; set build.entrypoint instead',
	'[queue] Processing jobs from `database:default`. Press Ctrl+C to stop.',
];

const GO_READY = '[server] Server running at `http://127.0.0.1:8200`. Press Ctrl+C to stop.';

const GO_REBUILT = [
	'[server] routes/web.go has changed',
	'[queue] routes/web.go has changed',
	'[server] Stopping. Waiting up to 20s for the work in progress.',
	GO_READY,
];

const GO_TYPE_ERROR = [
	'[server] routes/web.go has changed',
	'[server] # app/routes',
	'[server] routes/web.go:20:17: undefined: undefinedThing',
	'[server] Stopping. Waiting up to 20s for the work in progress.',
	GO_READY,
];

it('follows a Go server starting up', function () {
	$parser = parseDevOutput(GO_STARTUP);
	expect($parser->state)->toBe('building');

	expect($parser->feed(GO_READY))->toBeTrue()
		->and($parser->state)->toBe('running')
		->and($parser->port)->toBe(8200)
		->and($parser->stale)->toBeFalse();
});

it('goes through building to running when a Go rebuild succeeds', function () {
	$parser = parseDevOutput([...GO_STARTUP, GO_READY, GO_REBUILT[0]]);
	expect($parser->state)->toBe('building');

	parseDevOutput(array_slice(GO_REBUILT, 1), $parser);
	expect($parser->state)->toBe('running')->and($parser->error)->toBeNull()->and($parser->stale)->toBeFalse();
});

it('fails a Go build with its errors, staying failed while air serves the previous build', function () {
	$parser = parseDevOutput([...GO_STARTUP, GO_READY, ...array_slice(GO_TYPE_ERROR, 0, 3)]);
	expect($parser->state)->toBe('failed')->and($parser->stale)->toBeFalse();

	parseDevOutput(array_slice(GO_TYPE_ERROR, 3), $parser);
	expect($parser->state)->toBe('failed')
		->and($parser->stale)->toBeTrue()
		->and($parser->port)->toBe(8200)
		->and($parser->error)->toBe("# app/routes\nroutes/web.go:20:17: undefined: undefinedThing");
});

it('fails a Go build on a syntax error', function () {
	$parser = parseDevOutput([
		...GO_STARTUP,
		GO_READY,
		'[server] routes/web.go has changed',
		'[server] # app/routes',
		'[server] routes/web.go:24:1: syntax error: unexpected }, expected expression',
		'[server] Stopping. Waiting up to 20s for the work in progress.',
		GO_READY,
	]);

	expect($parser->state)->toBe('failed')
		->and($parser->stale)->toBeTrue()
		->and($parser->error)->toBe("# app/routes\nroutes/web.go:24:1: syntax error: unexpected }, expected expression");
});

it('keeps a Go error\'s indented lines and "too many errors"', function () {
	$parser = parseDevOutput([
		'[server] routes/web.go has changed',
		'[server] # app/routes',
		'[server] routes/web.go:20:17: not enough arguments in call to greet',
		"[server] \thave (int)",
		"[server] \twant (int, string)",
		'[server] routes/web.go:21:2: undefined: undefinedThing',
		'[server] too many errors',
		'[server] Stopping. Waiting up to 20s for the work in progress.',
		GO_READY,
	]);

	expect($parser->state)->toBe('failed')
		->and($parser->error)->toBe(implode("\n", [
			'# app/routes',
			'routes/web.go:20:17: not enough arguments in call to greet',
			"\thave (int)",
			"\twant (int, string)",
			'routes/web.go:21:2: undefined: undefinedThing',
			'too many errors',
		]));
});

it('fails when the first Go build fails, with nothing to serve', function () {
	$parser = parseDevOutput([
		...GO_STARTUP,
		'[server] # app/routes',
		'[server] routes/web.go:20:17: undefined: undefinedThing',
	]);

	expect($parser->state)->toBe('failed')
		->and($parser->stale)->toBeFalse()
		->and($parser->port)->toBeNull()
		->and($parser->error)->toBe("# app/routes\nroutes/web.go:20:17: undefined: undefinedThing");
});

it('clears a Go failure when a fix is saved, and runs once it is up', function () {
	$parser = parseDevOutput([...GO_STARTUP, GO_READY, ...GO_TYPE_ERROR]);

	parseDevOutput(['[server] routes/web.go has changed', '[queue] routes/web.go has changed'], $parser);
	expect($parser->state)->toBe('building')->and($parser->error)->toBeNull()->and($parser->stale)->toBeFalse();

	parseDevOutput(array_slice(GO_REBUILT, 2), $parser);
	expect($parser->state)->toBe('running')->and($parser->error)->toBeNull()->and($parser->stale)->toBeFalse();
});

it('ignores the Go queue worker\'s copy of a build error', function () {
	$parser = parseDevOutput([
		...GO_STARTUP,
		GO_READY,
		'[queue] routes/web.go has changed',
		'[queue] # app/routes',
		'[queue] routes/web.go:20:17: undefined: undefinedThing',
	]);

	expect($parser->state)->toBe('running')->and($parser->error)->toBeNull();
});

const GO_PANIC = [
	'[server] routes/web.go has changed',
	'[server] Stopping. Waiting up to 20s for the work in progress.',
	'[server] panic: boom',
	'[server]',
	'[server] goroutine 1 [running]:',
	'[server] app/routes.init.0()',
	'[server]         /home/dev/gotest/shop/routes/web.go:21 +0x25',
];

it('fails, not stale, when the Go app panics starting up, with the start of the trace', function () {
	$parser = parseDevOutput([...GO_STARTUP, GO_READY, ...GO_PANIC]);

	expect($parser->state)->toBe('failed')
		->and($parser->stale)->toBeFalse()
		->and($parser->error)->toBe(implode("\n", [
			'panic: boom',
			'',
			'goroutine 1 [running]:',
			'app/routes.init.0()',
			'        /home/dev/gotest/shop/routes/web.go:21 +0x25',
		]));
});

it('keeps only the first lines of a long Go panic trace', function () {
	$parser = parseDevOutput([
		'[server] fatal error: all goroutines are asleep - deadlock!',
		...array_map(fn ($i) => "[server] frame $i", range(1, 30)),
	]);

	expect($parser->state)->toBe('failed')
		->and(explode("\n", $parser->error))->toHaveCount(10)
		->and($parser->error)->toStartWith('fatal error: all goroutines are asleep - deadlock!');
});

it('runs again once a fix for a Go panic is saved', function () {
	$parser = parseDevOutput([...GO_STARTUP, GO_READY, ...GO_PANIC]);

	parseDevOutput(['[server] routes/web.go has changed'], $parser);
	expect($parser->state)->toBe('building')->and($parser->error)->toBeNull();

	parseDevOutput([GO_READY], $parser);
	expect($parser->state)->toBe('running')->and($parser->error)->toBeNull()->and($parser->stale)->toBeFalse();
});
