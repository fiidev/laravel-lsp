<?php

declare(strict_types=1);

namespace LaravelLsp;

/**
 * Standalone Eloquent / expression type-resolution engine.
 *
 * Resolves variables, expressions and member accesses (-> / ?-> / ::) against
 * the introspection data exposed by Symbols. All structural scanning is done
 * on a "masked" copy of the source where strings and comments are replaced by
 * spaces of equal length, so offsets in the original text stay valid.
 */
final class Eloquent
{
    private const MAX_DEPTH = 6;

    private const MANY_RELATIONS = [
        'HasMany', 'BelongsToMany', 'MorphMany', 'MorphToMany', 'HasManyThrough', 'MorphManyThrough',
    ];

    /** Methods forwarded from a Model static call to the Eloquent builder that yield a model instance. */
    private const BUILDER_MODEL = [
        'first' => true, 'firstorfail' => true, 'find' => true, 'findorfail' => true,
        'sole' => true, 'firstwhere' => true, 'firstornew' => true, 'findornew' => true,
        'create' => true, 'make' => true, 'firstorcreate' => true, 'updateorcreate' => true,
        'createorfirst' => true, 'forcecreate' => true, 'createquietly' => true,
        'forcecreatequietly' => true, 'newmodelinstance' => true, 'findsole' => true,
    ];

    /** Builder methods yielding a collection of models. */
    private const BUILDER_COLLECTION = [
        'all' => true, 'get' => true, 'findmany' => true, 'cursor' => true,
        'lazy' => true, 'lazybyid' => true, 'lazybyidmap' => true, 'lazybyiddesc' => true,
        'hydrate' => true,
    ];

    /** Builder methods yielding a paginator. */
    private const BUILDER_PAGINATOR = [
        'paginate' => true, 'simplepaginate' => true, 'cursorpaginate' => true,
    ];

    /** Builder methods yielding a scalar. */
    private const BUILDER_SCALAR = [
        'count' => true, 'exists' => true, 'doesntexist' => true, 'sum' => true,
        'avg' => true, 'average' => true, 'min' => true, 'max' => true, 'pluck' => true,
        'implode' => true, 'value' => true, 'solevalue' => true, 'tosql' => true,
        'tobase' => true, 'delete' => true, 'update' => true, 'increment' => true,
        'decrement' => true, 'incrementeach' => true, 'decrementeach' => true,
        'insert' => true, 'insertgetid' => true, 'insertorignore' => true,
        'insertusing' => true, 'forcedelete' => true, 'restore' => true, 'touch' => true,
        'chunk' => true, 'chunkbyid' => true, 'each' => true, 'raw' => true,
        'getcountforpagination' => true, 'getbindings' => true, 'count' => true,
    ];

    /** Builder static-forwarded methods handled internally (never treated as builders). */
    private const BUILDER_SPECIAL = ['factory' => true];

    /** Collection methods whose result is the item (model / enum / unknown item). */
    private const COLLECTION_ITEM = [
        'first' => true, 'firstorfail' => true, 'last' => true, 'find' => true,
        'firstwhere' => true, 'sole' => true, 'pop' => true, 'shift' => true,
        'pull' => true, 'get' => true, 'random' => true,
    ];

    /** Collection methods yielding a scalar. */
    private const COLLECTION_SCALAR = [
        'pluck' => true, 'count' => true, 'sum' => true, 'avg' => true, 'average' => true,
        'min' => true, 'max' => true, 'toarray' => true, 'isempty' => true,
        'isnotempty' => true, 'contains' => true, 'containsstrict' => true,
        'doesntcontain' => true, 'exists' => true, 'has' => true, 'keys' => true,
        'implode' => true, 'join' => true, 'tojson' => true, 'all' => true,
        'search' => true, 'indexof' => true, 'every' => true, 'some' => true,
        'modelkeys' => true, 'median' => true, 'mode' => true, 'percentage' => true,
        'tosql' => true, 'getbindings' => true,
    ];

    /** Paginator methods yielding a scalar. */
    private const PAGINATOR_SCALAR = [
        'total' => true, 'perpage' => true, 'currentpage' => true, 'lastpage' => true,
        'haspages' => true, 'hasmorepages' => true, 'url' => true, 'links' => true,
        'firstitem' => true, 'lastitem' => true, 'onfirstpage' => true,
        'count' => true, 'isempty' => true, 'isnotempty' => true, 'toarray' => true,
        'tojson' => true, 'pluck' => true, 'sum' => true, 'avg' => true, 'average' => true,
        'min' => true, 'max' => true, 'contains' => true, 'exists' => true,
        'path' => true, 'fragment' => true, 'withquerystring' => true,
        'appends' => true, 'addquery' => true, 'replicate' => true,
    ];

    /** Request methods yielding a scalar. */
    private const REQUEST_SCALAR = [
        'input' => true, 'get' => true, 'post' => true, 'string' => true,
        'integer' => true, 'boolean' => true, 'date' => true, 'array' => true,
        'has' => true, 'filled' => true, 'missing' => true, 'all' => true,
        'keys' => true, 'file' => true, 'query' => true,
    ];

    /** Relation factory methods on a model (Model::hasMany(...), ...). */
    private const RELATION_FACTORIES = [
        'hasmany' => true, 'hasone' => true, 'belongsto' => true, 'belongstomany' => true,
        'morphmany' => true, 'morphone' => true, 'morphtomany' => true, 'morphto' => true,
        'hasmanythrough' => true, 'hasonethrough' => true,
    ];

    private const SCALAR_TYPES = [
        'int' => true, 'integer' => true, 'float' => true, 'double' => true,
        'string' => true, 'bool' => true, 'boolean' => true, 'array' => true,
        'mixed' => true, 'void' => true, 'never' => true, 'null' => true,
        'true' => true, 'false' => true, 'object' => true, 'callable' => true,
        'iterable' => true, 'resource' => true,
    ];

    private const NON_TYPE_WORDS = [
        'return' => true, 'function' => true, 'new' => true, 'as' => true,
        'instanceof' => true, 'echo' => true, 'print' => true, 'public' => true,
        'private' => true, 'protected' => true, 'static' => true, 'readonly' => true,
        'var' => true, 'const' => true, 'use' => true, 'fn' => true, 'foreach' => true,
        'if' => true, 'else' => true, 'elseif' => true, 'while' => true, 'for' => true,
        'and' => true, 'or' => true, 'xor' => true, 'clone' => true, 'throw' => true,
        'yield' => true, 'from' => true, 'match' => true, 'case' => true, 'default' => true,
        'extends' => true, 'implements' => true, 'namespace' => true, 'class' => true,
        'interface' => true, 'trait' => true, 'enum' => true, 'abstract' => true,
        'final' => true, 'global' => true, 'catch' => true, 'try' => true, 'finally' => true,
    ];

    /* --------------------------------------------------------------- caches */

    private ?string $cacheKey = null;

    private string $maskFull = '';

    private string $maskDocs = '';

    /** @var array<string, array{kind:string,class:string}> */
    private array $publicVarCache = [];

    /** @var array<string, array<string, array<string, mixed>>> methods indexed by class then lowercase name */
    private array $methodIndex = [];

