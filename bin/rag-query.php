<?php

declare(strict_types=1);

require __DIR__ . '/../src/ContextPack.php';

use LaravelLsp\ContextPack;

$project = rtrim(realpath($argv[1] ?? getcwd()) ?: (string) ($argv[1] ?? getcwd()), '/');
$query = implode(' ', array_slice($argv, 2));
$pack = new ContextPack($project);
$limit = (int) (getenv('RAG_LIMIT') ?: 8);
echo $pack->pack($query, $limit), "\n";
