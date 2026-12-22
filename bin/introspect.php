<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Casts\Attribute as EloquentAttribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Component;

ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$project = $argv[1] ?? getcwd();
$project = rtrim(realpath($project) ?: (string) $project, '/');

if (!is_file($project . '/vendor/autoload.php')) {
    fwrite(STDERR, "vendor/autoload.php not found in {$project}\n");
    exit(1);
}

require $project . '/vendor/autoload.php';

try {
    $app = require $project . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
} catch (Throwable $e) {
    fwrite(STDERR, 'bootstrap failed: ' . $e->getMessage() . "\n");
    exit(1);
}

function docSummary(string|false $doc): string
{
    if ($doc === false || $doc === '') {
        return '';
    }
    $doc = preg_replace('/^\/\*\*|\*\/$/m', '', $doc);
    $lines = [];
    foreach (preg_split('/\R/', $doc) ?: [] as $line) {
        $line = trim(preg_replace('/^\s*\*\s?/', '', $line) ?? '');
        if ($line === '' || str_starts_with($line, '@')) {
            continue;
        }
        $lines[] = $line;
        if (count($lines) >= 2) {
            break;
        }
    }

    return trim(implode(' ', $lines));
}

function methodInfo(ReflectionMethod $method): array
{
    $params = [];
    foreach ($method->getParameters() as $param) {
        $text = $param->hasType() ? $param->getType() . ' ' : '';
        $text .= $param->isVariadic() ? '...' : '';
        $text .= '$' . $param->getName();
        if ($param->isOptional() && !$param->isVariadic()) {
            $text .= $param->isDefaultValueAvailable()
                ? ' = ' . var_export($param->getDefaultValue(), true)
                : ' = null';
        }
        $params[] = $text;
    }
    $return = $method->hasReturnType() ? ': ' . $method->getReturnType() : '';

    return [
        'name' => $method->getName(),
        'signature' => ($method->isStatic() ? 'static ' : '')
            . $method->getName() . '(' . implode(', ', $params) . ')' . $return,
        'declaring' => $method->getDeclaringClass()->getName(),
        'summary' => docSummary($method->getDocComment()),
        'file' => $method->getFileName() ?: null,
        'line' => $method->getStartLine() ?: null,
    ];
}

function ilFiles(string $dir, string $suffix = '.php'): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), $suffix)) {
                $files[] = $f->getPathname();
            }
        }
    } catch (Throwable) {
    }
    sort($files);

    return $files;
}

function ilLineAt(string $source, int $offset): int
{
    return substr_count(substr($source, 0, max(0, $offset)), "\n") + 1;
}

/** @return array{0:string,1:int}|null inner text and offset after the closing bracket. */
function ilBalanced(string $s, int $start): ?array
{
    $pairs = ['[' => ']', '(' => ')', '{' => '}'];
    $open = $s[$start] ?? '';
    if (!isset($pairs[$open])) {
        return null;
    }
    $close = $pairs[$open];
    $depth = 0;
    $len = strlen($s);
    $quote = null;
    for ($i = $start; $i < $len; $i++) {
        $c = $s[$i];
        if ($quote !== null) {
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($c === '"' || $c === "'") {
            $quote = $c;
            continue;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '/') {
            $nl = strpos($s, "\n", $i);
            if ($nl === false) {
                break;
            }
            $i = $nl;
            continue;
        }
        if ($c === '#') {
            $nl = strpos($s, "\n", $i);
            if ($nl === false) {
                break;
            }
            $i = $nl;
            continue;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
            $end = strpos($s, '*/', $i + 2);
            if ($end === false) {
                break;
            }
            $i = $end + 1;
            continue;
        }
        if ($c === $open) {
            $depth++;
        } elseif ($c === $close) {
            $depth--;
            if ($depth === 0) {
                return [substr($s, $start + 1, $i - $start - 1), $i + 1];
            }
        }
    }

    return null;
}

function ilCallArgs(string $s, int $openParen): ?array
{
    $b = ilBalanced($s, $openParen);
    if ($b === null) {
        return null;
    }

    return ilSplitTopLevel($b[0], ',');
}

function ilSplitTopLevel(string $s, string $delimiter): array
{
    $parts = [];
    $depth = 0;
    $len = strlen($s);
    $quote = null;
    $start = 0;
    $dlen = strlen($delimiter);
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($quote !== null) {
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($c === '"' || $c === "'") {
            $quote = $c;
            continue;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '/') {
            $nl = strpos($s, "\n", $i);
            if ($nl === false) {
                break;
            }
            $i = $nl;
            continue;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
            $end = strpos($s, '*/', $i + 2);
            if ($end === false) {
                break;
            }
            $i = $end + 1;
            continue;
        }
        if ($c === '(' || $c === '[' || $c === '{') {
            $depth++;
            continue;
        }
        if ($c === ')' || $c === ']' || $c === '}') {
            $depth--;
            continue;
        }
        if ($depth === 0 && substr($s, $i, $dlen) === $delimiter) {
            $parts[] = substr($s, $start, $i - $start);
            $i += $dlen - 1;
            $start = $i + 1;
        }
    }
    $parts[] = substr($s, $start);

    return array_values(array_filter($parts, static fn (string $p): bool => trim($p) !== ''));
}

function ilUnquote(string $s): string
{
    $s = trim($s);
    if (strlen($s) < 2) {
        return $s;
    }
    $q = $s[0];
    if (($q === "'" || $q === '"') && str_ends_with($s, $q)) {
        $body = substr($s, 1, -1);
        if ($q === "'") {
            return str_replace(["\\\\", "\\'"], ["\\", "'"], $body);
        }

        return stripcslashes($body);
    }

    return $s;
}

function ilArrayKey(string $raw): string|int|null
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if ($raw[0] === "'" || $raw[0] === '"') {
        return ilUnquote($raw);
    }
    if (preg_match('/^-?\d+$/', $raw)) {
        return (int) $raw;
    }
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $raw)) {
        return $raw;
    }

    return null;
}

/** @return list<array{key:string|int|null,value:string}> */
function ilArrayEntries(string $inner): array
{
    $entries = [];
    foreach (ilSplitTopLevel($inner, ',') as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $arrow = ilSplitTopLevel($part, '=>');
        if (count($arrow) >= 2) {
            $keyRaw = array_shift($arrow);
            $entries[] = ['key' => ilArrayKey((string) $keyRaw), 'value' => trim(implode('=>', $arrow))];
        } else {
            $entries[] = ['key' => null, 'value' => $part];
        }
    }

    return $entries;
}

function ilParseUses(string $source): array
{
    $uses = [];
    if (!preg_match_all('/^use\s+([^;]+);/m', $source, $matches)) {
        return $uses;
    }
    foreach ($matches[1] as $clause) {
        $clause = trim($clause);
        if (preg_match('/^(function|const)\s+/i', $clause)) {
            continue;
        }
        if (preg_match('/^(.+)\\\\\{(.+)\}$/', $clause, $group)) {
            $prefix = trim($group[1], '\\ ') . '\\';
            foreach (explode(',', $group[2]) as $item) {
                ilAddUse($uses, trim($prefix . trim($item)));
            }
            continue;
        }
        foreach (explode(',', $clause) as $item) {
            ilAddUse($uses, trim($item));
        }
    }

    return $uses;
}

function ilAddUse(array &$uses, string $item): void
{
    if ($item === '') {
        return;
    }
    $alias = null;
    if (preg_match('/^(.+?)\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $item, $m)) {
        $item = trim($m[1]);
        $alias = $m[2];
    }
    $fqcn = ltrim($item, '\\');
    if ($alias === null) {
        $pos = strrpos($fqcn, '\\');
        $alias = $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }
    $uses[strtolower($alias)] = $fqcn;
}

function ilResolveClass(string $name, string $namespace, array $uses): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    if ($name[0] === '\\') {
        return ltrim($name, '\\');
    }
    $parts = explode('\\', $name);
    $first = strtolower($parts[0]);
    if (isset($uses[$first])) {
        $parts[0] = $uses[$first];

        return implode('\\', $parts);
    }

    return $namespace !== '' ? $namespace . '\\' . $name : $name;
}

/** @return array{source:string,namespace:string,uses:array,decls:array,valid:bool} */
function ilFileInfo(string $file): array
{
    static $cache = [];
    if (isset($cache[$file])) {
        return $cache[$file];
    }
    $source = @file_get_contents($file);
    if ($source === false) {
        return $cache[$file] = ['source' => '', 'namespace' => '', 'uses' => [], 'decls' => [], 'valid' => false];
    }
    try {
        $tokens = token_get_all($source, TOKEN_PARSE);
    } catch (Throwable) {
        return $cache[$file] = ['source' => $source, 'namespace' => '', 'uses' => [], 'decls' => [], 'valid' => false];
    }
    $namespace = '';
    $decls = [];
    $count = count($tokens);
    $sig = static function (int $i, int $dir) use ($tokens, $count): ?int {
        for ($i += $dir; $i >= 0 && $i < $count; $i += $dir) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    };
    for ($i = 0; $i < $count; $i++) {
        $tok = $tokens[$i];
        if (!is_array($tok)) {
            continue;
        }
        if ($tok[0] === T_NAMESPACE) {
            $ns = '';
            for ($j = $sig($i, 1); $j !== null; $j = $sig($j, 1)) {
                $t = $tokens[$j];
                if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $ns .= $t[1];
                } elseif (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                } else {
                    break;
                }
            }
            $namespace = trim($ns, '\\');
            continue;
        }
        if (!in_array($tok[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            continue;
        }
        $prev = $sig($i, -1);
        if ($tok[0] === T_CLASS && $prev !== null) {
            $pt = $tokens[$prev];
            if ((is_array($pt) && $pt[0] === T_NEW) || (!is_array($pt) && $pt === '::') || (is_array($pt) && $pt[0] === T_DOUBLE_COLON)) {
                continue;
            }
        }
        $j = $sig($i, 1);
        if ($j === null || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
            continue;
        }
        $name = $tokens[$j][1];
        $abstract = false;
        for ($k = $prev; $k !== null && $k >= $i - 16; $k = $sig($k, -1)) {
            $pt = $tokens[$k];
            if (is_array($pt) && $pt[0] === T_ABSTRACT) {
                $abstract = true;
                break;
            }
            if ((!is_array($pt) && in_array($pt, [';', '{', '}'], true)) || (is_array($pt) && $pt[0] === T_OPEN_TAG)) {
                break;
            }
        }
        $extends = null;
        $inExtends = false;
        for ($k = $j; $k < $count; $k++) {
            $t = $tokens[$k];
            if (is_array($t) && $t[0] === T_EXTENDS) {
                $inExtends = true;
                continue;
            }
            if ($inExtends) {
                if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $extends .= $t[1];
                    continue;
                }
                if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                break;
            }
            if ((!is_array($t) && $t === '{') || (is_array($t) && in_array($t[0], [T_IMPLEMENTS, T_OPEN_TAG], true))) {
                break;
            }
        }
        $kind = match ($tok[0]) {
            T_CLASS => 'class',
            T_INTERFACE => 'interface',
            T_TRAIT => 'trait',
            default => 'enum',
        };
        $decls[] = [
            'name' => ($namespace !== '' ? $namespace . '\\' : '') . $name,
            'kind' => $kind,
            'extends' => $extends,
            'abstract' => $abstract,
            'line' => $tok[2] ?? 1,
        ];
    }

    return $cache[$file] = [
        'source' => $source,
        'namespace' => $namespace,
        'uses' => ilParseUses($source),
        'decls' => $decls,
        'valid' => true,
    ];
}

/** @return list<array{id:int|null,text:string,offset:int}> */
function ilTokens(string $source): array
{
    $raw = token_get_all($source);
    $tokens = [];
    $offset = 0;
    foreach ($raw as $t) {
        $text = is_array($t) ? $t[1] : $t;
        $tokens[] = ['id' => is_array($t) ? $t[0] : null, 'text' => $text, 'offset' => $offset];
        $offset += strlen($text);
    }

    return $tokens;
}

function ilSig(array $tokens, int $i, int $dir): ?int
{
    $n = count($tokens);
    for ($i += $dir; $i >= 0 && $i < $n; $i += $dir) {
        $id = $tokens[$i]['id'];
        if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
            continue;
        }

        return $i;
    }

    return null;
}

