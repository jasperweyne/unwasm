# UnWasm runtime

The runtime of WebAssembly modules compiled to PHP by
[UnWasm](https://github.com/jasperweyne/unwasm), and WASI preview1 for them.
A project that compiles its modules ahead of time needs only this package at
runtime: PHP 8.2 or newer and `psr/clock`, no extensions.

```bash
composer require jasperweyne/unwasm-runtime
```

Compile a module with UnWasm (`unwasm compile lib.wasm --class 'App\Wasm\Lib'
-o src/Wasm/Lib.php`), then instantiate the class with a `Linker`:

```php
use UnWasm\Runtime\Linker;

$lib = (new Linker())->instantiate(App\Wasm\Lib::class);
$sum = $lib->invoke('add', 2, 3);
```

See UnWasm's README for imports and WASI programs. `jasperweyne/unwasm`
contains this package (it replaces it), so do not require both.

## Layout

- `Runtime/` (`UnWasm\Runtime`): linking, instantiation and what generated
  code calls; start at `Runtime/CompiledModule.php`, the contract between
  generated classes and the runtime.
- `Wasi/` (`UnWasm\Wasi`): WASI preview1, sandboxed to the preopened
  directories; start at `Wasi/Wasi.php`.

This package is developed in the UnWasm repository; see its
CONTRIBUTING.md.
