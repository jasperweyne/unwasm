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

//! GC instructions (3.0): structs, arrays, i31 references, casts and the extern
//! conversions.
//!
//! A struct is a `GcStruct` and an array a `GcArray`, objects holding the
//! canonical key of their type and their fields or elements in a PHP array; an
//! i31 is a PHP int. Reads (which may trap on null or out of bounds) are
//! statements; allocations, `ref.i31`, `ref.test` and `ref.eq` are pure.

use wasmparser::{AbstractHeapType, FieldType, HeapType, Operator, RefType, StorageType, ValType};

use super::int32::sext;
use crate::func::FuncGen;
use crate::func::stack::Entry;
use crate::module::{self, ModuleInfo, TypeKind};

impl FuncGen<'_, '_> {
    pub(in crate::func) fn gc_op(&mut self, op: &Operator<'_>) -> bool {
        self.gc_struct(op) || self.gc_array(op) || self.gc_array_bulk(op) || self.gc_ref(op)
    }

    fn gc_struct(&mut self, op: &Operator<'_>) -> bool {
        match *op {
            Operator::StructNew { struct_type_index } => {
                let args = self.popn(self.m.struct_fields(struct_type_index).len());
                let vals: Vec<Vec<String>> = args.iter().map(Entry::vals).collect();
                let expr = module::new_struct(self.m, struct_type_index, &vals);
                self.push_expr(expr, STRUCT_REF, false, &args);
            }
            Operator::StructNewDefault { struct_type_index } => {
                let expr = module::default_struct(self.m, struct_type_index, self.int32);
                self.push_expr(expr, STRUCT_REF, false, &[]);
            }
            Operator::StructGet {
                struct_type_index,
                field_index,
            }
            | Operator::StructGetS {
                struct_type_index,
                field_index,
            }
            | Operator::StructGetU {
                struct_type_index,
                field_index,
            } => {
                let f = self.m.struct_fields(struct_type_index)[field_index as usize];
                let s = self.pop();
                let read = format!(
                    "({} ?? throw Trap::nullStructReference())->fields[{field_index}]",
                    s.val()
                );
                let signed = matches!(op, Operator::StructGetS { .. });
                self.push_field(f, &read, signed);
            }
            Operator::StructSet {
                struct_type_index,
                field_index,
            } => {
                let f = self.m.struct_fields(struct_type_index)[field_index as usize];
                let v = self.pop();
                let s = self.pop();
                // `$o`: the value expression may use `$t`
                self.out.line(format!(
                    "$o = {} ?? throw Trap::nullStructReference();",
                    s.val()
                ));
                self.out.line(format!(
                    "$o->fields[{field_index}] = {};",
                    ModuleInfo::field_value(f, &v.vals())
                ));
            }
            _ => return false,
        }
        true
    }

    fn gc_array(&mut self, op: &Operator<'_>) -> bool {
        match *op {
            Operator::ArrayNew { array_type_index } => {
                let n = self.pop();
                let init = self.pop();
                let expr =
                    module::new_array(self.m, array_type_index, &self.u32_arg(&n), &init.vals());
                // may fail to allocate
                self.push_stmt(&expr, ARRAY_REF);
            }
            Operator::ArrayNewDefault { array_type_index } => {
                let n = self.pop();
                let n = self.u32_arg(&n);
                let expr = module::default_array(self.m, array_type_index, &n, self.int32);
                self.push_stmt(&expr, ARRAY_REF);
            }
            Operator::ArrayNewFixed {
                array_type_index,
                array_size,
            } => {
                let args = self.popn(array_size as usize);
                let vals: Vec<Vec<String>> = args.iter().map(Entry::vals).collect();
                let expr = module::fixed_array(self.m, array_type_index, &vals);
                self.push_expr(expr, ARRAY_REF, false, &args);
            }
            Operator::ArrayNewData {
                array_type_index,
                array_data_index,
            } => {
                let (n, s) = (self.pop(), self.pop());
                let expr = format!(
                    "Gc::newData({}, $this->data{array_data_index}, {}, {}, '{}')",
                    self.m.key_lit(array_type_index),
                    self.u32_arg(&s),
                    self.u32_arg(&n),
                    self.elem_code(array_type_index)
                );
                self.push_stmt(&expr, ARRAY_REF);
            }
            Operator::ArrayNewElem {
                array_type_index,
                array_elem_index,
            } => {
                let (n, s) = (self.pop(), self.pop());
                let expr = format!(
                    "Gc::newElem({}, $this->elem{array_elem_index}, {}, {})",
                    self.m.key_lit(array_type_index),
                    self.u32_arg(&s),
                    self.u32_arg(&n)
                );
                self.push_stmt(&expr, ARRAY_REF);
            }
            Operator::ArrayGet { array_type_index }
            | Operator::ArrayGetS { array_type_index }
            | Operator::ArrayGetU { array_type_index } => {
                let f = self.m.array_field(array_type_index);
                self.flush_where(|e| e.deps.ea);
                let i = self.pop();
                let a = self.pop();
                self.array_check(&a, &i);
                let signed = matches!(op, Operator::ArrayGetS { .. });
                self.push_field(f, "$o->elements[$ea]", signed);
            }
            Operator::ArraySet { array_type_index } => {
                let f = self.m.array_field(array_type_index);
                self.flush_where(|e| e.deps.ea);
                let v = self.pop();
                let i = self.pop();
                let a = self.pop();
                self.array_check(&a, &i);
                self.out.line(format!(
                    "$o->elements[$ea] = {};",
                    ModuleInfo::field_value(f, &v.vals())
                ));
            }
            Operator::ArrayLen => {
                let a = self.pop();
                let expr = format!(
                    "\\count(({} ?? throw Trap::nullArrayReference())->elements)",
                    a.val()
                );
                self.push_stmt(&expr, ValType::I32);
            }
            _ => return false,
        }
        true
    }

