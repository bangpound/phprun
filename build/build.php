#!/usr/bin/env php
<?php

/**
 * Concatenates src/ into a single self-contained executable at bin/phprun.
 *
 * Each source file becomes a braced namespace block. That keeps every file's
 * own `use` statements valid where they are, so the build never has to parse
 * and hoist them — the transform is three deletions and a wrap.
 *
 * SOURCES is ordered and exhaustive. The bundle has no autoloader, so a class
 * must be declared before anything that extends or implements it, and a file
 * missing from the list would vanish from the binary without a word. The
 * inventory check below turns that into a build failure.
 */

declare(strict_types=1);

const SOURCES = [
    'src/Exception/PhprunException.php',
    'src/Process/ProcessRunner.php',
    'src/Process/SystemProcessRunner.php',
    'src/Manifest.php',
    'src/Cache.php',
    'src/Provisioner.php',
    'src/Application.php',
];

const ENTRY_POINT = 'src/main.php';
const OUTPUT = 'bin/phprun';

function abort(string $message): never
{
    fwrite(STDERR, "build: {$message}\n");

    exit(1);
}

/**
 * Every .php file under src/, relative to the project root.
 *
 * @return list<string>
 */
function inventory(string $root): array
{
    $found = [];

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS),
    );

    /** @var SplFileInfo $entry */
    foreach ($entries as $entry) {
        if ($entry->isFile() && $entry->getExtension() === 'php') {
            $found[] = substr($entry->getPathname(), strlen($root) + 1);
        }
    }

    sort($found);

    return $found;
}

function readSource(string $root, string $relative): string
{
    $source = file_get_contents($root . '/' . $relative);

    if ($source === false) {
        abort("cannot read {$relative}");
    }

    return $source;
}

/**
 * Strip the file header and wrap the remaining body in a braced namespace.
 *
 * The body is emitted unindented, even though it now sits inside a braced
 * block. Indenting it is purely cosmetic and would mean rewriting the
 * contents of every multi-line string literal in the file (heredocs,
 * nowdocs, plain "..." strings spanning lines) to match — silently making
 * the bundled binary's string values differ from source. Leaving the body
 * untouched keeps this transform limited to deleting three kinds of lines
 * and wrapping the rest in braces.
 */
function toNamespaceBlock(string $source, string $relative): string
{
    $namespace = '';

    if (preg_match('/^namespace\s+([^;]+);$/m', $source, $matches) === 1) {
        $namespace = ' ' . trim($matches[1]);
    }

    if ($namespace === '' && $relative !== ENTRY_POINT) {
        abort("no namespace declaration found in {$relative}; only " . ENTRY_POINT . ' may omit one');
    }

    $body = $source;

    foreach (
        [
            '/^<\?php\s*/',
            '/^declare\(strict_types=1\);\s*/m',
            '/^namespace\s+[^;]+;\s*/m',
        ] as $pattern
    ) {
        $stripped = preg_replace($pattern, '', $body, 1);

        if (!is_string($stripped)) {
            abort("failed to transform {$relative}");
        }

        $body = $stripped;
    }

    $trimmed = trim($body);

    return "// ---- {$relative} ----\nnamespace{$namespace} {\n{$trimmed}\n}\n";
}

// phpcs:disable PSR1.Files.SideEffects -- a build script necessarily mixes
// helper declarations above with the procedural build steps below.
$root = $argv[1] ?? dirname(__DIR__);

$listed = array_merge(SOURCES, [ENTRY_POINT]);
sort($listed);

$found = inventory($root);

if ($found !== $listed) {
    $missing = array_diff($found, $listed);
    $stale = array_diff($listed, $found);

    if ($missing !== []) {
        abort('source files not listed in build/build.php: ' . implode(', ', $missing));
    }

    abort('listed source files that do not exist: ' . implode(', ', $stale));
}

$parts = ["#!/usr/bin/env php\n<?php\n\ndeclare(strict_types=1);\n"];

foreach (SOURCES as $relative) {
    $parts[] = toNamespaceBlock(readSource($root, $relative), $relative);
}

$parts[] = toNamespaceBlock(readSource($root, ENTRY_POINT), ENTRY_POINT);

$output = $root . '/' . OUTPUT;
$directory = dirname($output);

if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
    abort('cannot create ' . $directory);
}

$written = file_put_contents($output, implode("\n", $parts));

if ($written === false) {
    abort('cannot write ' . OUTPUT);
}

if (!chmod($output, 0o755)) {
    abort('cannot make ' . OUTPUT . ' executable');
}

/** @var list<string> $lint */
$lint = [];
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($output) . ' 2>&1', $lint, $lintStatus);

if ($lintStatus !== 0) {
    abort("built binary does not parse:\n" . implode("\n", $lint));
}

/** @var list<string> $smoke */
$smoke = [];
exec(escapeshellarg($output) . ' --version 2>&1', $smoke, $smokeStatus);

if ($smokeStatus !== 0 || !str_contains(implode("\n", $smoke), 'phprun ')) {
    abort("built binary failed its smoke test:\n" . implode("\n", $smoke));
}

$size = filesize($output);

fwrite(STDERR, sprintf("build: wrote %s (%d bytes)\n", OUTPUT, $size === false ? 0 : $size));
