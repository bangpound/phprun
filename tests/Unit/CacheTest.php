<?php

declare(strict_types=1);

namespace Phprun\Tests\Unit;

use Phprun\Cache;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase
{
    public function testPhprunCacheTakesPrecedence(): void
    {
        $cache = new Cache([
            'PHPRUN_CACHE' => '/explicit',
            'XDG_CACHE_HOME' => '/xdg',
            'HOME' => '/home/x',
        ]);

        self::assertSame('/explicit', $cache->root());
    }

    public function testFallsBackToXdgCacheHome(): void
    {
        $cache = new Cache(['XDG_CACHE_HOME' => '/xdg', 'HOME' => '/home/x']);

        self::assertSame('/xdg/phprun', $cache->root());
    }

    public function testFallsBackToHomeDotCache(): void
    {
        self::assertSame('/home/x/.cache/phprun', (new Cache(['HOME' => '/home/x']))->root());
    }

    public function testFallsBackToTempDirectoryWithoutHome(): void
    {
        self::assertSame(
            sys_get_temp_dir() . '/.cache/phprun',
            (new Cache([]))->root(),
        );
    }

    public function testTreatsAnEmptyVariableAsUnset(): void
    {
        $cache = new Cache(['PHPRUN_CACHE' => '', 'HOME' => '/home/x']);

        self::assertSame('/home/x/.cache/phprun', $cache->root());
    }

    public function testEnvironmentPathUsesTheFirstSixteenKeyCharacters(): void
    {
        $cache = new Cache(['PHPRUN_CACHE' => '/c']);
        $key = str_repeat('a', 48) . str_repeat('b', 16);

        self::assertSame('/c/' . str_repeat('a', 16), $cache->environmentPath($key));
    }

    public function testClearRemovesNestedDirectories(): void
    {
        $root = sys_get_temp_dir() . '/phprun-cache-' . bin2hex(random_bytes(6));
        mkdir($root . '/abc123/vendor/composer', 0o755, true);
        file_put_contents($root . '/abc123/composer.json', '{}');
        file_put_contents($root . '/abc123/vendor/autoload.php', '<?php');
        file_put_contents($root . '/abc123/vendor/composer/installed.json', '{}');

        (new Cache(['PHPRUN_CACHE' => $root]))->clear();

        self::assertDirectoryDoesNotExist($root);
    }

    public function testClearIgnoresAMissingRoot(): void
    {
        $root = sys_get_temp_dir() . '/phprun-cache-' . bin2hex(random_bytes(6));

        (new Cache(['PHPRUN_CACHE' => $root]))->clear();

        self::assertDirectoryDoesNotExist($root);
    }

    public function testClearRemovesSymlinksWithoutFollowingThem(): void
    {
        // Composer path repositories put directory symlinks in vendor/. If
        // clear() followed them it would delete files outside the cache.
        $outside = sys_get_temp_dir() . '/phprun-outside-' . bin2hex(random_bytes(6));
        mkdir($outside, 0o755, true);
        file_put_contents($outside . '/keep.txt', 'keep me');

        $root = sys_get_temp_dir() . '/phprun-cache-' . bin2hex(random_bytes(6));
        mkdir($root . '/abc123/vendor', 0o755, true);
        symlink($outside, $root . '/abc123/vendor/linked');

        (new Cache(['PHPRUN_CACHE' => $root]))->clear();

        self::assertDirectoryDoesNotExist($root);
        self::assertFileExists($outside . '/keep.txt');

        unlink($outside . '/keep.txt');
        rmdir($outside);
    }

    public function testClearRaisesWhenAnEntryCannotBeRemoved(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root bypasses directory permissions');
        }

        $root = sys_get_temp_dir() . '/phprun-cache-' . bin2hex(random_bytes(6));
        mkdir($root . '/abc123', 0o755, true);
        file_put_contents($root . '/abc123/pinned', 'x');

        // Clearing the write bit on the PARENT is what blocks unlink of the child.
        chmod($root . '/abc123', 0o500);

        try {
            $this->expectException(\Phprun\Exception\PhprunException::class);
            $this->expectExceptionMessage('cannot remove');

            (new Cache(['PHPRUN_CACHE' => $root]))->clear();
        } finally {
            chmod($root . '/abc123', 0o755);
            unlink($root . '/abc123/pinned');
            rmdir($root . '/abc123');
            rmdir($root);
        }
    }

    public function testClearNamesThePathItCouldNotRemove(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root bypasses directory permissions');
        }

        $root = sys_get_temp_dir() . '/phprun-cache-' . bin2hex(random_bytes(6));
        mkdir($root . '/abc123', 0o755, true);
        file_put_contents($root . '/abc123/pinned', 'x');
        chmod($root . '/abc123', 0o500);

        $message = '';

        try {
            (new Cache(['PHPRUN_CACHE' => $root]))->clear();
        } catch (\Phprun\Exception\PhprunException $e) {
            $message = $e->getMessage();
        } finally {
            chmod($root . '/abc123', 0o755);
            unlink($root . '/abc123/pinned');
            rmdir($root . '/abc123');
            rmdir($root);
        }

        self::assertStringContainsString('pinned', $message);
    }
}