function ilMatchPair(array $tokens, int $openIndex, string $open, string $close): ?int
{
    $depth = 0;
    $n = count($tokens);
    for ($i = $openIndex; $i < $n; $i++) {
        $t = $tokens[$i]['text'];
        if ($t === $open) {
            $depth++;
        } elseif ($t === $close) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}

function ilEnumValues(string $class): array
{
    $class = ltrim($class, '\\');
    if (!enum_exists($class)) {
        return [];
    }
    $values = [];
    foreach ($class::cases() as $case) {
        $values[] = (string) ($case instanceof BackedEnum ? $case->value : $case->name);
    }

    return $values;
}

function ilClassConstantArg(string $arg, string $namespace, array $uses): ?string
{
    $arg = trim($arg);
    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::class$/', $arg, $m)) {
        return ilResolveClass($m[1], $namespace, $uses);
    }

    return null;
}

function ilRuleList(string $arg, string $namespace, array $uses): array
{
    $arg = trim($arg);
    if ($arg === '') {
        return [];
    }
    if ($arg[0] === '[') {
        $b = ilBalanced($arg, 0);
        if ($b !== null) {
            $out = [];
            foreach (ilArrayEntries($b[0]) as $e) {
                $v = ilRuleAtom($e['value'], $namespace, $uses);
                if (is_string($v) && $v !== '') {
                    $out[] = $v;
                }
            }

            return $out;
        }
    }
    if (preg_match('/^array\s*\(/', $arg)) {
        $pos = strpos($arg, '(');
        $b = $pos === false ? null : ilBalanced($arg, $pos);
        if ($b !== null) {
            return ilRuleList('[' . $b[0] . ']', $namespace, $uses);
        }
    }
    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::cases\s*\(/', $arg, $m)) {
        return ilEnumValues(ilResolveClass($m[1], $namespace, $uses));
    }
    $out = [];
    foreach (ilSplitTopLevel($arg, ',') as $part) {
        $v = ilRuleAtom($part, $namespace, $uses);
        if (is_string($v) && $v !== '') {
            $out[] = $v;
        }
    }

    return $out;
}

function ilRuleAtom(string $raw, string $namespace, array $uses): string|array
{
    $raw = trim($raw, " \t\n\r\0\x0B,");
    if ($raw === '') {
        return '';
    }
    if ($raw[0] === '"' || $raw[0] === "'") {
        return ilUnquote($raw);
    }
    if ($raw[0] === '[') {
        $b = ilBalanced($raw, 0);
        if ($b !== null) {
            return ilRuleArrayValue($b[0], $namespace, $uses);
        }
    }
    if (preg_match('/^array\s*\(/', $raw)) {
        $pos = strpos($raw, '(');
        $b = $pos === false ? null : ilBalanced($raw, $pos);
        if ($b !== null) {
            return ilRuleArrayValue($b[0], $namespace, $uses);
        }
    }
    if (preg_match('/^new\s+(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s*\(/', $raw, $m, PREG_OFFSET_CAPTURE)) {
        $class = ilResolveClass($m[1][0], $namespace, $uses);
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));
        $open = $m[0][1] + strlen($m[0][0]) - 1;
        $args = ilCallArgs($raw, $open) ?? [];
        if (in_array($short, ['Enum', 'EnumRule'], true)) {
            $enum = isset($args[0]) ? ilClassConstantArg($args[0], $namespace, $uses) : null;
            if ($enum !== null) {
                return 'in:' . implode(',', ilEnumValues($enum));
            }
        }
        if (in_array($short, ['In', 'NotIn', 'Unique', 'Exists'], true)) {
            $map = ['In' => 'in', 'NotIn' => 'not_in', 'Unique' => 'unique', 'Exists' => 'exists'];
            $parts = [];
            foreach ($args as $a) {
                $a = trim($a);
                if ($a !== '' && ($a[0] === "'" || $a[0] === '"')) {
                    $parts[] = ilUnquote($a);
                }
            }

            return $map[$short] . ':' . implode(',', $parts);
        }
        if (str_contains($short, 'Password')) {
            return 'password';
        }
    }
    if (preg_match('/^(?:\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::)([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $raw, $m, PREG_OFFSET_CAPTURE)) {
        $class = ilResolveClass($m[1][0], $namespace, $uses);
        $shortClass = substr($class, (int) strrpos('\\' . $class, '\\'));
        $method = $m[2][0];
        $open = $m[0][1] + strlen($m[0][0]) - 1;
        $args = ilCallArgs($raw, $open) ?? [];
        if ($shortClass === 'Rule') {
            switch ($method) {
                case 'in':
                    return 'in:' . implode(',', isset($args[0]) ? ilRuleList($args[0], $namespace, $uses) : []);
                case 'notIn':
                    return 'not_in:' . implode(',', isset($args[0]) ? ilRuleList($args[0], $namespace, $uses) : []);
                case 'enum':
                    $enum = isset($args[0]) ? ilClassConstantArg($args[0], $namespace, $uses) : null;
                    return 'in:' . ($enum !== null ? implode(',', ilEnumValues($enum)) : '');
                case 'unique':
                case 'exists':
                    $parts = [];
                    foreach ($args as $a) {
                        $a = trim($a);
                        if ($a !== '' && ($a[0] === "'" || $a[0] === '"')) {
                            $parts[] = ilUnquote($a);
                        }
                    }
                    return $method . ':' . implode(',', $parts);
                case 'requiredIf':
                case 'requiredUnless':
                    return 'required';
                default:
                    return '';
            }
        }
        if ($shortClass === 'Password' || str_contains($shortClass, 'Password')) {
            return 'password';
        }
        if (enum_exists($class)) {
            if ($method === 'cases') {
                return ilEnumValues($class);
            }
            if ($method === 'from' || $method === 'tryFrom') {
                return $class;
            }
        }
    }

    return '';
}

function ilRuleValue(string $raw, string $namespace, array $uses): string|array
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if ($raw[0] === '[') {
        $b = ilBalanced($raw, 0);
        if ($b !== null) {
            return ilRuleArrayValue($b[0], $namespace, $uses);
        }
    }
    if (preg_match('/^array\s*\(/', $raw)) {
        $pos = strpos($raw, '(');
        $b = $pos === false ? null : ilBalanced($raw, $pos);
        if ($b !== null) {
            return ilRuleArrayValue($b[0], $namespace, $uses);
        }
    }
    $parts = ilSplitTopLevel($raw, '.');
    if (count($parts) > 1) {
        $out = '';
        foreach ($parts as $part) {
            $v = ilRuleAtom($part, $namespace, $uses);
            if (is_string($v)) {
                $out .= $v;
            }
        }

        return $out;
    }

    return ilRuleAtom($raw, $namespace, $uses);
}

function ilRuleArrayValue(string $inner, string $namespace, array $uses): string|array
{
    $list = [];
    $assoc = [];
    foreach (ilArrayEntries($inner) as $e) {
        $v = ilRuleValue($e['value'], $namespace, $uses);
        if ($e['key'] !== null) {
            $assoc[(string) $e['key']] = $v;
        } elseif (is_string($v)) {
            if ($v !== '') {
                $list[] = $v;
            }
        }
    }
    if ($assoc !== []) {
        return $assoc;
    }

    return implode('|', $list);
}

function ilFlattenRuleValue(string $prefix, string|array $value, array &$fields, array &$rules): void
{
    if (is_string($value)) {
        $fields[] = $prefix;
        $rules[$prefix] = $value;

        return;
    }
    foreach ($value as $k => $v) {
        $path = $prefix . '.' . $k;
        if (is_string($v)) {
            $fields[] = $path;
            $rules[$path] = $v;
        } elseif (is_array($v)) {
            ilFlattenRuleValue($path, $v, $fields, $rules);
        }
    }
}

function ilParseRulesArray(string $inner, string $namespace, array $uses): array
{
    $fields = [];
    $rules = [];
    foreach (ilArrayEntries($inner) as $e) {
        if ($e['key'] === null) {
            continue;
        }
        $key = (string) $e['key'];
        $value = ilRuleValue($e['value'], $namespace, $uses);
        ilFlattenRuleValue($key, $value, $fields, $rules);
    }

    return [array_values(array_unique($fields)), $rules];
}

function ilRulesFromBody(string $body, string $namespace, array $uses): array
{
    if (!preg_match('/\breturn\b/', $body, $m, PREG_OFFSET_CAPTURE)) {
        return [[], []];
    }
    $pos = $m[0][1] + strlen($m[0][0]);
    $len = strlen($body);
    while ($pos < $len && ctype_space($body[$pos])) {
        $pos++;
    }
    if ($pos < $len && $body[$pos] === '[') {
        $b = ilBalanced($body, $pos);

        return $b === null ? [[], []] : ilParseRulesArray($b[0], $namespace, $uses);
    }
    if (preg_match('/^array\s*\(/', substr($body, $pos, 16), $am)) {
        $open = $pos + strpos($body, '(', $pos);
        $b = ilBalanced($body, $open);

        return $b === null ? [[], []] : ilParseRulesArray($b[0], $namespace, $uses);
    }

    return [[], []];
}

function ilParseRulesArg(string $arg, string $namespace, array $uses): array
{
    $arg = trim($arg);
    if ($arg === '') {
        return [[], []];
    }
    if ($arg[0] === '[') {
        $b = ilBalanced($arg, 0);

        return $b === null ? [[], []] : ilParseRulesArray($b[0], $namespace, $uses);
    }
    if (preg_match('/^array\s*\(/', $arg)) {
        $pos = strpos($arg, '(');
        $b = $pos === false ? null : ilBalanced($arg, $pos);

        return $b === null ? [[], []] : ilParseRulesArray($b[0], $namespace, $uses);
    }

    return [[], []];
}

function ilArrayArg(array $args, ?int $prefer = null): ?string
{
    if ($prefer !== null && isset($args[$prefer])) {
        $a = trim($args[$prefer]);
        if ($a !== '' && ($a[0] === '[' || preg_match('/^array\s*\(/', $a))) {
            return $a;
        }
    }
    foreach ($args as $a) {
        $a = trim($a);
        if ($a !== '' && ($a[0] === '[' || preg_match('/^array\s*\(/', $a))) {
            return $a;
        }
    }

    return null;
}

