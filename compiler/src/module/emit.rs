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

//! Emitting the PHP classes for a module: a class extending the runtime's
//! `CompiledModule`, so the runtime links it without parsing wasm again, and
//! the chunk classes holding its function bodies.
//!
//! - Constants: `CODE_VERSION`, `TARGET`, `TYPES`, `IMPORTS` and `EXPORTS`.
//! - Properties: imported functions as closures (`$fn{i}`); memories, tables,
//!   globals and tags as runtime objects (`$mem{i}`, ...), with a reference to
//!   the bytes of each memory (`$m{i}`) and the value of each global (`$g{i}`),
//!   shared with every module importing them.
//! - The constructor binds the imports and creates the rest; `funcRef()`
//!   creates function references on first use.
//! - Defined functions are public static methods `f{i}` of the chunk classes
//!   `{Class}Chunk{k}`, named in a comment, which take the instance as `$self`.
//!   A chunk extends the module class, so its methods reach the protected state.
//!   Consecutive functions share a chunk up to [`CHUNK_BYTES`] of code, a file
//!   of its own, loaded when one of its functions is first called.

use std::collections::HashSet;

use wasmparser::{ConstExpr, ExternalKind, MemoryType, Operator, TypeRef, ValType};

use super::{Data, ElemItem, Element, Mode, ModuleInfo, callable, const_expr, split_abi};
use crate::php::{self, Out};
use crate::{CODE_VERSION, Error, Options, Target, func};

/// The bytes of function bodies (in the binary) after which a chunk is full: a
/// chunk of generated code is some ten times larger.
const CHUNK_BYTES: u64 = 32 * 1024;

/// The classes of a module: the module class and its chunk classes.
pub(crate) struct Classes {
    pub(crate) module: String,
    pub(crate) chunks: Vec<String>,
}

/// The name of a chunk class, in the module class's namespace.
pub(crate) fn chunk_class(class_name: &str, chunk: u32) -> String {
    format!("{class_name}Chunk{chunk}")
}

pub(crate) fn emit_class(
    m: &ModuleInfo<'_>,
    class_name: &str,
    options: &Options,
) -> Result<Classes, Error> {
    let chunks = chunk_of(m);
    let facts = body_facts(m)?;
    Ok(Classes {
        module: emit_module_class(m, class_name, &chunks, &facts, options)?,
        chunks: emit_chunk_classes(m, class_name, &chunks, &facts.tail, options)?,
    })
}

/// The module class: its constants, its state, and the entry points to its
/// functions.
fn emit_module_class(
    m: &ModuleInfo<'_>,
    class_name: &str,
    chunks: &[u32],
    facts: &BodyFacts,
    options: &Options,
) -> Result<String, Error> {
    let mut out = Out::new(options.indent);
    out.line(format!("class {class_name} extends CompiledModule"));
    out.line("{");
    out.indent();

    out.line(format!("public const CODE_VERSION = {CODE_VERSION};"));
    out.line(format!(
        "public const TARGET = '{}';",
        options.target.as_str()
    ));
    emit_types_const(m, &mut out);
    emit_imports_const(m, &mut out, options.target);
    emit_exports_const(m, &mut out);
    out.line("");
    emit_properties(m, &mut out, facts);
    out.line("");
    emit_constructor(m, &mut out, class_name, options)?;
    let callee = |f: u32| chunk_class(class_name, chunks[(f - m.num_imported_funcs) as usize]);
    emit_func_ref(m, &mut out, options.target, &facts.tail, &callee);
    emit_start(m, &mut out, &callee);

    out.outdent();
    out.line("}");
    Ok(out.into_string())
}

