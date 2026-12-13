# UnWasm
Do you want to code in C++ while getting absolutely zero performance gain? Do
you want to code your next Wordpress plugin in Rust? Or do you want to run other
programming languages on your shared PHP hosting provider? Welcome to UnWasm!

UnWasm runs WebAssembly in the fastest way your environment allows. It uses 
Node.js if available, downloads [Wasmtime](https://wasmtime.dev) if possible, or
converts webassembly to plain PHP code and runs it without any extensions or
binaries if necessary: slower by orders of magnitude, but it runs anywhere PHP
does. It can be used for both standalone WebAssembly applications, as well as
modules that are used as libraries by your PHP code.

> [!NOTE]
> UnWasm is still very experimental. Use it in production at your own risk!

## Features

* **Full WebAssembly compliancy.** It implements the full
  [WebAssembly 3.0](https://webassembly.github.io/spec/core/) core specification.
  Every script of the official 3.0 testsuite passes, including SIMD, typed
  function references, tail calls, exception handling, garbage collection,
  memory64 and relaxed SIMD. Modules can be given in the binary (`.wasm`) or
  text (`.wat`) format; `.wast` scripts are used for testing. 
* **Any PHP >= 8.2, no extensions.** The default target needs 64-bit PHP; the
  portable `int32` target runs on 32-bit PHP as well, with exact 64-bit
  integer semantics.
* **Exact by default.** Integers wrap and floats round as WebAssembly
  requires; precision settings trade exactness for speed where you want.
* **AOT or JIT.** Compile WebAssembly modules to PHP ahead of time with
  `bin/unwasm`, or let UnWasm compile modules only when needed. Compiled classes
  need only the runtime (`lib/`), which has no dependencies on anything but
  `psr/clock`.
* **WASI preview1** for programs built against it. It sandboxes the module to
  its preopened directories, can cap descriptors and file sizes, and can serve
  connections on listening sockets you give it.
* **Threads.** The [threads proposal](https://github.com/WebAssembly/threads)
  (shared memories and atomic instructions) passes its testsuite, and WASI
  programs can spawn threads (wasi-threads, as `wasm32-wasip1-threads`
  toolchains build them). In PHP, threads are Fibers that take turns: they make
  progress, but not in parallel.

## Examples

Run JavaScript with [QuickJS](https://github.com/quickjs-ng/quickjs):

```bash
vendor/bin/unwasm run https://github.com/quickjs-ng/quickjs/releases/download/v0.18.0/qjs-wasi.wasm -e 'console.log([2, 3, 7].reduce((a, b) => a * b))'
```

Run Python with the [WebAssembly Language Runtimes](https://github.com/vmware-labs/webassembly-language-runtimes)
build of CPython, which has the standard library built in:

```bash
vendor/bin/unwasm run https://github.com/vmware-labs/webassembly-language-runtimes/releases/download/python%2F3.12.0%2B20231211-040d5a6/python-3.12.0.wasm -c 'import sys, json; print(json.dumps({"python": sys.version.split()[0], "platform": sys.platform}))'
```

Run Ruby (from the same project):

```bash
vendor/bin/unwasm run https://github.com/vmware-labs/webassembly-language-runtimes/releases/download/ruby%2F3.2.2%2B20230714-11be424/ruby-3.2.2.wasm -e 'puts "Hello from Ruby #{RUBY_VERSION}"'
```

Run PHP, sandboxed in WebAssembly:

```bash
echo '<?php echo "Hello from PHP ", PHP_VERSION, "\n";' | vendor/bin/unwasm run https://github.com/vmware-labs/webassembly-language-runtimes/releases/download/php%2F8.2.6%2B20230714-11be424/php-cgi-8.2.6-slim.wasm -q
```

Capture a frame from a video with [FFmpeg](https://github.com/yamt/FFmpeg-WASI):

```bash
# Make sure a file `video.mp4` is present in the current directory
vendor/bin/unwasm run --dir .::/w https://github.com/yamt/FFmpeg-WASI/releases/download/yamt-20230403/ffmpeg.wasm -ss 5 -i /w/video.mp4 -frames:v 1 /w/shot.png
```

More examples? Create a PR to add them here!

## Get started

```bash
composer require jasperweyne/unwasm
```

### Run a WASI application from the command line

```bash
vendor/bin/unwasm run --dir data::/data app.wasm --verbose
```

This runs `app.wasm` (or `app.wat`) in the fastest engine available: Node.js
when it is installed, else Wasmtime (downloaded into the workspace on first
use, unless you pass `--no-download`), else compiled to PHP. Arguments after
the module go to the application. `--dir HOST::GUEST` gives it a directory,
`--env NAME=VALUE` an environment variable; it gets nothing else from the host.
Node.js's WASI is no sandbox: for modules you do not trust, pick the engines
that are one with `--engine wasmtime,php`. Where modules run compiled to PHP,
`vendor/bin/unwasm compile app.wasm` compiles them ahead of time, so the first
run does not wait for the compiler. It takes the fastest compiler it finds: a
native `unwasm` binary (on the PATH or named by `UNWASM_COMPILER`), else the
compiler's wasm build in Wasmtime or Node.js, else PHP. Without PHP, the
`unwasm-<version>.wasm` of the
[releases](https://github.com/jasperweyne/unwasm/releases) is the same command
line in Wasmtime:

```bash
wasmtime run --dir . unwasm-0.1.0.wasm compile app.wasm -o app
```

The same from PHP:

```php
use UnWasm\UnWasm;

$http = new Symfony\Component\HttpClient\Psr18Client(); // to download Wasmtime (PSR-18)
$unwasm = new UnWasm(UnWasm::SANDBOXED, client: $http, requests: $http);
$app = $unwasm->runFile('app.wasm', args: ['--verbose'], preopens: ['/data' => __DIR__ . '/data'], stdout: STDOUT, stderr: STDERR);
$status = $app->exitCode();
```

A module that exports `_start` is a command: it runs to its end, and what
comes back has its exit status but takes no calls. Engines keep what they
make (Wasmtime, compiled modules) in a workspace: `unwasm-<uid>` in the
system's temporary directory by default, else `var/work-<uid>` in the
package (for shared hosting, which often keeps PHP out of the temporary
directory), or pass `workspace: new \UnWasm\Workspace('/var/cache/unwasm')`.

Modules compiled to PHP run several times faster with OPcache, which PHP
leaves off for the command line by default (`opcache.enable_cli`). Where PHP
has OPcache, `unwasm` restarts itself with it on, and keeps what OPcache
optimized in the workspace (`opcache/`), so later runs skip that work. The
restarted PHP reads the same ini files, but not options given with `-d`;
`UNWASM_NO_RESTART=1` turns the restart off. Where PHP code runs modules, as
under PHP-FPM, enable OPcache in PHP's configuration.

### Use a module as a library

A module without `_start` is instantiated instead, in the fastest engine
available, for PHP to call its exported functions and work in its memory:

```php
use UnWasm\UnWasm;

$lib = (new UnWasm())->runFile('lib.wasm');

[$sum] = $lib->call('add', 2, 3);
$lib->write(0, 'hello');
$bytes = $lib->read(0, 5);
```

The `ModuleInstance` is the same whatever runs it. Node.js and Wasmtime run
it in a separate process, which calls only the exported functions whose
parameters and results are `i32`, `i64`, `f32` or `f64`, as the module says,
and gives the module no standard streams: they carry the calls. A module in
the text format says nothing PHP reads: declare its functions, as name =>
parameter types and result types (`['add' => [['i32', 'i32'], ['i32']]]`,
the second argument of `runFile()`). For an instance
with streams, pass the `php` engine. The module may import WASI (with the
`args`, `env` and `preopens` you give); a `proc_exit` ends the call with a
`UnWasm\Wasi\ProcExit`. For a module that imports PHP functions, compile it to
PHP and give it a `Linker` (see below): `(new \UnWasm\Engine\PhpEngine())->link($wasm, $linker)`
compiles it the first time it sees it and keeps the class in the workspace.

### Precompile a module and ship only the runtime

Compile the module to a PHP class once, while building your application:

```bash
vendor/bin/unwasm compile lib.wasm --class 'App\Wasm\Lib' -o src/Wasm
```

This writes the class to `src/Wasm/Lib.php`, and its functions to chunk
classes of a file each (`LibChunk0.php`, ...), which load when one of their
functions is first called, so a run loads only the code it uses: autoload
them as PSR-4. The class needs only the runtime (`lib/`): no compiler, engines
or processes at runtime. Instantiate it with a `Linker`, which provides its
imports:

```php
use App\Wasm\Lib;
use UnWasm\Runtime\Extern\FuncRef;
use UnWasm\Runtime\Linker;

$linker = new Linker();
$linker->define('env', 'log', FuncRef::host('i:', function (int $value): void {
    echo "the module logged $value\n";
}));

$lib = $linker->instantiate(Lib::class);
$sum = $lib->invoke('add', 2, 3);
```

A host function's type lists its parameters and results, one character each
(`i` i32, `I` i64, `f` f32, `F` f64): `'ii:i'` takes two i32s and returns one.
A precompiled WASI application runs with the runtime's WASI:

```php
use UnWasm\Wasi\Wasi;

$wasi = new Wasi(args: ['app', '--verbose'], preopens: ['/data' => __DIR__ . '/data'], stdout: STDOUT, stderr: STDERR);
$linker = new Linker();
$linker->register(Wasi::MODULE, $wasi);
$status = $wasi->start($linker->instantiate(App\Wasm\App::class));
```

An application that spawns threads (it imports `wasi` `thread-spawn`) also
needs `\UnWasm\Wasi\WasiThreads::provide($linker, App\Wasm\App::class);`
before it is instantiated: it creates the shared memory the module imports, and
starts each thread as a new instance of the class.

Classes compiled for the default `int64` target need 64-bit PHP; compile with
`--target int32` for code that runs on 32-bit PHP as well.

## Known caveats
* Deep recursion traps ("call stack exhausted") before the stack could take more
  than three quarters of `memory_limit` (or 1 GiB when unlimited), as PHP's own
  stack overflow cannot be caught. Frames count at their size without OPcache,
  so the stack may get less than that.
* Transpiled code is slower than native WebAssembly by orders of magnitude.
* The `php` engine compiles with the fastest compiler there is. Where that is
  the compiler compiled to PHP, it takes about 100 MB, and more for large
  modules (about 200 MB for a 2 MB module): raise `memory_limit` for those, or
  compile the modules ahead of time with `unwasm compile` where a faster one
  runs. Large modules also take minutes to compile in PHP, longer than a web
  request may run: compile them ahead of time.
* A module gets only the standard streams you pass (`unwasm run` passes the
  process's): without them, it has no stdin and its output is discarded.
* Threads in PHP take turns: one runs until it waits (`memory.atomic.wait`, as
  locks do, or `sched_yield`) or has made many atomic accesses in a row, as a
  thread spinning on a flag does. Work between them holds up the other threads,
  and so does a blocking WASI call, such as a sleep or a read. Where every
  thread waits without a timeout, the module traps ("deadlock") rather than
  hanging.

## License
UnWasm is licensed under the Apache License, Version 2.0. Please refer to the
[LICENSE](LICENSE) file for more information.

## Contribute
Contributions are most welcome! Make sure your code follows the
[PER-CS 3.0](https://www.php-fig.org/per/coding-style/) code style with the
Symfony rules on top, please review these before opening a pull request. You can (partially) automate this by running the
`composer fix`.

See [CONTRIBUTING.md](CONTRIBUTING.md) for where things are and how to run
the checks and tests.

This project is licensed under the Apache license version 2.0. Therefore, your
contributions shall be under the Apache license version 2.0 unless explicitly
stated otherwise. For more information, refer to the [LICENSE](LICENSE).