function ilValidationFromBody(string $body, string $namespace, array $uses): array
{
    $fields = [];
    $rules = [];
    $seen = [];
    $patterns = [
        ['/\bvalidate\s*\(/i', null],
        ['/\bvalidateWithBag\s*\(/i', null],
        ['/\bValidator\s*::\s*make\s*\(/i', 1],
    ];
    foreach ($patterns as [$pattern, $prefer]) {
        if (!preg_match_all($pattern, $body, $matches, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($matches[0] as $match) {
            $open = $match[1] + strlen($match[0]) - 1;
            $args = ilCallArgs($body, $open);
            if ($args === null) {
                continue;
            }
            $arrayArg = ilArrayArg($args, $prefer);
            if ($arrayArg === null) {
                continue;
            }
            $sig = md5($arrayArg);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            [$f, $r] = ilParseRulesArg($arrayArg, $namespace, $uses);
            $fields = array_merge($fields, $f);
            $rules = array_merge($rules, $r);
        }
    }

    return [$fields, $rules];
}

function ilQuotedOrArrayFields(string $argsRaw): array
{
    $argsRaw = trim($argsRaw);
    if ($argsRaw === '') {
        return [];
    }
    if ($argsRaw[0] === '[') {
        $b = ilBalanced($argsRaw, 0);
        if ($b === null) {
            return [];
        }
        $out = [];
        foreach (ilArrayEntries($b[0]) as $e) {
            if ($e['key'] !== null) {
                $out[] = (string) $e['key'];
            } else {
                $v = ilRuleAtom($e['value'], '', []);
                if (is_string($v) && $v !== '') {
                    $out[] = $v;
                }
            }
        }

        return $out;
    }
    if ($argsRaw[0] === '"' || $argsRaw[0] === "'") {
        $v = ilUnquote(ilSplitTopLevel($argsRaw, ',')[0] ?? $argsRaw);

        return $v !== '' ? [$v] : [];
    }

    return [];
}

function ilRequestFields(string $body): array
{
    $fields = [];
    $patterns = [
        '/\$request->(?:input|get|post|has|filled|string|integer|boolean|date|array|collect)\(\s*([^)]*)\)/',
        '/\$request->(?:only|except)\(\s*([^)]*)\)/',
        '/->safe\s*\(\s*\)\s*->\s*(?:only|except)\(\s*([^)]*)\)/',
        '/\$request->validated\(\s*([^)]*)\)/',
        '/\$request->merge\(\s*([^)]*)\)/',
    ];
    foreach ($patterns as $pattern) {
        if (!preg_match_all($pattern, $body, $matches)) {
            continue;
        }
        foreach ($matches[1] as $argRaw) {
            $fields = array_merge($fields, ilQuotedOrArrayFields($argRaw));
        }
    }

    return $fields;
}

function ilNormalizeType(string $type, string $namespace = '', array $uses = []): ?string
{
    $type = trim($type);
    if ($type === '') {
        return null;
    }
    if (str_starts_with($type, '?')) {
        $type = substr($type, 1) . '|null';
    }
    $out = [];
    foreach (explode('|', $type) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $isArray = str_ends_with($part, '[]');
        if ($isArray) {
            $part = substr($part, 0, -2);
        }
        if ($part[0] === '\\') {
            $part = ltrim($part, '\\');
        } elseif (!in_array(strtolower($part), ['int', 'integer', 'float', 'double', 'string', 'bool', 'boolean', 'array', 'mixed', 'null', 'callable', 'iterable', 'object', 'void', 'never', 'false', 'true', 'self', 'static', 'parent'], true) && $namespace !== '' && !str_contains($part, '\\')) {
            $part = ilResolveClass($part, $namespace, $uses);
        } elseif (str_contains($part, '\\') && $part[0] !== '\\') {
            $part = ilResolveClass($part, $namespace, $uses);
        }
        $lower = strtolower($part);
        $map = ['integer' => 'int', 'double' => 'float', 'boolean' => 'bool', 'real' => 'float'];
        if (isset($map[$lower])) {
            $part = $map[$lower];
        } elseif (in_array($lower, ['self', 'static', 'parent', 'void', 'never'], true)) {
            continue;
        } else {
            $part = ltrim($part, '\\');
            if (class_exists($part) || enum_exists($part)) {
                if (class_exists($part) && is_subclass_of($part, 'Illuminate\\Support\\Collection')) {
                    $part = 'array';
                } elseif (str_contains($part, 'Paginator')) {
                    $part = 'array';
                }
            }
        }
        $out[] = $part . ($isArray ? '[]' : '');
    }
    $out = array_values(array_unique($out));
    if ($out === []) {
        return null;
    }

    return implode('|', $out);
}

function ilParseParamTypes(string $params, string $namespace, array $uses, int $line): array
{
    $vars = [];
    foreach (ilSplitTopLevel($params, ',') as $param) {
        $param = trim($param);
        if ($param === '' || str_starts_with($param, '...')) {
            continue;
        }
        if (str_starts_with($param, '#[')) {
            $b = ilBalanced($param, 1);
            if ($b !== null) {
                $param = trim(substr($param, $b[1]));
            }
        }
        $param = preg_replace('/^(?:public|protected|private|readonly|final)\s+/i', '', $param) ?? $param;
        $eq = ilSplitTopLevel($param, '=');
        $head = trim($eq[0] ?? $param);
        if (preg_match('/^(?:([?\\\\A-Za-z_][A-Za-z0-9_\\\\|&?]*)\s+)?(?:&\.\.\.|\.\.\.|&)?\$([A-Za-z_][A-Za-z0-9_]*)/', $head, $m)) {
            $name = $m[2];
            $type = isset($m[1]) && $m[1] !== '' ? ilNormalizeType($m[1], $namespace, $uses) : null;
            $vars[$name] = ['type' => $type, 'line' => $line];
        }
    }

    return $vars;
}

function ilFileScopes(string $source, string $namespace, array $uses): array
{
    $tokens = ilTokens($source);
    $scopes = [['start' => 0, 'end' => strlen($source), 'startIndex' => 0, 'endIndex' => count($tokens) - 1, 'params' => [], 'class' => null, 'line' => 1, 'name' => null]];
    $braceDepth = 0;
    $classStack = [];
    $pendingClass = null;
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];
        $id = $tok['id'];
        $text = $tok['text'];
        if (in_array($id, [T_CLASS, T_ENUM, T_TRAIT, T_INTERFACE], true)) {
            $prev = ilSig($tokens, $i, -1);
            if ($id === T_CLASS && $prev !== null && ($tokens[$prev]['id'] === T_NEW || $tokens[$prev]['text'] === '::' || $tokens[$prev]['id'] === T_DOUBLE_COLON)) {
                // anonymous class
            } else {
                $j = ilSig($tokens, $i, 1);
                if ($j !== null && $tokens[$j]['id'] === T_STRING) {
                    $pendingClass = ($namespace !== '' ? $namespace . '\\' : '') . $tokens[$j]['text'];
                }
            }
        }
        if ($text === '{') {
            $braceDepth++;
            if ($pendingClass !== null) {
                $classStack[] = ['class' => $pendingClass, 'depth' => $braceDepth];
                $pendingClass = null;
            }
        } elseif ($text === '}') {
            $braceDepth--;
            while ($classStack !== [] && end($classStack)['depth'] > $braceDepth) {
                array_pop($classStack);
            }
        }
        if ($id !== T_FUNCTION && $id !== T_FN) {
            continue;
        }
        $isArrow = $id === T_FN;
        $j = ilSig($tokens, $i, 1);
        if ($j === null) {
            continue;
        }
        if (!$isArrow && $tokens[$j]['text'] === '&') {
            $j = ilSig($tokens, $j, 1);
            if ($j === null) {
                continue;
            }
        }
        $name = null;
        if (!$isArrow && $tokens[$j]['id'] === T_STRING) {
            $name = $tokens[$j]['text'];
            $j = ilSig($tokens, $j, 1);
            if ($j === null) {
                continue;
            }
        }
        if ($tokens[$j]['text'] !== '(') {
            while ($j !== null && !in_array($tokens[$j]['text'], ['(', '{', ';'], true)) {
                $j = ilSig($tokens, $j, 1);
            }
            if ($j === null || $tokens[$j]['text'] !== '(') {
                continue;
            }
        }
        $open = $j;
        $close = ilMatchPair($tokens, $open, '(', ')');
        if ($close === null) {
            continue;
        }
        $paramsText = substr($source, $tokens[$open]['offset'] + 1, $tokens[$close]['offset'] - $tokens[$open]['offset'] - 1);
        $line = ilLineAt($source, $tok['offset']);
        $class = $classStack !== [] ? end($classStack)['class'] : null;
        $params = ilParseParamTypes($paramsText, $namespace, $uses, $line);
        if ($class !== null) {
            $params['this'] = ['type' => $class, 'line' => $line];
        }
        if ($isArrow) {
            $k = ilSig($tokens, $close, 1);
            while ($k !== null && $tokens[$k]['text'] !== '=>') {
                $k = ilSig($tokens, $k, 1);
            }
            if ($k === null) {
                continue;
            }
            $depth = 0;
            $endIndex = $k;
            for ($m = $k + 1; $m < $n; $m++) {
                $t = $tokens[$m]['text'];
                if (in_array($t, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($t, [')', ']', '}'], true)) {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                }
                if ($depth === 0 && ($t === ';' || $t === ',')) {
                    break;
                }
                $endIndex = $m;
            }
            $scopes[] = ['start' => $tok['offset'], 'end' => $tokens[$endIndex]['offset'] + strlen($tokens[$endIndex]['text']), 'startIndex' => $k + 1, 'endIndex' => $endIndex, 'params' => $params, 'class' => $class, 'line' => $line, 'name' => null];
            continue;
        }
        $k = ilSig($tokens, $close, 1);
        if ($k !== null && $tokens[$k]['id'] === T_USE) {
            $p = ilSig($tokens, $k, 1);
            if ($p !== null && $tokens[$p]['text'] === '(') {
                $pc = ilMatchPair($tokens, $p, '(', ')');
                if ($pc !== null) {
                    $k = ilSig($tokens, $pc, 1);
                }
            }
        }
        while ($k !== null && !in_array($tokens[$k]['text'], ['{', ';'], true)) {
            $k = ilSig($tokens, $k, 1);
        }
        if ($k === null || $tokens[$k]['text'] !== '{') {
            continue;
        }
        $bodyClose = ilMatchPair($tokens, $k, '{', '}');
        if ($bodyClose === null) {
            continue;
        }
        $scopes[] = ['start' => $tok['offset'], 'end' => $tokens[$bodyClose]['offset'] + strlen($tokens[$bodyClose]['text']), 'startIndex' => $i, 'endIndex' => $bodyClose, 'params' => $params, 'class' => $class, 'line' => $line, 'name' => $name];
    }
    usort($scopes, static fn (array $a, array $b): int => $a['start'] <=> $b['start'] ?: $b['end'] <=> $a['end']);

    return [$scopes, $tokens];
}

function ilScopeAt(array $scopes, int $offset): array
{
    $found = $scopes[0];
    foreach ($scopes as $scope) {
        if ($scope['start'] <= $offset && $scope['end'] >= $offset) {
            $found = $scope;
        }
    }

    return $found;
}

function ilAuthModel(object $app, array $modelMap): ?string
{
    try {
        $model = $app['config']->get('auth.providers.users.model');
        if (is_string($model) && $model !== '') {
            return $model;
        }
    } catch (Throwable) {
    }

    return isset($modelMap['App\\Models\\User']) ? 'App\\Models\\User' : null;
}

function ilElementType(?string $type): ?string
{
    if ($type === null) {
        return null;
    }
    $type = trim($type);
    if (str_ends_with($type, '[]')) {
        return substr($type, 0, -2);
    }
    if (in_array($type, ['array', 'mix', 'mixed'], true)) {
        return null;
    }

    return null;
}

function ilInferExprType(string $expr, array $vars, string $namespace, array $uses, array $modelMap, ?string $authModel): ?string
{
    $expr = trim($expr);
    if ($expr === '') {
        return null;
    }
    while (str_starts_with($expr, '(') && str_ends_with($expr, ')')) {
        $b = ilBalanced($expr, 0);
        if ($b === null || $b[1] !== strlen($expr)) {
            break;
        }
        $expr = trim($b[0]);
    }
    if ($expr === '') {
        return null;
    }
    $expr = preg_replace('/\s+/', ' ', $expr) ?? $expr;
    if (preg_match('/^\(?\s*(int|integer)\s*\)/i', $expr)) {
        return 'int';
    }
    if (preg_match('/^\(?\s*(float|double)\s*\)/i', $expr)) {
        return 'float';
    }
    if (preg_match('/^\(?\s*(string)\s*\)/i', $expr)) {
        return 'string';
    }
    if (preg_match('/^\(?\s*(bool|boolean)\s*\)/i', $expr)) {
        return 'bool';
    }
    if (preg_match('/^\(?\s*array\s*\)/i', $expr)) {
        return 'array';
    }
    if ($expr[0] === '[') {
        $b = ilBalanced($expr, 0);
        if ($b !== null) {
            $items = ilArrayEntries($b[0]);
            $itemTypes = [];
            foreach ($items as $e) {
                $itemTypes[] = ilInferExprType($e['value'], $vars, $namespace, $uses, $modelMap, $authModel);
            }
            $itemTypes = array_values(array_unique(array_filter($itemTypes)));
            if (count($itemTypes) === 1 && isset($modelMap[$itemTypes[0]])) {
                return $itemTypes[0] . '[]';
            }
        }

        return 'array';
    }
    if (preg_match('/^array\s*\(/', $expr)) {
        return 'array';
    }
    if ($expr[0] === "'" || $expr[0] === '"') {
        return 'string';
    }
    if (preg_match('/^-?\d+$/', $expr)) {
        return 'int';
    }
    if (preg_match('/^-?\d*\.\d+$/', $expr)) {
        return 'float';
    }
    if ($expr === 'true' || $expr === 'false') {
        return 'bool';
    }
    if ($expr === 'null') {
        return 'null';
    }
    if (preg_match('/^clone\s+(\$[A-Za-z_]\w*)/', $expr, $m)) {
        return ilInferExprType($m[1], $vars, $namespace, $uses, $modelMap, $authModel);
    }
    if (preg_match('/^new\s+(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)/', $expr, $m)) {
        $class = ilResolveClass($m[1], $namespace, $uses);
        $rest = substr($expr, strlen($m[0]));
        if (str_contains($rest, '->first(') || str_contains($rest, '->find(')) {
            return $class;
        }

        return $class;
    }
    if (preg_match('/^auth\s*\(\s*\)\s*->\s*user\s*\(|^Auth\s*::\s*user\s*\(|^\$request\s*->\s*user\s*\(/i', $expr)) {
        return $authModel;
    }
    if (preg_match('/^collect\s*\(/', $expr)) {
        $open = strpos($expr, '(');
        $b = $open === false ? null : ilBalanced($expr, $open);
        if ($b !== null) {
            $inner = trim($b[0]);
            if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)::/', $inner, $m)) {
                $class = ilResolveClass($m[1], $namespace, $uses);
                if (isset($modelMap[$class])) {
                    return $class . '[]';
                }
            }
            $t = ilInferExprType($inner, $vars, $namespace, $uses, $modelMap, $authModel);
            if ($t !== null && str_ends_with($t, '[]')) {
                return $t;
            }
        }

        return 'array';
    }
    if (preg_match('/^[\\\\]?([A-Za-z_][A-Za-z0-9_\\\\]*)::class$/', $expr)) {
        return 'string';
    }
    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $expr, $m)) {
        $class = ilResolveClass($m[1], $namespace, $uses);
        $method = $m[2];
        $chain = substr($expr, strlen($m[0]));
        if (isset($modelMap[$class])) {
            if (str_contains($chain, '->first(') || str_contains($chain, '->firstOrFail(') || str_contains($chain, '->find(') || str_contains($chain, '->findOrFail(') || str_contains($chain, '->sole(')) {
                return $class;
            }
            if (str_contains($chain, '->get(') || str_contains($chain, '->all(') || str_contains($chain, '->paginate(') || str_contains($chain, '->simplePaginate(') || str_contains($chain, '->cursorPaginate(')) {
                return $class . '[]';
            }
            if (in_array($method, ['all', 'get', 'paginate', 'simplePaginate', 'cursorPaginate'], true)) {
                return $class . '[]';
            }
            if (in_array($method, ['find', 'findOrFail', 'first', 'firstOrFail', 'create', 'make', 'updateOrCreate', 'firstOrCreate', 'firstWhere', 'sole'], true)) {
                return $class;
            }
            if ($method === 'pluck') {
                return 'array';
            }
            if (in_array($method, ['count', 'sum', 'avg', 'average', 'min', 'max'], true)) {
                return $method === 'count' ? 'int' : 'float';
            }
            if ($method === 'exists' || $method === 'doesntExist') {
                return 'bool';
            }
            if (in_array($method, ['query', 'with', 'where', 'orderBy', 'latest', 'oldest', 'select', 'withCount', 'withSum', 'limit'], true)) {
                return $class;
            }
        }
        if (enum_exists($class)) {
            if ($method === 'cases') {
                return $class . '[]';
            }
        }
        if (in_array($method, ['count', 'length'], true)) {
            return 'int';
        }
        if ($method === 'pluck' || $method === 'all') {
            return 'array';
        }
        if (class_exists($class)) {
            return $class;
        }

        return null;
    }
    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $m)) {
        $class = ilResolveClass($m[1], $namespace, $uses);
        if (enum_exists($class)) {
            return $class;
        }
    }
    if ($expr[0] === '$') {
        if (!preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)/', $expr, $m)) {
            return null;
        }
        $name = $m[1];
        $type = $vars[$name]['type'] ?? null;
        $rest = substr($expr, strlen($m[0]));
        while ($rest !== '' && str_starts_with($rest, '->')) {
            if (!preg_match('/^->([A-Za-z_][A-Za-z0-9_]*)/', $rest, $pm)) {
                break;
            }
            $prop = $pm[1];
            $after = substr($rest, strlen($pm[0]));
            $isCall = str_starts_with($after, '(');
            if ($isCall) {
                $b = ilBalanced($after, 0);
                $after = $b === null ? '' : substr($after, $b[1]);
                if ($type !== null && isset($modelMap[$type]['relations'][$prop])) {
                    $rel = $modelMap[$type]['relations'][$prop];
                    $related = (string) ($rel['related'] ?? '');
                    $type = in_array($rel['type'] ?? '', ['HasMany', 'BelongsToMany', 'MorphMany', 'MorphToMany', 'HasManyThrough'], true) ? $related . '[]' : $related;
                } elseif (in_array($prop, ['validated', 'safe', 'all', 'only', 'except', 'input', 'json', 'toArray'], true)) {
                    $type = $prop === 'safe' ? 'array' : 'array';
                } elseif (in_array($prop, ['get', 'all', 'paginate', 'simplePaginate', 'cursorPaginate', 'values', 'sortBy', 'sortByDesc', 'map', 'filter', 'reverse', 'unique', 'take', 'slice', 'collect'], true)) {
                    if ($type !== null && str_ends_with($type, '[]')) {
                        // already a collection
                    } elseif ($type !== null && isset($modelMap[$type])) {
                        $type = $type . '[]';
                    } else {
                        $type = 'array';
                    }
                } elseif (in_array($prop, ['first', 'firstOrFail', 'find', 'findOrFail', 'sole'], true)) {
                    $type = ilElementType($type);
                } elseif (in_array($prop, ['count', 'sum', 'avg', 'min', 'max'], true)) {
                    $type = $prop === 'count' ? 'int' : 'float';
                } elseif ($prop === 'toArray') {
                    $type = 'array';
                } elseif ($prop === 'user') {
                    $type = $authModel;
                } elseif ($type !== null && isset($modelMap[$type]['enumCasts'][$prop])) {
                    $type = $modelMap[$type]['enumCasts'][$prop]['class'] ?? null;
                } elseif ($type !== null && isset($modelMap[$type]['casts'][$prop])) {
                    $cast = $modelMap[$type]['casts'][$prop];
                    $type = match (true) {
                        in_array($cast, ['int', 'integer'], true) => 'int',
                        in_array($cast, ['float', 'double', 'decimal'], true) || str_starts_with((string) $cast, 'decimal:') => 'float',
                        in_array($cast, ['bool', 'boolean'], true) => 'bool',
                        $cast === 'array' || $cast === 'json' || str_contains((string) $cast, 'Array') => 'array',
                        $cast === 'string' => 'string',
                        default => null,
                    };
                } elseif ($type !== null && class_exists($type)) {
                    try {
                        $rm = new ReflectionMethod($type, $prop);
                        if ($rm->hasReturnType()) {
                            $rt = $rm->getReturnType();
                            if ($rt instanceof ReflectionNamedType) {
                                $type = ilNormalizeType($rt->getName(), $namespace, $uses);
                            }
                        } else {
                            $type = null;
                        }
                    } catch (Throwable) {
                        $type = null;
                    }
                } else {
                    $type = null;
                }
                $rest = $after;
                continue;
            }
            // property access
            if ($type !== null && isset($modelMap[$type]['enumCasts'][$prop])) {
                $type = $modelMap[$type]['enumCasts'][$prop]['class'] ?? null;
            } elseif ($type !== null && isset($modelMap[$type]['relations'][$prop])) {
                $rel = $modelMap[$type]['relations'][$prop];
                $related = (string) ($rel['related'] ?? '');
                $type = in_array($rel['type'] ?? '', ['HasMany', 'BelongsToMany', 'MorphMany', 'MorphToMany', 'HasManyThrough'], true) ? $related . '[]' : $related;
            } elseif ($type !== null && isset($modelMap[$type]['casts'][$prop])) {
                $cast = $modelMap[$type]['casts'][$prop];
                $type = match (true) {
                    in_array($cast, ['int', 'integer'], true) => 'int',
                    in_array($cast, ['float', 'double'], true) || str_starts_with((string) $cast, 'decimal:') => 'float',
                    in_array($cast, ['bool', 'boolean'], true) => 'bool',
                    $cast === 'array' || $cast === 'json' || str_contains((string) $cast, 'Array') => 'array',
                    $cast === 'string' => 'string',
                    default => null,
                };
            } elseif ($type !== null && enum_exists($type)) {
                $type = in_array($prop, ['name'], true) ? 'string' : ($prop === 'value' ? 'string' : null);
            } elseif ($type !== null && str_ends_with($type, '[]') && $prop === 'count') {
                $type = 'int';
            } else {
                $type = null;
            }
            $rest = $after;
        }
        if (str_starts_with($rest, '[')) {
            $type = ilElementType($type);
        }

        return $type;
    }
    if (preg_match('/^(count|sizeof|strlen|intval|count\()/i', $expr)) {
        return 'int';
    }
    if (preg_match('/^(now|today|date)\s*\(/i', $expr)) {
        return 'Illuminate\\Support\\Carbon';
    }
    if (preg_match('/^(trans|__|trans_choice|route|url|asset|strval)\s*\(/i', $expr)) {
        return 'string';
    }
    if (preg_match('/^(array_[a-z_]+|explode|range)\s*\(/i', $expr)) {
        return 'array';
    }
    if (preg_match('/^request\s*\(/i', $expr)) {
        return 'Illuminate\\Http\\Request';
    }
    if (preg_match('/^view\s*\(/i', $expr)) {
        return 'Illuminate\\View\\View';
    }
    $ternary = ilSplitTopLevel($expr, '?');
    if (count($ternary) === 2) {
        $right = ilSplitTopLevel($ternary[1], ':');
        if (count($right) === 2) {
            $a = ilInferExprType($right[0], $vars, $namespace, $uses, $modelMap, $authModel);
            $b = ilInferExprType($right[1], $vars, $namespace, $uses, $modelMap, $authModel);
            if ($a !== null && $a === $b) {
                return $a;
            }
        }
    }

    return null;
}

