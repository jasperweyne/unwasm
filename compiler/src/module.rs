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

//! Module-level structure: parsing a module and emitting its PHP class.

mod canon;
mod const_expr;
mod emit;
mod parse;
mod recursion;
mod types;

use std::collections::HashMap;

use wasmparser::types::{CoreTypeId, Types};
use wasmparser::{ConstExpr, ExternalKind, FuncType, FunctionBody, GlobalType, TypeRef, ValType};

use crate::Target;

pub(crate) use const_expr::{
    const_expr, default_array, default_struct, fixed_array, i31, new_array, new_struct,
};
pub(crate) use emit::emit_class;
pub(crate) use types::TypeKind;

/// An import, in declaration order.
pub(crate) struct Import<'a> {
    pub(crate) module: &'a str,
    pub(crate) name: &'a str,
    pub(crate) ty: TypeRef,
}

pub(crate) struct Global<'a> {
    pub(crate) ty: GlobalType,
    pub(crate) init: ConstExpr<'a>,
}

/// How a segment is used.
pub(crate) enum Mode<'a> {
    /// Copied into a table or memory at instantiation, then dropped.
    Active { index: u32, offset: ConstExpr<'a> },
    /// Kept for `table.init` / `memory.init`.
    Passive,
    /// Only declares functions referenced by `ref.func`; dropped at once.
    Declared,
}

pub(crate) struct Element<'a> {
    pub(crate) mode: Mode<'a>,
    pub(crate) items: Vec<ElemItem<'a>>,
}

pub(crate) enum ElemItem<'a> {
    Func(u32),
    Expr(ConstExpr<'a>),
}

pub(crate) struct Data<'a> {
    pub(crate) mode: Mode<'a>,
    pub(crate) bytes: &'a [u8],
}

/// Everything the code generator needs to know about a module.
pub(crate) struct ModuleInfo<'a> {
    /// The types of the module's types, functions, tables, memories, globals
    /// and tags, from validation (see [`types`]).
    types: Types,
    type_keys: HashMap<CoreTypeId, String>,
    pub(crate) imports: Vec<Import<'a>>,
    pub(crate) num_imported_funcs: u32,
    /// Per defined table, its initialiser (`None`: null).
    pub(crate) table_inits: Vec<Option<ConstExpr<'a>>>,
    pub(crate) num_imported_tables: u32,
    pub(crate) num_imported_memories: u32,
    pub(crate) globals: Vec<Global<'a>>,
    pub(crate) num_imported_globals: u32,
    pub(crate) num_imported_tags: u32,
    pub(crate) exports: Vec<(&'a str, ExternalKind, u32)>,
    pub(crate) start: Option<u32>,
    pub(crate) elements: Vec<Element<'a>>,
    pub(crate) data: Vec<Data<'a>>,
    pub(crate) bodies: Vec<FunctionBody<'a>>,
    pub(crate) func_names: HashMap<u32, &'a str>,
}

impl ModuleInfo<'_> {
    /// The type of a function (imported or defined).
    pub(crate) fn type_of_func(&self, func_idx: u32) -> &FuncType {
        self.func_type(self.types().core_function_at(func_idx))
    }

    pub(crate) fn is_imported_func(&self, func_idx: u32) -> bool {
        func_idx < self.num_imported_funcs
    }

    /// The value type of a global (imported or defined).
    pub(crate) fn global_type(&self, idx: u32) -> ValType {
        self.types().global_at(idx).content_type
    }

    pub(crate) fn call_expr(&self, func_idx: u32, args: &[String]) -> String {
        let args = args.join(", ");
        if self.is_imported_func(func_idx) {
            format!("($this->fn{func_idx})({args})")
        } else {
            format!("$this->f{func_idx}({args})")
        }
    }
}

/// Whether calls to functions of a type use the split calling convention (i64s
/// as two ints, see `FuncRef`): on the `Int32` target, when the type has i64
/// parameters or results.
pub(crate) fn split_abi(ft: &FuncType, int32: bool) -> bool {
    int32 && has_i64(ft)
}

/// The callable of the `FuncRef` expression `r` for a caller of type `ft`,
/// adapted to the caller's calling convention when the two can differ.
pub(crate) fn callable(r: &str, ft: &FuncType, int32: bool) -> String {
    if has_i64(ft) {
        format!("{r}->abi({})", crate::php::bool_lit(int32))
    } else {
        format!("{r}->fn")
    }
}

/// Whether a function type has i64 parameters or results, the only types whose
/// calling convention differs between the targets.
fn has_i64(ft: &FuncType) -> bool {
    ft.params()
        .iter()
        .chain(ft.results())
        .any(|t| *t == ValType::I64)
}

/// The runtime classes generated code imports and refers to by short name (so
/// modules cannot take these names); `{T}` stands for the target's math
/// namespace.
const RUNTIME_CLASSES: &[&str] = &[
    "Exception\\Trap",
    "Exception\\WasmException",
    "CallStack",
    "CompiledModule",
    "Extern\\FuncRef",
    "Extern\\GlobalVar",
    "Extern\\Memory",
    "Extern\\Table",
    "Extern\\Tag",
    "Gc\\Gc",
    "Gc\\GcArray",
    "Gc\\GcStruct",
    "Math\\{T}\\F32",
    "Math\\{T}\\F64",
    "Math\\{T}\\I32",
    "Math\\{T}\\I64",
    "Math\\V128",
    "TailCall",
    "Types",
];

pub(crate) fn use_statements(target: Target) -> String {
    let math = match target {
        Target::Int64 => "Target64",
        Target::Int32 => "Target32",
    };
    RUNTIME_CLASSES
        .iter()
        .map(|class| format!("use UnWasm\\Runtime\\{};\n", class.replace("{T}", math)))
        .collect::<Vec<_>>()
        .concat()
}

pub(crate) fn is_runtime_class(name: &str) -> bool {
    RUNTIME_CLASSES
        .iter()
        .any(|class| class.rsplit('\\').next() == Some(name))
}
