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

//! Parametric and variable operators.

use wasmparser::Operator;

use crate::func::{Entry, FuncGen};

impl FuncGen<'_, '_> {
    /// Handles `drop`, `select` and local/global access.
    pub(in crate::func) fn variable_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::Drop => {
                // the effects of a statement stay; its value is unused
                let v = self.pop();
                if let Some(expr) = self.take_stmt(&v) {
                    self.out.line(format!("{expr};"));
                }
            }
            Operator::Select | Operator::TypedSelect { .. } => {
                let n = self.stack.len();
                if self.stack[n - 2].is_pair() {
                    // the condition is evaluated for both halves
                    self.ensure_simple(0);
                }
                let c = self.pop();
                let (a, b) = self.pop2();
                let expr = format!("({} ? {} : {})", c.cond(), a.val(), b.val());
                if let (Some(ah), Some(bh)) = (&a.hi, &b.hi) {
                    let hi = format!("({} ? {ah} : {bh})", c.cond());
                    self.push_pair(expr, hi, &[a, b, c]);
                } else {
                    let ty = a.ty;
                    self.push_expr(expr, ty, false, &[a, b, c]);
                }
            }
            Operator::LocalGet { local_index } => {
                let ty = self.local_types[*local_index as usize];
                let split = self.split(ty);
                self.push(Entry::local(*local_index, ty, split));
            }
            Operator::LocalSet { local_index } | Operator::LocalTee { local_index } => {
                let n = *local_index;
                let v = self.pop();
                self.flush_where(|e| e.deps.locals.contains(&n));
                self.bounds.local_written(n);
                let v = self.reclaim(v);
                // high half first (see Entry::hi)
                if let Some(hi) = &v.hi {
                    self.out.line(format!("$l{n}h = {hi};"));
                }
                self.out.line(format!("$l{n} = {};", v.val()));
                if matches!(op, Operator::LocalTee { .. }) {
                    self.push(Entry::local(n, v.ty, v.is_pair()));
                }
            }
            Operator::GlobalGet { global_index } => {
                let ty = self.m.global_type(*global_index);
                let split = self.split(ty);
                self.push(Entry::global(*global_index, ty, split));
            }
            Operator::GlobalSet { global_index } => {
                let v = self.pop();
                self.flush_where(|e| e.deps.globals);
                let v = self.reclaim(v);
                // a split i64 global holds an I64 instance
                let value = match &v.hi {
                    Some(hi) => format!("new I64({}, {hi})", v.val()),
                    None => v.val(),
                };
                self.out.line(format!("$this->g{global_index} = {value};"));
            }
            _ => return false,
        }
        true
    }
}
