<?php

/**
 * Простой watcher для серверных тестов без внешних зависимостей.
 *
 * Следит за изменениями каталогов server/ и tests/ и при каждом
 * изменении запускает PHPUnit. Запуск:
 *
 *   composer test:watch
 *   # либо
 *   php tests/server/watch.php
 */

$root = dirname(__DIR__, 2);

// Каталоги и расширения, за которыми следим.
$watchDirs = [
    $root . '/server',
    $root . '/tests',
];
$extensions = ['php', 'xml'];

// CLI PHPUnit внутри vendor.
$phpunit = $root . '/vendor/phpunit/phpunit/phpunit';

if (! is_file($phpunit)) {
    fwrite(STDERR, "PHPUnit не найден: $phpunit\n");
    fwrite(STDERR, "Установите зависимости: composer install\n");
    exit(1);
}

/** Считает сигнатуру (путь + mtime + size) всех отслеживаемых файлов. */
function snapshot(array $dirs, array $extensions): array
{
    $signatures = [];
    foreach ($dirs as $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            if (! in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }
            $signatures[$file->getPathname()] = $file->getMTime() . ':' . $file->getSize();
        }
    }
    return $signatures;
}

/** Запускает PHPUnit в отдельном процессе, стримя вывод в текущий терминал. */
function runTests(string $phpunit, string $root): void
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpunit);
    passthru($cmd, $code);

    $stamp = date('H:i:s');
    if ($code === 0) {
        echo "\033[32m[watch $stamp] тесты пройдены\033[0m\n";
    } else {
        echo "\033[31m[watch $stamp] тесты упали (код $code)\033[0m\n";
    }
}

echo "PHPUnit watch запущен. Слежу за server/ и tests/. Ctrl+C для выхода.\n\n";

runTests($phpunit, $root);
$previous = snapshot($watchDirs, $extensions);

while (true) {
    usleep(500_000); // 0.5s
    $current = snapshot($watchDirs, $extensions);
    if ($current !== $previous) {
        $previous = $current;
        echo "\n[watch] изменения обнаружены — перезапуск...\n";
        runTests($phpunit, $root);
        $previous = snapshot($watchDirs, $extensions);
    }
}
