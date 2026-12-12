# Contributing

The design is documented in the code, from the top down: a file's comments
assume you have read those of the files it builds on. This file is only a map.

## Where things are


```
compiler/            the compiler, WebAssembly -> PHP (Rust): start at src/lib.rs
  src/module/        the module: parsing, types, the emitted class
  src/func/          function bodies; src/func/ops/ has one file per instruction family
  src/wast/          .wast scripts, for the tests
lib/                 the runtime, all that compiled classes need: start at Runtime/CompiledModule.php
  Runtime/           linking, values, traps, math per target (Math/), threads (Threads/)
  Wasi/              WASI preview1: start at Wasi.php; the sandbox is Fd/Walk.php
src/                 the library: start at UnWasm.php
  Engine/            running modules: Engine.php, one engine per runtime
  Compiler/          the compiler builds PHP can call: Compiler.php
  Console/           bin/unwasm
tests/               PHPUnit suites (phpunit.xml.dist); Wast/ runs .wast scripts
var/                 generated and downloaded files (see .gitignore)
```

`composer docs` opens the compiler's documentation, private items included.

## Checks and tests

- `composer fix` formats PHP and Rust; `composer lint` runs every static
  check, `composer check` also builds and runs every test. `composer list`
  describes the other scripts.
- The tests build the native compiler and the driver of the engines'
  processes themselves. The self-hosted compiler is built with `composer
  build:selfhost` (its tests are skipped without it); rebuild it after
  changing anything in `compiler/`, comments included, as its version covers
  every source file.
- The testsuites are git submodules: `tests/checkout-suites.sh` checks out the
  files the tests read (the whole repositories are hundreds of MB). Tests whose
  suite is missing are skipped.
- 32-bit PHP: the native compiler cannot run in the container, so run the
  Int32 tests on the host first, as the `php-32bit` job of
  `.github/workflows/ci.yml` does; `composer test:32bit` then runs the suites
  in an `i386/php` container, which finds what the host compiled in
  `var/tests/`.

## Releases

The package needs builds that git ignores (the self-hosted compiler and the
driver of the engines' processes), so a branch installed with Composer has no
compiler. A release adds them in a commit off main, which only its tag points to:
set the version in `compiler/Cargo.toml` on main, then run the Release workflow
(`.github/workflows/release.yml`). It pushes the tag, which Packagist picks up,
and attaches the WASI build of the compiler to the GitHub release.

## Environment variables

| Variable | |
|---|---|
| `UNWASM_COMPILER` | the native compiler to use, also in the tests |
| `UNWASM_WASMTIME` | the Wasmtime binary to use |
| `UNWASM_NODE` | the Node.js binary to use |
| `UNWASM_TESTS_WASMTIME_VERSION` | the Wasmtime release the tests install (default: the latest) |

## Code style

PHP follows [PER-CS 3.0](https://www.php-fig.org/per/coding-style/) with the
Symfony rules on top, and passes PHPStan at level max with its strict rules.
Rust passes Clippy's pedantic lints. Modules stay a few hundred lines.

Libraries are preferred over hand-written code, except where every detail
matters: on the hot path (the runtime's math) and in the WASI sandbox (path
resolution that follows symlinks itself). The runtime (`lib/`) depends on
nothing but `psr/clock`, as it is all that precompiled classes need.

Comments describe intent, reasoning and easy-to-miss edge cases, in
docblocks and rustdoc, and refer to other code with `{@see}` and intra-doc
links. They do not repeat what the code or a parent's comments already say.
