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

//! Compiles a `.wast` script into a "script plan": a PHP file declaring one
//! class per module and returning the list of commands, which the PHP
//! `UnWasm\Tests\Wast\Runner` executes. A `thread` command (the threads
//! proposal) holds the commands of its thread.

mod values;

use wast::lexer::Lexer;
use wast::parser::{self, ParseBuffer};
use wast::token::Span;
use wast::{QuoteWat, Wast, WastDirective, WastExecute};

use crate::php::{self, str_lit};
use crate::{Error, Options, compile_class, module};
use values::{action, id, invoke_action, result};

/// Compiles a `.wast` script to a PHP script plan whose classes live in
/// `namespace`.
///
/// # Errors
///
/// Returns an error when the script cannot be parsed. Modules that fail to
/// compile do not fail the script: the error is recorded in the plan.
pub fn compile_wast(source: &str, namespace: &str, options: &Options) -> Result<String, Error> {
    let to_err = |mut e: wast::Error| {
        e.set_text(source);
        Error::Malformed(e.to_string())
    };
    // the testsuite deliberately uses confusing unicode in names
    let mut lexer = Lexer::new(source);
    lexer.allow_confusing_unicode(true);
    let buf = ParseBuffer::new_with_lexer(lexer).map_err(to_err)?;
    let script = parser::parse::<Wast<'_>>(&buf).map_err(to_err)?;

    let mut plan = PlanBuilder {
        source,
        namespace: namespace.trim_matches('\\').to_string(),
        options: options.clone(),
        classes: vec![],
        commands: vec![],
    };
    for directive in script.directives {
        plan.directive(directive);
    }
    Ok(plan.finish())
}

/// Collects module classes and PHP command arrays.
struct PlanBuilder<'s> {
    source: &'s str,
    namespace: String,
    options: Options,
    /// Class declarations; empty for modules that failed to compile.
    classes: Vec<String>,
    commands: Vec<String>,
}

