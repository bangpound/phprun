<?php

declare(strict_types=1);

namespace Phprun;

use Phprun\Exception\PhprunException;
use Phprun\Process\ProcessRunner;

/**
 * Materializes a Composer environment for a manifest.
 *
 * Environments are content-addressed, so provisioning is idempotent: an
 * environment that already has an autoloader is left alone entirely.
 */
final class Provisioner
{
    private const COMPOSER_BINARIES = ['composer', 'composer.phar'];

    /** @var resource */
    private $stderr;

    /**
     * @param resource $stderr
     */
    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly bool $refresh,
        $stderr,
    ) {
        $this->stderr = $stderr;
    }

    /**
     * Ensure $environment holds an installed vendor tree for $manifest.
     *
     * @return string Path to the environment's autoloader.
     *
     * @throws PhprunException
     */
    public function provision(Manifest $manifest, string $environment): string
    {
        $autoload = $environment . '/vendor/autoload.php';

        if (!is_dir($environment) && !@mkdir($environment, 0o755, true) && !is_dir($environment)) {
            throw new PhprunException("cannot create environment at {$environment}");
        }

        $lock = fopen($environment . '/.lock', 'c');

        if ($lock === false) {
            throw new PhprunException('cannot acquire lock');
        }

        // Serialize concurrent invocations against the same environment, so
        // two shells starting the same script do not race Composer. This
        // must be fatal, not a warning: on a filesystem without advisory
        // locking (NFS without lockd, some FUSE and container bind-mounts),
        // flock() returns false and, if ignored, two processes would both
        // proceed into install() in the same directory. The loser can then
        // see a half-written vendor/ tree as complete and skip provisioning
        // forever — corrupting the cache permanently with no diagnostic.
        // Without the lock phprun cannot tell whether it is alone, so it
        // must refuse to guess.
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);

            throw new PhprunException("cannot lock {$environment}/.lock");
        }

        try {
            if (!is_file($autoload) || $this->refresh) {
                $this->install($manifest, $environment, $autoload);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $autoload;
    }

    /**
     * @throws PhprunException
     */
    private function install(Manifest $manifest, string $environment, string $autoload): void
    {
        if (file_put_contents($environment . '/composer.json', $manifest->toJson()) === false) {
            throw new PhprunException("cannot write {$environment}/composer.json");
        }

        fwrite($this->stderr, "phprun: resolving dependencies…\n");

        $composer = $this->locateComposer();
        $subcommand = is_file($environment . '/composer.lock') && !$this->refresh
            ? 'install'
            : 'update';

        $status = $this->runner->run([
            $composer,
            $subcommand,
            '--no-interaction',
            '--no-progress',
            '--no-audit',
            '--working-dir',
            $environment,
        ], $environment);

        if ($status !== 0 || !is_file($autoload)) {
            throw new PhprunException("composer {$subcommand} failed (exit {$status})", $status);
        }
    }

    /**
     * @throws PhprunException
     */
    private function locateComposer(): string
    {
        foreach (self::COMPOSER_BINARIES as $candidate) {
            $path = $this->runner->locate($candidate);

            if ($path !== null) {
                return $path;
            }
        }

        throw new PhprunException('composer not found on PATH');
    }
}