function ilScopeAssignments(array $scope, array $tokens, string $source, string $namespace, array $uses, array $modelMap, ?string $authModel): array
{
    $vars = $scope['params'];
    $assignments = [];
    $start = $scope['startIndex'];
    $end = min($scope['endIndex'], count($tokens) - 1);
    // Parameter defaults (`?string $format = null`) are not assignments.
    $signatureFrom = null;
    $signatureTo = null;
    if (in_array($tokens[$start]['id'] ?? null, [T_FUNCTION, T_FN], true)) {
        $sigOpen = null;
        for ($s = $start; $s <= $end; $s++) {
            if ($tokens[$s]['text'] === '(') {
                $sigOpen = $s;
                break;
            }
            if ($tokens[$s]['text'] === '{' || $tokens[$s]['text'] === ';') {
                break;
            }
        }
        $sigClose = $sigOpen === null ? null : ilMatchPair($tokens, $sigOpen, '(', ')');
        if ($sigOpen !== null && $sigClose !== null) {
            $signatureFrom = $tokens[$sigOpen]['offset'];
            $signatureTo = $tokens[$sigClose]['offset'];
        }
    }
    for ($i = $start; $i <= $end; $i++) {
        $tok = $tokens[$i];
        if ($tok['id'] === T_FOREACH) {
            $j = ilSig($tokens, $i, 1);
            if ($j !== null && $tokens[$j]['text'] === '(') {
                $close = ilMatchPair($tokens, $j, '(', ')');
                if ($close !== null) {
                    $inner = substr($source, $tokens[$j]['offset'] + 1, $tokens[$close]['offset'] - $tokens[$j]['offset'] - 1);
                    if (preg_match('/^(.*?)\s+as\s+(.*)$/is', $inner, $fm)) {
                        $leftType = ilInferExprType($fm[1], $vars, $namespace, $uses, $modelMap, $authModel);
                        $element = ilElementType($leftType);
                        if ($element === null && $leftType !== null && isset($modelMap[$leftType])) {
                            $element = $leftType;
                        }
                        $rightParts = ilSplitTopLevel($fm[2], '=>');
                        $valPart = trim(end($rightParts) ?: '');
                        $keyPart = count($rightParts) > 1 ? trim($rightParts[0]) : null;
                        if ($keyPart !== null && preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)/', $keyPart, $km)) {
                            $assignments[] = ['var' => $km[1], 'type' => 'int', 'offset' => $tok['offset'], 'line' => ilLineAt($source, $tok['offset'])];
                            $vars[$km[1]] = ['type' => 'int', 'line' => ilLineAt($source, $tok['offset'])];
                        }
                        if (preg_match('/\$([A-Za-z_][A-Za-z0-9_]*)/', $valPart, $vm)) {
                            $assignments[] = ['var' => $vm[1], 'type' => $element, 'offset' => $tok['offset'], 'line' => ilLineAt($source, $tok['offset'])];
                            $vars[$vm[1]] = ['type' => $element, 'line' => ilLineAt($source, $tok['offset'])];
                        }
                    }
                }
            }
            continue;
        }
        if ($tok['id'] === T_CATCH) {
            $j = ilSig($tokens, $i, 1);
            if ($j !== null && $tokens[$j]['text'] === '(') {
                $close = ilMatchPair($tokens, $j, '(', ')');
                if ($close !== null) {
                    $inner = substr($source, $tokens[$j]['offset'] + 1, $tokens[$close]['offset'] - $tokens[$j]['offset'] - 1);
                    $vars2 = ilParseParamTypes($inner, $namespace, $uses, ilLineAt($source, $tok['offset']));
                    foreach ($vars2 as $vn => $vt) {
                        $assignments[] = ['var' => $vn, 'type' => $vt['type'], 'offset' => $tok['offset'], 'line' => $vt['line']];
                        $vars[$vn] = $vt;
                    }
                }
            }
            continue;
        }
        if ($tok['id'] !== T_VARIABLE) {
            continue;
        }
        $name = substr($tok['text'], 1);
        if ($name === 'this') {
            continue;
        }
        if ($signatureFrom !== null && $signatureTo !== null && $tok['offset'] > $signatureFrom && $tok['offset'] < $signatureTo) {
            continue;
        }
        $prev = ilSig($tokens, $i, -1);
        if ($prev !== null && (in_array($tokens[$prev]['text'], ['->', '::', '$', ']'], true) || in_array($tokens[$prev]['id'], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true))) {
            continue;
        }
        $next = ilSig($tokens, $i, 1);
        if ($next === null || $tokens[$next]['text'] !== '=') {
            continue;
        }
        $exprStart = $next + 1;
        $depth = 0;
        $exprEnd = null;
        for ($k = $exprStart; $k <= $end; $k++) {
            $t = $tokens[$k]['text'];
            if (in_array($t, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($t, [')', ']', '}'], true)) {
                if ($depth > 0) {
                    $depth--;
                }
            }
            if ($t === ';' && $depth === 0) {
                $exprEnd = $k - 1;
                break;
            }
        }
        if ($exprEnd === null) {
            $exprEnd = $end;
        }
        if (!isset($tokens[$exprStart]) || !isset($tokens[$exprEnd]) || $exprEnd < $exprStart) {
            continue;
        }
        $from = $tokens[$exprStart]['offset'];
        $to = $tokens[$exprEnd]['offset'] + strlen($tokens[$exprEnd]['text']);
        $expr = trim(substr($source, $from, $to - $from));
        $type = ilInferExprType($expr, $vars, $namespace, $uses, $modelMap, $authModel);
        $line = ilLineAt($source, $tok['offset']);
        $assignments[] = ['var' => $name, 'type' => $type, 'offset' => $tok['offset'], 'line' => $line];
        $vars[$name] = ['type' => $type, 'line' => $line];
    }

    return $assignments;
}

