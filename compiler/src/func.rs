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

//! Function body code generation.
//!
//! The operand stack is mapped to PHP variables by depth: the value at depth
//! `d` lives in `$s{d}`, so values carried by branches usually already sit in
//! the right variable (see [`stack`]). Pure expressions (arithmetic,
//! comparisons, `select`, loads) stay symbolic and fold into their single
//! consumer; anything with effects or a possible trap is written as a statement
//! at once, so evaluation order is preserved.
//!
//! Operators are handled by family in [`ops`]; each handler returns whether it
//! recognised the operator.

mod bounds;
mod dispatch;
mod labels;
mod ops;
mod stack;

use std::collections::HashSet;

use wasmparser::{FuncType, FunctionBody, Operator, ValType};

use crate::module::ModuleInfo;
use crate::php::{self, Out};
use crate::{Error, Options, Precision, Target};
use bounds::{Bound, Bounds};
use labels::{Label, Role};
use stack::Entry;

/// Placeholder for the frame cost, known only once the body is generated.
const COST: &str = "@@FRAME_COST@@";

/// Placeholder line for the local memory and byte table aliases, known only at
/// the end too.
const ALIASES: &str = "@@MEMORY_ALIASES@@";

/// Fixed per-call stack cost, in value slots (PHP's call frame header).
const FRAME_OVERHEAD: usize = 8;

/// PHP compiler temporaries per generated line (measured, see [`frame_cost`]).
const TEMPS_PER_LINE: usize = 3;

/// Named scratch variables a function may use: `$t`, `$ea`, `$v` and `$o`.
const SCRATCH_VARS: usize = 4;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum FrameKind {
    Func,
    Block,
    Loop,
    If,
    TryTable,
}

/// An open control construct.
#[derive(Debug)]
struct Frame {
    kind: FrameKind,
    /// Operand stack height below the parameters; parameters and results live
    /// in `$s{height}`, `$s{height + 1}`, ...
    height: usize,
    params: Vec<ValType>,
    results: Vec<ValType>,
    /// Emitted as a PHP loop construct (because something branches to it).
    wrapped: bool,
    role: Role,
    end_reachable: bool,
    has_else: bool,
    label: usize,
    /// The checked bounds when the frame was opened.
    bounds: Vec<Bound>,
    /// The catch clauses of a `try_table`.
    catches: Vec<wasmparser::Catch>,
}

/// A statement `$s{slot} = {expr};` written at `start` in the output, up to
/// `end`.
#[derive(Debug)]
struct LastStmt {
    slot: usize,
    expr: String,
    start: usize,
    end: usize,
}

/// Code generator state for one function body.
#[allow(clippy::struct_excessive_bools)] // independent flags, not states
struct FuncGen<'m, 'a> {
    m: &'m ModuleInfo<'a>,
    out: &'m mut Out,
    stack: Vec<Entry>,
    /// The last statement evaluating an expression into a stack slot, while
    /// nothing was written after it (see [`FuncGen::reclaim`]).
    last_stmt: Option<LastStmt>,
    frames: Vec<Frame>,
    /// Per label (in order of appearance): targeted, and how it is emitted.
    labels: Vec<Label>,
    next_label: usize,
    reachable: bool,
    /// Nesting depth of control structures inside unreachable code.
    dead: u32,
    local_types: Vec<ValType>,
    /// Highest operand stack height seen (number of `$s` variables).
    max_height: usize,
    /// Most `$x` temporaries used by one parallel move.
    max_temps: usize,
    /// Other named variables (dispatch region labels, `$e` and `$st`).
    extra_vars: usize,
    /// Whether the function has a `try_table` (which uses `$e` and `$st`).
    uses_try: bool,
    /// Emitting for the portable Int32 target, where i64s are split into two
    /// halves.
    int32: bool,
    ctx: &'m Context<'m>,
    /// The chunk of this function.
    chunk: u32,
    try_depth: u32,
    /// Emitting the `t{i}` body of a function that makes tail calls, whose
    /// return type is `mixed` (so a void return is `return null;`).
    tail: bool,
    precision: Precision,