    /** @var array<string, string> FQCN cache for this text */
    private array $classCache = [];

    public function __construct(private Symbols $symbols, private ?string $project = null)
    {
    }

    /* ----------------------------------------------------------- public API */

    /**
     * @return array{kind:string,class:string}
     */
    public function resolveVariable(string $text, string $variable, ?string $path = null, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $name = ltrim($variable, '$');
        if ($name === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $this->prepare($text);
        $key = $name . '|' . ($path ?? '');
        if ($depth === 0 && isset($this->publicVarCache[$key])) {
            return $this->publicVarCache[$key];
        }
        $state = $this->resolveVariableAt($name, strlen($text), $path, $depth, true);
        if ($depth === 0) {
            $this->publicVarCache[$key] = $state;
        }

        return $state;
    }

    /**
     * @return array{kind:string,class:string}
     */
    public function resolveExpression(string $text, string $expression, ?string $path = null, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $this->prepare($text);

        return $this->resolveExpressionAt($this->maskCode($expression, false), strlen($text), $path, $depth, true);
    }

    /**
     * @return array{state:array{kind:string,class:string},prefix:string,start:int,static:bool,methods:bool}|null
     */
    public function chainAt(string $text, int $line, int $character, ?string $path = null): ?array
    {
        $caret = $this->offsetAt($text, $line, $character);
        if ($caret === null) {
            return null;
        }
        $this->prepare($text);
        $masked = $this->maskFull;

        // Partial identifier being typed right before the caret.
        $prefix = '';
        $p = $caret;
        while ($p > 0 && $this->isIdentChar($masked[$p - 1])) {
            $p--;
        }
        $prefix = substr($masked, $p, $caret - $p);
        $prefixStart = $p;

        // Operator right before the prefix.
        $q = $prefixStart;
        while ($q > 0 && ($masked[$q - 1] === ' ' || $masked[$q - 1] === "\t")) {
            $q--;
        }
        $static = false;
        $opStart = -1;
        if ($q >= 2 && $masked[$q - 2] === '-' && $masked[$q - 1] === '>') {
            $opStart = $q - 2;
        } elseif ($q >= 3 && $masked[$q - 3] === '?' && $masked[$q - 2] === '-' && $masked[$q - 1] === '>') {
            $opStart = $q - 3;
        } elseif ($q >= 2 && $masked[$q - 2] === ':' && $masked[$q - 1] === ':') {
            $opStart = $q - 2;
            $static = true;
        }
        if ($opStart < 0) {
            return null;
        }

        $exprStart = $this->chainStartBefore($masked, $opStart);
        if ($exprStart === null || $exprStart >= $opStart) {
            return null;
        }
        $expr = trim(substr($masked, $exprStart, $opStart - $exprStart));
        if ($expr === '') {
            return null;
        }
        $state = $this->resolveExpressionAt($expr, $caret, $path, 0, false);
        if (in_array($state['kind'], ['unknown', 'scalar'], true)) {
            return null;
        }
        $methods = !($state['kind'] === 'enum' && $static);

        return [
            'state' => $state,
            'prefix' => $prefix,
            'start' => $caret - strlen($prefix),
            'static' => $static,
            'methods' => $methods,
        ];
    }

    /**
     * @return array{state:array{kind:string,class:string},name:string,start:int,length:int,static:bool,call:bool}|null
     */
    public function memberAt(string $text, int $line, int $character, ?string $path = null): ?array
    {
        $caret = $this->offsetAt($text, $line, $character);
        if ($caret === null) {
            return null;
        }
        $this->prepare($text);
        $masked = $this->maskFull;
        $len = strlen($masked);

        // Locate the identifier under the caret (caret may sit just after it).
        $start = null;
        $end = null;
        if ($caret < $len && $this->isIdentStart($masked[$caret])) {
            $start = $caret;
        } elseif ($caret > 0 && $this->isIdentChar($masked[$caret - 1])) {
            $start = $caret - 1;
            while ($start > 0 && $this->isIdentChar($masked[$start - 1])) {
                $start--;
            }
        }
        if ($start === null) {
            return null;
        }
        $end = $start;
        while ($end < $len && $this->isIdentChar($masked[$end])) {
            $end++;
        }
        // Caret must be within [start, end].
        if ($caret < $start || $caret > $end) {
            return null;
        }
        $name = substr($masked, $start, $end - $start);
        if ($name === '' || !$this->isIdentStart($name[0])) {
            return null;
        }

        // Operator before the member name.
        $q = $start;
        while ($q > 0 && ($masked[$q - 1] === ' ' || $masked[$q - 1] === "\t")) {
            $q--;
        }
        $static = false;
        $opStart = -1;
        if ($q >= 2 && $masked[$q - 2] === '-' && $masked[$q - 1] === '>') {
            $opStart = $q - 2;
        } elseif ($q >= 3 && $masked[$q - 3] === '?' && $masked[$q - 2] === '-' && $masked[$q - 1] === '>') {
            $opStart = $q - 3;
        } elseif ($q >= 2 && $masked[$q - 2] === ':' && $masked[$q - 1] === ':') {
            $opStart = $q - 2;
            $static = true;
        }
        if ($opStart < 0) {
            return null;
        }

        $exprStart = $this->chainStartBefore($masked, $opStart);
        if ($exprStart === null || $exprStart >= $opStart) {
            return null;
        }
        $expr = trim(substr($masked, $exprStart, $opStart - $exprStart));
        if ($expr === '') {
            return null;
        }
        $state = $this->resolveExpressionAt($expr, $caret, $path, 0, false);
        if (in_array($state['kind'], ['unknown', 'scalar'], true)) {
            return null;
        }

        $call = false;
        $r = $end;
        while ($r < $len && ($masked[$r] === ' ' || $masked[$r] === "\t" || $masked[$r] === "\r" || $masked[$r] === "\n")) {
            $r++;
        }
        if ($r < $len && $masked[$r] === '(') {
            $call = true;
        }

        return [
            'state' => $state,
            'name' => $name,
            'start' => $start,
            'length' => $end - $start,
            'static' => $static,
            'call' => $call,
        ];
    }

    /* ------------------------------------------------------------- plumbing */

    private function prepare(string $text): void
    {
        $key = md5($text) . '|' . strlen($text);
        if ($this->cacheKey === $key) {
            return;
        }
        $this->cacheKey = $key;
        $this->maskFull = $this->maskCode($text, false);
        $this->maskDocs = $this->maskCode($text, true);
        $this->publicVarCache = [];
        $this->classCache = [];
    }

    private function offsetAt(string $text, int $line, int $character): ?int
    {
        if ($line < 0 || $character < 0) {
            return null;
        }
        $len = strlen($text);
        $current = 0;
        $lineStart = 0;
        while ($current < $line) {
            $nl = strpos($text, "\n", $lineStart);
            if ($nl === false) {
                return null;
            }
            $lineStart = $nl + 1;
            $current++;
        }
        $nl = strpos($text, "\n", $lineStart);
        $lineEnd = $nl === false ? $len : $nl;
        $lineLen = $lineEnd - $lineStart;
        if ($lineLen > 0 && $text[$lineEnd - 1] === "\r") {
            $lineLen--;
        }
        $character = min($character, $lineLen);

        return $lineStart + $character;
    }

    /**
     * Replaces strings and comments with spaces (offsets and newlines kept).
     * Doc comments are kept intact when $keepDocblocks is true.
     */
    private function maskCode(string $text, bool $keepDocblocks): string
    {
        $len = strlen($text);
        $out = '';
        $last = 0;
        $i = 0;
        while ($i < $len) {
            $c = $text[$i];
            $blankUntil = null;
            $next = $i + 1 < $len ? $text[$i + 1] : '';
            if ($c === '/' && $next === '/') {
                $nl = strpos($text, "\n", $i + 2);
                $blankUntil = $nl === false ? $len : $nl;
            } elseif ($c === '#' && $next !== '[') {
                $nl = strpos($text, "\n", $i + 1);
                $blankUntil = $nl === false ? $len : $nl;
            } elseif ($c === '/' && $next === '*') {
                $end = strpos($text, '*/', $i + 2);
                $endPos = $end === false ? $len : $end + 2;
                $isDoc = $keepDocblocks && ($text[$i + 2] ?? '') === '*' && ($text[$i + 3] ?? '') !== '/';
                if ($isDoc) {
                    $i = $endPos;
                    continue;
                }
                $blankUntil = $endPos;
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($text[$j] === "\n") {
                        // Unterminated string while typing: recover at end of line.
                        break;
                    }
                    if ($text[$j] === '\\' && $j + 1 < $len && $text[$j + 1] !== "\n") {
                        $j += 2;
                        continue;
                    }
                    if ($text[$j] === $c) {
                        $j++;
                        break;
                    }
                    $j++;
                }
                $blankUntil = min($j, $len);
            } elseif ($c === '<' && $next === '<' && substr($text, $i, 3) === '<<<') {
                $blankUntil = $this->heredocEnd($text, $i, $len);
            }
            if ($blankUntil !== null && $blankUntil > $i) {
                $out .= substr($text, $last, $i - $last);
                $chunk = substr($text, $i, $blankUntil - $i);
                $out .= preg_replace('/[^\r\n]/', ' ', $chunk) ?? str_repeat(' ', strlen($chunk));
                $last = $blankUntil;
                $i = $blankUntil;
                continue;
            }
            $i++;
        }
        if ($last < $len) {
            $out .= substr($text, $last);
        }

        return $out;
    }