function ilVarsAt(array $scope, array $assignments, int $offset): array
{
    $vars = $scope['params'];
    foreach ($assignments as $a) {
        if ($a['offset'] >= $offset) {
            break;
        }
        $vars[$a['var']] = ['type' => $a['type'], 'line' => $a['line']];
    }

    return $vars;
}

function ilViewDataEntries(string $arg, array $vars, string $namespace, array $uses, array $modelMap, ?string $authModel, int $viewLine, string $file): array
{
    $arg = trim($arg);
    $out = [];
    if ($arg === '') {
        return $out;
    }
    if ($arg[0] === '[') {
        $b = ilBalanced($arg, 0);
        if ($b === null) {
            return $out;
        }
        foreach (ilArrayEntries($b[0]) as $e) {
            if ($e['key'] === null) {
                continue;
            }
            $key = (string) $e['key'];
            $expr = trim($e['value']);
            $type = ilInferExprType($expr, $vars, $namespace, $uses, $modelMap, $authModel);
            $line = $viewLine;
            if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $expr, $vm) && isset($vars[$vm[1]]['line'])) {
                $line = (int) $vars[$vm[1]]['line'];
            }
            $out[$key] = ['type' => $type, 'line' => $line, 'file' => $file];
        }

        return $out;
    }
    if (preg_match('/^compact\s*\(/', $arg)) {
        $open = strpos($arg, '(');
        $args = $open === false ? [] : (ilCallArgs($arg, $open) ?? []);
        $names = [];
        foreach ($args as $a) {
            $names = array_merge($names, ilQuotedOrArrayFields($a));
        }
        foreach ($names as $name) {
            $type = $vars[$name]['type'] ?? null;
            $line = isset($vars[$name]['line']) ? (int) $vars[$name]['line'] : $viewLine;
            $out[$name] = ['type' => $type, 'line' => $line, 'file' => $file];
        }

        return $out;
    }
    if (preg_match('/^array_merge\s*\(/', $arg)) {
        $open = strpos($arg, '(');
        foreach (ilCallArgs($arg, $open === false ? 0 : $open) ?? [] as $a) {
            $out = array_merge($out, ilViewDataEntries($a, $vars, $namespace, $uses, $modelMap, $authModel, $viewLine, $file));
        }
    }

    return $out;
}

function ilViewCalls(string $source, string $file, string $namespace, array $uses, array $modelMap, ?string $authModel): array
{
    $calls = [];
    $shared = [];
    $pattern = '/\bview\s*\(|View\s*::\s*make\s*\(/';
    if (preg_match($pattern, $source)) {
        [$scopes, $tokens] = ilFileScopes($source, $namespace, $uses);
        $scopeCache = [];
        $matches = [];
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);
        $seen = [];
        foreach ($matches[0] as $m) {
            $offset = $m[1];
            $open = $offset + strlen($m[0]) - 1;
            if (($source[$open] ?? '') !== '(') {
                continue;
            }
            $args = ilCallArgs($source, $open);
            if ($args === null || !isset($args[0])) {
                continue;
            }
            $name = ilUnquote(trim($args[0]));
            if ($name === '' || !preg_match('/^[A-Za-z0-9_.\-\/]+$/', $name)) {
                continue;
            }
            $sig = $name . '@' . $offset;
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $scope = ilScopeAt($scopes, $offset);
            $key = $scope['start'] . ':' . $scope['end'];
            if (!isset($scopeCache[$key])) {
                $scopeCache[$key] = ilScopeAssignments($scope, $tokens, $source, $namespace, $uses, $modelMap, $authModel);
            }
            $vars = ilVarsAt($scope, $scopeCache[$key], $offset);
            $line = ilLineAt($source, $offset);
            $data = [];
            if (isset($args[1])) {
                $data = array_merge($data, ilViewDataEntries($args[1], $vars, $namespace, $uses, $modelMap, $authModel, $line, $file));
            }
            $b = ilBalanced($source, $open);
            if ($b !== null) {
                $after = substr($source, $b[1], 400);
                $semi = strpos($after, ';');
                if ($semi !== false) {
                    $after = substr($after, 0, $semi);
                }
                if (preg_match_all('/->with\s*\(/', $after, $wm, PREG_OFFSET_CAPTURE)) {
                    foreach ($wm[0] as $w) {
                        $wopen = $b[1] + $w[1] + strlen($w[0]) - 1;
                        $wargs = ilCallArgs($source, $wopen);
                        if ($wargs === null || !isset($wargs[0])) {
                            continue;
                        }
                        if (str_starts_with(trim($wargs[0]), '[') || preg_match('/^array\s*\(/', trim($wargs[0]))) {
                            $data = array_merge($data, ilViewDataEntries($wargs[0], $vars, $namespace, $uses, $modelMap, $authModel, $line, $file));
                        } elseif (isset($wargs[1])) {
                            $wkey = ilUnquote(trim($wargs[0]));
                            if ($wkey !== '') {
                                $type = ilInferExprType(trim($wargs[1]), $vars, $namespace, $uses, $modelMap, $authModel);
                                $data[$wkey] = ['type' => $type, 'line' => $line, 'file' => $file];
                            }
                        }
                    }
                }
            }
            if ($data !== []) {
                $calls[] = ['view' => $name, 'data' => $data, 'line' => $line];
            }
        }
    }
    $sharePattern = '/View\s*::\s*share\s*\(/';
    if (preg_match($sharePattern, $source)) {
        [$scopes, $tokens] = ilFileScopes($source, $namespace, $uses);
        $scopeCache = [];
        if (preg_match_all($sharePattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $m) {
                $open = $m[1] + strlen($m[0]) - 1;
                $args = ilCallArgs($source, $open);
                if ($args === null || !isset($args[0])) {
                    continue;
                }
                $offset = $m[1];
                $scope = ilScopeAt($scopes, $offset);
                $key = $scope['start'] . ':' . $scope['end'];
                if (!isset($scopeCache[$key])) {
                    $scopeCache[$key] = ilScopeAssignments($scope, $tokens, $source, $namespace, $uses, $modelMap, $authModel);
                }
                $vars = ilVarsAt($scope, $scopeCache[$key], $offset);
                $line = ilLineAt($source, $offset);
                if (str_starts_with(trim($args[0]), '[')) {
                    $shared = array_merge($shared, ilViewDataEntries($args[0], $vars, $namespace, $uses, $modelMap, $authModel, $line, $file));
                } elseif (isset($args[1])) {
                    $skey = ilUnquote(trim($args[0]));
                    if ($skey !== '') {
                        $type = ilInferExprType(trim($args[1]), $vars, $namespace, $uses, $modelMap, $authModel);
                        $shared[$skey] = ['type' => $type, 'line' => $line, 'file' => $file];
                    }
                }
            }
        }
    }

    return [$calls, $shared];
}

function ilShortClass(string $class): string
{
    $pos = strrpos($class, '\\');

    return $pos === false ? $class : substr($class, $pos + 1);
}

function ilAuthModelConfig(array $modelMap): ?string
{
    try {
        $model = app('config')->get('auth.providers.users.model');
        if (is_string($model) && $model !== '') {
            return $model;
        }
    } catch (Throwable) {
    }

    return isset($modelMap['App\\Models\\User']) ? 'App\\Models\\User' : null;
}

$out = [
    'project' => $project,
    'models' => [],
    'controllers' => [],
    'facades' => [],
    'routes' => [],
    'endpoints' => [],
    'config' => [],
    'views' => [],
    'env' => [],
    'requests' => [],
    'formRequests' => [],
    'translations' => [],
    'policies' => [],
    'enums' => [],
    'factories' => [],
    'viewData' => [],
    'tables' => [],
    'middlewareAliases' => [],
    'middlewareGroups' => [],
    'gates' => [],
    'components' => [],
    'customDirectives' => [],
    'translationDetails' => [],
    'viewDataTypes' => [],
];

// Tables.
try {
    $schema = Schema::getFacadeRoot();
    $list = [];
    if (method_exists($schema, 'getTableListing')) {
        $list = $schema->getTableListing();
    } elseif (method_exists($schema, 'getTables')) {
        foreach ($schema->getTables() as $t) {
            $list[] = is_array($t) ? ($t['name'] ?? '') : (string) $t;
        }
    }
    if ($list === []) {
        try {
            $driver = $schema->getConnection()->getDriverName();
            if ($driver === 'sqlite') {
                $list = $schema->getConnection()->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
            } elseif ($driver === 'mysql' || $driver === 'mariadb') {
                foreach ($schema->getConnection()->select('SHOW TABLES') as $row) {
                    $list[] = array_values((array) $row)[0] ?? '';
                }
            } elseif ($driver === 'pgsql') {
                foreach ($schema->getConnection()->select("SELECT table_name FROM information_schema.tables WHERE table_schema='public'") as $row) {
                    $list[] = $row->table_name ?? '';
                }
            }
        } catch (Throwable) {
        }
    }
    $tables = [];
    foreach ($list as $name) {
        $name = (string) $name;
        if (str_contains($name, '.')) {
            $name = substr($name, (int) strrpos($name, '.') + 1);
        }
        if ($name !== '') {
            $tables[$name] = true;
        }
    }
    $out['tables'] = array_keys($tables);
    sort($out['tables'], SORT_STRING);
} catch (Throwable) {
}