    /// Per memory, its weighted number of uses (see [`FuncGen::mem`]).
    mem_uses: Vec<u32>,
    /// Per byte table, its weighted number of uses (see [`FuncGen::byte_table`]).
    table_uses: [u32; 2],
    bounds: Bounds,
    /// Per bounds check token, its local and whether an access uses the
    /// unsigned address it keeps (see [`resolve_unsigned`]).
    unsigned: Vec<(u32, bool)>,
}

/// What a function's emission needs to know about the rest of the module.
pub(crate) struct Context<'a> {
    /// Whether the function charges the call stack budget: only functions that
    /// may take part in recursion need to (see `module::recursion`).
    pub(crate) checked: bool,
    /// Per defined function, whether it makes tail calls (and so has a `t{i}`
    /// body behind its `f{i}` trampoline).
    pub(crate) tail_funcs: &'a [bool],
    /// The module class, which names the chunk classes (see
    /// `module::chunk_class`).
    pub(crate) class_name: &'a str,
    /// Per defined function, its chunk.
    pub(crate) chunks: &'a [u32],
}

/// Emits `public static function f{func_idx}($this, ...)` for a defined
/// function, a method of its chunk class (where `$this` becomes `$self`).
pub(crate) fn emit_function(
    m: &ModuleInfo<'_>,
    func_idx: u32,
    body: &FunctionBody<'_>,
    options: &Options,
    ctx: &Context<'_>,
    outer: &mut Out,
) -> Result<(), Error> {
    let ft = m.type_of_func(func_idx);
    let mut local_types: Vec<ValType> = ft.params().to_vec();
    for local in body.get_locals_reader()? {
        let (count, ty) = local?;
        local_types.extend(std::iter::repeat_n(ty, count as usize));
    }

    // the name is written outside the buffer, so placeholders cannot clash with
    // it
    match m.func_names.get(&func_idx) {
        Some(name) => outer.line(format!("// func[{func_idx}] {}", name.escape_debug())),
        None => outer.line(format!("// func[{func_idx}]")),
    }
    // generated into a buffer: the frame cost and aliases are substituted at
    // the end
    let mut out = outer.nested();
    let int32 = options.target == Target::Int32;
    let tail = ctx.tail_funcs[(func_idx - m.num_imported_funcs) as usize];
    emit_prologue(
        func_idx,
        ft,
        &local_types,
        int32,
        (ctx.checked, tail),
        &mut out,
    );

    let num_locals = local_types.len();
    let mut cg = FuncGen {
        m,
        out: &mut out,
        stack: vec![],
        last_stmt: None,
        frames: vec![Frame {
            kind: FrameKind::Func,
            height: 0,
            params: vec![],
            results: ft.results().to_vec(),
            wrapped: false,
            role: Role::Plain,
            end_reachable: false,
            has_else: false,
            label: usize::MAX,
            bounds: vec![],
            catches: vec![],
        }],
        labels: labels::analyze(body, options.dispatch_depth)?,
        next_label: 0,
        reachable: true,
        dead: 0,
        local_types,
        max_height: 0,
        max_temps: 0,
        extra_vars: 0,
        uses_try: false,
        int32,
        ctx,
        chunk: ctx.chunks[(func_idx - m.num_imported_funcs) as usize],
        try_depth: 0,
        tail,
        precision: options.precision,

        mem_uses: vec![0; m.types().memory_count() as usize],
        table_uses: [0; 2],
        bounds: Bounds::new(num_locals),
        unsigned: vec![],
    };
    for op in body.get_operators_reader()? {
        cg.op(&op?)?;
        cg.max_height = cg.max_height.max(cg.stack.len());
    }
    // split i64s may double the variables
    let factor = if int32 { 2 } else { 1 };
    let mem_uses = std::mem::take(&mut cg.mem_uses);
    let table_uses = cg.table_uses;
    let unsigned = std::mem::take(&mut cg.unsigned);
    let max_height = factor * (cg.max_height + cg.max_temps) + cg.extra_vars;

    out.outdent();
    out.line("}");
    let (text, aliases) = resolve_aliases(out.into_string(), &mem_uses, table_uses);
    let (text, unsigned_vars) = resolve_unsigned(&text, &unsigned);
    let cost = frame_cost(
        factor * num_locals,
        max_height + aliases + unsigned_vars,
        text.lines().count(),
    );
    outer.raw(&text.replace(COST, &cost.to_string()));
    if tail {
        emit_trampoline(func_idx, ft, int32, outer);
    }
    Ok(())
}

