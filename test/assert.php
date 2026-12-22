<?php

declare(strict_types=1);

if (!function_exists('_lsp_test_state')) {
    function &_lsp_test_state(): array
    {
        static $state = ['checks' => 0, 'failures' => []];

        return $state;
    }
}

if (!function_exists('_lsp_test_export')) {
    function _lsp_test_export(mixed $value): string
    {
        if (is_string($value)) {
            $text = '"' . $value . '"';
        } elseif (is_bool($value)) {
            $text = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $text = 'null';
        } elseif (is_int($value) || is_float($value)) {
            $text = (string) $value;
        } else {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $text = is_string($json) ? $json : get_debug_type($value);
        }
        if (strlen($text) > 500) {
            $text = substr($text, 0, 497) . '...';
        }

        return $text;
    }
}

if (!function_exists('_lsp_test_pass')) {
    function _lsp_test_pass(): void
    {
        $state = &_lsp_test_state();
        $state['checks']++;
    }
}

if (!function_exists('_lsp_test_fail')) {
    function _lsp_test_fail(string $label, string $detail = ''): void
    {
        $state = &_lsp_test_state();
        $state['checks']++;
        $state['failures'][] = ['label' => $label, 'detail' => $detail];
    }
}

if (!function_exists('_lsp_test_array_contains')) {
    function _lsp_test_array_contains(array $haystack, string $needle): bool
    {
        foreach ($haystack as $key => $value) {
            if (is_string($key) && ($key === $needle || str_contains($key, $needle))) {
                return true;
            }
            if (is_string($value) && ($value === $needle || str_contains($value, $needle))) {
                return true;
            }
            if (is_array($value) && _lsp_test_array_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('assert_same')) {
    function assert_same(mixed $expected, mixed $actual, string $label): bool
    {
        if ($expected === $actual) {
            _lsp_test_pass();

            return true;
        }
        _lsp_test_fail($label, 'expected ' . _lsp_test_export($expected) . ', got ' . _lsp_test_export($actual));

        return false;
    }
}

if (!function_exists('assert_true')) {
    function assert_true(mixed $condition, string $label): bool
    {
        if ($condition) {
            _lsp_test_pass();

            return true;
        }
        _lsp_test_fail($label, 'condition is false');

        return false;
    }
}

if (!function_exists('assert_contains')) {
    function assert_contains(string $needle, array|string $haystack, string $label): bool
    {
        $ok = is_string($haystack)
            ? str_contains($haystack, $needle)
            : _lsp_test_array_contains($haystack, $needle);
        if ($ok) {
            _lsp_test_pass();

            return true;
        }
        _lsp_test_fail($label, '"' . $needle . '" not found in ' . _lsp_test_export($haystack));

        return false;
    }
}

if (!function_exists('assert_count')) {
    function assert_count(int $expected, array $actual, string $label): bool
    {
        $count = count($actual);
        if ($count === $expected) {
            _lsp_test_pass();

            return true;
        }
        _lsp_test_fail($label, "expected count {$expected}, got {$count}");

        return false;
    }
}

if (!function_exists('test_summary')) {
    function test_summary(): int
    {
        $state = &_lsp_test_state();
        if ($state['failures'] === []) {
            echo "all good\n";

            return 0;
        }
        echo count($state['failures']), ' failure(s) of ', $state['checks'], " check(s):\n";
        foreach ($state['failures'] as $failure) {
            echo '  FAIL ', $failure['label'];
            if ($failure['detail'] !== '') {
                echo ': ', $failure['detail'];
            }
            echo "\n";
        }

        return 1;
    }
}

if (!function_exists('test_fixture_dir')) {
    function test_fixture_dir(): string
    {
        $fixture = getenv('LSP_FIXTURE');
        if (is_string($fixture) && $fixture !== '') {
            return rtrim($fixture, '/');
        }
        $cacheHome = getenv('XDG_CACHE_HOME');
        if (!is_string($cacheHome) || $cacheHome === '') {
            $home = getenv('HOME');
            $cacheHome = (is_string($home) && $home !== '' ? $home : sys_get_temp_dir()) . '/.cache';
        }

        return rtrim($cacheHome, '/') . '/laravel-lsp/fixture';
    }
}
