<?php

declare(strict_types=1);

namespace Phprun;

use FilesystemIterator;
use Phprun\Exception\PhprunException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Locates and manages phprun's content-addressed environment cache.
 */
final class Cache
{
    /**
     * @param array<string, string> $env
     */
    public function __construct(private readonly array $env)
    {
    }

    public function root(): string
    {
        if (($this->env['PHPRUN_CACHE'] ?? '') !== '') {
            return $this->env['PHPRUN_CACHE'];
        }

        $base = $this->env['XDG_CACHE_HOME'] ?? '';

        if ($base === '') {
            $home = $this->env['HOME'] ?? '';
            $base = ($home !== '' ? $home : sys_get_temp_dir()) . '/.cache';
        }

        return $base . '/phprun';
    }

    /**
     * Where the environment for a given manifest key lives.
     */
    public function environmentPath(string $key): string
    {
        return $this->root() . '/' . substr($key, 0, 16);
    }

    public function clear(): void
    {
        $root = $this->root();

        if (!is_dir($root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            // isDir() follows symlinks, so a symlinked directory must be
            // unlinked rather than rmdir'd — see the symlink test.
            $this->remove($entry->getPathname(), $entry->isDir() && !$entry->isLink());
        }

        $this->remove($root, true);
    }

    /**
     * @throws PhprunException When the entry survives.
     */
    private function remove(string $path, bool $isDirectory): void
    {
        // Suppressed: a failure becomes a PhprunException naming the path,
        // which is more useful than a raw warning to an unknown destination.
        $removed = $isDirectory ? @rmdir($path) : @unlink($path);

        if (!$removed) {
            throw new PhprunException("cannot remove {$path}");
        }
    }
}
