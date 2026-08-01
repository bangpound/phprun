# CLAUDE.md

`phprun` runs standalone PHP scripts that declare their own Composer
dependencies in an inline `// /// composer` metadata block. Source lives in
`src/`; `build/build.php` concatenates it into a single dependency-free
executable at `bin/phprun` (gitignored).

See `README.md` for user-facing docs and
`docs/superpowers/specs/2026-08-01-phprun-design.md` for design rationale.

## Commands

```bash
make check      # lint + static analysis + default test suite
make test       # default suite only (offline)
make test-all   # adds the network-dependent tests
make build      # regenerate bin/phprun
make install    # copy bin/phprun to $(PREFIX)/bin, PREFIX ?= $HOME
./tools/phprun  # run from source via the Composer autoloader, no build
```

## Hazards

These are the things that have actually gone wrong here. Most are invisible
from reading the code.

### Never run a build concurrently with the test suite

`tests/Integration/BuildTest.php` builds the real `bin/phprun`, and the
drift-guard test builds against a temp copy of `src/`. Running `make build`
in parallel with the suite races it. Run commands **sequentially** — not as
parallel tool calls. This has already killed one developer's `watch phpunit`
loop.

### Check exit codes, not the summary line

`phpunit.xml.dist` sets `failOnWarning="true"`. PHPUnit prints
**"OK, but there were issues!"** and still exits 1. Reading the summary
instead of `$?` has produced a false "all tests pass" report here. Always:

```bash
vendor/bin/phpunit; echo "exit=$?"
```

### Adding a class to `src/` requires editing `build/build.php`

The bundle has no autoloader, so `SOURCES` is an explicit, dependency-ordered
list — a class must appear after anything it `implements` or `extends`. A file
under `src/` that is missing from the list would silently vanish from the
shipped binary, so the build has an inventory guard that fails loudly instead.
Add new files to `SOURCES` in the right position.

### `src/main.php` must never declare a namespace

The build keys off its absence to emit the final global `namespace { }` block
holding the bootstrap. Adding a namespace there puts the bootstrap in the wrong
namespace and the binary stops working. A guard aborts the build if any *other*
source file lacks a namespace.

### Tests that spawn the binary must set `PHPRUN_CACHE`

Every subprocess invocation goes through a helper that points `PHPRUN_CACHE` at
a temp directory. A test that shells out without it would use the developer's
real `~/.cache/phprun` — and `testClearCacheReportsTheRootItCleared` would
**delete it**.

### Do not "fix" the `{}` / `[]` hash collision in `Manifest`

`{"require":{}}` and `{"require":[]}` produce the same cache key. That is
deliberate and pinned by `testEmptyObjectAndEmptyListHashAsTheOriginalScriptDid`.
The hash must stay byte-compatible with the original `~/bin/phprun`, which
decoded associatively and could not tell them apart. Changing it invalidates
every existing cached environment.

This is why `Manifest` holds two representations of one decode: `$data`
(associative) for hashing, `$shape` (`stdClass`) for serialization, so `{}`
still round-trips faithfully into `composer.json` at any depth.

### stdout belongs to the script

All phprun output goes to **stderr**, including `--version`. `run()` redirects
Composer's stdout to stderr for the same reason. Two one-token changes break
this while leaving every other test green, so it is pinned by
`BuiltBinaryTest::testVersionGoesToStderrLeavingStdoutEmpty` and
`SystemProcessRunnerTest::testRunRedirectsTheCommandsStdoutToOurStderr`. Do not
weaken either.

Note that a test asserting Composer's *chatter* stays off stdout does **not**
catch the `run()` regression — Composer writes that to its own stderr
regardless of descriptor wiring. Test the descriptor mapping directly.

### Behavior parity with the original script

Behavior matches `~/bin/phprun` except three deliberate fixes: empty-file reads
(`=== false`, not falsy), native recursive delete instead of `rm -rf`, and an
explicit child environment instead of `putenv`/`getenv`. Anything else that
differs is a bug, including apparent improvements — a blank line inside a
metadata block must still raise.

## Architecture

Five units plus a process seam. Each seam exists to buy a specific test:

| File | Responsibility |
|---|---|
| `src/Manifest.php` | Extract/decode/canonicalize the block, compute the cache key. Pure — takes the PHP version as a parameter rather than reading constants. |
| `src/Cache.php` | Cache root, environment paths, recursive clear. Takes the environment as a constructor array, never `getenv()`. |
| `src/Provisioner.php` | Lock, write `composer.json`, choose `install` vs `update`, run Composer. |
| `src/Application.php` | argv dispatch, wiring, command assembly, process handover. |
| `src/Process/ProcessRunner.php` | Interface over the process table; `SystemProcessRunner` is real, `tests/Support/FakeProcessRunner` records. |

`ProcessRunner` is what makes the suite offline and fast — no test runs real
Composer except the two in the `integration` group.

## Conventions

- **PHP 8.1** floor, **PSR-12**, phpstan at level `max` over `src/` and `build/`
- Library code never calls `exit()` or writes to `STDERR` directly. It throws
  `PhprunException` or writes to an injected stream. `src/main.php` is the only
  `exit()`.
- Check the result of every I/O call and throw on failure. This codebase has
  had three bugs where a failure reported success.
- `phpunit.xml.dist` excludes the **group** `integration`, not the directory.
  Tests in `tests/Integration/` without that attribute run by default — only
  network-dependent ones are opted out.

## Verifying a change

`make check` is necessary but not sufficient — every bug found in this project
was in code that passed its tests. For anything touching provisioning, the
build, or stream handling, also run the binary end to end:

```bash
make build
PHPRUN_CACHE=$(mktemp -d) ./bin/phprun some-script.php
```

To confirm a new test actually guards something, inject the regression it
targets, watch it fail, then revert. A test that passes under its own
regression is worse than no test.
