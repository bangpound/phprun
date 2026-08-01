# phprun — design

**Date:** 2026-08-01
**Status:** approved for planning

## Summary

`phprun` runs standalone PHP scripts that declare their own Composer
dependencies in an inline metadata block. It exists today as a single
6.5 KB procedural script at `~/bin/phprun`. This spec covers porting it into
`bangpound/phprun` as a structured, unit-tested project that builds back down
to a single-file executable.

The shipped artifact stays exactly what it is today: one PHP file with a
shebang, no autoloader, no vendor directory, no runtime dependencies beyond
PHP itself and `composer` on `PATH`.

## Goals

- Preserve the current CLI behavior exactly, minus three specific bugs (below).
- Make the dependency-resolution logic — the actual point of the tool — unit
  testable without network access or a real Composer run.
- Produce `bin/phprun` from source with one command.

## Non-goals

- Distributing as a Composer library. Nothing depends on `phprun` as a package;
  it is an executable.
- Supporting inline metadata formats other than the existing
  `// /// composer` block.
- A plugin or extension mechanism.

## Decisions

Four decisions were settled before this spec was written. Three of them were
resolved by the author; one set was taken by recommendation and is flagged for
review.

### Settled by the author

| Decision | Choice | Reasoning |
|---|---|---|
| Build target | Concatenated PHP file | `phprun` has zero runtime dependencies, so a PHAR buys nothing and costs opacity, a `phar.readonly=0` build requirement, and per-startup class-loading. A concatenated file stays readable and diffable. |
| Test depth | Seam the process boundary | Parsing and hashing become pure; provisioning is tested against a fake Composer so the suite is fast and offline. End-to-end tests exist but are opt-in. |
| Code style | PSR-12 | The source is being restructured into classes regardless, so this is the cheapest moment to move off Drupal style onto what every PHP contributor and linter expects by default. |
| Ship artifact | Gitignored | `bin/` is build output. Users run `make`, or download from a GitHub release. Keeps history free of regenerated-file noise. |

### Taken by recommendation — flagged for review

These were proposed and not explicitly confirmed. Each is cheap to reverse.

| Question | Taken as | If you disagree |
|---|---|---|
| Add a `--version` flag? | **Yes.** A literal `Application::VERSION` const, not stamped by the build. | Drop `--version` from `Application`; the build smoke test then runs the no-dependency fixture instead. |
| PHP floor | **8.1.** The code uses `never` and `array_is_list`, both 8.1. The existing doc-block already claims 8.1+. | Raising to 8.2/8.3 only widens available syntax; nothing in the design needs it. |
| Dev tooling | **phpstan + phpcs.** PSR-12 was chosen, so phpcs is what enforces it; phpstan at max catches the nullable-return and array-shape mistakes this code is prone to. | Drop phpcs, keep phpstan; the `lint` Make target and its CI step go away. |

## Architecture

Namespace `Phprun`. Five units plus one process seam. Every unit answers
"what does it do, how do you use it, what does it depend on" without reference
to the others' internals.

| Unit | Responsibility | Depends on |
|---|---|---|
| `Phprun\Manifest` | Extract the metadata block from script source, decode it, canonicalize it, compute the cache key | nothing — pure |
| `Phprun\Cache` | Resolve cache root from environment, map key to environment directory, clear the tree | an env array |
| `Phprun\Provisioner` | Ensure `vendor/autoload.php` exists for a manifest: lock, write `composer.json`, choose `install` vs `update` | `Cache`, `ProcessRunner` |
| `Phprun\Application` | Parse argv, dispatch flags, wire the above, assemble the final command, hand off | all of the above |
| `Phprun\Process\ProcessRunner` | Interface over the process boundary | — |

`ProcessRunner` has three methods:

```php
interface ProcessRunner
{
    /** Run to completion with stdout redirected to stderr. */
    public function run(array $command, string $cwd): int;

    /** Hand over this process; returns an exit code only if handoff is unavailable. */
    public function execute(array $command, array $env): int;

    /** Resolve an executable on PATH, or null. */
    public function locate(string $name): ?string;
}
```

Two implementations: `Phprun\Process\SystemProcessRunner` (`proc_open`,
`pcntl_exec`, `command -v`) and `Tests\Support\FakeProcessRunner`.

`Phprun\Cache` takes the environment as a constructor array rather than calling
`getenv()` directly. This is the seam that makes cache-root resolution testable
without mutating global process state between tests.

`Phprun\Manifest` stays pure by taking the PHP version as a parameter rather
than reading the `PHP_MAJOR_VERSION` constants: `cacheKey(string $phpVersion)`.
`Application` passes the running version. This is what lets a test assert that
two PHP minor versions yield different keys inside one process.

`Application` receives only the `ProcessRunner` and the environment array; it
constructs `Cache` and `Provisioner` itself. Tests steer it by setting
`PHPRUN_CACHE` in the injected environment.