// App file index.
$appInfos = [];
foreach (ilFiles($project . '/app') as $file) {
    $appInfos[$file] = ilFileInfo($file);
}

// Models.
$builderMethods = null;
$columnCache = [];
foreach ($appInfos as $file => $info) {
    if (!$info['valid']) {
        continue;
    }
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || $decl['abstract']) {
            continue;
        }
        $extendsShort = $decl['extends'] !== null ? ilShortClass(ltrim((string) $decl['extends'], '\\')) : '';
        $candidate = str_contains(str_replace('\\', '/', $file), '/app/Models/')
            || in_array($extendsShort, ['Model', 'Authenticatable', 'Pivot', 'MorphPivot'], true)
            || str_ends_with($extendsShort, 'Model');
        if (!$candidate) {
            continue;
        }
        $class = $decl['name'];
        if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
            continue;
        }
        try {
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                continue;
            }
        } catch (Throwable) {
            continue;
        }
        try {
            $model = $ref->newInstance();
        } catch (Throwable) {
            try {
                $model = $ref->newInstanceWithoutConstructor();
            } catch (Throwable) {
                $model = null;
            }
        }
        if ($model === null) {
            continue;
        }
        $entry = [
            'table' => null,
            'file' => $ref->getFileName() ?: null,
            'line' => $ref->getStartLine() ?: null,
            'columns' => [],
            'columnTypes' => [],
            'fillable' => [],
            'casts' => [],
            'enumCasts' => [],
            'relations' => [],
            'accessors' => [],
            'methods' => [],
            'guarded' => [],
            'hidden' => [],
            'appends' => [],
            'scopes' => [],
        ];
        try {
            $entry['table'] = $model->getTable();
        } catch (Throwable) {
        }
        try {
            $entry['fillable'] = array_values($model->getFillable());
        } catch (Throwable) {
        }
        try {
            $entry['guarded'] = array_values($model->getGuarded());
        } catch (Throwable) {
        }
        try {
            $entry['hidden'] = array_values($model->getHidden());
        } catch (Throwable) {
        }
        try {
            $entry['appends'] = array_values($model->getAppends());
        } catch (Throwable) {
        }
        try {
            $entry['casts'] = $model->getCasts();
        } catch (Throwable) {
        }
        if (is_string($entry['table'] ?? null) && $entry['table'] !== '') {
            $table = $entry['table'];
            if (!isset($columnCache[$table])) {
                $columns = [];
                $types = [];
                try {
                    $root = Schema::getFacadeRoot();
                    if (method_exists($root, 'getColumns')) {
                        foreach ($root->getColumns($table) as $column) {
                            $name = $column['name'] ?? null;
                            if (is_string($name)) {
                                $columns[] = $name;
                                $types[$name] = $column['type'] ?? null;
                            }
                        }
                    } else {
                        $columns = Schema::getColumnListing($table);
                        foreach ($columns as $name) {
                            $types[$name] = Schema::getColumnType($table, $name);
                        }
                    }
                } catch (Throwable) {
                }
                $columnCache[$table] = [$columns, $types];
            }
            [$entry['columns'], $entry['columnTypes']] = $columnCache[$table];
        }
        foreach ($entry['casts'] as $column => $cast) {
            $castClass = is_string($cast) ? ltrim($cast, '\\') : '';
            if ($castClass !== '' && str_contains($castClass, '\\') && enum_exists($castClass)) {
                try {
                    $values = [];
                    foreach ($castClass::cases() as $case) {
                        $values[] = ['name' => $case->name, 'value' => $case instanceof BackedEnum ? $case->value : $case->name];
                    }
                    $entry['enumCasts'][$column] = ['class' => $castClass, 'cases' => $values];
                } catch (Throwable) {
                }
            }
        }
        if ($builderMethods === null) {
            $builderMethods = [];
            $seenBuilder = [];
            try {
                $probe = new class extends Model {
                    protected $table = '_';
                };
                $query = app('db')->connection()->query();
                $builders = [$probe->newQuery(), $query];
            } catch (Throwable) {
                $builders = [];
            }
            foreach ($builders as $builder) {
                try {
                    $bref = new ReflectionClass($builder);
                    foreach ($bref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                        if ($m->isStatic() || $m->isConstructor() || $m->getDeclaringClass()->getName() === 'stdClass' || isset($seenBuilder[$m->getName()])) {
                            continue;
                        }
                        $seenBuilder[$m->getName()] = true;
                        $builderMethods[] = methodInfo($m);
                    }
                } catch (Throwable) {
                }
            }
        }
        $entry['methods'] = $builderMethods;
        try {
            $seenMethods = array_fill_keys(array_column($entry['methods'], 'name'), true);
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isStatic() || $m->isConstructor() || isset($seenMethods[$m->getName()])) {
                    continue;
                }
                $seenMethods[$m->getName()] = true;
                $entry['methods'][] = methodInfo($m);
            }
        } catch (Throwable) {
        }
        try {
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isStatic() || $m->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $mname = $m->getName();
                if (str_starts_with($mname, 'scope') && strlen($mname) > 5) {
                    $info = methodInfo($m);
                    $info['name'] = lcfirst(substr($mname, 5));
                    $entry['scopes'][$info['name']] = $info;
                    continue;
                }
                if ($m->getNumberOfRequiredParameters() > 0) {
                    continue;
                }
                $returnType = $m->getReturnType();
                $returnName = $returnType instanceof ReflectionNamedType ? ltrim($returnType->getName(), '\\') : null;
                if ($returnName === EloquentAttribute::class || $returnName === 'Attribute') {
                    $type = null;
                    $mfile = $m->getFileName();
                    if ($mfile !== false) {
                        $lines = @file($mfile) ?: [];
                        $body = implode('', array_slice($lines, ($m->getStartLine() ?: 1) - 1, max(0, ($m->getEndLine() ?: 1) - ($m->getStartLine() ?: 1) + 1)));
                        if (preg_match('/(?:get|set)\s*:\s*(?:fn|function)\s*\([^)]*\)\s*:\s*([?\\\\A-Za-z_][A-Za-z0-9_\\\\|?]*)/', $body, $tm)) {
                            $type = $tm[1];
                        }
                    }
                    $entry['accessors'][$mname] = ['type' => $type, 'file' => $m->getFileName() ?: null, 'line' => $m->getStartLine() ?: null];
                    continue;
                }
                if (preg_match('/^get([A-Z][A-Za-z0-9_]*)Attribute$/', $mname, $am)) {
                    $key = lcfirst($am[1]);
                    $type = $returnType instanceof ReflectionNamedType ? (string) $returnType : null;
                    $entry['accessors'][$key] = ['type' => $type, 'file' => $m->getFileName() ?: null, 'line' => $m->getStartLine() ?: null];
                    continue;
                }
                try {
                    $result = $m->invoke($model);
                } catch (Throwable) {
                    continue;
                }
                if ($result instanceof Relation) {
                    $foreignKey = null;
                    foreach (['getForeignKeyName', 'getForeignPivotKeyName', 'getQualifiedForeignKeyName'] as $fkMethod) {
                        try {
                            if (method_exists($result, $fkMethod)) {
                                $candidateFk = $result->{$fkMethod}();
                                if (is_string($candidateFk) && $candidateFk !== '') {
                                    $foreignKey = $candidateFk;
                                    if (str_contains($foreignKey, '.')) {
                                        $foreignKey = substr($foreignKey, (int) strrpos($foreignKey, '.') + 1);
                                    }
                                    break;
                                }
                            }
                        } catch (Throwable) {
                        }
                    }
                    $entry['relations'][$mname] = [
                        'type' => (new ReflectionClass($result))->getShortName(),
                        'related' => get_class($result->getRelated()),
                        'file' => $m->getFileName() ?: null,
                        'line' => $m->getStartLine() ?: null,
                        'foreignKey' => $foreignKey,
                    ];
                }
            }
        } catch (Throwable) {
        }
        $out['models'][$class] = $entry;
    }
}

// Enums (also from casts).
$enumClasses = [];
foreach ($appInfos as $file => $info) {
    if (!$info['valid']) {
        continue;
    }
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] === 'enum' && enum_exists($decl['name'])) {
            $enumClasses[$decl['name']] = true;
        }
    }
}
foreach ($out['models'] as $model) {
    foreach ($model['enumCasts'] as $cast) {
        if (enum_exists($cast['class'])) {
            $enumClasses[$cast['class']] = true;
        }
    }
}
foreach (array_keys($enumClasses) as $class) {
    try {
        $ref = new ReflectionEnum($class);
        $cases = [];
        foreach ($class::cases() as $case) {
            $cases[] = ['name' => $case->name, 'value' => $case instanceof BackedEnum ? $case->value : $case->name];
        }
        $methods = [];
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->isConstructor() || $m->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            if (in_array($m->getName(), ['cases', 'from', 'tryFrom'], true) && $m->getDeclaringClass()->getName() === $class) {
                $methods[$m->getName()] = methodInfo($m);
                continue;
            }
            $methods[$m->getName()] = methodInfo($m);
        }
        $out['enums'][$class] = [
            'file' => $ref->getFileName() ?: null,
            'cases' => $cases,
            'methods' => $methods,
        ];
    } catch (Throwable) {
    }
}

// Form requests.
foreach ($appInfos as $file => $info) {
    if (!$info['valid']) {
        continue;
    }
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || $decl['abstract']) {
            continue;
        }
        $class = $decl['name'];
        if (!str_starts_with($class, 'App\\Http\\Requests\\') && !str_contains(str_replace('\\', '/', $file), '/Http/Requests/')) {
            continue;
        }
        if (!class_exists($class) || !method_exists($class, 'rules')) {
            continue;
        }
        try {
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                continue;
            }
            $rm = $ref->getMethod('rules');
            $rfile = $rm->getFileName();
            $body = '';
            if ($rfile !== false) {
                $lines = @file($rfile) ?: [];
                $body = implode('', array_slice($lines, ($rm->getStartLine() ?: 1) - 1, max(0, ($rm->getEndLine() ?: 1) - ($rm->getStartLine() ?: 1) + 1)));
            }
            $finfo = $rfile !== false ? ilFileInfo($rfile) : ['namespace' => '', 'uses' => []];
            [$fields, $rules] = ilRulesFromBody($body, (string) ($finfo['namespace'] ?? ''), (array) ($finfo['uses'] ?? []));
            $out['formRequests'][$class] = [
                'file' => $rfile ?: null,
                'fields' => $fields,
                'rules' => $rules,
            ];
        } catch (Throwable) {
        }
    }
}

// Controllers.
foreach ($appInfos as $file => $info) {
    if (!$info['valid']) {
        continue;
    }
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || $decl['abstract']) {
            continue;
        }
        $class = $decl['name'];
        if (!str_starts_with($class, 'App\\Http\\Controllers\\') && !str_contains(str_replace('\\', '/', $file), '/Http/Controllers/')) {
            continue;
        }
        if (!class_exists($class)) {
            continue;
        }
        try {
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                continue;
            }
            $methods = [];
            $views = [];
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isConstructor() || $m->isStatic()) {
                    continue;
                }
                $methods[] = methodInfo($m);
                $mfile = $m->getFileName();
                $body = '';
                if ($mfile !== false) {
                    $lines = @file($mfile) ?: [];
                    $body = implode('', array_slice($lines, ($m->getStartLine() ?: 1) - 1, max(0, ($m->getEndLine() ?: 1) - ($m->getStartLine() ?: 1) + 1)));
                }
                if ($body !== '' && preg_match_all('/(?:View\s*::\s*make|Response\s*::\s*view|response\s*\(\s*\)\s*->\s*view|\bview)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $body, $vm)) {
                    $views = array_merge($views, $vm[1]);
                }
                $finfo = $mfile !== false ? ilFileInfo($mfile) : ['namespace' => '', 'uses' => []];
                $namespace = (string) ($finfo['namespace'] ?? '');
                $uses = (array) ($finfo['uses'] ?? []);
                $formRequest = null;
                $fields = [];
                $rules = [];
                foreach ($m->getParameters() as $param) {
                    $type = $param->getType();
                    $types = [];
                    if ($type instanceof ReflectionNamedType) {
                        $types[] = $type->getName();
                    } elseif ($type instanceof ReflectionUnionType) {
                        foreach ($type->getTypes() as $t) {
                            if ($t instanceof ReflectionNamedType) {
                                $types[] = $t->getName();
                            }
                        }
                    }
                    foreach ($types as $t) {
                        $t = ltrim($t, '\\');
                        if (class_exists($t) && is_subclass_of($t, FormRequest::class)) {
                            $formRequest = $t;
                            break 2;
                        }
                        if (str_contains($t, 'Request')) {
                            $formRequest = $t;
                        }
                    }
                }
                if ($formRequest !== null && isset($out['formRequests'][$formRequest])) {
                    $fields = $out['formRequests'][$formRequest]['fields'];
                    $rules = $out['formRequests'][$formRequest]['rules'];
                }
                [$vf, $vr] = ilValidationFromBody($body, $namespace, $uses);
                $fields = array_merge($fields, $vf);
                $rules = array_merge($rules, $vr);
                $fields = array_merge($fields, ilRequestFields($body));
                $fields = array_values(array_unique($fields));
                $out['requests'][$class . '@' . $m->getName()] = [
                    'fields' => $fields,
                    'rules' => $rules,
                    'formRequest' => $formRequest,
                ];
            }
            $out['controllers'][$class] = [
                'file' => $ref->getFileName() ?: null,
                'methods' => $methods,
                'views' => array_values(array_unique($views)),
            ];
        } catch (Throwable) {
        }
    }
}

