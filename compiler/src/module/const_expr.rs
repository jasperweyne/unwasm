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

//! Constant expressions (global, table and segment initialisers, segment
//! offsets) and the GC allocations they share with function bodies.

use wasmparser::{ConstExpr, Operator};

use super::ModuleInfo;
use crate::php;
use crate::{Error, Target};

/// A PHP expression for a constant expression (globals, offsets, elements,
/// table initialisers). On the `Int32` target an i64 is an `I64` instance.
pub(crate) fn const_expr(
    expr: &ConstExpr<'_>,
    m: &ModuleInfo<'_>,
    target: Target,
) -> Result<String, Error> {
    let int32 = target == Target::Int32;
    let mut stack: Vec<String> = vec![];
    for op in expr.get_operators_reader() {
        let op = op?;
        let value = match op {
            Operator::I32Const { value } => php::i32_lit(value),
            Operator::I64Const { value } if int32 => {
                let (lo, hi) = php::split_i64(value);
                format!("new I64({}, {})", php::i32_lit(lo), php::i32_lit(hi))
            }
            Operator::I64Const { value } => php::i64_lit(value),
            Operator::F64Const { value } if int32 => php::f64_expr32(value.bits()),
            Operator::F32Const { value } => php::f32_expr(value.bits()),
            Operator::F64Const { value } => php::f64_expr(value.bits()),
            Operator::V128Const { value } => php::str_lit(value.bytes()),
            Operator::GlobalGet { global_index } => format!("$this->g{global_index}"),
            Operator::RefNull { .. } => "null".to_string(),
            Operator::RefFunc { function_index } => {
                format!("$this->funcRef({function_index})")
            }
            // extended constant expressions
            Operator::I32Add | Operator::I32Sub | Operator::I32Mul => {
                let b = stack.pop().expect("validated");
                let a = stack.pop().expect("validated");
                match (op, int32) {
                    (Operator::I32Mul, true) => format!("I32::mul({a}, {b})"),
                    (Operator::I32Add, true) => format!("I32::wrap({a} + {b})"),
                    (Operator::I32Sub, true) => format!("I32::wrap({a} - {b})"),
                    // the product of two i32s fits a 64-bit int
                    (Operator::I32Mul, false) => format!("(({a} * {b}) << 32 >> 32)"),
                    (Operator::I32Add, false) => format!("(({a} + {b}) << 32 >> 32)"),
                    _ => format!("(({a} - {b}) << 32 >> 32)"),
                }
            }
            Operator::I64Add | Operator::I64Sub | Operator::I64Mul => {
                let b = stack.pop().expect("validated");
                let a = stack.pop().expect("validated");
                let f = match op {
                    Operator::I64Add => "add",
                    Operator::I64Sub => "sub",
                    _ => "mul",
                };
                if int32 {
                    format!("I64::{f}Boxed({a}, {b})")
                } else {
                    format!("I64::{f}({a}, {b})")
                }
            }
            Operator::End => break,
            other => const_gc(&other, &mut stack, m, int32).ok_or_else(|| {
                Error::Unsupported(format!("constant expression operator {other:?}"))
            })?,
        };
        stack.push(value);
    }
    stack
        .pop()
        .ok_or_else(|| Error::Malformed("empty constant expression".into()))
}

/// The GC (3.0) instructions allowed in constant expressions; `None` for any
/// other operator.
fn const_gc(
    op: &Operator<'_>,
    stack: &mut Vec<String>,
    m: &ModuleInfo<'_>,
    int32: bool,
) -> Option<String> {
    Some(match *op {
        Operator::RefI31 => i31(&stack.pop().expect("validated")),
        Operator::AnyConvertExtern => {
            format!("Gc::internalize({})", stack.pop().expect("validated"))
        }
        Operator::ExternConvertAny => {
            format!("Gc::externalize({})", stack.pop().expect("validated"))
        }
        Operator::StructNew { struct_type_index } => {
            let n = m.struct_fields(struct_type_index).len();
            let args = stack.split_off(stack.len() - n);
            new_struct(m, struct_type_index, &operands(args))
        }
        Operator::StructNewDefault { struct_type_index } => {
            default_struct(m, struct_type_index, int32)
        }
        Operator::ArrayNew { array_type_index } => {
            let n = stack.pop().expect("validated");
            let init = stack.pop().expect("validated");
            new_array(m, array_type_index, &n, &[init])
        }
        Operator::ArrayNewDefault { array_type_index } => {
            let n = stack.pop().expect("validated");
            default_array(m, array_type_index, &n, int32)
        }
        Operator::ArrayNewFixed {
            array_type_index,
            array_size,
        } => {
            let args = stack.split_off(stack.len() - array_size as usize);
            fixed_array(m, array_type_index, &operands(args))
        }
        _ => return None,
    })
}

/// An i31 reference: the low 31 bits of an i32, sign-extended (a PHP int).
pub(crate) fn i31(v: &str) -> String {
    format!("((({v} & 0x7FFFFFFF) ^ 0x40000000) - 0x40000000)")
}

/// Constant expression values as allocation operands (one PHP value each).
fn operands(values: Vec<String>) -> Vec<Vec<String>> {
    values.into_iter().map(|v| vec![v]).collect()
}

/// A new struct of a type, from the PHP values of its field operands (two for a
/// split i64).
pub(crate) fn new_struct(m: &ModuleInfo<'_>, ty: u32, operands: &[Vec<String>]) -> String {
    let values: Vec<String> = m
        .struct_fields(ty)
        .iter()
        .zip(operands)
        .map(|(f, v)| ModuleInfo::field_value(*f, v))
        .collect();
    format!("new GcStruct({}, [{}])", m.key_lit(ty), values.join(", "))
}

/// A new struct of a type with default field values.
pub(crate) fn default_struct(m: &ModuleInfo<'_>, ty: u32, int32: bool) -> String {
    let values: Vec<String> = m
        .struct_fields(ty)
        .iter()
        .map(|f| ModuleInfo::field_zero(*f, int32))
        .collect();
    format!("new GcStruct({}, [{}])", m.key_lit(ty), values.join(", "))
}

/// A new array of a type with `n` elements set to the operand `init`.
pub(crate) fn new_array(m: &ModuleInfo<'_>, ty: u32, n: &str, init: &[String]) -> String {
    let init = ModuleInfo::field_value(m.array_field(ty), init);
    format!("Gc::newArray({}, {n}, {init})", m.key_lit(ty))
}

/// A new array of a type with `n` elements set to the default value.
pub(crate) fn default_array(m: &ModuleInfo<'_>, ty: u32, n: &str, int32: bool) -> String {
    let init = ModuleInfo::field_zero(m.array_field(ty), int32);
    format!("Gc::newArray({}, {n}, {init})", m.key_lit(ty))
}

/// A new array of a type from the PHP values of its element operands.
pub(crate) fn fixed_array(m: &ModuleInfo<'_>, ty: u32, operands: &[Vec<String>]) -> String {
    let f = m.array_field(ty);
    let values: Vec<String> = operands
        .iter()
        .map(|v| ModuleInfo::field_value(f, v))
        .collect();
    format!("new GcArray({}, [{}])", m.key_lit(ty), values.join(", "))
}