### Error handling

Library code throws `Phprun\Exception\PhprunException`, which carries an exit
code. It never calls `exit()` or writes to stderr. This replaces the current
`fail()` function, whose `never` return type is what forces the present script
into a single procedural body.

`Application::run(array $argv): int` catches `PhprunException`, writes
`phprun: <message>` to stderr, and returns the code. `src/main.php` — the only
place in the codebase that terminates — calls `exit()` on that return value.

The single exception is process handoff: `pcntl_exec` replaces the process
image and legitimately does not return.

## Data flow

```
argv → Application::run()
        ├─ --clear-cache → Cache::clear() → 0
        ├─ --version     → print version  → 0
        └─ <script> [args...]
             ├─ resolve + read script source
             └─ Manifest::fromSource($source)
                  ├─ null (no block)
                  │    └─ [php, -f, script, --, ...args]
                  └─ Manifest
                       ├─ key = sha256(canonical_json | "php8.5")
                       ├─ Cache::environmentPath(key) → $ROOT/<key[0:16]>
                       └─ Provisioner::provision(manifest) → …/vendor/autoload.php
                            └─ [php, -d auto_prepend_file=…, -f, script, --, ...args]
        → ProcessRunner::execute($command, $env)
```

Cache-root resolution order is unchanged: `PHPRUN_CACHE`, else
`XDG_CACHE_HOME`, else `$HOME/.cache`, else `sys_get_temp_dir()/.cache`; then
`/phprun` appended.

Provisioning decisions are unchanged: skip Composer entirely when
`vendor/autoload.php` already exists and `PHPRUN_REFRESH` is unset; otherwise
`install` when a `composer.lock` exists and `PHPRUN_REFRESH` is unset, else
`update`. Concurrent invocations against the same environment serialize on an
exclusive `flock` of `<env>/.lock`.

## Behavior changes

Behavior is otherwise identical to the current script. Three bugs are fixed:

1. **Empty script files.** `file_get_contents($script) ?: fail("cannot read")`
   reports a read failure for a file that is legitimately empty, since `''` is
   falsy. Compare against `false` explicitly.

2. **`--clear-cache` shells out to `rm -rf`.** This makes cache clearing
   untestable without a subprocess and depends on `rm` semantics. Replace with
   a native recursive delete inside `Cache::clear()`.

3. **Environment passed to `pcntl_exec`.** The current code calls
   `putenv('PHPRUN_VENDOR_DIR=…')` and separately passes `getenv()` to
   `pcntl_exec`. This happens to work, but relies on ordering between a
   global mutation and a global read. `Application` will build the child
   environment as an explicit array and pass it to `ProcessRunner::execute()`.

Nothing else changes. Flags, exit codes, stderr messages, cache layout, and the
hash input all stay as they are — existing cache directories remain valid.

## Build

`build/build.php`, invoked via `make build` or `composer build`.

Each source file becomes a **braced namespace block** in the output. This
avoids hoisting and deduplicating `use` statements, which would otherwise
require parsing rather than a line transform. Verified working on PHP 8.5:
`declare(strict_types=1);` followed by repeated braced blocks — including two
blocks for the same namespace, each with its own `use` statements — plus a
final global `namespace { }`, all under a shebang, with the exit code
propagating correctly.

Output shape:

```php
#!/usr/bin/env php
<?php
declare(strict_types=1);

namespace Phprun\Exception { final class PhprunException … }
namespace Phprun\Process   { interface ProcessRunner … }
namespace Phprun\Process   { final class SystemProcessRunner … }
namespace Phprun           { final class Manifest … }
namespace Phprun           { final class Cache … }
namespace Phprun           { final class Provisioner … }
namespace Phprun           { final class Application … }
namespace                  { exit((new \Phprun\Application(…))->run($argv)); }
```

The per-file transform is three deletions and a wrap:

1. Strip the opening `<?php`.
2. Strip `declare(strict_types=1);` — emitted once, at the top of the bundle.
3. Replace `namespace X;` with `namespace X {`, reindent the remaining body one
   level, and append `}`.

Source files are listed in **explicit order** in the build script. Order
matters: `implements` and `extends` require the parent declared earlier in the
file, because there is no autoloader in the bundle. A glob would be fragile
here, so the list is written out and a missing or unlisted file is a build
error.

After writing, the build runs `php -l` on the output, smoke-tests
`bin/phprun --version`, and `chmod 0755`.

### Shared bootstrap

The bootstrap is written once, in `src/main.php`, in the global namespace:

```php
exit((new \Phprun\Application(new \Phprun\Process\SystemProcessRunner(), getenv()))->run($argv));
```

The build wraps it in `namespace { }` as the final block. For running from
source, a committed four-line `tools/phprun` requires `vendor/autoload.php` and
then `src/main.php`. There is exactly one copy of the bootstrap, so the
development entry point and the built binary cannot drift.