/// The chunk classes: each defined function as static methods of its chunk.
fn emit_chunk_classes(
    m: &ModuleInfo<'_>,
    class_name: &str,
    chunks: &[u32],
    tail_funcs: &[bool],
    options: &Options,
) -> Result<Vec<String>, Error> {
    let recursive = super::recursion::recursive_functions(m)?;
    let mut classes: Vec<Out> = vec![];
    let funcs = (m.num_imported_funcs..).zip(&m.bodies).zip(recursive);
    for (((func_idx, body), checked), &chunk) in funcs.zip(chunks) {
        // chunks are numbered in order
        if chunk as usize == classes.len() {
            let mut out = Out::new(options.indent);
            out.line(format!(
                "abstract class {} extends {class_name}",
                chunk_class(class_name, chunk)
            ));
            out.line("{");
            out.indent();
            classes.push(out);
        } else {
            classes[chunk as usize].line("");
        }
        let ctx = func::Context {
            checked,
            tail_funcs,
            class_name,
            chunks,
        };
        let out = &mut classes[chunk as usize];
        func::emit_function(m, func_idx, body, options, &ctx, out)?;
    }
    Ok(classes
        .into_iter()
        .map(|mut out| {
            out.outdent();
            out.line("}");
            // the methods are static, with the instance as a parameter (string
            // literals escape `$`)
            out.into_string().replace("$this", "$self")
        })
        .collect())
}

/// The chunk of each defined function: consecutive functions share one until
/// their bodies reach [`CHUNK_BYTES`].
fn chunk_of(m: &ModuleInfo<'_>) -> Vec<u32> {
    let (mut chunk, mut bytes) = (0, 0);
    m.bodies
        .iter()
        .map(|body| {
            if bytes >= CHUNK_BYTES {
                (chunk, bytes) = (chunk + 1, 0);
            }
            let range = body.range();
            bytes += range.end - range.start;
            chunk
        })
        .collect()
}

/// What the function bodies use, found in one pass over them.
struct BodyFacts {
    /// Per defined function, whether it makes tail calls.
    tail: Vec<bool>,
    /// The element segments instructions refer to (`table.init`, `elem.drop`,
    /// `array.new_elem`, `array.init_elem`).
    elems: HashSet<u32>,
    /// The data segments instructions refer to (`memory.init`, `data.drop`,
    /// `array.new_data`, `array.init_data`).
    data: HashSet<u32>,
}

fn body_facts(m: &ModuleInfo<'_>) -> Result<BodyFacts, Error> {
    let mut facts = BodyFacts {
        tail: vec![],
        elems: HashSet::new(),
        data: HashSet::new(),
    };
    for body in &m.bodies {
        let mut tail = false;
        for op in body.get_operators_reader()? {
            match op? {
                Operator::ReturnCall { .. }
                | Operator::ReturnCallIndirect { .. }
                | Operator::ReturnCallRef { .. } => tail = true,
                Operator::TableInit { elem_index, .. }
                | Operator::ElemDrop { elem_index }
                | Operator::ArrayNewElem {
                    array_elem_index: elem_index,
                    ..
                }
                | Operator::ArrayInitElem {
                    array_elem_index: elem_index,
                    ..
                } => {
                    facts.elems.insert(elem_index);
                }
                Operator::MemoryInit { data_index, .. }
                | Operator::DataDrop { data_index }
                | Operator::ArrayNewData {
                    array_data_index: data_index,
                    ..
                }
                | Operator::ArrayInitData {
                    array_data_index: data_index,
                    ..
                } => {
                    facts.data.insert(data_index);
                }
                _ => {}
            }
        }
        facts.tail.push(tail);
    }
    Ok(facts)
}

/// A memory type as the arguments of `new Memory()`, and the elements of its
/// type in `IMPORTS`: `minimum, maximum, is64, shared`.
fn memory_args(t: &MemoryType, target: Target) -> String {
    format!(
        "{}, {}, {}, {}",
        limit_lit(t.initial, target),
        max_lit(t.maximum, target),
        php::bool_lit(t.memory64),
        php::bool_lit(t.shared)
    )
}

fn max_lit(max: Option<u64>, target: Target) -> String {
    max.map_or("null".to_string(), |v| limit_lit(v, target))
}