    private function heredocEnd(string $text, int $start, int $len): int
    {
        $after = $start + 3;
        while ($after < $len && ($text[$after] === ' ' || $text[$after] === "\t")) {
            $after++;
        }
        $quote = $text[$after] ?? '';
        if ($quote === "'" || $quote === '"') {
            $after++;
        }
        $labelStart = $after;
        while ($after < $len && $this->isIdentChar($text[$after])) {
            $after++;
        }
        $label = substr($text, $labelStart, $after - $labelStart);
        if ($label === '') {
            // Not a valid heredoc; just skip the `<<<` so we make progress.
            return $start + 3;
        }
        $pos = strpos($text, "\n", $after);
        while ($pos !== false) {
            $lineStart = $pos + 1;
            $lineEnd = strpos($text, "\n", $lineStart);
            $lineEnd = $lineEnd === false ? $len : $lineEnd;
            $line = trim(substr($text, $lineStart, $lineEnd - $lineStart));
            if ($line === $label . ';' || $line === $label || $line === $label . ',') {
                return $lineEnd;
            }
            $pos = $lineEnd < $len ? $lineEnd : false;
        }

        return $len;
    }

    private function isIdentStart(string $c): bool
    {
        return $c === '_' || ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ord($c) >= 0x80;
    }

    private function isIdentChar(string $c): bool
    {
        return $this->isIdentStart($c) || ($c >= '0' && $c <= '9');
    }

    /**
     * Walks backwards from the operator at $opPos over a receiver chain and
     * returns the offset where the receiver expression starts, or null.
     */
    private function chainStartBefore(string $masked, int $opPos): ?int
    {
        $i = $opPos;
        $steps = 0;
        while ($steps++ < 200) {
            // Skip whitespace before the current token.
            $j = $i;
            while ($j > 0 && $this->isSpace($masked[$j - 1])) {
                $j--;
            }
            if ($j <= 0) {
                return null;
            }
            $ch = $masked[$j - 1];
            if ($ch === ')') {
                $open = $this->matchBackward($masked, $j - 1, '(', ')');
                if ($open === null) {
                    return null;
                }
                // Function / method name before the paren.
                $k = $open;
                while ($k > 0 && $this->isSpace($masked[$k - 1])) {
                    $k--;
                }
                $nameEnd = $k;
                while ($k > 0 && $this->isIdentChar($masked[$k - 1])) {
                    $k--;
                }
                if ($k === $nameEnd) {
                    return null;
                }
                $name = substr($masked, $k, $nameEnd - $k);
                // Walk over namespace separators for static calls (Foo\Bar::m()).
                $nameStart = $k;
                while ($nameStart > 0 && $masked[$nameStart - 1] === '\\') {
                    $segEnd = $nameStart - 1;
                    $segStart = $segEnd;
                    while ($segStart > 0 && $this->isIdentChar($masked[$segStart - 1])) {
                        $segStart--;
                    }
                    if ($segStart === $segEnd) {
                        $nameStart = $segEnd;
                        break;
                    }
                    $nameStart = $segStart;
                }
                if ($nameStart > 0 && $masked[$nameStart - 1] === '\\') {
                    $nameStart--;
                }
                // Control structures and language constructs are not expressions.
                $lower = strtolower($name);
                if (in_array($lower, ['if', 'while', 'for', 'foreach', 'switch', 'match', 'function', 'fn', 'array', 'list', 'isset', 'unset', 'empty', 'catch', 'declare'], true)) {
                    return null;
                }
                // Preceded by `new` → constructor expression starts at `new`.
                $before = $this->skipSpaceBack($masked, $nameStart);
                $wordEnd = $before;
                while ($before > 0 && $this->isIdentChar($masked[$before - 1])) {
                    $before--;
                }
                $word = strtolower(substr($masked, $before, $wordEnd - $before));
                if ($word === 'new') {
                    return $before;
                }
                $before = $this->skipSpaceBack($masked, $nameStart);
                $op = $this->operatorEndingAt($masked, $before);
                if ($op === null) {
                    // Plain function call: expression starts at the function name.
                    return $nameStart;
                }
                $i = $op;
                continue;
            }
            if ($ch === ']') {
                $open = $this->matchBackward($masked, $j - 1, '[', ']');
                if ($open === null) {
                    return null;
                }
                $i = $open;
                continue;
            }
            if ($this->isIdentChar($ch)) {
                $end = $j;
                while ($j > 0 && $this->isIdentChar($masked[$j - 1])) {
                    $j--;
                }
                $word = strtolower(substr($masked, $j, $end - $j));
                if ($word === 'new') {
                    return $j;
                }
                if (isset(self::NON_TYPE_WORDS[$word]) && !in_array($word, ['static', 'self', 'parent'], true)) {
                    return null;
                }
                // Namespace-qualified name.
                $nameStart = $j;
                while ($nameStart > 0 && $masked[$nameStart - 1] === '\\') {
                    $segEnd = $nameStart - 1;
                    $segStart = $segEnd;
                    while ($segStart > 0 && $this->isIdentChar($masked[$segStart - 1])) {
                        $segStart--;
                    }
                    if ($segStart === $segEnd) {
                        $nameStart = $segEnd;
                        break;
                    }
                    $nameStart = $segStart;
                }
                if ($nameStart > 0 && $masked[$nameStart - 1] === '\\') {
                    $nameStart--;
                }
                $before = $this->skipSpaceBack($masked, $nameStart);
                if ($before > 0 && $masked[$before - 1] === '$') {
                    return $before - 1;
                }
                $op = $this->operatorEndingAt($masked, $before);
                if ($op !== null) {
                    $i = $op;
                    continue;
                }
                return $nameStart;
            }
            if ($ch === '$') {
                return $j - 1;
            }

            return null;
        }

        return null;
    }

