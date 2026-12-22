<?php

declare(strict_types=1);

namespace LaravelLsp;

use PDO;

/**
 * Local retrieval store for AI context: dependency versions from lockfiles
 * plus an SQLite FTS5 index over project and dependency source files.
 *
 * Keeps framework knowledge fresh without touching the model: the installed
 * sources on disk are the source of truth, re-indexed on demand.
 */
final class ContextPack
{
    private const EXTENSIONS = [
        'php', 'blade.php', 'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'go', 'rs',
        'json', 'md', 'css', 'scss', 'html', 'vue', 'svelte', 'sql', 'yaml', 'yml', 'toml', 'py', 'rb',
    ];

    private const SKIP_DIRS = [
        '.git', '.hg', '.svn', 'node_modules/.cache', 'storage', 'public/build',
        'target', 'dist', 'build', '.cache', '.next', '.nuxt', 'coverage', 'tmp',
    ];

    private const MAX_FILE_BYTES = 524288;

    private const CHUNK_LINES = 80;

    private const CHUNK_OVERLAP = 10;

    public function __construct(private readonly string $project, private ?string $storeFile = null)
    {
    }

    public function storeFile(): string
    {
        if ($this->storeFile !== null) {
            return $this->storeFile;
        }
        $cacheHome = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') . '/.cache');
        $dir = rtrim((string) $cacheHome, '/') . '/laravel-lsp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        return $this->storeFile = $dir . '/context-' . md5($this->project) . '.sqlite';
    }

    /**
     * Installed versions read from lockfiles and manifests.
     *
     * @return array<string, mixed>
     */
    public function versions(): array
    {
        $project = rtrim($this->project, '/');
        $out = ['php' => [], 'npm' => [], 'go' => null, 'rust' => []];
        $composer = $project . '/composer.lock';
        if (is_file($composer)) {
            $data = json_decode((string) @file_get_contents($composer), true);
            foreach (['packages', 'packages-dev'] as $section) {
                foreach ((array) ($data[$section] ?? []) as $package) {
                    if (is_array($package) && isset($package['name'], $package['version'])) {
                        $out['php'][(string) $package['name']] = (string) $package['version'];
                    }
                }
            }
        }
        $packageJson = $project . '/package.json';
        if (is_file($packageJson)) {
            $data = json_decode((string) @file_get_contents($packageJson), true);
            foreach (['dependencies', 'devDependencies'] as $section) {
                foreach ((array) ($data[$section] ?? []) as $name => $version) {
                    $out['npm'][(string) $name] = (string) $version;
                }
            }
        }
        if (is_file($project . '/go.mod')) {
            $out['go'] = trim((string) @file_get_contents($project . '/go.mod'));
        }
        $cargo = $project . '/Cargo.lock';
        if (is_file($cargo)) {
            if (preg_match_all('/^name = "([^"]+)"\nversion = "([^"]+)"/m', (string) @file_get_contents($cargo), $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $out['rust'][$m[1]] = $m[2];
                }
            }
        }

        return $out;
    }

    /**
     * One-line summary like "Laravel 13.40 · React 20 · Go 1.27".
     */
    public function versionsSummary(): string
    {
        $versions = $this->versions();
        $parts = [];
        $php = $versions['php'];
        if (isset($php['laravel/framework'])) {
            $parts[] = 'Laravel ' . ltrim((string) $php['laravel/framework'], 'v');
        }
        if (isset($php['php'])) {
            $parts[] = 'PHP ' . $php['php'];
        }
        $npm = $versions['npm'];
        foreach (['next', 'react', 'vue', 'svelte', 'typescript'] as $name) {
            if (isset($npm[$name])) {
                $parts[] = $name . ' ' . ltrim((string) $npm[$name], '^~');
            }
        }
        if (is_string($versions['go']) && preg_match('/^go ([\d.]+)/m', $versions['go'], $m)) {
            $parts[] = 'Go ' . $m[1];
        }

        return implode(' · ', $parts);
    }

    /**
     * (Re)builds the full-text index. Returns counters.
     *
     * @return array{files:int, chunks:int, bytes:int, seconds:float}
     */
    public function index(int $maxFiles = 20000, int $maxBytes = 209715200): array
    {
        $started = microtime(true);
        $db = $this->db();
        $db->exec('DELETE FROM chunks');
        $files = 0;
        $chunks = 0;
        $bytes = 0;
        $insert = $db->prepare('INSERT INTO chunks (path, start_line, content) VALUES (?, ?, ?)');
        $db->beginTransaction();
        foreach ($this->fileList() as $file) {
            if ($files >= $maxFiles || $bytes >= $maxBytes) {
                break;
            }
            $size = @filesize($file);
            if (!is_int($size) || $size === 0 || $size > self::MAX_FILE_BYTES) {
                continue;
            }
            $source = @file_get_contents($file);
            if (!is_string($source) || str_contains(substr($source, 0, 4096), "\0")) {
                continue;
            }
            $relative = str_starts_with($file, rtrim($this->project, '/') . '/')
                ? substr($file, strlen(rtrim($this->project, '/')) + 1)
                : $file;
            foreach ($this->chunks($source) as [$line, $content]) {
                $insert->execute([$relative, $line, $content]);
                $chunks++;
            }
            $files++;
            $bytes += $size;
        }
        $db->commit();
        $this->writeMeta($db, 'indexed_at', (string) time());

        return ['files' => $files, 'chunks' => $chunks, 'bytes' => $bytes, 'seconds' => round(microtime(true) - $started, 2)];
    }