`src/main.php` sits inside `src/` but is never autoloaded — PSR-4 resolves by
class name, and this file declares none.

## Layout

```
composer.json
phpunit.xml.dist
phpstan.neon.dist
phpcs.xml.dist
Makefile
.gitignore
README.md
build/build.php
src/
  Application.php
  Cache.php
  Manifest.php
  Provisioner.php
  main.php
  Exception/PhprunException.php
  Process/ProcessRunner.php
  Process/SystemProcessRunner.php
tools/phprun                          # development entry point
tests/
  Unit/{Manifest,Cache,Provisioner,Application}Test.php
  Integration/BuiltBinaryTest.php
  Support/FakeProcessRunner.php
  fixtures/
bin/                                  # gitignored build output
```

`.gitignore` covers `/bin/`, `/vendor/`, `/.phpunit.cache/`, and
`/.phpstan.cache/`.

## Testing

`phpunit.xml.dist` excludes the `integration` group by default, so the default
run is pure unit: offline, no Composer, milliseconds. Integration runs
explicitly via `--group integration`.

`FakeProcessRunner` records every invocation and returns scripted exit codes.
For provisioning tests it is configured with a callback that creates
`vendor/autoload.php` in the working directory, simulating a successful
Composer run. Filesystem operations are real, against temporary directories —
the fake covers the process boundary only, which is where the slowness and the
network live.

### Coverage

**`ManifestTest`**
- source with no block returns null
- block extracted between `// /// composer` and `// ///`
- both `//` and `// ` comment prefixes stripped
- non-comment line inside the block raises
- block opened but never closed raises
- invalid JSON raises, with the JSON error in the message
- JSON that is not an object raises
- semantically identical blocks with reordered keys produce the same key
- nested object key order does not affect the key
- a different PHP minor version produces a different key

**`CacheTest`**
- `PHPRUN_CACHE` takes precedence over everything
- `XDG_CACHE_HOME` used when `PHPRUN_CACHE` is unset
- `$HOME/.cache` fallback
- `sys_get_temp_dir()` fallback when `HOME` is unset
- environment path is the first 16 hex characters of the key
- `clear()` removes the tree, including nested directories
- `clear()` on a nonexistent root is not an error

**`ProvisionerTest`** — fake Composer, real temporary directories
- `vendor/autoload.php` already present: Composer is never invoked
- fresh environment: runs `update`
- `composer.lock` present: runs `install`
- `PHPRUN_REFRESH` set: runs `update` even with a lock present
- `PHPRUN_REFRESH` set: rewrites `composer.json` even when autoload exists
- `composer.json` written pretty-printed with unescaped slashes
- Composer exits non-zero: raises, propagating that exit code
- Composer exits zero but no autoload appears: raises
- `composer` absent from `PATH`: raises

**`ApplicationTest`** — fake runner, temporary cache root
- `--clear-cache` clears and returns 0 without touching the runner
- `--version` prints and returns 0
- no arguments: usage error
- nonexistent script path: error naming the path
- empty script file is read successfully, not reported as unreadable
- script without a block: command is `[php, -f, script, --]`
- script with a block: command includes `-d auto_prepend_file=<env>/vendor/autoload.php`
- trailing arguments are passed through after `--`
- `PHPRUN_VENDOR_DIR` is present in the environment handed to `execute()`

**`BuiltBinaryTest`** — runs the real built binary
- builds `bin/phprun`, asserts `php -l` clean
- runs a fixture with no metadata block: no network needed, asserts stdout and
  exit code
- runs a fixture declaring a real dependency: `@group integration`, needs
  network and real Composer
- asserts a script's own non-zero exit code propagates through the handoff

## Tooling

Makefile targets:

| Target | Action |
|---|---|
| `build` | `php build/build.php` → `bin/phprun` |
| `test` | unit suite |
| `test-all` | unit + integration |
| `lint` | phpcs, PSR-12 |
| `stan` | phpstan at max |
| `install` | copy `bin/phprun` to `$(PREFIX)/bin`, `PREFIX ?= $$HOME` |
| `clean` | remove `bin/`, caches |

Dev dependencies: `phpunit/phpunit`, `phpstan/phpstan`,
`squizlabs/php_codesniffer`.

CI (GitHub Actions): matrix over PHP 8.1 through 8.5 running `lint`, `stan`,
and the unit suite; integration on the newest version only, where network is
acceptable.

## Open risks

- **`pcntl` availability.** `pcntl_exec` is absent on many PHP builds,
  including most Windows and some hardened Linux packages. The current script
  already falls back to `proc_open` passthrough, and that path is preserved.
  `BuiltBinaryTest` exercises whichever path the test machine provides; the
  other is covered only by `ApplicationTest` through the fake.

- **Composer output ordering.** Composer writes progress to stdout, which
  `run()` redirects to stderr so script stdout stays clean. Preserved as-is,
  but it means Composer failures interleave with the script's own stderr.