// Facades.
$facadeDir = $project . '/vendor/laravel/framework/src/Illuminate/Support/Facades';
foreach (glob($facadeDir . '/*.php') ?: [] as $ffile) {
    $short = basename($ffile, '.php');
    $class = 'Illuminate\\Support\\Facades\\' . $short;
    if (!class_exists($class) || !is_subclass_of($class, Facade::class)) {
        continue;
    }
    try {
        $root = $class::getFacadeRoot();
    } catch (Throwable) {
        continue;
    }
    if (!is_object($root)) {
        continue;
    }
    $methods = [];
    $seenFacade = [];
    $collect = static function (object $obj, string $via) use (&$methods, &$seenFacade): void {
        try {
            $ref = new ReflectionClass($obj);
        } catch (Throwable) {
            return;
        }
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->isConstructor() || isset($seenFacade[$m->getName()])) {
                continue;
            }
            $seenFacade[$m->getName()] = true;
            $info = methodInfo($m);
            $info['via'] = $via;
            $methods[] = $info;
        }
    };
    $collect($root, get_class($root));
    if (method_exists($root, '__call')) {
        foreach (['driver', 'store', 'connection', 'disk', 'channel', 'queue', 'mailer', 'broker', 'schema'] as $resolver) {
            if (!method_exists($root, $resolver)) {
                continue;
            }
            try {
                $target = $root->{$resolver}();
            } catch (Throwable) {
                continue;
            }
            if (is_object($target)) {
                $collect($target, get_class($target));
            }
        }
    }
    $out['facades'][$short] = ['root' => get_class($root), 'methods' => $methods];
}

// Routes and endpoints.
$routeEntries = [];
try {
    foreach (Illuminate\Support\Facades\Route::getRoutes() as $route) {
        try {
            $uri = (string) $route->uri();
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $action = $route->getActionName();
            $name = $route->getName() ?: '';
            $middleware = [];
            try {
                $middleware = array_values($route->gatherMiddleware());
            } catch (Throwable) {
            }
            $parameters = [];
            if (preg_match_all('/\{([^}]+)\}/', $uri, $pm)) {
                foreach ($pm[1] as $raw) {
                    $raw = trim($raw);
                    $optional = str_ends_with($raw, '?');
                    $raw = rtrim($raw, '?');
                    $pname = explode(':', $raw, 2)[0];
                    if ($pname !== '') {
                        $parameters[] = ['name' => $pname, 'optional' => $optional];
                    }
                }
            }
            $domain = null;
            try {
                $domain = $route->getDomain();
            } catch (Throwable) {
            }
            $actionFile = null;
            $actionLine = null;
            try {
                if (str_contains($action, '@')) {
                    [$actionClass, $actionMethod] = explode('@', $action, 2);
                    if (class_exists($actionClass)) {
                        $rm = new ReflectionMethod($actionClass, $actionMethod);
                        $actionFile = $rm->getFileName() ?: null;
                        $actionLine = $rm->getStartLine() ?: null;
                    }
                } elseif (class_exists($action)) {
                    $rm = new ReflectionMethod($action, '__invoke');
                    $actionFile = $rm->getFileName() ?: null;
                    $actionLine = $rm->getStartLine() ?: null;
                }
            } catch (Throwable) {
            }
            $entry = [
                'uri' => $uri,
                'methods' => $methods,
                'action' => $action,
                'file' => $actionFile,
                'line' => $actionLine,
                'routeFile' => null,
                'routeLine' => null,
                'middleware' => $middleware,
                'parameters' => $parameters,
                'domain' => $domain,
            ];
            $routeEntries[] = $entry;
            if ($name !== '') {
                $out['routes'][$name] = $entry;
            }
        } catch (Throwable) {
        }
    }
} catch (Throwable) {
}
$out['endpoints'] = $routeEntries;

// Best-effort route file/line mapping.
$routeFiles = ilFiles($project . '/routes');
foreach ($routeFiles as $rfile) {
    $source = @file_get_contents($rfile);
    if ($source === false) {
        continue;
    }
    $setEndpoint = static function (callable $predicate, int $line) use (&$out, $rfile): void {
        foreach ($out['endpoints'] as &$ep) {
            if (($ep['routeFile'] ?? null) === null && $predicate($ep)) {
                $ep['routeFile'] = $rfile;
                $ep['routeLine'] = $line;
                if (($ep['file'] ?? null) === null) {
                    $ep['file'] = $rfile;
                    $ep['line'] = $line;
                }
            }
        }
        unset($ep);
        foreach ($out['routes'] as &$re) {
            if (($re['routeFile'] ?? null) === null && $predicate($re)) {
                $re['routeFile'] = $rfile;
                $re['routeLine'] = $line;
                if (($re['file'] ?? null) === null) {
                    $re['file'] = $rfile;
                    $re['line'] = $line;
                }
            }
        }
        unset($re);
    };
    if (preg_match_all('/Route\s*::\s*(get|post|put|patch|delete|options|any|view|redirect)\s*\(\s*([\'"])([^\'"]+)\2/', $source, $rm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($rm as $m) {
            $verb = strtoupper($m[1][0]);
            if ($verb === 'ANY') {
                $verb = 'GET';
            } elseif (in_array($verb, ['VIEW', 'REDIRECT'], true)) {
                $verb = 'GET';
            }
            $uri = trim($m[3][0], '/');
            $line = ilLineAt($source, $m[0][1]);
            $setEndpoint(static fn (array $ep): bool => in_array($verb, $ep['methods'], true) && trim((string) $ep['uri'], '/') === $uri, $line);
        }
    }
    if (preg_match_all('/\[\s*\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]/', $source, $am, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($am as $m) {
            $action = $m[1][0] . '@' . $m[2][0];
            $line = ilLineAt($source, $m[0][1]);
            $setEndpoint(static fn (array $ep): bool => str_ends_with((string) $ep['action'], $action), $line);
        }
    }
    if (preg_match_all('/[\'"]([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)@([A-Za-z0-9_]+)[\'"]/', $source, $sm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($sm as $m) {
            $action = $m[1][0] . '@' . $m[2][0];
            $line = ilLineAt($source, $m[0][1]);
            $setEndpoint(static fn (array $ep): bool => str_ends_with((string) $ep['action'], $action), $line);
        }
    }
    if (preg_match_all('/->name\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $nm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($nm as $m) {
            $rname = $m[1][0];
            if (isset($out['routes'][$rname])) {
                $line = ilLineAt($source, $m[0][1]);
                $out['routes'][$rname]['file'] = $rfile;
                $out['routes'][$rname]['line'] = $line;
            }
        }
    }
    if (preg_match_all('/Route\s*::\s*(apiResource|resource|apiResources|resources)\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::class/', $source, $resm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($resm as $m) {
            $short = ilShortClass(str_replace('\\\\', '\\', $m[3][0]));
            $line = ilLineAt($source, $m[0][1]);
            $setEndpoint(static function (array $ep) use ($short): bool {
                $action = (string) $ep['action'];
                $pos = strrpos('\\' . $action, '\\');
                $controller = $pos === false ? $action : substr('\\' . $action, 1);

                return str_contains($action, '@') && (
                    str_starts_with($action, $short . '@')
                    || str_contains($action, '\\' . $short . '@')
                    || (str_contains($action, '\\') && ilShortClass(explode('@', $action, 2)[0]) === $short)
                );
            }, $line);
        }
    }
}

// Config.
try {
    $allConfig = $app['config']->all();
    $walkConfig = static function (string $prefix, mixed $value, ?string $file) use (&$walkConfig, &$out): void {
        if (is_array($value)) {
            $out['config'][$prefix] = ['file' => $file, 'leaf' => $value === []];
            foreach ($value as $k => $v) {
                $walkConfig($prefix . '.' . $k, $v, $file);
            }
        } else {
            $out['config'][$prefix] = ['file' => $file, 'leaf' => true];
        }
    };
    foreach ($allConfig as $segment => $value) {
        $file = is_file($project . '/config/' . $segment . '.php') ? $project . '/config/' . $segment . '.php' : null;
        $walkConfig((string) $segment, $value, $file);
    }
} catch (Throwable) {
}

// Views.
$viewsDir = $project . '/resources/views';
foreach (ilFiles($viewsDir, '.blade.php') as $vfile) {
    $rel = ltrim(str_replace('\\', '/', substr($vfile, strlen($viewsDir))), '/');
    $name = str_replace('/', '.', substr($rel, 0, -strlen('.blade.php')));
    $out['views'][$name] = $vfile;
}
ksort($out['views']);

// Env.
$envFile = $project . '/.env';
if (is_file($envFile)) {
    foreach (@file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key] = explode('=', $line, 2);
        $key = trim($key);
        if ($key !== '') {
            $out['env'][$key] = true;
        }
    }
}

// Translations.
$translationDirs = [];
if (is_dir($project . '/lang')) {
    $translationDirs[] = $project . '/lang';
}
if (is_dir($project . '/resources/lang')) {
    $translationDirs[] = $project . '/resources/lang';
}
$flattenTranslationValues = static function (array $values, string $prefix = ''): array {
    $flat = [];
    foreach ($values as $k => $v) {
        $key = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (is_array($v)) {
            $flat += ilFlattenTranslation($v, $key);
        } else {
            $flat[$key] = $v;
        }
    }

    return $flat;
};
function ilFlattenTranslation(array $values, string $prefix): array
{
    $flat = [];
    foreach ($values as $k => $v) {
        $key = $prefix . '.' . $k;
        if (is_array($v)) {
            $flat += ilFlattenTranslation($v, $key);
        } else {
            $flat[$key] = $v;
        }
    }

    return $flat;
}
foreach ($translationDirs as $tdir) {
    foreach (ilFiles($tdir, '.php') as $tfile) {
        $rel = ltrim(str_replace('\\', '/', substr($tfile, strlen($tdir))), '/');
        $slash = strpos($rel, '/');
        if ($slash === false) {
            continue;
        }
        $locale = substr($rel, 0, $slash);
        $group = substr($rel, $slash + 1, -strlen('.php'));
        try {
            $values = require $tfile;
        } catch (Throwable) {
            continue;
        }
        if (!is_array($values)) {
            continue;
        }
        $flat = $flattenTranslationValues($values, $group);
        foreach ($flat as $key => $value) {
            $detailValue = is_scalar($value) ? (string) $value : '';
            $out['translations'][$key] = $tfile;
            $out['translationDetails'][$key] = ['file' => $tfile, 'locale' => $locale, 'value' => $detailValue];
        }
    }
    foreach (ilFiles($tdir, '.json') as $jfile) {
        $rel = ltrim(str_replace('\\', '/', substr($jfile, strlen($tdir))), '/');
        $locale = basename($rel, '.json');
        $decoded = json_decode((string) @file_get_contents($jfile), true);
        if (!is_array($decoded)) {
            continue;
        }
        $flat = $flattenTranslationValues($decoded);
        foreach ($flat as $key => $value) {
            $detailValue = is_scalar($value) ? (string) $value : '';
            $out['translations'][$key] = $jfile;
            $out['translationDetails'][$key] = ['file' => $jfile, 'locale' => $locale, 'value' => $detailValue];
        }
    }
}

// Policies.
$policyModel = static function (string $policyClass, array $modelMap): ?string {
    $base = ilShortClass($policyClass);
    $base = preg_replace('/Policy$/', '', $base) ?? $base;
    $candidate = 'App\\Models\\' . $base;
    if (isset($modelMap[$candidate])) {
        return $candidate;
    }
    foreach (array_keys($modelMap) as $modelClass) {
        if (ilShortClass($modelClass) === $base) {
            return $modelClass;
        }
    }

    return null;
};
foreach (ilFiles($project . '/app/Policies') as $pfile) {
    $info = ilFileInfo($pfile);
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || !class_exists($decl['name'])) {
            continue;
        }
        try {
            $ref = new ReflectionClass($decl['name']);
            $methods = [];
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isConstructor() || $m->isStatic() || $m->getDeclaringClass()->getName() !== $decl['name']) {
                    continue;
                }
                $methods[] = methodInfo($m);
            }
            $out['policies'][$decl['name']] = [
                'file' => $ref->getFileName() ?: null,
                'model' => $policyModel($decl['name'], $out['models']),
                'methods' => $methods,
            ];
        } catch (Throwable) {
        }
    }
}

