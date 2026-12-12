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

//! Command-line argument handling, shared by the native `unwasm` binary and the
//! self-hosted (wasm32) build, so both produce the same output for the same
//! request.

use crate::{Options, OutputFile, Target};

/// Usage text of the command-line interface.
pub const USAGE: &str = "usage:
  unwasm compile <module.wasm|module.wat> [--class Fqcn] [options] [-o dir]
  unwasm wast <script.wast> --namespace Ns [options] [-o out.php]
    (a test script; only builds with the `wast` feature have this command)
  unwasm version
    (the version and source id: builds of the same source share it, and
    produce the same output)

Instead of a module file, `-` can be specified to use the standard input as a
webassembly source. `compile` writes the class to Class.php and its chunks of
functions to ClassChunkN.php, which the class loads when one of their
functions is first called: in the directory given with `-o`, else the current
one. `-o -` writes to the standard output: a script's PHP as is, a module's
files each as its path, a NUL, its length in bytes, a NUL and its contents.

options:
  --target int64|int32  PHP integer model: int64 needs 64-bit PHP, int32 runs
                        on any PHP (default int64)
  --dispatch-depth N    lower block chains nested deeper than N to dispatch
                        regions (default 512; 0 lowers every targeted block)
  --indent              indent the generated code PER-CS style (default: no
                        indentation, which keeps deeply nested code small)
  --fast i32,i64,f32|all  trade exactness for speed: i32 add/sub and i64
                        add/sub/mul do not wrap on overflow, f32 arithmetic is
                        done in double precision (default: exact)
  --no-bounds-checks    leave out memory bounds checks (unsafe: an out of
                        bounds access is undefined)";

/// What to do with the input.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Command {
    /// Compile a module to a class.
    Compile {
        /// Fully qualified class name.
        class: String,
    },
    /// Compile a `.wast` script to a script plan.
    Wast {
        /// Namespace of the plan's classes.
        namespace: String,
    },
    /// Print the version and source id.
    Version,
    /// Print the usage text.
    Help,
}

/// A parsed command line.
#[derive(Clone, Debug)]
pub struct Invocation {
    /// The command.
    pub command: Command,
    /// Path of the input file, when given.
    pub input: Option<String>,
    /// Path of the output file (`-o`), when given.
    pub output: Option<String>,
    /// Code generation options.
    pub options: Options,
}

/// Parses command-line arguments (without the program name). The input path is
/// optional here; the native binary requires it.
///
/// # Errors
///
/// Returns a message for unknown or malformed arguments.
pub fn parse_args(args: impl IntoIterator<Item = String>) -> Result<Invocation, String> {
    let mut positional = vec![];
    let mut class = "WasmModule\\Module".to_string();
    let mut namespace = None;
    let mut output = None;
    let mut options = Options::default();

    let mut it = args.into_iter();
    while let Some(arg) = it.next() {
        let mut value = |name: &str| it.next().ok_or(format!("{name} needs a value"));
        match arg.as_str() {
            "--class" => class = value("--class")?,
            "--namespace" => namespace = Some(value("--namespace")?),
            "-o" | "--output" => output = Some(value("-o")?),
            "--target" => {
                options.target = match value("--target")?.as_str() {
                    "int64" => Target::Int64,
                    "int32" => Target::Int32,
                    other => return Err(format!("unknown target {other}")),
                };
            }
            "--dispatch-depth" => {
                let depth = value("--dispatch-depth")?;
                options.dispatch_depth = depth
                    .parse()
                    .map_err(|_| format!("invalid dispatch depth {depth}"))?;
            }
            "--indent" => options.indent = true,
            "--fast" => {
                for item in value("--fast")?.split(',') {
                    let p = &mut options.precision;
                    match item {
                        "i32" => p.fast_i32 = true,
                        "i64" => p.fast_i64 = true,
                        "f32" => p.fast_f32 = true,
                        "all" => (p.fast_i32, p.fast_i64, p.fast_f32) = (true, true, true),
                        other => return Err(format!("unknown --fast category {other}")),
                    }
                }
            }
            "--no-bounds-checks" => options.precision.bounds_checks = false,

            "-h" | "--help" => {
                return Ok(Invocation {
                    command: Command::Help,
                    input: None,
                    output: None,
                    options,
                });
            }
            option if option.starts_with("--") => {
                return Err(format!("unknown option {option}\n{USAGE}"));
            }
            _ => positional.push(arg),
        }
    }

    let mut positional = positional.into_iter();
    let command = match positional.next().as_deref() {
        Some("compile") => Command::Compile { class },
        Some("version") => Command::Version,
        Some("wast") => Command::Wast {
            namespace: namespace.ok_or("wast needs --namespace")?,
        },
        Some(other) => return Err(format!("unknown command {other}\n{USAGE}")),
        None => return Err(USAGE.to_string()),
    };
    let input = positional.next();
    if positional.next().is_some() {
        return Err(USAGE.to_string());
    }
    Ok(Invocation {
        command,
        input,
        output,
        options,
    })
}