/// A table or memory size, clamped to the target's int literal range (the i32
/// range on `Int32`): larger sizes cannot be allocated anyway.
fn limit_lit(v: u64, target: Target) -> String {
    match target {
        Target::Int32 => v.min(i32::MAX as u64).to_string(),
        Target::Int64 => v.min(i64::MAX as u64).to_string(),
    }
}

/// `TYPES`: the supertypes of every type that has any, for runtime subtype
/// checks (`key => [supertype key => true, ...]`).
fn emit_types_const(m: &ModuleInfo<'_>, out: &mut Out) {
    let mut seen = HashSet::new();
    let entries: Vec<String> = (0..m.types().core_type_count_in_module())
        // equal types (from equal groups) have the same key
        .filter(|&idx| seen.insert(m.type_key(idx)))
        .filter_map(|idx| {
            let supers = m.supertype_keys(idx);
            (!supers.is_empty()).then(|| {
                let supers: Vec<String> = supers
                    .iter()
                    .map(|k| format!("{} => true", php::str_lit(k.as_bytes())))
                    .collect();
                format!(
                    "{} => [{}],",
                    m.key_lit(idx),
                    supers.join(", ")
                )
            })
        })
        .collect();
    if entries.is_empty() {
        return;
    }
    out.line("public const TYPES = [");
    out.indent();
    out.lines(entries);
    out.outdent();
    out.line("];");
}

/// `IMPORTS`: `[module, name, kind, type]` per import, checked by the linker.
fn emit_imports_const(m: &ModuleInfo<'_>, out: &mut Out, target: Target) {
    out.line("public const IMPORTS = [");
    out.indent();
    for import in &m.imports {
        let (kind, ty) = match import.ty {
            TypeRef::Func(idx) | TypeRef::FuncExact(idx) => ("func", m.key_lit(idx)),
            TypeRef::Memory(t) => ("memory", format!("[{}]", memory_args(&t, target))),
            TypeRef::Table(t) => (
                "table",
                format!(
                    "[{}, {}, {}, {}]",
                    m.val_desc_lit(ValType::Ref(t.element_type)),
                    limit_lit(t.initial, target),
                    max_lit(t.maximum, target),
                    php::bool_lit(t.table64)
                ),
            ),
            TypeRef::Global(t) => (
                "global",
                format!(
                    "[{}, {}]",
                    m.val_desc_lit(t.content_type),
                    php::bool_lit(t.mutable)
                ),
            ),
            TypeRef::Tag(t) => ("tag", m.key_lit(t.func_type_idx)),
        };
        out.line(format!(
            "[{}, {}, '{kind}', {ty}],",
            php::str_lit(import.module.as_bytes()),
            php::str_lit(import.name.as_bytes())
        ));
    }
    out.outdent();
    out.line("];");
}

/// `EXPORTS`: `name => [kind, index]`.
fn emit_exports_const(m: &ModuleInfo<'_>, out: &mut Out) {
    out.line("public const EXPORTS = [");
    out.indent();
    for (name, kind, index) in &m.exports {
        let kind = match kind {
            ExternalKind::Func | ExternalKind::FuncExact => "func",
            ExternalKind::Table => "table",
            ExternalKind::Memory => "memory",
            ExternalKind::Global => "global",
            ExternalKind::Tag => "tag",
        };
        out.line(format!(
            "{} => ['{kind}', {index}],",
            php::str_lit(name.as_bytes())
        ));
    }
    out.outdent();
    out.line("];");
}

fn emit_properties(m: &ModuleInfo<'_>, out: &mut Out, facts: &BodyFacts) {
    for f in 0..m.num_imported_funcs {
        out.line(format!("protected \\Closure $fn{f};"));
    }
    for i in 0..m.types().memory_count() {
        out.line(format!("protected Memory $mem{i};"));
        out.line(format!("protected string $m{i};"));
    }
    for i in 0..m.types().table_count() {
        out.line(format!("protected Table $tab{i};"));
    }
    for i in 0..m.types().global_count() {
        out.line(format!("protected GlobalVar $glob{i};"));
        out.line(format!("protected $g{i};"));
    }
    for i in 0..m.types().tag_count() {
        out.line(format!("protected Tag $tag{i};"));
    }
    // the segments instructions use (empty once dropped; active and declared
    // segments are dropped at instantiation), and the passive ones
    for (i, e) in (0u32..).zip(&m.elements) {
        if matches!(e.mode, Mode::Passive) || facts.elems.contains(&i) {
            out.line(format!("protected array $elem{i} = [];"));
        }
    }
    for (i, d) in (0u32..).zip(&m.data) {
        let passive = matches!(d.mode, Mode::Passive);
        if passive || facts.data.contains(&i) {
            let bytes = if passive { d.bytes } else { b"" };
            out.line(format!(
                "protected string $data{i} = {};",
                php::str_lit(bytes)
            ));
        }
    }
}

