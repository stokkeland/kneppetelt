<?php

/**
 * Shared start-up for the web front controller and the CLI.
 *
 * Registers the class autoloader and turns PHP warnings into exceptions.
 * It does not read configuration or touch the database.
 */

declare(strict_types=1);

if (!defined('KNEPPETELT_ROOT')) {
    define('KNEPPETELT_ROOT', dirname(__DIR__));
}

// Third-party libraries, when there are any, are committed in vendor/.
if (is_file(KNEPPETELT_ROOT . '/vendor/autoload.php')) {
    require KNEPPETELT_ROOT . '/vendor/autoload.php';
}

// Our own classes: Kneppetelt\Foo\Bar -> src/Foo/Bar.php (PSR-4).
spl_autoload_register(static function (string $class): void {
    $prefix = 'Kneppetelt\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = KNEPPETELT_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Guarded so a missing mbstring extension is reported by `check`, not a crash.
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
