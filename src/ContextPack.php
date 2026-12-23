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

    /**
     * OpenAI-compatible embedding endpoint, or null when disabled.
     */
    private function embedUrl(): ?string
    {
        $url = getenv('LARAVEL_LSP_EMBED_URL');
        if ($url === '0') {
            return null;
        }
        if (!is_string($url) || $url === '') {
            $url = 'http://127.0.0.1:8081';
        }
        if (getenv('RAG_HYBRID') !== '1') {
            // Hybrid rerank is opt-in until it measurably beats plain FTS.
            return null;
        }

        return rtrim($url, '/');
    }

    /**
     * @param list<string> $texts
     * @return list<list<float>>|null
     */
    private function embedMany(array $texts): ?array
    {
        $base = $this->embedUrl();
        if ($base === null || $texts === []) {
            return null;
        }
        $ch = curl_init($base . '/v1/embeddings');
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['model' => 'bge', 'input' => array_values($texts)]),
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        if (!is_string($response)) {
            return null;
        }
        $decoded = json_decode($response, true);
        $vectors = [];
        foreach ((array) ($decoded['data'] ?? []) as $item) {
            if (is_array($item['embedding'] ?? null)) {
                $vectors[] = array_map('floatval', $item['embedding']);
            }
        }

        return count($vectors) === count($texts) ? $vectors : null;
    }

    private function blobFor(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /**
     * @return list<float>
     */
    private function vectorFromBlob(string $blob): array
    {
        $values = unpack('g*', $blob);

        return is_array($values) ? array_values($values) : [];
    }

    private function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na += $a[$i] * $a[$i];
            $nb += $b[$i] * $b[$i];
        }
        if ($na <= 0.0 || $nb <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($na) * sqrt($nb));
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
     * (Re)builds the index incrementally: unchanged files keep their chunks.
     *
     * @return array{files:int, skipped:int, chunks:int, embedded:int, bytes:int, seconds:float}
     */
    public function index(int $maxFiles = 20000, int $maxBytes = 209715200): array
    {
        $started = microtime(true);
        $db = $this->db();
        // Bulk-load pragmas: durability is not needed for a rebuildable cache.
        $db->exec('PRAGMA synchronous = OFF');
        $db->exec('PRAGMA journal_mode = MEMORY');
        $db->exec('PRAGMA cache_size = -64000');
        $db->exec('PRAGMA temp_store = MEMORY');
        $known = [];
        foreach ($db->query('SELECT path, size, mtime FROM files')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $known[(string) $row['path']] = [(int) $row['size'], (int) $row['mtime']];
        }
        $files = 0;
        $skipped = 0;
        $chunks = 0;
        $bytes = 0;
        $pendingVectors = [];
        $insert = $db->prepare('INSERT INTO chunks (path, start_line, content) VALUES (?, ?, ?)');
        $deleteVectors = $db->prepare('DELETE FROM embeddings WHERE chunk_id IN (SELECT rowid FROM chunks WHERE path = ?)');
        $deleteChunks = $db->prepare('DELETE FROM chunks WHERE path = ?');
        $saveFile = $db->prepare('INSERT INTO files (path, size, mtime) VALUES (?, ?, ?) ON CONFLICT(path) DO UPDATE SET size = excluded.size, mtime = excluded.mtime');
        $embedMax = (int) (getenv('RAG_EMBED_MAX') ?: 4000);
        $db->beginTransaction();
        foreach ($this->fileList() as $file) {
            if ($files + $skipped >= $maxFiles || $bytes >= $maxBytes) {
                break;
            }
            $size = @filesize($file);
            $mtime = @filemtime($file);
            if (!is_int($size) || $size === 0 || $size > self::MAX_FILE_BYTES || !is_int($mtime)) {
                continue;
            }
            $relative = str_starts_with($file, rtrim($this->project, '/') . '/')
                ? substr($file, strlen(rtrim($this->project, '/')) + 1)
                : $file;
            if (isset($known[$relative]) && $known[$relative] === [$size, $mtime]) {
                $skipped++;
                // Backfill vectors for unchanged files that were indexed
                // before embeddings existed (or were cut off by the cap).
                if ($this->embeddable($relative) && count($pendingVectors) < $embedMax) {
                    $missing = $db->prepare('SELECT rowid, content FROM chunks WHERE path = ? AND rowid NOT IN (SELECT chunk_id FROM embeddings) LIMIT 64');
                    $missing->execute([$relative]);
                    foreach ($missing->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        if (count($pendingVectors) >= $embedMax) {
                            break;
                        }
                        $pendingVectors[] = [(int) $row['rowid'], (string) $row['content']];
                    }
                }
                continue;
            }
            $source = @file_get_contents($file);
            if (!is_string($source) || str_contains(substr($source, 0, 4096), "\0")) {
                continue;
            }
            if (isset($known[$relative])) {
                // FTS5 has no index on path: deleting is a full scan, so only
                // do it for files that actually have stale chunks.
                $deleteVectors->execute([$relative]);
                $deleteChunks->execute([$relative]);
            }
            $embeddable = $this->embeddable($relative);
            foreach ($this->chunks($source) as [$line, $content]) {
                $insert->execute([$relative, $line, $content]);
                $chunks++;
                if ($embeddable && count($pendingVectors) < $embedMax) {
                    $pendingVectors[] = [(int) $db->lastInsertId(), $content];
                }
            }
            $saveFile->execute([$relative, $size, $mtime]);
            $files++;
            $bytes += $size;
        }
        $db->commit();
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA synchronous = NORMAL');
        $embedded = $this->storeVectors($db, $pendingVectors);
        $this->writeMeta($db, 'indexed_at', (string) time());

        return ['files' => $files, 'skipped' => $skipped, 'chunks' => $chunks, 'embedded' => $embedded, 'bytes' => $bytes, 'seconds' => round(microtime(true) - $started, 2)];
    }

    private function embeddable(string $relative): bool
    {
        if ($this->embedUrl() === null) {
            return false;
        }
        $normalized = str_replace('\\', '/', $relative);
        if (str_starts_with($normalized, 'vendor/') || str_starts_with($normalized, 'node_modules/') || str_starts_with($normalized, '/')) {
            return false;
        }

        return true;
    }

    /**
     * @param list<array{0:int, 1:string}> $pending
     */
    private function storeVectors(PDO $db, array $pending): int
    {
        if ($pending === []) {
            return 0;
        }
        $insert = $db->prepare('INSERT OR REPLACE INTO embeddings (chunk_id, vector) VALUES (?, ?)');
        $stored = 0;
        foreach (array_chunk($pending, 16) as $batch) {
            $vectors = $this->embedMany(array_map(static fn (array $entry): string => substr($entry[1], 0, 1000), $batch));
            if ($vectors === null) {
                break;
            }
            foreach ($batch as $index => $entry) {
                if (!isset($vectors[$index])) {
                    continue;
                }
                $insert->execute([$entry[0], $this->blobFor($vectors[$index])]);
                $stored++;
            }
        }

        return $stored;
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
        $limit = max(1, $limit);
        $candidates = min(64, max($limit * 8, 32));
        try {
            $stmt = $db->prepare('SELECT rowid AS id, path, start_line, snippet(chunks, 2, \'…\', \'…\', \'…\', 14) AS snippet FROM chunks WHERE chunks MATCH ? ORDER BY rank LIMIT ?');
            $stmt->execute([$expr, $candidates]);
        } catch (\Throwable) {
            return [];
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        // Hybrid rerank: cosine over stored embeddings for the FTS candidates.
        if ($this->embedUrl() !== null) {
            $vectors = $this->embedMany([$query]);
            $queryVector = $vectors[0] ?? null;
            if ($queryVector !== null) {
                $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $vstmt = $db->prepare('SELECT chunk_id, vector FROM embeddings WHERE chunk_id IN (' . $placeholders . ')');
                $vstmt->execute($ids);
                $byId = [];
                foreach ($vstmt->fetchAll(PDO::FETCH_ASSOC) as $vectorRow) {
                    $byId[(int) $vectorRow['chunk_id']] = $this->vectorFromBlob((string) $vectorRow['vector']);
                }
                if ($byId !== []) {
                    $scored = [];
                    foreach ($rows as $order => $row) {
                        $vector = $byId[(int) $row['id']] ?? null;
                        $score = $vector !== null ? $this->cosine($queryVector, $vector) : 0.0;
                        $scored[] = ['row' => $row, 'rank' => $score - $order * 0.0001];
                    }
                    usort($scored, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);
                    $rows = array_map(static fn (array $entry): array => $entry['row'], $scored);
                }
            }
        }

        $result = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $result[] = [
                'path' => (string) $row['path'],
                'line' => (int) $row['start_line'],
                'snippet' => (string) $row['snippet'],
            ];
        }

        return $result;
    }

    /**
     * Query plus the neighbouring chunks of each hit, so the model sees the
     * whole method/class instead of a 80-line window cut in the middle.
     *
     * @return list<array{path:string, line:int, snippet:string}>
     */
    public function queryExpanded(string $query, int $limit = 8, int $radius = 1): array
    {
        $rows = $this->query($query, $limit);
        if ($rows === [] || $radius <= 0) {
            return $rows;
        }
        $db = $this->db();
        $span = self::CHUNK_LINES * $radius;
        $neighbor = $db->prepare('SELECT path, start_line, content FROM chunks WHERE path = ? AND start_line BETWEEN ? AND ? ORDER BY start_line');
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $seen[$row['path'] . ':' . $row['line']] = true;
            $out[] = $row;
        }
        foreach ($rows as $row) {
            try {
                $neighbor->execute([$row['path'], max(1, $row['line'] - $span), $row['line'] + $span]);
            } catch (\Throwable) {
                continue;
            }
            foreach ($neighbor->fetchAll(PDO::FETCH_ASSOC) as $entry) {
                $nkey = (string) $entry['path'] . ':' . (int) $entry['start_line'];
                if (isset($seen[$nkey])) {
                    continue;
                }
                $seen[$nkey] = true;
                $out[] = [
                    'path' => (string) $entry['path'],
                    'line' => (int) $entry['start_line'],
                    'snippet' => substr((string) $entry['content'], 0, 500),
                ];
            }
        }

        return array_slice($out, 0, max(count($rows), $limit * (2 * $radius + 1)));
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
        $rows = $this->queryExpanded($query, $limit, 1);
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
        $db->exec('CREATE TABLE IF NOT EXISTS embeddings (chunk_id INTEGER PRIMARY KEY, vector BLOB)');
        $db->exec('CREATE TABLE IF NOT EXISTS files (path TEXT PRIMARY KEY, size INTEGER, mtime INTEGER)');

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
        $goModCache = getenv('GOMODCACHE');
        if (!is_string($goModCache) || $goModCache === '') {
            $goPath = getenv('GOPATH');
            $goModCache = (is_string($goPath) && $goPath !== '' ? $goPath : (getenv('HOME') . '/go')) . '/pkg/mod';
        }
        if (is_dir($goModCache)) {
            $candidates[] = $goModCache;
        }
        $cargoHome = getenv('CARGO_HOME');
        $cargoRegistry = (is_string($cargoHome) && $cargoHome !== '' ? $cargoHome : (getenv('HOME') . '/.cargo')) . '/registry/src';
        if (is_dir($cargoRegistry)) {
            $candidates[] = $cargoRegistry;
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
