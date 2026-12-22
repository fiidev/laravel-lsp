<?php

declare(strict_types=1);

require __DIR__ . '/assert.php';
require __DIR__ . '/../src/ContextPack.php';

use LaravelLsp\ContextPack;

$dir = sys_get_temp_dir() . '/laravel-lsp-context-' . getmypid();
exec('rm -rf ' . escapeshellarg($dir));
@mkdir($dir . '/app', 0777, true);
@mkdir($dir . '/vendor/acme/support/src', 0777, true);

file_put_contents($dir . '/composer.lock', json_encode([
    'packages' => [
        ['name' => 'laravel/framework', 'version' => 'v13.40.0'],
        ['name' => 'acme/support', 'version' => 'v2.1.0'],
    ],
]));
file_put_contents($dir . '/package.json', json_encode(['dependencies' => ['react' => '^20.0.0', 'next' => '16.1.0']]));
file_put_contents($dir . '/app/PaymentGateway.php', "<?php\n\nclass PaymentGateway\n{\n    public function chargeCard(string \$token): bool\n    {\n        return \$token !== '';\n    }\n}\n");
file_put_contents($dir . '/vendor/acme/support/src/Helper.php', "<?php\n\nnamespace Acme\\Support;\n\nfunction refundTransaction(int \$id): void\n{\n}\n");

$pack = new ContextPack($dir, $dir . '/store.sqlite');
$summary = $pack->versionsSummary();
assert_contains('Laravel 13.40.0', $summary, 'versions summary has laravel');
assert_contains('react', $summary, 'versions summary has react');

assert_count(0, $pack->query('chargeCard'), 'query before indexing is empty');

$stats = $pack->index(200, 10485760);
assert_true($stats['files'] >= 2, 'index counted files');
assert_true($stats['chunks'] >= 2, 'index counted chunks');
assert_true($stats['seconds'] >= 0.0, 'index timing recorded');

$rows = $pack->query('chargeCard');
assert_true($rows !== [], 'query finds project code');
assert_same('app/PaymentGateway.php', $rows[0]['path'] ?? null, 'query ranks project file');
assert_contains('chargeCard', $rows[0]['snippet'] ?? '', 'snippet contains the match');

$rows = $pack->query('refundTransaction');
$paths = array_column($rows, 'path');
assert_true(in_array('vendor/acme/support/src/Helper.php', $paths, true), 'vendor source is searchable');

assert_count(0, $pack->query('zzzznotfound'), 'unknown query is empty');
$packed = $pack->pack('chargeCard', 3);
assert_contains('Project stack:', $packed, 'pack includes stack');
assert_contains('Relevant code from this machine', $packed, 'pack includes retrieval header');

exec('rm -rf ' . escapeshellarg($dir));
exit(test_summary());
