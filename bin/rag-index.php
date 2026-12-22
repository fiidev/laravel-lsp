<?php

declare(strict_types=1);

require __DIR__ . '/../src/ContextPack.php';

use LaravelLsp\ContextPack;

$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$pack = new ContextPack($project);
$stats = $pack->index();
printf(
    "indexed %d files, %d chunks, %.1f MB in %.2fs -> %s\n",
    $stats['files'],
    $stats['chunks'],
    $stats['bytes'] / 1048576,
    $stats['seconds'],
    $pack->storeFile()
);
$summary = $pack->versionsSummary();
if ($summary !== '') {
    echo 'versions: ', $summary, "\n";
}
