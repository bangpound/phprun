# phprun

Run standalone PHP scripts that declare their own Composer dependencies.

```php
#!/usr/bin/env phprun
<?php

// /// composer
// {
//   "require": { "nesbot/carbon": "^3.8" }
// }
// ///

echo Carbon\Carbon::parse('next friday')->diffForHumans(), "\n";
```

```console
$ chmod +x when.php && ./when.php
phprun: resolving dependencies…
4 days from now
```

## How it works

The metadata block is literal `composer.json`, so anything Composer
understands works: `require`, `repositories`, `autoload`,
`minimum-stability`, `config`, and a `php` constraint that Composer will
enforce for you.

Environments are content-addressed by the hash of the block plus the PHP minor
version, so identical blocks share one vendor tree and different blocks never
collide. Reordering keys in the block does not invalidate the cache; reordering
a JSON array does, because order is meaningful to Composer.

A script with no metadata block is handed straight to PHP untouched.

All of phprun's own output goes to stderr. Stdout belongs to your script.

## Requirements

PHP 8.1 or newer, and `composer` (or `composer.phar`) on `PATH`.

## Install

```console
$ git clone https://github.com/bangpound/phprun && cd phprun
$ composer install
$ make install            # copies bin/phprun to ~/bin
$ make install PREFIX=/usr/local
```

`bin/phprun` is a single dependency-free PHP file. Once built, it can be copied
anywhere on its own.

## Environment variables

| Variable | Effect |
|---|---|
| `PHPRUN_CACHE` | Cache root. Overrides `XDG_CACHE_HOME` and `HOME`. |
| `XDG_CACHE_HOME` | Cache root base; `$XDG_CACHE_HOME/phprun` is used. |
| `PHPRUN_REFRESH` | Re-resolve dependencies even when a vendor tree exists. |
| `PHPRUN_VENDOR_DIR` | Set *by* phprun for the script: the vendor directory in use. |

## Flags

| Flag | Effect |
|---|---|
| `--clear-cache` | Remove every cached environment. |
| `--version` | Print the version. |

## Development

```console
$ make check              # lint + static analysis + unit tests
$ make test               # unit tests only
$ make test-all           # adds the network-dependent tests
$ make build              # regenerate bin/phprun
```

Source lives in `src/`; `bin/phprun` is generated and gitignored. The build
wraps each source file in a braced `namespace X { }` block and concatenates
them, so the shipped file needs no autoloader. `build/build.php` fails if a
file under `src/` is missing from its ordered source list.

`tools/phprun` runs the same code straight from `src/` via the Composer
autoloader, without a build.

The default test run excludes the `integration` group, which is where the
tests that reach the network live. Everything else — including the tests that
spawn the built binary — runs offline.