fn emit_constructor(
    m: &ModuleInfo<'_>,
    out: &mut Out,
    class_name: &str,
    options: &Options,
) -> Result<(), Error> {
    out.line("public function __construct(array $imports)");
    out.line("{");
    out.indent();
    out.line(format!(
        "self::loadChunks(self::class . 'Chunk', __DIR__ . '/{class_name}Chunk');"
    ));
    emit_import_bindings(m, out, options.target);
    emit_definitions(m, out, options.target)?;
    emit_segments(m, out, options)?;
    out.outdent();
    out.line("}");
    out.line("");
    Ok(())
}

fn emit_import_bindings(m: &ModuleInfo<'_>, out: &mut Out, target: Target) {
    let (mut f, mut mem, mut tab, mut glob, mut tag) = (0, 0, 0, 0, 0);
    for (k, import) in m.imports.iter().enumerate() {
        match import.ty {
            TypeRef::Func(idx) | TypeRef::FuncExact(idx) => {
                out.line(format!("$this->refs[{f}] = $imports[{k}];"));
                // a function with i64s is adapted when the provider uses the
                // other calling convention
                let callable = callable(
                    &format!("$imports[{k}]"),
                    m.func_type(idx),
                    target == Target::Int32,
                );
                out.line(format!("$this->fn{f} = {callable};"));
                f += 1;
            }
            TypeRef::Memory(_) => {
                out.line(format!("$this->mem{mem} = $imports[{k}];"));
                out.line(format!("$this->m{mem} = &$this->mem{mem}->bytes;"));
                mem += 1;
            }
            TypeRef::Table(_) => {
                out.line(format!("$this->tab{tab} = $imports[{k}];"));
                tab += 1;
            }
            TypeRef::Global(_) => {
                out.line(format!("$this->glob{glob} = $imports[{k}];"));
                out.line(format!("$this->g{glob} = &$this->glob{glob}->value;"));
                glob += 1;
            }
            TypeRef::Tag(_) => {
                out.line(format!("$this->tag{tag} = $imports[{k}];"));
                tag += 1;
            }
        }
    }
}

fn emit_definitions(m: &ModuleInfo<'_>, out: &mut Out, target: Target) -> Result<(), Error> {
    for i in m.num_imported_memories..m.types().memory_count() {
        let t = m.types().memory_at(i);
        out.line(format!(
            "$this->mem{i} = new Memory({});",
            memory_args(&t, target)
        ));
        out.line(format!("$this->m{i} = &$this->mem{i}->bytes;"));
    }
    for (i, init) in (m.num_imported_tables..).zip(&m.table_inits) {
        let t = m.types().table_at(i);
        let init = match init {
            Some(expr) => const_expr(expr, m, target)?,
            None => "null".to_string(),
        };
        let is64 = php::bool_lit(t.table64);
        out.line(format!(
            "$this->tab{i} = new Table({}, {}, {}, {init}, {is64});",
            m.val_desc_lit(ValType::Ref(t.element_type)),
            limit_lit(t.initial, target),
            max_lit(t.maximum, target)
        ));
    }
    for i in m.num_imported_tags..m.types().tag_count() {
        out.line(format!(
            "$this->tag{i} = new Tag({});",
            m.key_lit(m.types().tag_at(i))
        ));
    }
    for (i, g) in (m.num_imported_globals as usize..).zip(&m.globals) {
        out.line(format!(
            "$this->glob{i} = new GlobalVar({}, {}, {});",
            m.val_desc_lit(g.ty.content_type),
            php::bool_lit(g.ty.mutable),
            const_expr(&g.init, m, target)?
        ));
        out.line(format!("$this->g{i} = &$this->glob{i}->value;"));
    }
    Ok(())
}