impl PlanBuilder<'_> {
    fn line(&self, span: Span) -> usize {
        span.linecol_in(self.source).0 + 1
    }

    fn compile(&self, module: &mut QuoteWat<'_>, class_name: &str) -> Result<String, Error> {
        let bytes = module
            .encode()
            .map_err(|e| Error::Malformed(e.to_string()))?;
        // the classes in the plan's file, the chunks with the module class
        let classes = compile_class(&bytes, class_name, &self.options)?;
        Ok(std::iter::once(classes.module)
            .chain(classes.chunks)
            .collect::<Vec<_>>()
            .join("\n"))
    }

    /// Compiles a module; returns `'class' => ..., 'error' => ...` fields.
    fn module(&mut self, module: &mut QuoteWat<'_>) -> String {
        let name = format!("M{}", self.classes.len());
        let (class, error) = match self.compile(module, &name) {
            Ok(class) => {
                self.classes.push(class);
                (
                    str_lit(format!("{}\\{name}", self.namespace).as_bytes()),
                    "null".into(),
                )
            }
            Err(e) => {
                // keep class numbering stable
                self.classes.push(String::new());
                ("null".into(), str_lit(e.to_string().as_bytes()))
            }
        };
        format!("'class' => {class}, 'error' => {error}")
    }

    /// Checks that a module is rejected; returns the PHP fields.
    fn rejection(&self, module: &mut QuoteWat<'_>) -> String {
        match self.compile(module, "Rejected") {
            Ok(_) => "'rejected' => false, 'error' => null".into(),
            Err(e @ Error::Unsupported(_)) => {
                format!(
                    "'rejected' => false, 'error' => {}",
                    str_lit(e.to_string().as_bytes())
                )
            }
            Err(e) => {
                format!(
                    "'rejected' => true, 'error' => {}",
                    str_lit(e.to_string().as_bytes())
                )
            }
        }
    }

    fn push(&mut self, kind: &str, span: Span, fields: &str) {
        let line = self.line(span);
        let sep = if fields.is_empty() { "" } else { ", " };
        self.commands.push(format!(
            "['type' => '{kind}', 'line' => {line}{sep}{fields}],"
        ));
    }

    fn directive(&mut self, directive: WastDirective<'_>) {
        let span = directive.span();
        match directive {
            WastDirective::Module(mut module) => {
                let name = id(module.name());
                let fields = format!("'name' => {name}, {}", self.module(&mut module));
                self.push("module", span, &fields);
            }
            WastDirective::ModuleDefinition(mut module) => {
                let name = id(module.name());
                let fields = format!("'name' => {name}, {}", self.module(&mut module));
                self.push("module_definition", span, &fields);
            }
            WastDirective::ModuleInstance {
                instance, module, ..
            } => {
                let fields = format!("'name' => {}, 'module' => {}", id(instance), id(module));
                self.push("module_instance", span, &fields);
            }
            WastDirective::Register { name, module, .. } => {
                let fields = format!(
                    "'as' => {}, 'name' => {}",
                    str_lit(name.as_bytes()),
                    id(module)
                );
                self.push("register", span, &fields);
            }
            WastDirective::Thread(thread) => {
                // the thread's commands, collected apart
                let outer = std::mem::take(&mut self.commands);
                for directive in thread.directives {
                    self.directive(directive);
                }
                let commands = std::mem::replace(&mut self.commands, outer);
                let fields = format!(
                    "'name' => {}, 'shared' => {}, 'commands' => [{}]",
                    id(Some(thread.name)),
                    id(thread.shared_module),
                    commands.join(" ")
                );
                self.push("thread", span, &fields);
            }
            WastDirective::Wait { thread, .. } => {
                self.push("wait", span, &format!("'thread' => {}", id(Some(thread))));
            }
            WastDirective::Invoke(invoke) => {
                self.push(
                    "action",
                    span,
                    &format!("'action' => {}", invoke_action(&invoke)),
                );
            }
            other => self.assertion(other, span),
        }
    }

    /// Assertion directives (and the unsupported rest).
    fn assertion(&mut self, directive: WastDirective<'_>, span: Span) {
        let text = |message: &str| format!("'text' => {}", str_lit(message.as_bytes()));
        match directive {
            WastDirective::AssertException { exec, .. } => {
                let action = action(&exec).expect("invoke or get");
                self.push("assert_exception", span, &format!("'action' => {action}"));
            }
            WastDirective::AssertReturn { exec, results, .. } => {
                if let Some(action) = action(&exec) {
                    let expected: Vec<String> = results.iter().map(result).collect();
                    let fields = format!(
                        "'action' => {action}, 'expected' => [{}]",
                        expected.join(", ")
                    );
                    self.push("assert_return", span, &fields);
                } else {
                    self.push("unsupported", span, "'what' => 'assert_return on a module'");
                }
            }
            WastDirective::AssertTrap {
                exec: WastExecute::Wat(wat),
                message,
                ..
            } => {
                let fields = format!(
                    "{}, {}",
                    self.module(&mut QuoteWat::Wat(wat)),
                    text(message)
                );
                self.push("assert_trap_module", span, &fields);
            }
            WastDirective::AssertTrap { exec, message, .. } => {
                let action = action(&exec).expect("invoke or get");
                self.push(
                    "assert_trap",
                    span,
                    &format!("'action' => {action}, {}", text(message)),
                );
            }
            WastDirective::AssertExhaustion { call, message, .. } => {
                let fields = format!("'action' => {}, {}", invoke_action(&call), text(message));
                self.push("assert_exhaustion", span, &fields);
            }
            WastDirective::AssertInvalid {
                mut module,
                message,
                ..
            } => {
                let fields = format!("{}, {}", text(message), self.rejection(&mut module));
                self.push("assert_invalid", span, &fields);
            }
            WastDirective::AssertMalformed {
                mut module,
                message,
                ..
            } => {
                let fields = format!("{}, {}", text(message), self.rejection(&mut module));
                self.push("assert_malformed", span, &fields);
            }
            WastDirective::AssertUnlinkable {
                module, message, ..
            } => {
                let fields = format!(
                    "{}, {}",
                    self.module(&mut QuoteWat::Wat(module)),
                    text(message)
                );
                self.push("assert_unlinkable", span, &fields);
            }
            // a malformed or invalid custom section: an implementation may
            // ignore custom sections (the spec's JS harness checks nothing)
            WastDirective::AssertMalformedCustom { .. }
            | WastDirective::AssertInvalidCustom { .. } => {
                self.push("assert_custom", span, "");
            }
            other => {
                let what = format!("{other:?}");
                let what = what.split([' ', '(', '{']).next().unwrap_or("directive");
                self.push(
                    "unsupported",
                    span,
                    &format!("'what' => {}", str_lit(what.as_bytes())),
                );
            }
        }
    }

    fn finish(self) -> String {
        let mut out = String::from(php::FILE_HEADER);
        out.push_str("namespace ");
        out.push_str(&self.namespace);
        out.push_str(" {\n\n");
        out.push_str(&module::use_statements(self.options.target));
        for class in self.classes.iter().filter(|c| !c.is_empty()) {
            out.push('\n');
            out.push_str(class);
        }
        out.push_str("\n}\n\nnamespace {\n\nreturn [\n");
        for command in &self.commands {
            if self.options.indent {
                out.push_str("    ");
            }
            out.push_str(command);
            out.push('\n');
        }
        out.push_str("];\n\n}\n");
        out
    }
}