    /// Bulk array instructions: fill, copy and segment initialisation.
    fn gc_array_bulk(&mut self, op: &Operator<'_>) -> bool {
        match *op {
            Operator::ArrayFill { array_type_index } => {
                let field = self.m.array_field(array_type_index);
                let (len, value, dest, array) = (self.pop(), self.pop(), self.pop(), self.pop());
                self.out.line(format!(
                    "Gc::fill({}, {}, {}, {});",
                    array.val(),
                    self.u32_arg(&dest),
                    ModuleInfo::field_value(field, &value.vals()),
                    self.u32_arg(&len)
                ));
            }
            Operator::ArrayCopy { .. } => {
                let (n, s, src, d, dst) =
                    (self.pop(), self.pop(), self.pop(), self.pop(), self.pop());
                self.out.line(format!(
                    "Gc::copy({}, {}, {}, {}, {});",
                    dst.val(),
                    self.u32_arg(&d),
                    src.val(),
                    self.u32_arg(&s),
                    self.u32_arg(&n)
                ));
            }
            Operator::ArrayInitData {
                array_type_index,
                array_data_index,
            } => {
                let (n, s, d, a) = (self.pop(), self.pop(), self.pop(), self.pop());
                self.out.line(format!(
                    "Gc::initData({}, {}, $this->data{array_data_index}, {}, {}, '{}');",
                    a.val(),
                    self.u32_arg(&d),
                    self.u32_arg(&s),
                    self.u32_arg(&n),
                    self.elem_code(array_type_index)
                ));
            }
            Operator::ArrayInitElem {
                array_elem_index, ..
            } => {
                let (n, s, d, a) = (self.pop(), self.pop(), self.pop(), self.pop());
                self.out.line(format!(
                    "Gc::initElem({}, {}, $this->elem{array_elem_index}, {}, {});",
                    a.val(),
                    self.u32_arg(&d),
                    self.u32_arg(&s),
                    self.u32_arg(&n)
                ));
            }
            _ => return false,
        }
        true
    }

    fn gc_ref(&mut self, op: &Operator<'_>) -> bool {
        match *op {
            Operator::RefI31 => {
                self.unop(ValType::Ref(RefType::I31), false, module::i31);
            }
            Operator::I31GetS | Operator::I31GetU => {
                let a = self.pop();
                let v = format!("({} ?? throw Trap::nullI31Reference())", a.val());
                let expr = if matches!(op, Operator::I31GetU) {
                    format!("({v} & 0x7FFFFFFF)")
                } else {
                    v
                };
                self.push_stmt(&expr, ValType::I32);
            }
            Operator::RefEq => self.binop(ValType::I32, true, |a, b| format!("({a} === {b})")),
            Operator::AnyConvertExtern => {
                let ty = ValType::Ref(RefType::ANYREF);
                self.unop(ty, false, |a| format!("Gc::internalize({a})"));
            }
            Operator::ExternConvertAny => {
                let ty = ValType::Ref(RefType::EXTERNREF);
                self.unop(ty, false, |a| format!("Gc::externalize({a})"));
            }
            Operator::RefTestNonNull { hty } | Operator::RefTestNullable { hty } => {
                let nullable = matches!(op, Operator::RefTestNullable { .. });
                let rt = RefType::new(nullable, hty).expect("validated: ref type");
                self.ensure_simple(0);
                let a = self.pop();
                let test = self.ref_test(&a.val(), rt);
                self.push_expr(test, ValType::I32, true, &[a]);
            }
            Operator::RefCastNonNull { hty } | Operator::RefCastNullable { hty } => {
                let nullable = matches!(op, Operator::RefCastNullable { .. });
                let rt = RefType::new(nullable, hty).expect("validated: ref type");
                self.ensure_simple(0);
                let a = self.pop();
                let test = self.ref_test(&a.val(), rt);
                let expr = format!("({test} ? {} : throw Trap::castFailure())", a.val());
                self.push_stmt(&expr, ValType::Ref(rt));
            }
            Operator::BrOnCast {
                relative_depth,
                to_ref_type,
                ..
            }
            | Operator::BrOnCastFail {
                relative_depth,
                to_ref_type,
                ..
            } => {
                // the branch carries the reference, which also stays on the
                // stack when the branch is not taken
                self.ensure_simple(0);
                let v = self.stack.last().expect("validated").val();
                let test = self.ref_test(&v, to_ref_type);
                let cond = if matches!(op, Operator::BrOnCast { .. }) {
                    test
                } else {
                    format!("!{test}")
                };
                let stmts = self.branch(relative_depth, 0);
                self.out.guarded(&cond, stmts);
            }
            _ => return false,
        }
        true
    }

