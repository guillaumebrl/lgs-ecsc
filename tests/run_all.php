<?php

declare(strict_types=1);

/**
 * Lance tous les tests automatisés : php tests/run_all.php
 * Chaque fichier s'exécute dans un processus séparé avec une base SQLite temporaire.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$failures = 0;
foreach (['association_test.php', 'exchange_test.php', 'exchange_run_test.php', 'official_test.php'] as $file) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $file) . ' 2>&1', $output, $code);
    printf("%-22s %s\n", $file, end($output) ?: '');
    if ($code !== 0) {
        $failures++;
        echo implode("\n", $output), "\n";
    }
}
exit($failures > 0 ? 1 : 0);