/// What a command produces.
#[derive(Debug)]
pub enum Output {
    /// Text: the PHP of a script, the version or the usage.
    Text(String),
    /// The files of a module.
    Files(Vec<OutputFile>),
}

impl Output {
    /// The output as one string: text as is, and files each as its path, a
    /// NUL, its length in bytes (decimal), a NUL and its contents.
    #[must_use]
    pub fn encode(self) -> String {
        match self {
            Output::Text(text) => text,
            Output::Files(files) => {
                let mut out = String::new();
                for f in files {
                    out.push_str(&f.path);
                    out.push('\0');
                    out.push_str(&f.contents.len().to_string());
                    out.push('\0');
                    out.push_str(&f.contents);
                }
                out
            }
        }
    }
}

/// Runs a command on the input bytes; returns what it produces.
///
/// # Errors
///
/// Returns a message when the input cannot be compiled.
pub fn run(invocation: &Invocation, input: &[u8]) -> Result<Output, String> {
    let options = &invocation.options;
    match &invocation.command {
        Command::Compile { class } => crate::compile(input, class, options)
            .map(Output::Files)
            .map_err(|e| e.to_string()),
        Command::Wast { namespace } => wast(input, namespace, options).map(Output::Text),
        Command::Version => Ok(Output::Text(version())),
        Command::Help => Ok(Output::Text(format!("{USAGE}\n"))),
    }
}

/// The version and the source id (see `build.rs`), e.g. `unwasm 0.1.0 0123456789abcdef0123456789abcdef`.
fn version() -> String {
    format!(
        "unwasm {} {}\n",
        env!("CARGO_PKG_VERSION"),
        env!("UNWASM_SOURCE_ID")
    )
}

#[cfg(feature = "wast")]
fn wast(input: &[u8], namespace: &str, options: &Options) -> Result<String, String> {
    let source = std::str::from_utf8(input).map_err(|_| "the script is not UTF-8".to_string())?;
    crate::wast::compile_wast(source, namespace, options).map_err(|e| e.to_string())
}

#[cfg(not(feature = "wast"))]
fn wast(_: &[u8], _: &str, _: &Options) -> Result<String, String> {
    Err("this build cannot compile .wast scripts: it was built without the `wast` feature".into())
}

