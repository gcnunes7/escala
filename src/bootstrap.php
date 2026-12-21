<?php
declare(strict_types=1);

// Carrega as classes do Win.Calend (sem Composer).

spl_autoload_register(static function (string $class): void {
    $prefix = 'WinCalend\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
