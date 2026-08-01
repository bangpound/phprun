<?php

declare(strict_types=1);

namespace Phprun;

use FilesystemIterator;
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

        // RecursiveDirectoryIterator does not descend into symlinked
        // directories by default, so a Composer path repository's symlink is
        // unlinked rather than followed and emptied.
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($root);
    }
}