/// Runs a command given as NUL-separated arguments (the command line without
/// the input path, e.g. `compile\0--class\0Ns\\Mod`), as the wasm32 build gets
/// it (see `abi`). The output is encoded as [`Output::encode`] says.
///
/// # Errors
///
/// Returns the message for bad arguments or input that does not compile.
pub fn execute(args: &[u8], input: &[u8]) -> Result<String, String> {
    let args = std::str::from_utf8(args).map_err(|_| "arguments are not UTF-8".to_string())?;
    let args = args.split('\0').filter(|a| !a.is_empty()).map(String::from);
    run(&parse_args(args)?, input).map(Output::encode)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(s: &str) -> Vec<String> {
        s.split_whitespace().map(String::from).collect()
    }

    #[test]
    fn parses_precision() {
        let inv =
            parse_args(args("compile m.wasm --fast i64,f32 --no-bounds-checks")).expect("parses");
        let p = inv.options.precision;
        assert!(!p.fast_i32 && p.fast_i64 && p.fast_f32 && !p.bounds_checks);
        let all = parse_args(args("compile m.wasm --fast all"))
            .expect("parses")
            .options
            .precision;
        assert!(all.fast_i32 && all.fast_i64 && all.fast_f32 && all.bounds_checks);
        assert!(parse_args(args("compile m.wasm --fast f64")).is_err());
    }

    #[test]
    fn parses_commands() {
        let inv = parse_args(args(
            "wast a.wast --namespace Ns --target int32 --indent -o out.php",
        ))
        .expect("parses");
        assert_eq!(
            inv.command,
            Command::Wast {
                namespace: "Ns".into()
            }
        );
        assert_eq!(inv.input.as_deref(), Some("a.wast"));
        assert_eq!(inv.output.as_deref(), Some("out.php"));
        assert_eq!(inv.options.target, Target::Int32);
        assert!(inv.options.indent);
        // the input path is optional (the self-hosted build gets bytes)
        let inv = parse_args(args("compile --class A\\B")).expect("parses");
        assert_eq!(
            inv.command,
            Command::Compile {
                class: "A\\B".into()
            }
        );
        assert!(inv.input.is_none());
    }

    #[cfg(not(feature = "wast"))]
    #[test]
    fn wast_needs_the_feature() {
        let inv = parse_args(args("wast --namespace Ns")).expect("parses");
        let err = run(&inv, b"(module)").expect_err("no .wast support");
        assert!(err.contains("without the `wast` feature"));
    }

    #[test]
    fn executes_nul_separated_commands() {
        let php = execute(b"compile\0--class\0Ns\\Mod", b"(module)").expect("compiles");
        assert!(php.contains("class Mod extends CompiledModule"));
        assert!(execute(b"compile", b"(module").is_err());
    }

    #[test]
    fn compiles_to_the_class_and_its_chunks() {
        let wat = b"(module (func (export \"f\")) (func (export \"g\") call 0))";
        let encoded = execute(b"compile\0--class\0Ns\\Mod", wat).expect("compiles");
        let Output::Files(files) = run(
            &parse_args(args("compile --class Ns\\Mod")).expect("parses"),
            wat,
        )
        .expect("compiles") else {
            panic!("files expected");
        };
        let paths: Vec<&str> = files.iter().map(|f| f.path.as_str()).collect();
        assert_eq!(paths, ["Mod.php", "ModChunk0.php"]);
        assert!(files[0].contents.contains("self::loadChunks("));
        assert!(files[1].contents.contains("namespace Ns;"));
        assert!(
            files[1]
                .contents
                .contains("abstract class ModChunk0 extends Mod")
        );
        let len = files[0].contents.len();
        assert!(encoded.starts_with(&format!("Mod.php\0{len}\0<?php")));
    }

    #[test]
    fn prints_the_version() {
        let version = execute(b"version", b"").expect("runs");
        assert!(version.starts_with(concat!("unwasm ", env!("CARGO_PKG_VERSION"), " ")));
        assert_eq!(
            version.len(),
            "unwasm ".len() + env!("CARGO_PKG_VERSION").len() + 34
        );
    }

    #[test]
    fn rejects_bad_arguments() {
        assert!(parse_args(args("wast a.wast")).is_err());
        assert!(parse_args(args("compile a b")).is_err());
        assert!(parse_args(args("compile m.wasm --spec 3")).is_err());
        assert!(parse_args(args("frobnicate")).is_err());
    }
}
