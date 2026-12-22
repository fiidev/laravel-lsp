<?php

declare(strict_types=1);

namespace LaravelLsp;

final class Symbols
{
    /** @var array<string, mixed> */
    private array $data;

    public function __construct(string $file)
    {
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = $raw === false ? null : json_decode($raw, true);
        $this->data = is_array($decoded) ? $decoded : [];
    }

    public function isEmpty(): bool
    {
        return $this->data === [];
    }

    /**
     * Methods available on a model class or facade, by FQCN or short name.
     *
     * @return list<array<string, mixed>>
     */
    public function methodsFor(string $class): array
    {
        $class = ltrim($class, '\\');
        $models = $this->section('models');
        if (isset($models[$class]['methods'])) {
            return $models[$class]['methods'];
        }
        foreach ($models as $fqcn => $model) {
            if (self::short($fqcn) === $class) {
                return $model['methods'] ?? [];
            }
        }
        $facades = $this->section('facades');
        if (isset($facades[$class]['methods'])) {
            return $facades[$class]['methods'];
        }

        return [];
    }

    /**
     * Every discovered Eloquent model, keyed by FQCN.
     *
     * @return array<string, array<string, mixed>>
     */
    public function models(): array
    {
        return $this->section('models');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function modelFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $models = $this->section('models');
        if (isset($models[$class])) {
            return $models[$class];
        }
        foreach ($models as $fqcn => $model) {
            if (self::short($fqcn) === $class) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function modelByFile(string $file): ?array
    {
        $real = realpath($file) ?: $file;
        foreach ($this->section('models') as $model) {
            if (($model['file'] ?? null) !== null && (realpath($model['file']) ?: $model['file']) === $real) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function columnsFor(string $class): array
    {
        return array_values($this->modelFor($class)['columns'] ?? []);
    }

    /**
     * @return array<string, string>
     */
    public function columnTypesFor(string $class): array
    {
        return $this->modelFor($class)['columnTypes'] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function relationsFor(string $class): array
    {
        return $this->modelFor($class)['relations'] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function config(): array
    {
        return $this->section('config');
    }

    /**
     * @return array<string, string>
     */
    public function views(): array
    {
        return $this->section('views');
    }

    /**
     * Variables each Blade view receives, by dotted view name.
     *
     * @return array<string, list<string>>
     */
    public function viewData(): array
    {
        return $this->section('viewData');
    }

    public function viewNameForFile(string $file): ?string
    {
        $real = realpath($file) ?: $file;
        foreach ($this->views() as $name => $path) {
            if ((realpath($path) ?: $path) === $real) {
                return (string) $name;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function routes(): array
    {
        return $this->section('routes');
    }

    /**
     * Every registered route, named or not.
     *
     * @return list<array<string, mixed>>
     */
    public function endpoints(): array
    {
        return array_values($this->section('endpoints'));
    }

    /**
     * @return list<string>
     */
    public function envKeys(): array
    {
        return array_keys($this->section('env'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function controllers(): array
    {
        return $this->section('controllers');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function controllerFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $controllers = $this->section('controllers');
        if (isset($controllers[$class])) {
            return $controllers[$class];
        }
        foreach ($controllers as $fqcn => $controller) {
            if (self::short($fqcn) === $class) {
                return $controller;
            }
        }

        return null;
    }

    /**
     * Routes whose action is `$class@$method`.
     *
     * @return list<array<string, mixed>>
     */
    public function routesForAction(string $class, string $method): array
    {
        $class = ltrim($class, '\\');
        $found = [];
        foreach ($this->endpoints() as $route) {
            $action = (string) ($route['action'] ?? '');
            if ($action === $class . '@' . $method || ($action === $class && $method === '__invoke')) {
                $found[] = $route;
            }
        }

        return $found;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function requestInfo(string $class, string $method): ?array
    {
        return $this->section('requests')[$class . '@' . $method] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function formRequests(): array
    {
        return $this->section('formRequests');
    }

    /**
     * @return array<string, string>
     */
    public function translations(): array
    {
        return $this->section('translations');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function policies(): array
    {
        return $this->section('policies');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function factories(): array
    {
        return $this->section('factories');
    }

    /**
     * Middleware aliases registered on the HTTP kernel, keyed by alias.
     *
     * @return array<string, array<string, mixed>>
     */
    public function middlewareAliases(): array
    {
        return $this->section('middlewareAliases');
    }

    /**
     * Middleware groups (web, api, ...), each a list of middleware names.
     *
     * @return array<string, list<string>>
     */
    public function middlewareGroups(): array
    {
        return $this->section('middlewareGroups');
    }

    /**
     * Gate abilities defined with Gate::define(), with file and line.
     *
     * @return array<string, array<string, mixed>>
     */
    public function gates(): array
    {
        return $this->section('gates');
    }

    /**
     * Blade components keyed by tag name without the `x-` prefix (e.g. `alert`,
     * `forms.input`). Anonymous components carry their view path; class
     * components carry their class name and props.
     *
     * @return array<string, array<string, mixed>>
     */
    public function components(): array
    {
        return $this->section('components');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function componentFor(string $name): ?array
    {
        $name = preg_replace('/^x-/', '', trim($name, '<>/ ')) ?? $name;
        $name = str_replace(['.', '::'], ['.', '-'], $name);
        $components = $this->components();
        if (isset($components[$name])) {
            return $components[$name];
        }
        $short = $name;
        if (str_contains($name, '::')) {
            $short = substr($name, strrpos($name, '::') + 2);
        }
        if ($short !== $name && isset($components[$short])) {
            return $components[$short];
        }

        return null;
    }

    /**
     * Translation values with their file and locale.
     *
     * @return array<string, array<string, mixed>>
     */
    public function translationDetails(): array
    {
        return $this->section('translationDetails');
    }

    /**
     * Custom Blade directives and Blade::if() names, with the file where they
     * are registered.
     *
     * @return array<string, array<string, mixed>>
     */
    public function customDirectives(): array
    {
        return $this->section('customDirectives');
    }

    /**
     * Types of variables passed to each view from controllers, by dotted view
     * name and variable name (without the `$`).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function viewDataTypes(): array
    {
        return $this->section('viewDataTypes');
    }

    /**
     * Database tables discovered through the connection's schema.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        return array_values($this->section('tables'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function factoryFor(string $class): ?array
    {
        $class = ltrim($class, '\\');
        $factories = $this->section('factories');
        if (isset($factories[$class])) {
            return $factories[$class];
        }
        foreach ($factories as $model => $factory) {
            if (self::short($model) === $class) {
                return $factory;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function enums(): array
    {
        return $this->section('enums');
    }

    public static function short(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function section(string $name): array
    {
        return is_array($this->data[$name] ?? null) ? $this->data[$name] : [];
    }
}