/// Initialises tables and memories from the active segments, segment by segment
/// (a segment that does not fit traps), and keeps the passive ones.
fn emit_segments(m: &ModuleInfo<'_>, out: &mut Out, options: &Options) -> Result<(), Error> {
    let target = options.target;
    for (i, e) in m.elements.iter().enumerate() {
        match &e.mode {
            Mode::Active { index, offset } => {
                let is64 = m.types().table_at(*index).table64;
                let len = e.items.len();
                let (start, check) =
                    segment_offset(m, out, &format!("$e{i}"), offset, is64, len, target)?;
                let cond = format!(
                    "{check}{} > \\count($this->tab{index}->elements)",
                    start.plus(len)
                );
                out.guarded(&cond, ["throw Trap::tableOutOfBounds();"]);
                emit_elem_writes(m, out, &start, *index, e, target)?;
            }
            Mode::Passive => {
                let items = e
                    .items
                    .iter()
                    .map(|item| elem_item(m, item, target))
                    .collect::<Result<Vec<_>, _>>()?;
                out.line(format!("$this->elem{i} = [{}];", items.join(", ")));
            }
            Mode::Declared => {}
        }
    }
    for (i, d) in m.data.iter().enumerate() {
        let Mode::Active { index, offset } = &d.mode else {
            continue;
        };
        let is64 = m.types().memory_at(*index).memory64;
        let len = d.bytes.len();
        let (start, check) = segment_offset(m, out, &format!("$d{i}"), offset, is64, len, target)?;
        let cond = format!("{check}{} > \\strlen($this->m{index})", start.plus(len));
        out.guarded(&cond, ["throw Trap::memoryOutOfBounds();"]);
        emit_data_write(out, &start, *index, d);
    }
    Ok(())
}

/// The offset of an active segment: a literal when it is a constant that stays
/// in the target's int range, else a variable.
enum Offset {
    Const(u64),
    Var(String),
}

impl Offset {
    fn plus(&self, k: usize) -> String {
        match self {
            Offset::Const(c) => (c + k as u64).to_string(),
            Offset::Var(v) if k == 0 => v.clone(),
            Offset::Var(v) => format!("{v} + {k}"),
        }
    }
}

/// The offset of an active segment of `len` items, and the start of its bounds
/// check condition. A constant offset is folded when the segment's end fits the
/// target's ints. Otherwise it is assigned to `var`: a 32-bit offset is made
/// unsigned on the `Int64` target; otherwise a negative offset (2^31 or more on
/// `Int32`, 2^63 or more on `Int64`) is out of bounds. On `Int32` a 64-bit
/// offset is an `I64` instance, in range only when its high half is 0.
fn segment_offset(
    m: &ModuleInfo<'_>,
    out: &mut Out,
    var: &str,
    offset: &ConstExpr<'_>,
    is64: bool,
    len: usize,
    target: Target,
) -> Result<(Offset, String), Error> {
    if let Some(c) = const_offset(offset, is64, len, target) {
        return Ok((Offset::Const(c), String::new()));
    }
    let value = const_expr(offset, m, target)?;
    let check = match (target, is64) {
        (Target::Int64, false) => {
            out.line(format!("{var} = {value} & 0xFFFFFFFF;"));
            String::new()
        }
        (Target::Int32, true) => {
            format!("({var} = (($t = {value})->hi === 0 ? $t->lo : -1)) < 0 || ")
        }
        _ => format!("({var} = {value}) < 0 || "),
    };
    Ok((Offset::Var(var.to_string()), check))
}

