<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

// Test classes: Kneppetelt\Tests\Foo -> tests/Foo.php
spl_autoload_register(static function (string $class): void {
    $prefix = 'Kneppetelt\\Tests\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