/// Replaces the placeholders of memories (see [`FuncGen::mem`]) and byte tables
/// (see [`FuncGen::byte_table`]): by local aliases, set in the prologue, where
/// they are used often enough, else by the property. Returns the text and the
/// number of aliases.
fn resolve_aliases(mut text: String, mem_uses: &[u32], table_uses: [u32; 2]) -> (String, usize) {
    let mut lines = vec![];
    for (i, &uses) in mem_uses.iter().enumerate().filter(|(_, u)| **u > 0) {
        let var = if uses >= ops::ALIAS_USES {
            lines.push(format!("$m{i} = &$this->m{i};"));
            format!("$m{i}")
        } else {
            format!("$this->m{i}")
        };
        text = text.replace(&format!("@@M{i}@@"), &var);
    }
    for t in ops::ByteTable::ALL {
        let (name, property) = (t.name(), format!("Memory::${}", t.name()));
        let var = if table_uses[t as usize] >= ops::ALIAS_USES {
            lines.push(format!("${name} = {property};"));
            format!("${name}")
        } else {
            property
        };
        text = text.replace(&t.token(), &var);
    }
    (replace_line(&text, ALIASES, &lines), lines.len())
}

/// The `f{i}` of a function that makes tail calls: calls its body `t{i}` and
/// then the callees of the tail calls it returns, until a result comes back
/// (see `ops::call`).
fn emit_trampoline(func_idx: u32, ft: &FuncType, int32: bool, out: &mut Out) {
    let (params, args, ret) = signature_parts(ft, int32);
    out.line("");
    out.line(format!(
        "public static function f{func_idx}({}): {ret}",
        this_first(&params).join(", ")
    ));
    out.line("{");
    out.indent();
    out.line(format!(
        "$r = self::t{func_idx}({});",
        this_first(&args).join(", ")
    ));
    out.line("while ($r instanceof TailCall) {");
    out.indent();
    out.line("$r = ($r->fn)(...$r->args);");
    out.outdent();
    out.line("}");
    if ret != "void" {
        out.line("return $r;");
    }
    out.outdent();
    out.line("}");
}

/// The parameters or arguments of a defined function's static method: the
/// instance, then the function's.
pub(crate) fn this_first(rest: &[String]) -> Vec<String> {
    std::iter::once("$this".to_string())
        .chain(rest.iter().cloned())
        .collect()
}

/// The parameter declarations, argument variables and return type of a function;
/// a split i64 (Int32 target) is passed as two ints, `$l{i}` and `$l{i}h`.
pub(crate) fn signature_parts(
    ft: &FuncType,
    int32: bool,
) -> (Vec<String>, Vec<String>, &'static str) {
    let mut params = vec![];
    let mut args = vec![];
    for (i, t) in ft.params().iter().enumerate() {
        params.push(format!("{} $l{i}", php::php_type(*t)));
        args.push(format!("$l{i}"));
        if int32 && *t == ValType::I64 {
            params.push(format!("int $l{i}h"));
            args.push(format!("$l{i}h"));
        }
    }
    let ret = match ft.results() {
        [] => "void",
        [t] => php::php_type(*t),
        _ => "array",
    };
    (params, args, ret)
}

/// Replaces the bounds check tokens (`@@U{token}@@`, see the memory ops): with the
/// assignment of the unsigned address to `$u{n}` where an access uses it, else
/// with nothing. Returns the text and the number of `$u` variables.
fn resolve_unsigned(text: &str, tokens: &[(u32, bool)]) -> (String, usize) {
    let vars: HashSet<u32> = tokens.iter().filter(|t| t.1).map(|t| t.0).collect();
    let mut result = String::with_capacity(text.len());
    let mut rest = text;
    while let Some(at) = rest.find("@@U") {
        result.push_str(&rest[..at]);
        let after = &rest[at + 3..];
        let digits = after.find("@@").expect("a closed token");
        let token: usize = after[..digits].parse().expect("a token number");
        let (local, used) = tokens[token];
        if used {
            result.push_str("$u");
            result.push_str(&local.to_string());
            result.push_str(" = ");
        }
        rest = &after[digits + 2..];
    }
    result.push_str(rest);
    (result, vars.len())
}