    private function skipSpaceBack(string $masked, int $i): int
    {
        while ($i > 0 && $this->isSpace($masked[$i - 1])) {
            $i--;
        }

        return $i;
    }

    /**
     * If text ending at $i ends with ->, ?-> or ::, return the offset where that operator starts.
     */
    private function operatorEndingAt(string $masked, int $i): ?int
    {
        if ($i >= 2 && $masked[$i - 2] === '-' && $masked[$i - 1] === '>') {
            return $i - 2;
        }
        if ($i >= 3 && $masked[$i - 3] === '?' && $masked[$i - 2] === '-' && $masked[$i - 1] === '>') {
            return $i - 3;
        }
        if ($i >= 2 && $masked[$i - 2] === ':' && $masked[$i - 1] === ':') {
            return $i - 2;
        }

        return null;
    }

    private function isSpace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r";
    }

    private function matchBackward(string $masked, int $closePos, string $open, string $close): ?int
    {
        $depth = 0;
        for ($i = $closePos; $i >= 0; $i--) {
            $c = $masked[$i];
            if ($c === $close) {
                $depth++;
            } elseif ($c === $open) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function matchForward(string $masked, int $openPos, string $open, string $close): ?int
    {
        $len = strlen($masked);
        $depth = 0;
        for ($i = $openPos; $i < $len; $i++) {
            $c = $masked[$i];
            if ($c === $open) {
                $depth++;
            } elseif ($c === $close) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Splits top-level arguments (comma separated) from a masked argument list.
     *
     * @return list<string>
     */
    private function splitArgs(string $args): array
    {
        $result = [];
        $depth = 0;
        $start = 0;
        $len = strlen($args);
        for ($i = 0; $i < $len; $i++) {
            $c = $args[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth <= 0) {
                $result[] = trim(substr($args, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $tail = trim(substr($args, $start));
        if ($tail !== '' || $result !== []) {
            $result[] = $tail;
        }

        return $result;
    }

    /* ---------------------------------------------------------- resolution */

    /**
     * Resolves a variable name at a byte position in the prepared text.
     *
     * @return array{kind:string,class:string}
     */
    private function resolveVariableAt(string $variable, int $pos, ?string $path, int $depth): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        if ($depth > self::MAX_DEPTH || $variable === '') {
            return $unknown;
        }
        if ($variable === 'this') {
            return $this->classState($this->declaredClass());
        }
        $cacheKey = $this->cacheKey . '|' . $variable . '|' . $pos;
        if (isset($this->publicVarCache[$cacheKey])) {
            return $this->publicVarCache[$cacheKey];
        }
        $masked = $this->maskFull;
        $name = preg_quote($variable, '/');
        $bestPos = -1;
        $best = $unknown;

        // @var Type $name (docblocks survive in maskDocs).
        if (preg_match_all('/@var\s+([^\s*\/]+)\s+\$' . $name . '\b/', $this->maskDocs, $vm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($vm as $m) {
                $p = (int) $m[0][1];
                if ($p > $pos) {
                    break;
                }
                $type = trim((string) $m[1][0], "? ");
                $bestPos = $p;
                $best = $this->stateFromTypeName($type, $p, $path);
            }
            if ($bestPos < 0) {
                foreach ($vm as $m) {
                    $p = (int) $m[0][1];
                    $type = trim((string) $m[1][0], "? ");
                    $bestPos = $p;
                    $best = $this->stateFromTypeName($type, $p, $path);
                    break;
                }
            }
        }

        // Last assignment before the caret.
        if (preg_match_all('/(?<![A-Za-z0-9_$])\$' . $name . '\s*=(?![=>])/', $masked, $am, PREG_OFFSET_CAPTURE)) {
            for ($k = count($am) - 1; $k >= 0; $k--) {
                $p = (int) $am[$k][0][1];
                if ($p >= $pos) {
                    continue;
                }
                if ($p > $bestPos) {
                    $exprStart = $p + strlen((string) $am[$k][0][0]);
                    $expr = $this->readStatementExpr($masked, $exprStart);
                    $best = $expr !== '' ? $this->resolveExpressionAt($expr, $p, $path, $depth + 1, false) : $unknown;
                    $bestPos = $p;
                }
                break;
            }
        }

        // foreach ($source as [$key =>] $name)
        if (preg_match_all('/foreach\s*\(\s*([^;]{0,400}?)\s+as\s+(?:[^)]*?=>\s*)?\$' . $name . '\b/', $masked, $fm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            for ($k = count($fm) - 1; $k >= 0; $k--) {
                $p = (int) $fm[$k][0][1];
                if ($p >= $pos) {
                    continue;
                }
                if ($p > $bestPos) {
                    $source = trim((string) $fm[$k][1][0]);
                    $sourceState = $this->resolveExpressionAt($source, $p, $path, $depth + 1, false);
                    if ($sourceState['kind'] === 'model') {
                        $sourceState = ['kind' => 'collection', 'class' => $sourceState['class']];
                    } elseif ($sourceState['kind'] === 'builder') {
                        $sourceState = ['kind' => 'collection', 'class' => $sourceState['class']];
                    }
                    $best = $this->itemState($sourceState);
                    $bestPos = $p;
                }
                break;
            }
        }

        // Parameter / property / catch type hint: `User $user`.
        $head = substr($masked, 0, max(0, $pos));
        if (preg_match_all('/(?<![$\w\\\\>])(\??[A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s+\$' . $name . '\b/', $head, $tm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            for ($k = count($tm) - 1; $k >= 0; $k--) {
                $p = (int) $tm[$k][0][1];
                $type = ltrim((string) $tm[$k][1][0], '?');
                if (isset(self::NON_TYPE_WORDS[strtolower(Symbols::short($type))])) {
                    continue;
                }
                if ($p > $bestPos) {
                    $bestPos = $p;
                    $best = $this->stateFromTypeName($type, $p, $path);
                }
                break;
            }
        }

        return $this->publicVarCache[$cacheKey] = $best;
    }

    /**
     * Expression end: top-level `;` or newline without chain continuation.
     */
    private function readStatementExpr(string $masked, int $start): string
    {
        $len = strlen($masked);
        $i = $this->skipWs($masked, $start);
        $begin = $i;
        $depth = 0;
        $limit = min($len, $start + 3000);
        while ($i < $limit) {
            $c = $masked[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                $i++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
                $i++;
                continue;
            }
            if ($depth === 0 && $c === ';') {
                break;
            }
            if ($depth === 0 && ($c === "\n" || $c === "\r")) {
                $prev = $this->skipSpaceBack($masked, $i);
                $prevCh = $prev > 0 ? $masked[$prev - 1] : '';
                $j = $this->skipWs($masked, $i);
                $next = substr($masked, $j, 3);
                $continues = in_array($prevCh, [',', '.', '=', '(', '[', '?', ':', '&', '|', '-', '>', '+', '*'], true)
                    || str_starts_with($next, '->') || str_starts_with($next, '?->') || str_starts_with($next, '::');
                if (!$continues) {
                    break;
                }
            }
            $i++;
        }

        return trim(substr($masked, $begin, $i - $begin));
    }

    /**
     * Resolves an expression (variable, `new`, static call, chain) at a byte position.
     *
     * @return array{kind:string,class:string}
     */
    private function resolveExpressionAt(string $expr, int $pos, ?string $path, int $depth, bool $report): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        if ($depth > self::MAX_DEPTH) {
            return $unknown;
        }
        $s = trim($expr);
        if ($s === '') {
            return $unknown;
        }
        while (str_starts_with($s, '(') && $this->closingAt($s, 0) === strlen($s) - 1) {
            $s = trim(substr($s, 1, -1));
        }
        if (preg_match('/^(?:clone\s+|@\s*)+/i', $s, $m)) {
            $s = ltrim(substr($s, strlen($m[0])));
        }
        if ($s === '') {
            return $unknown;
        }
        $len = strlen($s);
        $i = 0;
        $state = $unknown;

        if ($s[0] === '$') {
            $j = 1;
            while ($j < $len && $this->isIdentChar($s[$j])) {
                $j++;
            }
            $var = substr($s, 1, $j - 1);
            if ($var === '') {
                return $unknown;
            }
            $state = $this->resolveVariableAt($var, $pos, $path, $depth + 1);
            $i = $j;
        } elseif (preg_match('/^new\s+/i', $s, $m)) {
            $i = strlen($m[0]);
            $i = $this->skipWs($s, $i);
            $name = $this->readName($s, $i);
            if ($name === '') {
                return $unknown;
            }
            $i = $this->skipWs($s, $i);
            if ($i < $len && $s[$i] === '(') {
                $close = $this->closingAt($s, $i);
                $i = $close === null ? $len : $close + 1;
            }
            $state = $this->classState($this->resolveClassName($name, $pos, $path));
        } elseif (preg_match('/^[A-Za-z_\\\\]/', $s[0])) {
            $name = $this->readName($s, $i);
            if ($name === '') {
                return $unknown;
            }
            $j = $this->skipWs($s, $i);
            if (($s[$j] ?? '') === ':' && ($s[$j + 1] ?? '') === ':') {
                $i = $this->skipWs($s, $j + 2);
                $member = $this->readName($s, $i);
                if ($member === '') {
                    return $unknown;
                }
                $j = $this->skipWs($s, $i);
                $call = false;
                $args = '';
                if (($s[$j] ?? '') === '(') {
                    $close = $this->closingAt($s, $j);
                    $args = substr($s, $j + 1, ($close ?? $len) - $j - 1);
                    $i = $close === null ? $len : $close + 1;
                    $call = true;
                } else {
                    $i = $j;
                }
                $state = $this->applyStatic($name, $pos, $path, $member, $call, $args, $depth);
            } elseif (($s[$j] ?? '') === '(') {
                $close = $this->closingAt($s, $j);
                $args = substr($s, $j + 1, ($close ?? $len) - $j - 1);
                $i = $close === null ? $len : $close + 1;
                $state = $this->applyFunctionCall(strtolower($name), $args, $pos, $path, $depth);
            } else {
                $lower = strtolower($name);
                if (in_array($lower, ['true', 'false', 'null'], true)) {
                    $state = ['kind' => 'scalar', 'class' => ''];
                } else {
                    $state = $this->classState($this->resolveClassName($name, $pos, $path));
                }
                $i = $j;
            }
        } else {
            return $unknown;
        }

        while ($i < $len) {
            $i = $this->skipWs($s, $i);
            if ($i >= $len) {
                break;
            }
            $c = $s[$i];
            if ($c === '-' && ($s[$i + 1] ?? '') === '>') {
                $i += 2;
            } elseif ($c === '?' && ($s[$i + 1] ?? '') === '-' && ($s[$i + 2] ?? '') === '>') {
                $i += 3;
            } elseif ($c === ':' && ($s[$i + 1] ?? '') === ':') {
                $i = $this->skipWs($s, $i + 2);
                $member = $this->readName($s, $i);
                if ($member === '' || in_array($state['kind'], ['unknown', 'scalar'], true)) {
                    return $unknown;
                }
                $call = false;
                $args = '';
                $j = $this->skipWs($s, $i);
                if (($s[$j] ?? '') === '(') {
                    $close = $this->closingAt($s, $j);
                    $args = substr($s, $j + 1, ($close ?? $len) - $j - 1);
                    $i = $close === null ? $len : $close + 1;
                    $call = true;
                }
                $state = $this->applyStaticOnClass($state['class'], $member, $call, $args, $pos, $path, $depth);
                continue;
            } elseif ($c === '[') {
                $close = $this->closingAt($s, $i);
                $i = $close === null ? $len : $close + 1;
                if (in_array($state['kind'], ['collection', 'paginator'], true)) {
                    $state = $this->itemState($state);
                } elseif ($state['kind'] === 'model') {
                    $state = ['kind' => 'scalar', 'class' => ''];
                } else {
                    $state = $unknown;
                }
                continue;
            } elseif ($c === '(') {
                $close = $this->closingAt($s, $i);
                $i = $close === null ? $len : $close + 1;
                $state = $unknown;
                continue;
            } else {
                break;
            }

            $i = $this->skipWs($s, $i);
            $member = $this->readName($s, $i);
            if ($member === '') {
                break;
            }
            $call = false;
            $args = '';
            $j = $this->skipWs($s, $i);
            if (($j < $len && ($s[$j] === '(' || $s[$j] === '{')) || $j < $len && $s[$j] === '{') {
                $close = $this->closingAt($s, $j);
                $args = substr($s, $j + 1, ($close ?? $len) - $j - 1);
                $i = $close === null ? $len : $close + 1;
                $call = true;
            } else {
                $i = $j;
            }
            $state = $this->applyDynamicMember($state, $member, $call, $args, $pos, $path, $depth);
            if ($state['kind'] === 'unknown' && $report) {
                return $unknown;
            }
        }

        return $state;
    }

    /**
     * @return array{kind:string,class:string}
     */
    private function applyFunctionCall(string $function, string $args, int $pos, ?string $path, int $depth): array
    {
        $scalar = ['kind' => 'scalar', 'class' => ''];

        return match ($function) {
            'collect' => ['kind' => 'collection', 'class' => ''],
            'now', 'today', 'str', 'e', 'bcrypt', 'encrypt', 'decrypt', 'config', 'env', 'route', 'url', 'asset', 'mix', 'app', 'resolve', 'abort', 'back', 'old', 'session', 'info', 'logger', 'class_basename', 'data_get' => $scalar,
            default => ['kind' => 'unknown', 'class' => ''],
        };
    }

    /**
     * @return array{kind:string,class:string}
     */
    private function applyStatic(string $name, int $pos, ?string $path, string $member, bool $call, string $args, int $depth): array
    {
        $class = $this->resolveClassName($name, $pos, $path);

        return $this->applyStaticOnClass($class, $member, $call, $args, $pos, $path, $depth);
    }

    /**
     * Static member access on a resolved class name.
     *
     * @return array{kind:string,class:string}
     */
    private function applyStaticOnClass(string $class, string $member, bool $call, string $args, int $pos, ?string $path, int $depth): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        $scalar = ['kind' => 'scalar', 'class' => ''];
        $class = ltrim($class, '\\');
        if ($class === '') {
            return $unknown;
        }
        $lc = strtolower($member);
        if ($lc === 'class') {
            return $scalar;
        }
        $enum = $this->enumFor($class);
        if ($enum !== null) {
            if ($lc === 'cases' && $call) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (($lc === 'from' || $lc === 'tryfrom') && $call) {
                return ['kind' => 'enum', 'class' => $class];
            }
            if (!$call) {
                foreach ($enum['cases'] ?? [] as $case) {
                    $caseName = is_array($case) ? (string) ($case['name'] ?? '') : (string) $case;
                    if (strcasecmp($caseName, $member) === 0) {
                        return ['kind' => 'enum', 'class' => $class];
                    }
                }
            }

            return $scalar;
        }
        if ($this->symbols->modelFor($class) !== null) {
            if ($call && isset(self::BUILDER_MODEL[$lc])) {
                return ['kind' => 'model', 'class' => $class];
            }
            if ($call && isset(self::BUILDER_COLLECTION[$lc])) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if ($call && isset(self::BUILDER_PAGINATOR[$lc])) {
                return ['kind' => 'paginator', 'class' => $class];
            }
            if ($call && isset(self::BUILDER_SCALAR[$lc])) {
                return $scalar;
            }
            if ($call && $lc === 'factory') {
                return ['kind' => 'factory', 'class' => $class];
            }
            if ($call && isset(self::RELATION_FACTORIES[$lc])) {
                return $unknown;
            }
            if ($lc === 'query') {
                return $call ? ['kind' => 'builder', 'class' => $class] : $unknown;
            }
            if ($call) {
                // Static-forwarded builder methods return the builder.
                return ['kind' => 'builder', 'class' => $class];
            }

            return $scalar;
        }
        if ($this->formRequestFor($class) !== null) {
            return $call ? $scalar : $unknown;
        }
        // Facades / plain classes: only a few well-known result types are inferred.
        $short = strtolower(Symbols::short($class));
        if ($call && ($short === 'auth' || $short === 'request') && $lc === 'user') {
            if ($this->symbols->modelFor('User') !== null || $this->symbols->modelFor('App\\Models\\User') !== null) {
                return ['kind' => 'model', 'class' => 'App\\Models\\User'];
            }
        }
        if ($call && $short === 'cache' && in_array($lc, ['get', 'pull', 'remember', 'sear'], true)) {
            return $unknown;
        }

        return $unknown;
    }

    /**
     * Instance member access (`->`, `?->`) on a resolved state.
     *
     * @param array{kind:string,class:string} $state
     * @return array{kind:string,class:string}
     */
    private function applyDynamicMember(array $state, string $member, bool $call, string $args, int $pos, ?string $path, int $depth): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        $scalar = ['kind' => 'scalar', 'class' => ''];
        $kind = $state['kind'] ?? 'unknown';
        $class = ltrim((string) ($state['class'] ?? ''), '\\');
        $lc = strtolower($member);

        if ($kind === 'unknown' || $kind === 'scalar') {
            return $unknown;
        }
        if ($kind === 'collection' || $kind === 'paginator') {
            if (!$call) {
                return $unknown;
            }
            if ($lc === 'getcollection' || $lc === 'items' || $lc === 'toBase') {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (isset(self::COLLECTION_ITEM[$lc])) {
                return $this->itemState($state);
            }
            if ($kind === 'paginator' && isset(self::PAGINATOR_SCALAR[$lc])) {
                return $scalar;
            }
            if (isset(self::COLLECTION_SCALAR[$lc])) {
                return $scalar;
            }
            if (in_array($lc, ['map', 'filter', 'reject', 'each', 'chunk', 'values', 'unique', 'sortby', 'sortbydesc', 'reverse', 'take', 'skip', 'slice', 'merge', 'concat', 'groupby', 'keyby', 'zip', 'where', 'wherein', 'pluck'], true)) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (in_array($lc, ['load', 'loadmissing', 'fresh', 'makevisible', 'makehidden', 'append', 'prepend'], true)) {
                return ['kind' => 'collection', 'class' => $class];
            }
            $item = $this->itemState($state);
            if ($item['kind'] !== 'unknown') {
                $probe = $this->applyDynamicMember($item, $member, $call, $args, $pos, $path, $depth);
                if ($probe['kind'] !== 'unknown' && $probe['kind'] !== 'scalar') {
                    return $probe;
                }
            }

            return $unknown;
        }
        if ($kind === 'enum') {
            if (!$call && ($lc === 'value' || $lc === 'name')) {
                return $scalar;
            }
            return $scalar;
        }
        if ($kind === 'request') {
            if ($call && $lc === 'user') {
                if ($this->symbols->modelFor('User') !== null) {
                    return ['kind' => 'model', 'class' => 'App\\Models\\User'];
                }
                if ($this->symbols->modelFor('App\\Models\\User') !== null) {
                    return ['kind' => 'model', 'class' => 'App\\Models\\User'];
                }
            }

            return $scalar;
        }
        if ($kind === 'factory') {
            if (!$call) {
                return $unknown;
            }
            if (in_array($lc, ['create', 'make', 'createone', 'makeone'], true)) {
                return ['kind' => 'model', 'class' => $class];
            }
            if (in_array($lc, ['createmany', 'makemany', 'createquietly'], true)) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (in_array($lc, ['count', 'createonequietly'], true)) {
                return $scalar;
            }
            if (in_array($lc, ['state', 'states', 'for', 'has', 'aftermaking', 'aftercreating', 'raw', 'connection', 'trashed', 'with', 'sequence'], true)) {
                return ['kind' => 'factory', 'class' => $class];
            }

            return $unknown;
        }

        // model / builder
        $model = $this->symbols->modelFor($class);
        if ($model === null) {
            return $unknown;
        }
        if ($kind === 'builder') {
            if (isset(self::BUILDER_MODEL[$lc]) && $call) {
                return ['kind' => 'model', 'class' => $class];
            }
            if (isset(self::BUILDER_COLLECTION[$lc]) && $call) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (isset(self::BUILDER_PAGINATOR[$lc]) && $call) {
                return ['kind' => 'paginator', 'class' => $class];
            }
            if (isset(self::BUILDER_SCALAR[$lc]) && $call) {
                return $scalar;
            }
            if ($call) {
                return ['kind' => 'builder', 'class' => $class];
            }
            $relations = $model['relations'] ?? [];
            if (isset($relations[$member]) && is_array($relations[$member])) {
                return $this->relationState($relations[$member], false);
            }

            return $unknown;
        }

        // model instance
        $relations = $model['relations'] ?? [];
        if (isset($relations[$member]) && is_array($relations[$member])) {
            return $this->relationState($relations[$member], $call);
        }
        if ($call) {
            if (isset(self::BUILDER_COLLECTION[$lc])) {
                return ['kind' => 'collection', 'class' => $class];
            }
            if (isset(self::BUILDER_MODEL[$lc])) {
                return ['kind' => 'model', 'class' => $class];
            }
            if (isset(self::BUILDER_PAGINATOR[$lc])) {
                return ['kind' => 'paginator', 'class' => $class];
            }
            if (isset(self::BUILDER_SCALAR[$lc])) {
                return $scalar;
            }
            if (in_array($lc, ['refresh', 'fresh', 'replicate', 'load', 'loadmissing', 'loadavg', 'touches'], true)) {
                return ['kind' => 'model', 'class' => $class];
            }
            if (in_array($lc, ['query', 'newquery', 'newmodelquery', 'with', 'without', 'where', 'wherein', 'orderby', 'latest', 'oldest', 'limit'], true)) {
                return ['kind' => 'builder', 'class' => $class];
            }
            $info = $this->methodInfo($class, $member);
            if ($info !== null) {
                $name = strtolower((string) ($info['name'] ?? ''));
                if (in_array($name, ['first', 'firstorfail', 'sole', 'find', 'findorfail', 'create', 'make', 'firstorcreate', 'updateorcreate'], true)) {
                    return ['kind' => 'model', 'class' => $class];
                }
                if (in_array($name, ['get', 'all', 'findmany', 'cursor', 'lazy', 'hydrate'], true)) {
                    return ['kind' => 'collection', 'class' => $class];
                }
                if (in_array($name, ['paginate', 'simplepaginate', 'cursorpaginate'], true)) {
                    return ['kind' => 'paginator', 'class' => $class];
                }

                return $scalar;
            }

            return $unknown;
        }
        if ($lc === 'factory') {
            return ['kind' => 'factory', 'class' => $class];
        }
        if ($lc === 'query') {
            return ['kind' => 'builder', 'class' => $class];
        }
        $enumCasts = $model['enumCasts'] ?? [];
        if (isset($enumCasts[$member]) && is_string($enumCasts[$member]) && $enumCasts[$member] !== '') {
            return ['kind' => 'enum', 'class' => ltrim($enumCasts[$member], '\\')];
        }
        $columns = $model['columns'] ?? [];
        if (in_array($member, $columns, true)) {
            $casts = $model['casts'] ?? [];
            $cast = $casts[$member] ?? null;
            if (is_string($cast) && $cast !== '') {
                $base = strtolower((string) preg_replace('/:.*/', '', $cast));
                if (!isset(self::SCALAR_TYPES[$base]) && !in_array($base, ['datetime', 'date', 'timestamp', 'immutable_datetime', 'immutable_date', 'json', 'object', 'collection', 'encrypted', 'hashed'], true)) {
                    $castState = $this->stateFromTypeName($cast, $pos, $path);
                    if ($castState['kind'] !== 'unknown') {
                        return $castState;
                    }
                }
            }

            return $scalar;
        }
        $accessors = $model['accessors'] ?? [];
        $accessor = null;
        if (is_array($accessors)) {
            if (isset($accessors[$member])) {
                $accessor = $accessors[$member];
            } elseif (in_array($member, $accessors, true)) {
                $accessor = true;
            }
        }
        if ($accessor !== null) {
            if (is_array($accessor) && isset($accessor['type']) && is_string($accessor['type']) && $accessor['type'] !== '') {
                $accState = $this->stateFromTypeName($accessor['type'], $pos, $path);
                if ($accState['kind'] !== 'unknown') {
                    return $accState;
                }
            }

            return $scalar;
        }
        $scopes = $model['scopes'] ?? [];
        if (is_array($scopes)) {
            $scopeMatch = isset($scopes[$member]) || isset($scopes[$lc]) || in_array($member, $scopes, true) || in_array('scope' . ucfirst($member), $scopes, true);
            if ($scopeMatch) {
                return $call ? ['kind' => 'builder', 'class' => $class] : $scalar;
            }
        }

        return $unknown;
    }

    /**
     * @param array<string, mixed> $relation
     * @return array{kind:string,class:string}
     */
    private function relationState(array $relation, bool $called): array
    {
        $related = ltrim((string) ($relation['related'] ?? ''), '\\');
        if ($related === '') {
            return ['kind' => 'unknown', 'class' => ''];
        }
        $many = in_array((string) ($relation['type'] ?? ''), self::MANY_RELATIONS, true);
        if ($many) {
            return $called
                ? ['kind' => 'builder', 'class' => $related]
                : ['kind' => 'collection', 'class' => $related];
        }

        return ['kind' => 'model', 'class' => $related];
    }

    /**
     * Item state of a collection / paginator state.
     *
     * @param array{kind:string,class:string} $state
     * @return array{kind:string,class:string}
     */
    private function itemState(array $state): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        if (!in_array($state['kind'] ?? '', ['collection', 'paginator'], true)) {
            return $unknown;
        }
        $class = ltrim((string) ($state['class'] ?? ''), '\\');
        if ($class === '') {
            return $unknown;
        }
        if ($this->enumFor($class) !== null) {
            return ['kind' => 'enum', 'class' => $class];
        }
        if ($this->symbols->modelFor($class) !== null) {
            return ['kind' => 'model', 'class' => $class];
        }
        if ($this->formRequestFor($class) !== null) {
            return ['kind' => 'request', 'class' => $class];
        }

        return $unknown;
    }

    /**
     * @return array{kind:string,class:string}
     */
    private function classState(string $fqcn): array
    {
        $fqcn = ltrim($fqcn, '\\');
        if ($fqcn === '') {
            return ['kind' => 'unknown', 'class' => ''];
        }
        if ($this->enumFor($fqcn) !== null) {
            return ['kind' => 'enum', 'class' => $fqcn];
        }
        if ($this->formRequestFor($fqcn) !== null) {
            return ['kind' => 'request', 'class' => $fqcn];
        }
        if ($this->symbols->modelFor($fqcn) !== null) {
            return ['kind' => 'model', 'class' => $fqcn];
        }

        return ['kind' => 'unknown', 'class' => ''];
    }

    /**
     * @return array{kind:string,class:string}
     */
    private function stateFromTypeName(string $type, int $pos = 0, ?string $path = null): array
    {
        $unknown = ['kind' => 'unknown', 'class' => ''];
        $type = trim($type);
        if ($type === '') {
            return $unknown;
        }
        $type = ltrim($type, '?');
        if (str_contains($type, '&')) {
            $type = trim(explode('&', $type)[0]);
        }
        if (str_contains($type, '|')) {
            foreach (explode('|', $type) as $part) {
                $part = trim($part);
                if ($part === '' || strtolower(ltrim($part, '\\')) === 'null') {
                    continue;
                }
                $state = $this->stateFromTypeName($part, $pos, $path);
                if (!in_array($state['kind'], ['unknown', 'scalar'], true)) {
                    return $state;
                }
            }

            return $unknown;
        }
        if (preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*<\s*(.+?)\s*>?$/', $type, $m)) {
            $base = strtolower(Symbols::short(ltrim($m[1], '\\')));
            $inner = trim($m[2]);
            if (str_contains($inner, ',')) {
                $parts = explode(',', $inner);
                $inner = trim((string) end($parts));
            }
            $inner = ltrim(trim($inner), '?\\');
            $innerFqcn = $this->resolveClassName($inner, $pos, $path);
            if (str_contains($base, 'collection')) {
                return ['kind' => 'collection', 'class' => $innerFqcn];
            }
            if (str_contains($base, 'paginator')) {
                return ['kind' => 'paginator', 'class' => $innerFqcn];
            }
            if (str_contains($base, 'builder') || $base === 'relation') {
                return ['kind' => 'builder', 'class' => $innerFqcn];
            }
            $type = $m[1];
        }
        $base = strtolower(Symbols::short(ltrim($type, '\\')));
        if (isset(self::SCALAR_TYPES[$base])) {
            return ['kind' => 'scalar', 'class' => ''];
        }
        if ($base === 'collection' || $base === 'eloquentcollection' || $base === 'basecollection' || str_ends_with($base, 'collection')) {
            return ['kind' => 'collection', 'class' => ''];
        }
        if (str_contains($base, 'paginator')) {
            return ['kind' => 'paginator', 'class' => ''];
        }
        if ($base === 'builder' || $base === 'relation') {
            return ['kind' => 'builder', 'class' => ''];
        }
        $fqcn = $this->resolveClassName($type, $pos, $path);
        $state = $this->classState($fqcn);
        if ($state['kind'] !== 'unknown') {
            return $state;
        }

        return $this->classState(ltrim($type, '\\'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function enumFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $enums = $this->symbols->enums();
        if (isset($enums[$class])) {
            return $enums[$class];
        }
        foreach ($enums as $fqcn => $enum) {
            if (Symbols::short((string) $fqcn) === Symbols::short($class)) {
                return $enum;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formRequestFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $forms = $this->symbols->formRequests();
        if (isset($forms[$class])) {
            return $forms[$class];
        }
        foreach ($forms as $key => $form) {
            if (Symbols::short((string) $key) === Symbols::short($class)) {
                return is_array($form) ? $form : null;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function methodInfo(string $class, string $name): ?array
    {
        $key = ltrim($class, '\\');
        if (!isset($this->methodIndex[$key])) {
            $index = [];
            foreach ($this->symbols->methodsFor($key) as $method) {
                $methodName = strtolower((string) ($method['name'] ?? ''));
                if ($methodName !== '' && !isset($index[$methodName])) {
                    $index[$methodName] = $method;
                }
            }
            $this->methodIndex[$key] = $index;
        }

        return $this->methodIndex[$key][strtolower($name)] ?? null;
    }

    private function knownClass(string $class): bool
    {
        if ($this->enumFor($class) !== null || $this->formRequestFor($class) !== null) {
            return true;
        }

        return $this->symbols->modelFor($class) !== null;
    }

    private function resolveClassName(string $name, int $pos, ?string $path): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $lower = strtolower($name);
        if ($lower === 'self' || $lower === 'static') {
            return $this->declaredClass();
        }
        if ($lower === 'parent') {
            return '';
        }
        $name = ltrim($name, '\\');
        if (str_contains($name, '\\')) {
            return $name;
        }
        if (isset($this->classCache[$name])) {
            return $this->classCache[$name];
        }
        if (preg_match_all('/^\s*use\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?:\s+as\s+([A-Za-z_][A-Za-z0-9_]*))?\s*;/m', substr($this->maskFull, 0, max(0, $pos)), $imports, PREG_SET_ORDER)) {
            foreach ($imports as $import) {
                $fqcn = ltrim((string) $import[1], '\\');
                $alias = ($import[2] ?? '') !== '' ? (string) $import[2] : Symbols::short($fqcn);
                if (strcasecmp($alias, $name) === 0) {
                    return $this->classCache[$name] = $fqcn;
                }
            }
        }
        $namespace = '';
        if (preg_match('/\bnamespace\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*;/', $this->maskFull, $nm)) {
            $namespace = (string) $nm[1];
        }
        $candidates = [];
        if ($namespace !== '') {
            $candidates[] = $namespace . '\\' . $name;
        }
        $candidates[] = $name;
        $candidates[] = 'App\\' . $name;
        $candidates[] = 'App\\Models\\' . $name;
        foreach ($candidates as $candidate) {
            if ($this->knownClass($candidate)) {
                return $this->classCache[$name] = $candidate;
            }
        }

        return $this->classCache[$name] = $name;
    }

    private function declaredClass(): string
    {
        $namespace = '';
        if (preg_match('/\bnamespace\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*;/', $this->maskFull, $nm)) {
            $namespace = (string) $nm[1];
        }
        if (!preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/', $this->maskFull, $cm)) {
            return '';
        }

        return ($namespace !== '' ? $namespace . '\\' : '') . $cm[1];
    }

    private function skipWs(string $s, int $i): int
    {
        $len = strlen($s);
        while ($i < $len && ($s[$i] === ' ' || $s[$i] === "\t" || $s[$i] === "\n" || $s[$i] === "\r")) {
            $i++;
        }

        return $i;
    }

    /**
     * Reads a (possibly namespaced) identifier starting at $i and advances $i.
     */
    private function readName(string $s, int &$i): string
    {
        $len = strlen($s);
        $start = $i;
        if ($i < $len && $s[$i] === '\\') {
            $i++;
        }
        while ($i < $len) {
            if ($this->isIdentChar($s[$i])) {
                $i++;
                continue;
            }
            if ($s[$i] === '\\' && $i + 1 < $len && $this->isIdentStart($s[$i + 1])) {
                $i++;
                continue;
            }
            break;
        }

        return substr($s, $start, $i - $start);
    }

    private function closingAt(string $s, int $open): ?int
    {
        $len = strlen($s);
        $openChar = $s[$open] ?? '';
        $closeChar = $openChar === '(' ? ')' : ($openChar === '[' ? ']' : ($openChar === '{' ? '}' : ''));
        if ($closeChar === '') {
            return null;
        }
        $depth = 0;
        for ($i = $open; $i < $len; $i++) {
            if ($s[$i] === $openChar) {
                $depth++;
            } elseif ($s[$i] === $closeChar) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }
}
