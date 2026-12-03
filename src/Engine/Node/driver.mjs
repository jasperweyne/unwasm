/*
 * Copyright 2021-2026 Jasper Weyne
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

// The Node.js side of UnWasm's Node engine (see Node.php): node driver.mjs MODE
// MODULE [ARGS...], with modules as binary files.
//
// - validate: compiles the module; a message on stderr and status 1 when it
//   does not compile.
// - run: runs a WASI command module with config {args, env, preopens, abort},
//   ending with the exit status of the Engine contract (see Engine.php).
// - instance MODULE THUNKS DRIVER CONFIG: links the module (with WASI as config
//   {args, env, preopens} gives it), the thunks module and the driver of
//   PipeModuleInstance (see PipeModuleInstance.php) and runs the driver, which
//   serves the requests of NodeModuleInstance. The module's proc_exit ends the
//   process with its exit status.

import { openSync, readFileSync, writeSync } from 'node:fs';
import { devNull } from 'node:os';
import { WASI } from 'node:wasi';

const [mode, file, ...rest] = process.argv.slice(2);
// run: the config; instance: the thunks module, the driver and the config
const options = mode === 'run' ? JSON.parse(rest[0]) : mode === 'instance' ? JSON.parse(rest[2]) : {};
const [thunksFile, driverFile] = rest;

/**
 * Writes a message to stderr (fd 2 stays blocking: the script never opens
 * process.stderr as a stream).
 */
function report(message) {
    writeSync(2, `unwasm: ${message}\n`);
}

/**
 * The message of a trap, or an uncaught wasm exception, that a module threw;
 * null for another error.
 */
function trapMessage(error) {
    if (error instanceof WebAssembly.Exception) {
        return 'uncaught exception';
    }
    if (error instanceof RangeError && /call stack/i.test(error.message)) {
        return 'call stack exhausted';
    }
    return error instanceof WebAssembly.RuntimeError ? error.message : null;
}

/**
 * The imports of a module from the given import object; throws the message
 * for one that is not there (as Wasmtime does, where V8 gives a TypeError).
 */
function checkImports(module, imports) {
    for (const { module: name, name: field } of WebAssembly.Module.imports(module)) {
        if (!(name in imports) || !(field in imports[name])) {
            throw new WebAssembly.LinkError(`unknown import: \`${name}::${field}\` has not been defined`);
        }
    }
    return imports;
}

function compile(path = file) {
    return new WebAssembly.Module(readFileSync(path));
}

function validate() {
    try {
        compile();
    } catch (e) {
        writeSync(2, `${e.message}\n`);
        process.exitCode = 1;
    }
}

function run() {
    const wasi = new WASI({
        version: 'preview1',
        args: options.args,
        env: options.env,
        preopens: options.preopens,
        returnOnExit: true,
    });
    const module = compile();
    let instance;
    try {
        instance = new WebAssembly.Instance(module, checkImports(module, wasi.getImportObject()));
    } catch (e) {
        if (e instanceof WebAssembly.LinkError || e instanceof TypeError) {
            report(`cannot instantiate the module: ${e.message}`);
            process.exitCode = 1;
            return;
        }
        // a trap in the start function
        report(`wasm trap: ${trapMessage(e) ?? e}`);
        process.exitCode = options.abort;
        return;
    }
    let status;
    try {
        status = wasi.start(instance);
    } catch (e) {
        report(`wasm trap: ${trapMessage(e) ?? e}`);
        process.exitCode = options.abort;
        return;
    }
    if (status >>> 0 > 125) {
        report(`invalid exit status ${status >>> 0}: WASI exit statuses are 0-125`);
        process.exitCode = 1;
        return;
    }
    process.exitCode = status;
}

function instance() {
    // the module, with WASI if it imports it but without the standard streams:
    // they carry the requests. Its proc_exit exits the process.
    const libWasi = new WASI({
        version: 'preview1',
        args: options.args,
        env: options.env,
        preopens: options.preopens,
        stdin: openSync(devNull, 'r'),
        stdout: 2,
        returnOnExit: false,
    });
    const libModule = compile(file);
    const lib = new WebAssembly.Instance(libModule, checkImports(libModule, libWasi.getImportObject()));
    if (WebAssembly.Module.imports(libModule).some((i) => i.module === 'wasi_snapshot_preview1')) {
        libWasi.initialize(lib);
    } else if (typeof lib.exports._initialize === 'function') {
        lib.exports._initialize();
    }
    // linked as Wasmtime's --preload links them
    const thunks = new WebAssembly.Instance(compile(thunksFile), { lib: lib.exports });
    const wasi = new WASI({ version: 'preview1', args: ['driver'], env: {}, returnOnExit: true });
    const driver = new WebAssembly.Instance(compile(driverFile), { ...wasi.getImportObject(), thunks: thunks.exports });
    wasi.start(driver);
}

try {
    ({ validate, run, instance })[mode]();
} catch (e) {
    // a trap ends the instance (instance), as in Wasmtime; anything else is a
    // failure of the driver
    const trap = trapMessage(e);
    report(trap !== null ? `wasm trap: ${trap}` : (e?.message ?? String(e)));
    process.exitCode = mode === 'run' ? 1 : 2;
}