/// An offset given as a single `i32.const` (`i64.const` for a 64-bit table or
/// memory), when offset + `len` fits the target's (non-negative) ints.
fn const_offset(offset: &ConstExpr<'_>, is64: bool, len: usize, target: Target) -> Option<u64> {
    let mut ops = offset.get_operators_reader();
    let value = match (ops.read().ok()?, is64) {
        (Operator::I32Const { value }, false) => u64::from(value.cast_unsigned()),
        (Operator::I64Const { value }, true) => value.cast_unsigned(),
        _ => return None,
    };
    if !matches!(ops.read().ok()?, Operator::End) {
        return None;
    }
    let max = match target {
        Target::Int64 => i64::MAX.cast_unsigned(),
        Target::Int32 => u64::from(i32::MAX.cast_unsigned()),
    };
    (value.checked_add(len as u64)? <= max).then_some(value)
}

fn elem_item(m: &ModuleInfo<'_>, item: &ElemItem<'_>, target: Target) -> Result<String, Error> {
    match item {
        ElemItem::Func(f) => Ok(format!("$this->funcRef({f})")),
        ElemItem::Expr(expr) => const_expr(expr, m, target),
    }
}

fn emit_elem_writes(
    m: &ModuleInfo<'_>,
    out: &mut Out,
    start: &Offset,
    table: u32,
    e: &Element<'_>,
    target: Target,
) -> Result<(), Error> {
    for (k, item) in e.items.iter().enumerate() {
        out.line(format!(
            "$this->tab{table}->elements[{}] = {};",
            start.plus(k),
            elem_item(m, item, target)?
        ));
    }
    Ok(())
}

fn emit_data_write(out: &mut Out, start: &Offset, memory: u32, d: &Data<'_>) {
    if !d.bytes.is_empty() {
        out.line(format!(
            "self::writeData($this->mem{memory}, {}, {});",
            start.plus(0),
            php::str_lit(d.bytes)
        ));
    }
}

/// `funcRef()`: lazily created references to the module's functions. `callee`
/// is the chunk class of a defined function.
fn emit_func_ref(
    m: &ModuleInfo<'_>,
    out: &mut Out,
    target: Target,
    tail_funcs: &[bool],
    callee: &dyn Fn(u32) -> String,
) {
    out.line("protected function funcRef(int $index): FuncRef");
    out.line("{");
    out.indent();
    let defined = m.num_imported_funcs..m.types().function_count();
    if defined.is_empty() {
        out.line("return $this->refs[$index];");
    } else {
        out.line("return $this->refs[$index] ??= match ($index) {");
        out.indent();
        for f in defined {
            let ft = m.type_of_func(f);
            let split = split_abi(ft, target == Target::Int32);
            let chunk = callee(f);
            // a closure taking the parameters as they are: spreading them costs
            // more
            let (_, names, _) = func::signature_parts(ft, target == Target::Int32);
            let (params, args) = (names.join(", "), func::this_first(&names).join(", "));
            let closure = |method: &str| format!("fn ({params}) => {chunk}::{method}{f}({args})");
            // a function that makes tail calls also has its body, for callers'
            // trampolines
            let extra = if tail_funcs[(f - m.num_imported_funcs) as usize] {
                format!(", {}, {}", php::bool_lit(split), closure("t"))
            } else if split {
                ", true".to_string()
            } else {
                String::new()
            };
            let key = m.key_lit(m.types().core_function_at(f));
            out.line(format!(
                "{f} => new FuncRef({key}, {}{extra}),",
                closure("f")
            ));
        }
        out.outdent();
        out.line("};");
    }
    out.outdent();
    out.line("}");
    out.line("");
}

fn emit_start(m: &ModuleInfo<'_>, out: &mut Out, callee: &dyn Fn(u32) -> String) {
    out.line("protected function runStart(): void");
    out.line("{");
    if let Some(start) = m.start {
        out.indent();
        if m.is_imported_func(start) {
            out.line(format!("($this->fn{start})();"));
        } else {
            out.line(format!("{}::f{start}($this);", callee(start)));
        }
        out.outdent();
    }
    out.line("}");
}
