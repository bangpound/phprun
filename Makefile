PREFIX ?= $(HOME)

.PHONY: all build test test-all lint stan check install clean

all: build

build:
	php build/build.php

test:
	vendor/bin/phpunit

# The default phpunit run excludes the `integration` group; --group re-includes
# it, so the network-dependent tests need their own invocation.
test-all:
	vendor/bin/phpunit
	vendor/bin/phpunit --group integration

lint:
	vendor/bin/phpcs

stan:
	vendor/bin/phpstan analyse

check: lint stan test

install: build
	install -d $(PREFIX)/bin
	install -m 0755 bin/phprun $(PREFIX)/bin/phprun

clean:
	rm -rf bin .phpunit.cache .phpstan.cache
