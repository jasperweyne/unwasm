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

use unwasm_compiler::cli::{self, Command, USAGE};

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
        print!("{}", cli::run(&invocation, &[])?);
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
    let php = cli::run(&invocation, &bytes)?;
    if let Some(path) = &invocation.output {
        std::fs::write(path, php).map_err(|e| format!("cannot write {path}: {e}"))
    } else {
        print!("{php}");
        Ok(())
    }
}
