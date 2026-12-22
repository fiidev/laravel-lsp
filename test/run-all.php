<?php

declare(strict_types=1);

/**
 * Runs every test/*-test.php (sorted) plus the full LSP client test when a
 * project directory is given.
 *
 * Usage: php test/run-all.php [laravel-project-dir]
 */

$root = dirname(__DIR__);
$project = $argv[1] ?? null;
$tests = glob(__DIR__ . '/*-test.php') ?: [];
sort($tests);

$jobs = [];
foreach ($tests as $test) {
    $jobs[] = [basename($test), [PHP_BINARY, $test]];
}
if ($project !== null) {
    putenv('LSP_PROJECT=' . $project);
    $jobs[] = ['client.php', [PHP_BINARY, __DIR__ . '/client.php', $project]];
}

$failed = 0;
foreach ($jobs as [$name, $command]) {
    $start = microtime(true);
    $process = proc_open($command, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $root);
    if (!is_resource($process)) {
        fwrite(STDERR, "FAIL {$name} (could not start)\n");
        $failed++;
        continue;
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $elapsed = sprintf('%.1fs', microtime(true) - $start);
    if ($code === 0) {
        echo "PASS {$name} ({$elapsed})\n";
        continue;
    }
    $failed++;
    echo "FAIL {$name} ({$elapsed}, exit {$code})\n";
    $tail = trim((string) $stdout . "\n" . (string) $stderr);
    $lines = preg_split('/\R/', $tail) ?: [];
    foreach (array_slice($lines, -8) as $line) {
        echo '  ' . $line . "\n";
    }
}

echo $failed === 0 ? "all good\n" : "{$failed} failed\n";
exit($failed === 0 ? 0 : 1);