    fn elem_code(&self, ty: u32) -> &'static str {
        ModuleInfo::elem_code(self.m.array_field(ty), self.int32)
    }

    /// Checks an array operand and index: `$o` is then the array and `$ea` the
    /// index, in bounds. Entries reading `$ea` are settled first.
    fn array_check(&mut self, a: &Entry, i: &Entry) {
        let idx = self.u32_arg(i);
        self.out.line(format!(
            "$o = {} ?? throw Trap::nullArrayReference();",
            a.val()
        ));
        // on the Int32 target an index of 2^31 or more is negative
        let cond = if self.int32 {
            format!("($ea = {idx}) < 0 || $ea >= \\count($o->elements)")
        } else {
            format!("($ea = {idx}) >= \\count($o->elements)")
        };
        self.out.guarded(&cond, ["throw Trap::arrayOutOfBounds();"]);
    }

    /// Pushes a field (or element) read: packed values are extended, a split
    /// i64 is read from its `I64` instance.
    fn push_field(&mut self, f: FieldType, read: &str, signed: bool) {
        match f.element_type {
            StorageType::I8 | StorageType::I16 => {
                let bits = if f.element_type == StorageType::I8 {
                    8
                } else {
                    16
                };
                let expr = if signed {
                    sext(read, bits)
                } else {
                    read.to_string()
                };
                self.push_stmt(&expr, ValType::I32);
            }
            StorageType::Val(ValType::I64) if self.int32 => {
                self.push_stmt_hi(&format!("($t = {read})->lo"), ValType::I64, Some("$t->hi"));
            }
            StorageType::Val(t) => self.push_stmt(read, t),
        }
    }

    /// A PHP condition testing whether the value `v` (a simple expression, read
    /// several times) has the reference type `rt` (`ref.test`).
    fn ref_test(&self, v: &str, rt: RefType) -> String {
        let heap = match rt.heap_type() {
            HeapType::Abstract { ty, .. } => match ty {
                AbstractHeapType::Any
                | AbstractHeapType::Func
                | AbstractHeapType::Extern
                | AbstractHeapType::Exn => "true".to_string(),
                AbstractHeapType::Eq => {
                    format!("(\\is_int({v}) || {v} instanceof GcStruct || {v} instanceof GcArray)")
                }
                AbstractHeapType::I31 => format!("\\is_int({v})"),
                AbstractHeapType::Struct => format!("{v} instanceof GcStruct"),
                AbstractHeapType::Array => format!("{v} instanceof GcArray"),
                _ => "false".to_string(),
            },
            HeapType::Concrete(i) | HeapType::Exact(i) => {
                let key = self.m.key_lit(i);
                // a final type has no subtypes
                let ty = if self.m.is_final(i) {
                    format!("{v}->type === {key}")
                } else {
                    format!("({v}->type === {key} || isset(Types::$supers[{v}->type][{key}]))")
                };
                match self.m.type_kind(i) {
                    TypeKind::Func => ty,
                    TypeKind::Struct => format!("({v} instanceof GcStruct && {ty})"),
                    TypeKind::Array => format!("({v} instanceof GcArray && {ty})"),
                }
            }
        };
        match (rt.is_nullable(), heap.as_str()) {
            (true, "true") => "true".to_string(),
            (true, "false") => format!("({v} === null)"),
            (true, _) => format!("({v} === null || {heap})"),
            (false, "true") => format!("({v} !== null)"),
            (false, "false") => "false".to_string(),
            (false, _) => format!("({v} !== null && {heap})"),
        }
    }
}

/// The types allocations are tracked with (only the PHP form matters).
const STRUCT_REF: ValType = ValType::Ref(RefType::STRUCT);
const ARRAY_REF: ValType = ValType::Ref(RefType::ARRAY);
