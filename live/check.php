<?php

declare(strict_types=1);

// The hand-run live check (task LG-25): php live/check.php <preset>
//
// It sends REAL requests to the REAL provider of the preset, with the key in your environment, and that may cost
// money. Only a person runs it. The test suite, `composer check` and CI never do. See live/README.md.

use OrganiseYou\LlmGateway\Live\LiveCheck;
use OrganiseYou\LlmGateway\Live\Printer;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

// The backstop: no trace keeps the arguments of a call (a key is one of them somewhere), and an exception that
// escapes everything is shown by its class only, never by its text or its trace.
ini_set('zend.exception_ignore_args', '1');
set_exception_handler(static function (Throwable $thrown): void {
    fwrite(STDERR, 'The live check stopped on an exception of class ' . $thrown::class . ".\n");

    exit(1);
});

$root = dirname(__DIR__);
if (! is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run composer install first, with the dev dependencies (Guzzle and the preset definitions under tests/Presets).\n");

    exit(2);
}

require $root . '/vendor/autoload.php';
require __DIR__ . '/src/PresetTable.php';
require __DIR__ . '/src/TokenFromVariable.php';
require __DIR__ . '/src/Plan.php';
require __DIR__ . '/src/Reading.php';
require __DIR__ . '/src/Environment.php';
require __DIR__ . '/src/Printer.php';
require __DIR__ . '/src/LiveCheck.php';

$given = $_SERVER['argv'] ?? [];
$arguments = is_array($given) ? array_values(array_filter($given, 'is_string')) : [];

exit(LiveCheck::run($arguments, getenv(), new Printer(STDOUT)));
