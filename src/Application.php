<?php

declare(strict_types=1);

namespace Phprun;

use Phprun\Exception\PhprunException;
use Phprun\Process\ProcessRunner;

/**
 * phprun's command line.
 *
 * Every diagnostic phprun emits goes to stderr, including --version: stdout
 * belongs to the script being run, and a phprun script's output should be
 * pipeable without filtering.
 */
final class Application
{
    public const VERSION = '1.0.0';

    /** @var resource */
    private $stderr;

    /**
     * @param array<string, string> $env
     * @param resource              $stderr
     */
    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly array $env,
        $stderr,
    ) {
        $this->stderr = $stderr;
    }

    /**
     * @param list<string> $argv Including the program name at index 0.
     */
    public function run(array $argv): int
    {
        try {
            return $this->dispatch(array_slice($argv, 1));
        } catch (PhprunException $e) {
            fwrite($this->stderr, 'phprun: ' . $e->getMessage() . "\n");

            return $e->exitCode();
        }
    }

    /**
     * @param list<string> $args
     *
     * @throws PhprunException
     */
    private function dispatch(array $args): int
    {
        switch ($args[0] ?? '') {
            case '--clear-cache':
                $cache = new Cache($this->env);
                $root = $cache->root();
                $cache->clear();
                fwrite($this->stderr, "phprun: cleared {$root}\n");

                return 0;

            case '--version':
                fwrite($this->stderr, 'phprun ' . self::VERSION . "\n");

                return 0;

            default:
                return $this->runScript($args);
        }
    }

    /**
     * @param list<string> $args
     *
     * @throws PhprunException
     */
    private function runScript(array $args): int
    {
        $given = array_shift($args);

        if ($given === null || $given === '') {
            throw new PhprunException('usage: phprun <script.php> [args...]');
        }

        $script = realpath($given);

        if ($script === false) {
            throw new PhprunException("no such script: {$given}");
        }

        $source = file_get_contents($script);

        // Compared against false, not falsy: an empty script is legitimate.
        if ($source === false) {
            throw new PhprunException("cannot read {$script}");
        }

        $manifest = Manifest::fromSource($source);
        $env = $this->env;

        if ($manifest === null) {
            $command = [PHP_BINARY, '-f', $script, '--', ...$args];
        } else {
            $environment = (new Cache($this->env))->environmentPath(
                $manifest->cacheKey(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION),
            );

            $provisioner = new Provisioner(
                $this->runner,
                ($this->env['PHPRUN_REFRESH'] ?? '') !== '',
                $this->stderr,
            );

            $autoload = $provisioner->provision($manifest, $environment);

            $env['PHPRUN_VENDOR_DIR'] = $environment . '/vendor';

            $command = [
                PHP_BINARY,
                '-d',
                'auto_prepend_file=' . $autoload,
                '-f',
                $script,
                '--',
                ...$args,
            ];
        }

        return $this->runner->execute($command, $env);
    }
}