// Factories.
foreach (ilFiles($project . '/database/factories') as $ffile) {
    $info = ilFileInfo($ffile);
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || $decl['abstract'] || !class_exists($decl['name'])) {
            continue;
        }
        try {
            $ref = new ReflectionClass($decl['name']);
            $methods = [];
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->isConstructor() || $m->isStatic() || $m->getDeclaringClass()->getName() !== $decl['name']) {
                    continue;
                }
                $methods[] = methodInfo($m);
            }
            $modelClass = null;
            if ($ref->hasProperty('model')) {
                $prop = $ref->getProperty('model');
                if ($prop->hasDefaultValue() && is_string($prop->getDefaultValue())) {
                    $modelClass = $prop->getDefaultValue();
                }
            }
            if ($modelClass === null && preg_match('/([A-Za-z0-9_]+)Factory$/', $decl['name'], $fm)) {
                $candidate = 'App\\Models\\' . $fm[1];
                if (isset($out['models'][$candidate])) {
                    $modelClass = $candidate;
                } else {
                    foreach (array_keys($out['models']) as $mc) {
                        if (ilShortClass($mc) === $fm[1]) {
                            $modelClass = $mc;
                            break;
                        }
                    }
                }
            }
            if ($modelClass !== null) {
                $out['factories'][$modelClass] = [
                    'class' => $decl['name'],
                    'file' => $ref->getFileName() ?: null,
                    'methods' => $methods,
                ];
            }
        } catch (Throwable) {
        }
    }
}

// Middleware aliases and groups.
$router = null;
try {
    $router = $app->make('router');
} catch (Throwable) {
}
$aliasInfo = static function (string $class): array {
    $file = null;
    $line = null;
    if (class_exists($class)) {
        try {
            $ref = new ReflectionClass($class);
            $file = $ref->getFileName() ?: null;
            $line = $ref->getStartLine() ?: null;
        } catch (Throwable) {
        }
    }

    return ['class' => $class, 'file' => $file, 'line' => $line];
};
try {
    if (is_object($router) && method_exists($router, 'getMiddleware')) {
        foreach ($router->getMiddleware() as $alias => $class) {
            $out['middlewareAliases'][(string) $alias] = $aliasInfo(is_string($class) ? $class : get_debug_type($class));
        }
    }
    if (is_object($router) && method_exists($router, 'getMiddlewareGroups')) {
        foreach ($router->getMiddlewareGroups() as $group => $list) {
            $out['middlewareGroups'][(string) $group] = array_values(array_map(static fn ($v): string => is_string($v) ? $v : get_debug_type($v), (array) $list));
        }
    }
} catch (Throwable) {
}
if ($out['middlewareAliases'] === [] && is_file($project . '/app/Http/Kernel.php')) {
    $kinfo = ilFileInfo($project . '/app/Http/Kernel.php');
    $ksource = $kinfo['source'];
    if (preg_match('/\$middlewareAliases\s*=\s*\[/', $ksource, $km, PREG_OFFSET_CAPTURE)) {
        $open = strpos($ksource, '[', $km[0][1]);
        if ($open !== false) {
            $b = ilBalanced($ksource, $open);
            if ($b !== null) {
                foreach (ilArrayEntries($b[0]) as $e) {
                    if ($e['key'] === null) {
                        continue;
                    }
                    $val = trim($e['value']);
                    if (preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::class$/', $val, $cm)) {
                        $class = ilResolveClass($cm[1], $kinfo['namespace'], $kinfo['uses']);
                    } else {
                        $class = ilUnquote($val);
                    }
                    $out['middlewareAliases'][(string) $e['key']] = $aliasInfo($class);
                }
            }
        }
    }
    if (preg_match('/\$middlewareGroups\s*=\s*\[/', $ksource, $km, PREG_OFFSET_CAPTURE)) {
        $open = strpos($ksource, '[', $km[0][1]);
        if ($open !== false) {
            $b = ilBalanced($ksource, $open);
            if ($b !== null) {
                foreach (ilArrayEntries($b[0]) as $e) {
                    if ($e['key'] === null || !str_starts_with(trim($e['value']), '[')) {
                        continue;
                    }
                    $inner = ilBalanced(trim($e['value']), 0);
                    $out['middlewareGroups'][(string) $e['key']] = $inner === null ? [] : array_map(static fn (array $x): string => ilUnquote($x['value']), ilArrayEntries($inner[0]));
                }
            }
        }
    }
}

// Gates, custom directives.
foreach (array_merge(ilFiles($project . '/app'), ilFiles($project . '/routes'), ilFiles($project . '/bootstrap')) as $gfile) {
    $source = @file_get_contents($gfile);
    if ($source === false) {
        continue;
    }
    if (preg_match_all('/\bGate\s*::\s*define\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $gm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($gm as $m) {
            $out['gates'][$m[1][0]] = ['file' => $gfile, 'line' => ilLineAt($source, $m[0][1])];
        }
    }
    if (preg_match_all('/\bBlade\s*::\s*(?:directive|if)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $dm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($dm as $m) {
            $out['customDirectives'][$m[1][0]] = ['file' => $gfile, 'line' => ilLineAt($source, $m[0][1])];
        }
    }
}

// Components.
$componentsDir = $project . '/resources/views/components';
foreach (ilFiles($componentsDir, '.blade.php') as $cfile) {
    $rel = ltrim(str_replace('\\', '/', substr($cfile, strlen($componentsDir))), '/');
    $name = str_replace('/', '.', substr($rel, 0, -strlen('.blade.php')));
    $props = [];
    $source = (string) @file_get_contents($cfile);
    if (preg_match('/@props\s*\(\s*\[/', $source, $pm, PREG_OFFSET_CAPTURE)) {
        $open = strpos($source, '[', $pm[0][1]);
        if ($open !== false) {
            $b = ilBalanced($source, $open);
            if ($b !== null) {
                foreach (ilArrayEntries($b[0]) as $e) {
                    if ($e['key'] !== null) {
                        $props[] = (string) $e['key'];
                    } else {
                        $v = ilUnquote(ilSplitTopLevel($e['value'], '=>')[0] ?? '');
                        if ($v !== '') {
                            $props[] = $v;
                        }
                    }
                }
            }
        }
    }
    $out['components'][$name] = [
        'type' => 'anonymous',
        'class' => null,
        'view' => $cfile,
        'props' => array_values(array_unique($props)),
        'file' => $cfile,
        'line' => 1,
    ];
}
$resolveViewPath = static function (?string $viewName) use (&$out, $project): ?string {
    if ($viewName === null || $viewName === '') {
        return null;
    }
    if (isset($out['views'][$viewName])) {
        return $out['views'][$viewName];
    }
    $candidate = $project . '/resources/views/' . str_replace('.', '/', $viewName) . '.blade.php';

    return is_file($candidate) ? $candidate : null;
};
$viewComponents = [];
foreach ($appInfos as $file => $info) {
    foreach ($info['decls'] as $decl) {
        if ($decl['kind'] !== 'class' || $decl['abstract']) {
            continue;
        }
        if (!str_contains(str_replace('\\', '/', $file), '/app/View/Components/') && !str_starts_with($decl['name'], 'App\\View\\Components\\')) {
            continue;
        }
        $class = $decl['name'];
        if (!class_exists($class) || !is_subclass_of($class, Component::class)) {
            continue;
        }
        try {
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                continue;
            }
            $prefix = 'App\\View\\Components\\';
            $relative = str_starts_with($class, $prefix) ? substr($class, strlen($prefix)) : $ref->getShortName();
            $tag = implode('.', array_map(static fn (string $s): string => strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $s) ?? $s), explode('\\', $relative)));
            $props = [];
            foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $prop) {
                if ($prop->isStatic() || $prop->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $props[] = $prop->getName();
            }
            $viewName = null;
            if ($ref->hasMethod('render')) {
                $rm = $ref->getMethod('render');
                $rfile = $rm->getFileName();
                if ($rfile !== false) {
                    $lines = @file($rfile) ?: [];
                    $body = implode('', array_slice($lines, ($rm->getStartLine() ?: 1) - 1, max(0, ($rm->getEndLine() ?: 1) - ($rm->getStartLine() ?: 1) + 1)));
                    if (preg_match('/return\s+view\s*\(\s*[\'"]([^\'"]+)[\'"]/', $body, $vm)) {
                        $viewName = $vm[1];
                    }
                }
            }
            $out['components'][$tag] = [
                'type' => 'class',
                'class' => $class,
                'view' => $resolveViewPath($viewName),
                'props' => array_values(array_unique($props)),
                'file' => $ref->getFileName() ?: null,
                'line' => $ref->getStartLine() ?: null,
            ];
        } catch (Throwable) {
        }
    }
}

// View data and types.
$viewDataSets = [];
$viewDataTypes = [];
$sharedViewData = [];
$viewCandidates = [];
foreach ($appInfos as $file => $info) {
    $viewCandidates[$file] = $info['source'];
}
foreach (ilFiles($project . '/routes') as $rfile) {
    $viewCandidates[$rfile] = (string) @file_get_contents($rfile);
}
$authModel = ilAuthModelConfig($out['models']);
foreach ($viewCandidates as $vfile => $source) {
    if ($source === '' || (!str_contains($source, 'view') && !str_contains($source, 'View::'))) {
        continue;
    }
    $finfo = ilFileInfo($vfile);
    $namespace = (string) ($finfo['namespace'] ?? '');
    $uses = (array) ($finfo['uses'] ?? []);
    try {
        [$calls, $shared] = ilViewCalls($source, $vfile, $namespace, $uses, $out['models'], $authModel);
    } catch (Throwable $e) {
        fwrite(STDERR, 'viewData ' . $vfile . ': ' . $e->getMessage() . "\n");
        continue;
    }
    foreach ($calls as $call) {
        $name = $call['view'];
        foreach ($call['data'] as $key => $meta) {
            $viewDataSets[$name][$key] = true;
            $viewDataTypes[$name][$key] = ['type' => $meta['type'], 'file' => $meta['file'] ?? $vfile, 'line' => $meta['line'] ?? $call['line']];
        }
    }
    foreach ($shared as $key => $meta) {
        $sharedViewData[$key] = ['type' => $meta['type'], 'file' => $meta['file'] ?? $vfile, 'line' => $meta['line'] ?? 1];
    }
}
foreach ($sharedViewData as $key => $meta) {
    foreach ($viewDataSets as $name => $keys) {
        if (!isset($keys[$key])) {
            $viewDataSets[$name][$key] = true;
            $viewDataTypes[$name][$key] = $meta;
        }
    }
}
foreach ($viewDataSets as $name => $keys) {
    $out['viewData'][$name] = array_keys($keys);
}
$out['viewDataTypes'] = $viewDataTypes;

$json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
if ($json === false) {
    $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';
}
echo $json . PHP_EOL;
exit(0);