/// Replaces the line holding `token` by `lines`, at its indentation.
fn replace_line(text: &str, token: &str, lines: &[String]) -> String {
    let Some(at) = text.find(token) else {
        return text.to_string();
    };
    let start = text[..at].rfind('\n').map_or(0, |i| i + 1);
    let end = text[at..].find('\n').map_or(text.len(), |i| at + i + 1);
    let indent = &text[start..at];
    let mut result = text[..start].to_string();
    for line in lines {
        result.push_str(indent);
        result.push_str(line);
        result.push('\n');
    }
    result.push_str(&text[end..]);
    result
}

/// The signature line, the stack budget check, memory aliases and local
/// initialisation. The body of a function that makes tail calls is `t{i}`,
/// which may return a `TailCall`.
fn emit_prologue(
    func_idx: u32,
    ft: &FuncType,
    local_types: &[ValType],
    int32: bool,
    (checked, tail): (bool, bool),
    out: &mut Out,
) {
    let split = |ty: ValType| int32 && ty == ValType::I64;
    let (params, _, ret) = signature_parts(ft, int32);
    let (name, ret) = if tail { ("t", "mixed") } else { ("f", ret) };
    out.line(format!(
        "public static function {name}{func_idx}({}): {ret}",
        this_first(&params).join(", ")
    ));
    out.line("{");
    out.indent();
    // charge the call stack budget by frame size: PHP's VM stack lives on the
    // heap, so deep recursion would otherwise end in a fatal memory error
    if checked {
        let cond = format!("(CallStack::$used += {COST}) > CallStack::$limit");
        out.guarded(&cond, ["CallStack::exceeded();"]);
    }
    out.line(ALIASES);
    for (i, ty) in local_types.iter().enumerate().skip(ft.params().len()) {
        out.line(format!("$l{i} = {};", php::zero(*ty)));
        if split(*ty) {
            out.line(format!("$l{i}h = 0;"));
        }
    }
}

/// Frame size in 16-byte value slots, which a function that may recurse charges
/// the call stack budget: named variables (locals, stack slots, scratch
/// variables), PHP's compiler temporaries (measured at about three per
/// generated line, without opcache) and the frame header. A call count would
/// not do: PHP gives every temporary a slot, so frames differ in size.
///
/// TODO: the per-line estimate underestimates very large functions; counting
/// the temporaries of each expression would be closer.
fn frame_cost(num_locals: usize, max_height: usize, lines: usize) -> usize {
    num_locals + max_height + SCRATCH_VARS + TEMPS_PER_LINE * lines + FRAME_OVERHEAD
}

impl FuncGen<'_, '_> {
    fn op(&mut self, op: &Operator<'_>) -> Result<(), Error> {
        if !self.reachable && self.skip_dead(op) {
            return Ok(());
        }
        let handled = self.control_op(op)?
            || self.call_op(op)
            || self.variable_op(op)
            || self.memory_op(op)
            || self.atomic_op(op)
            || self.table_op(op)
            || self.numeric_op(op)
            || self.simd_op(op)
            || self.gc_op(op);
        if handled {
            Ok(())
        } else {
            Err(Error::Unsupported(format!("operator {op:?}")))
        }
    }

    /// Tracks nesting in unreachable code; returns whether `op` is skipped.
    /// Only the `else`/`end` of the frame that became unreachable is not.
    fn skip_dead(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::Block { .. }
            | Operator::Loop { .. }
            | Operator::If { .. }
            | Operator::TryTable { .. } => {
                self.dead += 1;
                self.next_label += 1;
                true
            }
            Operator::Else | Operator::End if self.dead == 0 => false,
            Operator::End => {
                self.dead -= 1;
                true
            }
            _ => true,
        }
    }
}