    /**
     * Top matching chunks for a free-text query.
     *
     * @return list<array{path:string, line:int, snippet:string}>
     */
    public function query(string $query, int $limit = 8): array
    {
        if (!is_file($this->storeFile())) {
            return [];
        }
        $tokens = preg_split('/[^A-Za-z0-9_]+/', strtolower($query)) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $t): bool => strlen($t) >= 2));
        if ($tokens === []) {
            return [];
        }
        $expr = implode(' OR ', array_map(static fn (string $t): string => '"' . str_replace('"', '', $t) . '"*', array_slice($tokens, 0, 12)));
        $db = $this->db();
        try {
            $stmt = $db->prepare('SELECT path, start_line, snippet(chunks, 2, \'…\', \'…\', \'…\', 14) AS snippet FROM chunks WHERE chunks MATCH ? ORDER BY rank LIMIT ?');
            $stmt->execute([$expr, max(1, $limit)]);
        } catch (\Throwable) {
            return [];
        }
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'path' => (string) $row['path'],
                'line' => (int) $row['start_line'],
                'snippet' => (string) $row['snippet'],
            ];
        }

        return $rows;
    }

    /**
     * Markdown context block for a prompt: installed versions plus retrieved
     * snippets.
     */
    public function pack(string $query, int $limit = 8): string
    {
        $out = [];
        $summary = $this->versionsSummary();
        if ($summary !== '') {
            $out[] = 'Project stack: ' . $summary;
        }
        $rows = $this->query($query, $limit);
        if ($rows !== []) {
            $out[] = 'Relevant code from this machine (prefer it over memory):';
            foreach ($rows as $row) {
                $out[] = "--- {$row['path']}:{$row['line']} ---\n{$row['snippet']}";
            }
        }

        return implode("\n\n", $out);
    }

    private function db(): PDO
    {
        $db = new PDO('sqlite:' . $this->storeFile());
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE VIRTUAL TABLE IF NOT EXISTS chunks USING fts5(path, start_line UNINDEXED, content, tokenize = \'unicode61\')');
        $db->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT)');

        return $db;
    }

    private function writeMeta(PDO $db, string $key, string $value): void
    {
        $stmt = $db->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $stmt->execute([$key, $value]);
    }

    /**
     * @return iterable<string>
     */
    private function fileList(): iterable
    {
        $root = rtrim($this->project, '/');
        if (!is_dir($root)) {
            return;
        }
        $seen = [];
        $candidates = [$root];
        // Dependency sources next to the project are indexed too, so the
        // model sees the installed framework version rather than its memory.
        foreach (['vendor', 'node_modules'] as $dep) {
            if (is_dir($root . '/' . $dep)) {
                $candidates[] = $root . '/' . $dep;
            }
        }
        foreach ($candidates as $base) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $current): bool {
                        if (!$current->isDir()) {
                            return true;
                        }
                        $name = $current->getFilename();
                        $path = str_replace('\\', '/', $current->getPathname());
                        if ($name === '.git' || $name === '.hg' || $name === '.svn') {
                            return false;
                        }
                        foreach (self::SKIP_DIRS as $skip) {
                            if (str_ends_with($path, '/' . $skip) || $name === $skip) {
                                return false;
                            }
                        }

                        return true;
                    }
                )
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $path = $file->getPathname();
                if (isset($seen[$path]) || !$this->isSource($path)) {
                    continue;
                }
                $seen[$path] = true;
                yield $path;
            }
        }
    }

    private function isSource(string $path): bool
    {
        $lower = strtolower($path);
        foreach (self::EXTENSIONS as $extension) {
            if (str_ends_with($lower, '.' . $extension)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{0:int, 1:string}>
     */
    private function chunks(string $source): array
    {
        $lines = preg_split('/\R/', $source) ?: [];
        $total = count($lines);
        if ($total === 0) {
            return [];
        }
        $chunks = [];
        $start = 0;
        while ($start < $total) {
            $slice = array_slice($lines, $start, self::CHUNK_LINES);
            $chunks[] = [$start + 1, implode("\n", $slice)];
            if ($start + self::CHUNK_LINES >= $total) {
                break;
            }
            $start += self::CHUNK_LINES - self::CHUNK_OVERLAP;
        }

        return $chunks;
    }
}
