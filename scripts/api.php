<?php

// SPDX-License-Identifier: MIT
// Copyright (c) 2026 Joystery Ltd

declare(strict_types=1);

// Writes the public names of the package to `api.txt`: `php scripts/api.php`.
// With `--check` it writes nothing, and fails when the file is not what a fresh run would write.

namespace Beepy\Laravel\Scripts;

require __DIR__ . '/../vendor/autoload.php';

const FILE = __DIR__ . '/../api.txt';

/** @param \ReflectionClass<object>|\ReflectionMethod $of */
function isInternal(\ReflectionClass|\ReflectionMethod $of): bool
{
    return str_contains((string) $of->getDocComment(), '@internal');
}

/**
 * The type behind a tag of a comment, which says more than PHP can, such as `list<Post>`. Else the type PHP knows.
 */
function type(\ReflectionProperty|\ReflectionMethod $of, string $tag, ?\ReflectionType $type): string
{
    $comment = (string) $of->getDocComment();
    $at = strpos($comment, "{$tag} ");
    if ($at === false) {
        return (string) $type;
    }
    $depth = 0;
    $found = '';
    foreach (str_split(substr($comment, $at + strlen($tag) + 1)) as $letter) {
        $depth += ['<' => 1, '>' => -1][$letter] ?? 0;
        if ($depth === 0 && trim($letter) === '') {
            break;
        }
        $found .= $letter;
    }

    return $found;
}

function parameter(\ReflectionParameter $parameter): string
{
    $default = '';
    if ($parameter->isDefaultValueAvailable()) {
        $value = $parameter->getDefaultValue();
        $default = ' = ' . ($value === [] ? '[]' : ($value === null ? 'null' : var_export($value, true)));
    }

    return "{$parameter->getType()} \${$parameter->getName()}{$default}";
}

/**
 * @param  \ReflectionClass<object>  $class
 * @return iterable<string>
 */
function names(\ReflectionClass $class): iterable
{
    $name = $class->getName();
    $parent = $class->getParentClass();
    yield $name
        . ($parent === false ? '' : " extends {$parent->getName()}");
    // What the facade hands on to the client stands in its comment only.
    preg_match_all('/^ \* @method static (\S+) (\w+\(.*\)) /m', (string) $class->getDocComment(), $forwarded, PREG_SET_ORDER);
    foreach ($forwarded as [, $result, $method]) {
        yield "{$name}::{$method}: " . ltrim($result, '\\');
    }
    foreach ($class->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
        yield "{$name}::{$constant->getName()}"; // without its value: the version changes with every release
    }
    foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->getDeclaringClass()->getName() === $name) {
            yield "{$name}->{$property->getName()}: " . type($property, '@var', $property->getType());
        }
    }
    foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        $isOurs = $method->getDeclaringClass()->getName() === $name && ! isInternal($method);
        if (! $isOurs || ($method->getName() !== '__construct' && str_starts_with($method->getName(), '__'))) {
            continue;
        }
        $parameters = implode(', ', array_map(parameter(...), $method->getParameters()));
        $result = $method->isConstructor() ? '' : ': ' . type($method, '@return', $method->getReturnType());
        yield $name . ($method->isStatic() ? '::' : '->') . "{$method->getName()}({$parameters}){$result}";
    }
}

$source = (string) realpath(__DIR__ . '/../src');
$lines = [];
/** @var \SplFileInfo $file */
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
    /** @var class-string $name */
    $name = 'Beepy\\Laravel\\' . strtr(substr($file->getPathname(), strlen($source) + 1, -strlen('.php')), DIRECTORY_SEPARATOR, '\\');
    $class = new \ReflectionClass($name);
    if (! isInternal($class)) {
        array_push($lines, ...names($class));
    }
}
/** @var array<string, mixed> $config */
$config = require __DIR__ . '/../config/beepy.php';
foreach (array_keys($config) as $key) {
    $lines[] = "config beepy.{$key}";
}
sort($lines, SORT_STRING);
$fresh = implode("\n", $lines) . "\n";

if (($argv[1] ?? '') !== '--check') {
    file_put_contents(FILE, $fresh);
    exit(0);
}
$kept = is_file(FILE) ? explode("\n", trim((string) file_get_contents(FILE))) : [];
$changes = [
    ...array_map(static fn(string $line): string => "- {$line}", array_diff($kept, $lines)),
    ...array_map(static fn(string $line): string => "+ {$line}", array_diff($lines, $kept)),
];
if ($changes !== [] || count($kept) !== count($lines)) {
    fwrite(STDERR, "The public names changed. Run `composer api`, and look at api.txt:\n" . implode("\n", $changes) . "\n");
    exit(1);
}
