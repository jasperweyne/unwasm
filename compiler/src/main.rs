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

//! Command-line interface of the unwasm compiler.

use std::io::Read;
use std::process::ExitCode;

use unwasm_compiler::cli::{self, Command, Output, USAGE};

fn main() -> ExitCode {
    match run(std::env::args().skip(1)) {
        Ok(()) => ExitCode::SUCCESS,
        Err(msg) => {
            eprintln!("unwasm: {msg}");
            ExitCode::FAILURE
        }
    }
}

fn run(args: impl IntoIterator<Item = String>) -> Result<(), String> {
    let invocation = cli::parse_args(args)?;
    if matches!(invocation.command, Command::Help | Command::Version) {
        print!("{}", cli::run(&invocation, &[])?.encode());
        return Ok(());
    }
    let input = invocation.input.as_deref().ok_or(USAGE)?;
    let bytes = if input == "-" {
        let mut bytes = vec![];
        std::io::stdin()
            .read_to_end(&mut bytes)
            .map_err(|e| format!("cannot read the standard input: {e}"))?;
        bytes
    } else {
        std::fs::read(input).map_err(|e| format!("cannot read {input}: {e}"))?
    };
    match (cli::run(&invocation, &bytes)?, invocation.output.as_deref()) {
        (output @ Output::Text(_), None) | (output, Some("-")) => {
            print!("{}", output.encode());
            Ok(())
        }
        (Output::Text(php), Some(path)) => {
            std::fs::write(path, php).map_err(|e| format!("cannot write {path}: {e}"))
        }
        (Output::Files(files), dir) => {
            let dir = dir.unwrap_or(".");
            std::fs::create_dir_all(dir).map_err(|e| format!("cannot create {dir}: {e}"))?;
            for file in files {
                let path = std::path::Path::new(dir).join(&file.path);
                std::fs::write(&path, file.contents)
                    .map_err(|e| format!("cannot write {}: {e}", path.display()))?;
            }
            Ok(())
        }
    }
}
