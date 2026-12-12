/*
 * Copyright 2026 Jasper Weyne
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

//! The unwasm compiler: WebAssembly 3.0 (binary or text) to PHP.
//!
//! [`compile`] turns a module into a PHP file declaring one class, which needs
//! only the PHP runtime (`lib/`, `UnWasm\Runtime`): see its `CompiledModule`
//! for the contract between the two, including how values are represented. With
//! the `wast` feature (on by default), [`wast::compile_wast`] turns a `.wast`
//! script into a script plan for the PHP `UnWasm\Tests\Wast\Runner`.
//!
//! Generated code must run on any PHP 8.2 or newer: it uses the `Core`,
//! `standard` and `SPL` extensions only, assumes nothing about the integer
//! width (the [`Target`] says what it needs) and never uses `goto`.
//!
//! # Pipeline
//!
//! 1. Text is converted to binary first, so everything after has one input.
//! 2. Validation (against 3.0, which includes every earlier version) yields the
//!    module's types; generated code may assume the module is valid.
//! 3. Each function body is lowered in one pass over a symbolic operand stack
//!    ([`func`]), folding constants, dropping dead code and lowering deep block
//!    nesting to dispatch regions on the way.
//! 4. The class is emitted for the chosen [`Target`] and [`Precision`]
//!    ([`module`]). A different setting is a different class.
//!
//! # Self-hosting
//!
//! The crate also builds for wasm32 (`composer build:wasm`): as a library with
//! the C-like ABI of the `abi` module, and as the `unwasm` binary for WASI.
//! `composer build:selfhost` compiles both to PHP with the native compiler, so
//! PHP can compile modules without a native binary. Argument handling lives in
//! [`cli`], so every build gives the same output for the same request.

#[cfg(target_arch = "wasm32")]
pub mod abi;
pub mod cli;
mod error;
mod func;
mod module;
mod options;
mod php;
#[cfg(feature = "wast")]
pub mod wast;

pub use error::Error;
pub use options::{Options, Precision, Target};

/// Version of the generated code's contract with the PHP runtime, recorded in
/// every class as `CODE_VERSION`. Raise it when generated code needs a runtime
/// change that older classes do not fit (and the runtime's
/// `CompiledModule::MAX_CODE_VERSION` with it).
pub const CODE_VERSION: u32 = 1;

/// A generated file: its path, relative to where the output goes, and its
/// contents.
#[derive(Debug)]
pub struct OutputFile {
    /// `{Class}.php`, or `{Class}Chunk{k}.php` for a chunk.
    pub path: String,
    /// The PHP source.
    pub contents: String,
}

/// Compiles a module (binary `.wasm` or text `.wat`) to the PHP files declaring
/// the class `fqcn`, in `{Class}.php`, and its chunk classes `{fqcn}Chunk{k}`,
/// each in `{Class}Chunk{k}.php` (the PSR-4 layout): the class loads a chunk
/// when one of its functions is first called.
///
/// # Errors
///
/// Returns an error when the class name is not a valid PHP class name, the
/// input is malformed or invalid, or it uses a feature the compiler does not
/// support yet.
pub fn compile(input: &[u8], fqcn: &str, options: &Options) -> Result<Vec<OutputFile>, Error> {
    let (namespace, name) = split_class_name(fqcn)?;
    // `wat::parse_bytes` passes binary modules through unchanged.
    let binary = wat::parse_bytes(input).map_err(|e| Error::Malformed(e.to_string()))?;
    let classes = compile_class(&binary, name, options)?;

    let uses = module::use_statements(options.target);
    let file = |path: String, class: &str| {
        let mut contents = String::from(php::FILE_HEADER);
        if !namespace.is_empty() {
            contents.push_str("namespace ");
            contents.push_str(namespace);
            contents.push_str(";\n\n");
        }
        contents.push_str(&uses);
        contents.push('\n');
        contents.push_str(class);
        OutputFile { path, contents }
    };
    let chunks = (0..)
        .zip(&classes.chunks)
        .map(|(k, chunk)| file(format!("{}.php", module::chunk_class(name, k)), chunk));
    Ok(
        std::iter::once(file(format!("{name}.php"), &classes.module))
            .chain(chunks)
            .collect(),
    )
}

/// Validates a binary module against WebAssembly 3.0 (which includes 1.0 and
/// 2.0) and emits its classes.
pub(crate) fn compile_class(
    binary: &[u8],
    class_name: &str,
    options: &Options,
) -> Result<module::Classes, Error> {
    let info = module::ModuleInfo::parse(binary)?;
    module::emit_class(&info, class_name, options)
}

/// Splits a fully qualified class name into namespace and short name.
fn split_class_name(fqcn: &str) -> Result<(&str, &str), Error> {
    let fqcn = fqcn.trim_start_matches('\\');
    let (namespace, name) = fqcn.rsplit_once('\\').unwrap_or(("", fqcn));
    let valid = |s: &str| {
        let mut chars = s.chars();
        chars
            .next()
            .is_some_and(|c| c.is_ascii_alphabetic() || c == '_')
            && chars.all(|c| c.is_ascii_alphanumeric() || c == '_')
    };
    if !valid(name) || !(namespace.is_empty() || namespace.split('\\').all(valid)) {
        return Err(Error::Usage(format!("invalid PHP class name: {fqcn}")));
    }
    if module::is_runtime_class(name) {
        return Err(Error::Usage(format!(
            "class name {name} is reserved for runtime classes"
        )));
    }
    Ok((namespace, name))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn splits_class_names() {
        assert_eq!(split_class_name("A\\B\\Mod").ok(), Some(("A\\B", "Mod")));
        assert_eq!(split_class_name("\\Mod").ok(), Some(("", "Mod")));
    }

    #[test]
    fn rejects_bad_class_names() {
        for name in [
            "1Mod",
            "A\\\\B",
            "A-B\\Mod",
            "",
            "Mod\\",
            "I32",
            "Ns\\Trap",
            "CallStack",
        ] {
            assert!(split_class_name(name).is_err(), "{name} should be rejected");
        }
    }
}
