<?php

declare(strict_types=1);

$root = __DIR__;
$pharFile = $root . '/laravel-lsp.phar';
if (is_file($pharFile)) {
    unlink($pharFile);
}

$phar = new Phar($pharFile);
$phar->startBuffering();

foreach (['bin', 'src'] as $dir) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $phar->addFile($file->getPathname(), $relative);
    }
}

$phar->setStub(<<<'STUB'
#!/usr/bin/env php
<?php
Phar::mapPhar('laravel-lsp.phar');
require 'phar://laravel-lsp.phar/bin/laravel-lsp';
__HALT_COMPILER();
STUB);

$phar->stopBuffering();
chmod($pharFile, 0755);
echo 'built ' . $pharFile . ' (' . round(filesize($pharFile) / 1024) . " KB)\n";
