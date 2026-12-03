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

//! Reference and table instructions (WebAssembly 2.0).
//!
//! Table accesses are method calls on the runtime `Table`, which checks bounds
//! before writing anything.

use wasmparser::{Operator, RefType, ValType};

use crate::func::FuncGen;
use crate::func::stack::Entry;

impl FuncGen<'_, '_> {
    /// Handles `ref.*`, `table.*` and `elem.drop`.
    pub(in crate::func) fn table_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::RefNull { hty } => {
                let ty = ValType::Ref(RefType::new(true, *hty).expect("validated: ref type"));
                self.push(Entry::konst("null".into(), ty));
            }
            Operator::RefAsNonNull => {
                let a = self.pop();
                let expr = format!("({} ?? throw Trap::nullReference())", a.val());
                self.push_stmt(&expr, a.ty);
            }
            Operator::RefIsNull => {
                self.unop(ValType::I32, true, |a| format!("({a} === null)"));
            }
            Operator::RefFunc { function_index } => {
                // references are created once and cached: pure
                let expr = format!("$this->funcRef({function_index})");
                self.push_expr(expr, ValType::FUNCREF, false, &[]);
            }
            Operator::TableGet { table } => {
                let i = self.pop();
                let ty = ValType::Ref(self.m.types().table_at(*table).element_type);
                let i = self.index_arg(&i, self.table64(*table));
                self.push_stmt(&format!("$this->tab{table}->get({i})"), ty);
            }
            Operator::TableSet { table } => {
                let v = self.pop();
                let i = self.pop();
                self.out.line(format!(
                    "$this->tab{table}->set({}, {});",
                    self.index_arg(&i, self.table64(*table)),
                    v.val()
                ));
            }
            Operator::TableSize { table } => {
                let expr = format!("\\count($this->tab{table}->elements)");
                self.push_index_result(&expr, self.table64(*table));
            }
            Operator::TableGrow { table } => {
                let n = self.pop();
                let init = self.pop();
                let is64 = self.table64(*table);
                let expr = format!(
                    "$this->tab{table}->grow({}, {})",
                    self.index_arg(&n, is64),
                    init.val()
                );
                self.push_index_result(&expr, is64);
            }
            Operator::TableFill { table } => {
                let (n, v, i) = (self.pop(), self.pop(), self.pop());
                let is64 = self.table64(*table);
                self.out.line(format!(
                    "$this->tab{table}->fill({}, {}, {});",
                    self.index_arg(&i, is64),
                    v.val(),
                    self.index_arg(&n, is64)
                ));
            }
            Operator::TableCopy {
                dst_table,
                src_table,
            } => {
                let (d64, s64) = (self.table64(*dst_table), self.table64(*src_table));
                let args = self.range_args(d64, s64, d64 && s64);
                self.out.line(format!(
                    "$this->tab{dst_table}->copyFrom($this->tab{src_table}, {args});"
                ));
            }
            Operator::TableInit { elem_index, table } => {
                let args = self.range_args(self.table64(*table), false, false);
                self.out.line(format!(
                    "$this->tab{table}->init($this->elem{elem_index}, {args});"
                ));
            }
            Operator::ElemDrop { elem_index } => {
                self.out.line(format!("$this->elem{elem_index} = [];"));
            }
            _ => return false,
        }
        true
    }

    /// Pops the `dest, src, count` operands of a copy or init instruction, each
    /// of a 64-bit index type or not.
    pub(in crate::func) fn range_args(&mut self, d64: bool, s64: bool, n64: bool) -> String {
        let (n, s, d) = (self.pop(), self.pop(), self.pop());
        format!(
            "{}, {}, {}",
            self.index_arg(&d, d64),
            self.index_arg(&s, s64),
            self.index_arg(&n, n64)
        )
    }

    /// An index or count operand of a memory or table with a 64-bit (`is64`) or
    /// 32-bit index type: an int that equals the unsigned value, or is negative
    /// when the value does not fit (which the runtime and the generated bounds
    /// checks treat as out of bounds). On the `Int32` target a 64-bit operand
    /// fits only when its high half is 0.
    pub(in crate::func) fn index_arg(&self, e: &Entry, is64: bool) -> String {
        if !is64 {
            return self.u32_arg(e);
        }
        match &e.hi {
            Some(hi) if hi != "0" => format!("({hi} === 0 ? {} : -1)", e.val()),
            _ => e.val(),
        }
    }

    /// Pushes the result of a size or grow operation (an index-typed value, or
    /// -1), evaluated now.
    pub(in crate::func) fn push_index_result(&mut self, expr: &str, is64: bool) {
        if is64 && self.int32 {
            // the result is below 2^31, or -1
            self.push_stmt_hi(expr, ValType::I64, Some("({lo} >> 31)"));
        } else {
            self.push_stmt(expr, if is64 { ValType::I64 } else { ValType::I32 });
        }
    }

    pub(in crate::func) fn table64(&self, table: u32) -> bool {
        self.m.types().table_at(table).table64
    }

    pub(in crate::func) fn mem64(&self, mem: u32) -> bool {
        self.m.types().memory_at(mem).memory64
    }

    /// An i32 operand used as an unsigned index or count. On the `Int64` target
    /// it is made unsigned; on the `Int32` target it is passed as is, and the
    /// runtime treats a negative value (2^31 or more) as out of bounds.
    pub(in crate::func) fn u32_arg(&self, e: &Entry) -> String {
        if self.int32 || e.is_bool {
            // a bool is 0 or 1
            return e.val();
        }
        match e.i32_const() {
            Some(c) => c.cast_unsigned().to_string(),
            None => format!("({} & 0xFFFFFFFF)", e.raw().0),
        }
    }
}
