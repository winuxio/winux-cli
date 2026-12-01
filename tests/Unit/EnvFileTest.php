<?php

use App\Classes\EnvFile;

it('reads plain, quoted and commented values', function () {
	$env = EnvFile::fromString(implode("\n", [
		'PLAIN=value',
		'DOUBLE="two words"',
		"SINGLE='a\$b'",
		'ESCAPED="say \"hi\" \\\\ there"',
		'COMMENTED=value # a comment',
		'QUOTED_COMMENT="a # b" # comment',
		'EMPTY=',
		'REFERENCE="${APP_NAME}"',
		'export EXPORTED=yes',
		'# DISABLED=nope',
		'',
	]));

	expect($env->get('PLAIN'))->toBe('value')
		->and($env->get('DOUBLE'))->toBe('two words')
		->and($env->get('SINGLE'))->toBe('a$b')
		->and($env->get('ESCAPED'))->toBe('say "hi" \\ there')
		->and($env->get('COMMENTED'))->toBe('value')
		->and($env->get('QUOTED_COMMENT'))->toBe('a # b')
		->and($env->get('EMPTY'))->toBe('')
		->and($env->get('REFERENCE'))->toBe('${APP_NAME}')
		->and($env->get('EXPORTED'))->toBe('yes')
		->and($env->get('DISABLED'))->toBeNull()
		->and($env->get('MISSING'))->toBeNull();
});

it('does not mistake a key for one that ends the same way', function () {
	$env = EnvFile::fromString("DB_CACHE_CONNECTION=\nDB_CONNECTION=postgres\n");

	expect($env->get('DB_CONNECTION'))->toBe('postgres');

	$env->set('DB_CONNECTION', 'sqlite');
	expect($env->contents())->toBe("DB_CACHE_CONNECTION=\nDB_CONNECTION=sqlite\n");
});

it('changes only the line it sets and keeps comments, order and blank lines', function () {
	$original = "# App\nAPP_NAME=Laravel\nAPP_URL=http://localhost:8000\n\n# Database\nDB_CONNECTION=postgres\n";

	$env = EnvFile::fromString($original)->set('APP_URL', 'https://blog.local.winux.io');

	expect($env->contents())->toBe("# App\nAPP_NAME=Laravel\nAPP_URL=https://blog.local.winux.io\n\n# Database\nDB_CONNECTION=postgres\n");
});

it('appends missing keys, adding a newline the file lacked', function () {
	expect(EnvFile::fromString('A=1')->set('B', '2')->contents())->toBe("A=1\nB=2\n")
		->and(EnvFile::fromString("A=1\n")->set('B', '2')->contents())->toBe("A=1\nB=2\n")
		->and(EnvFile::fromString('')->set('B', '2')->contents())->toBe("B=2\n");
});

it('quotes values so they read back unchanged', function (string $value, string $written) {
	$env = EnvFile::fromString("KEY=old\n")->set('KEY', $value);

	expect($env->contents())->toBe("KEY=$written\n")
		->and($env->get('KEY'))->toBe($value);
})->with([
	'plain' => ['value', 'value'],
	'url' => ['postgres://app:pw@127.0.0.1:5433/app', 'postgres://app:pw@127.0.0.1:5433/app'],
	'percent-encoded' => ['postgres://app:a%24b%20c@127.0.0.1/app', 'postgres://app:a%24b%20c@127.0.0.1/app'],
	'dollar' => ['pa$$word', "'pa\$\$word'"],
	'dollar and spaces' => ['a $b c', "'a \$b c'"],
	'spaces' => ['My App', '"My App"'],
	'hash' => ['abc#def', '"abc#def"'],
	'double quote' => ['say "hi"', '"say \"hi\""'],
	'backslash' => ['a\\b', '"a\\\\b"'],
	'dollar and single quote' => ["it's \$5", '"it\'s \$5"'],
	'empty' => ['', ''],
]);

it('keeps a ${VAR} reference bare or double-quoted like the original', function () {
	$env = EnvFile::fromString("MAIL_FROM_NAME=\${APP_NAME}\nVITE_KEY=\"\${REVERB_APP_KEY}\"\n")
		->set('MAIL_FROM_NAME', '${APP_NAME}')
		->set('VITE_KEY', '${REVERB_APP_KEY}');

	expect($env->contents())->toBe("MAIL_FROM_NAME=\${APP_NAME}\nVITE_KEY=\"\${REVERB_APP_KEY}\"\n");
});

it('single-quotes a new ${VAR} value so it is taken literally', function () {
	expect(EnvFile::fromString('')->set('NEW', '${HOME}/x')->contents())->toBe("NEW='\${HOME}/x'\n");
});

it('keeps the quote style and trailing comment of the line it replaces', function () {
	$env = EnvFile::fromString("A=\"old\"\nB='old'\nC=old # keep me\nD=\"\"\n")
		->set('A', 'new')
		->set('B', 'new')
		->set('C', 'new')
		->set('D', '');

	expect($env->contents())->toBe("A=\"new\"\nB='new'\nC=new # keep me\nD=\"\"\n");
});

it('leaves commented-out keys alone and appends a real one', function () {
	expect(EnvFile::fromString("# SERVER_PORT=8000\n")->set('SERVER_PORT', '8123')->contents())
		->toBe("# SERVER_PORT=8000\nSERVER_PORT=8123\n");
});

it('saves to the file it loaded, or reads a missing one as empty', function () {
	$path = sys_get_temp_dir() . '/winux-env-' . bin2hex(random_bytes(4));

	expect(EnvFile::load($path)->contents())->toBe('');

	file_put_contents($path, "A=1\n");
	expect(EnvFile::load($path)->set('A', '2')->save())->toBeTrue()
		->and(file_get_contents($path))->toBe("A=2\n");

	unlink($path);
});
