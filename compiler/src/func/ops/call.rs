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

//! Direct, indirect and reference calls, and tail calls.
//!
//! A function with several results returns a PHP array, which the caller
//! destructures into consecutive stack slots.
//!
//! Tail calls use a trampoline, as PHP has none: a function that makes tail
//! calls is emitted as a body `t{i}`, which returns a `TailCall` (callee and
//! arguments) instead of making the call, and a trampoline `f{i}` that makes
//! the calls until a result comes back. A tail call to a function without tail
//! calls of its own is made directly, as that adds a bounded number of frames
//! (but not inside `try_table`, whose handlers must not see the callee's
//! exceptions).

use wasmparser::{FuncType, Operator};

use crate::func::{self, Entry, FuncGen};
use crate::{module, php};

impl FuncGen<'_, '_> {
    /// Handles `call` and `call_indirect`.
    pub(in crate::func) fn call_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::Call { function_index } => {
                let ft = self.m.type_of_func(*function_index).clone();
                let args = self.call_args(&ft, true);
                let call = self.call_expr(*function_index, &args);
                self.call_result(&ft, &call);
            }
            Operator::CallIndirect {
                type_index,
                table_index,
            } => {
                let ft = self.m.func_type(*type_index).clone();
                let idx = self.pop();
                let args = self.call_args(&ft, false);
                // the callee may use the other calling convention for i64s
                let split = self.split_lit(&ft);
                let idx = self.index_arg(&idx, self.table64(*table_index));
                let call = format!(
                    "(self::callIndirect($this->tab{table_index}, {idx}, {}, {split}))({})",
                    self.m.key_lit(*type_index),
                    args.join(", ")
                );
                self.call_result(&ft, &call);
            }
            Operator::CallRef { type_index } => {
                let ft = self.m.func_type(*type_index).clone();
                let r = self.pop();
                let args = self.call_args(&ft, false);
                let callee = self.ref_callee(&r, &ft);
                self.call_result(&ft, &format!("({callee})({})", args.join(", ")));
            }
            Operator::ReturnCall { function_index } => {
                let ft = self.m.type_of_func(*function_index).clone();
                // a direct call is made after the budget is charged back
                let args = self.call_args(&ft, !self.ctx.checked);
                let f = *function_index;
                if self.m.is_imported_func(f) {
                    // the body when the provider makes tail calls (perhaps back
                    // to this module), so chains across modules stay in
                    // constant stack depth
                    let split = self.split_lit(&ft);
                    self.tail_call(
                        &format!("self::tailTarget($this->refs[{f}], {split})"),
                        &args,
                    );
                } else if self.ctx.tail_funcs[(f - self.m.num_imported_funcs) as usize] {
                    self.tail_call(&format!("$this->funcRef({f})->tail"), &args);
                } else if self.try_depth == 0 {
                    // bounded: the callee makes no tail calls
                    let call = self.call_expr(f, &args);
                    self.return_value(&ft, &call);
                } else {
                    let callee = format!("{}::f{f}(...)", self.chunk_class(f));
                    self.tail_call(&callee, &func::this_first(&args));
                }
            }
            Operator::ReturnCallIndirect {
                type_index,
                table_index,
            } => {
                let ft = self.m.func_type(*type_index).clone();
                let idx = self.pop();
                let args = self.call_args(&ft, false);
                let idx = self.index_arg(&idx, self.table64(*table_index));
                let key = self.m.key_lit(*type_index);
                let split = self.split_lit(&ft);
                let callee = format!(
                    "self::tailTarget(self::indirectRef($this->tab{table_index}, {idx}, {key}), {split})"
                );
                self.tail_call(&callee, &args);
            }
            Operator::ReturnCallRef { type_index } => {
                let ft = self.m.func_type(*type_index).clone();
                let r = self.pop();
                let args = self.call_args(&ft, false);
                let split = self.split_lit(&ft);
                let callee = format!(
                    "self::tailTarget(({} ?? throw Trap::nullFunctionReference()), {split})",
                    r.val()
                );
                self.tail_call(&callee, &args);
            }
            _ => return false,
        }
        true
    }

    /// The callable of a function reference operand of `call_ref`, in this
    /// target's calling convention; traps on null.
    fn ref_callee(&self, r: &Entry, ft: &FuncType) -> String {
        let r = format!("({} ?? throw Trap::nullFunctionReference())", r.val());
        module::callable(&r, ft, self.int32)
    }

    /// `true` when calls of type `ft` use the split calling convention.
    pub(in crate::func) fn split_lit(&self, ft: &FuncType) -> &'static str {
        php::bool_lit(module::split_abi(ft, self.int32))
    }

    /// A direct call: a closure call for an imported function, a static call for
    /// a defined one.
    fn call_expr(&self, f: u32, args: &[String]) -> String {
        if self.m.is_imported_func(f) {
            format!("($this->fn{f})({})", args.join(", "))
        } else {
            let args = func::this_first(args).join(", ");
            format!("{}::f{f}({args})", self.chunk_class(f))
        }
    }

    /// The chunk class of a defined function: `self` for this function's.
    fn chunk_class(&self, f: u32) -> String {
        match self.ctx.chunks[(f - self.m.num_imported_funcs) as usize] {
            k if k == self.chunk => "self".to_string(),
            k => module::chunk_class(self.ctx.class_name, k),
        }
    }

    /// Ends the function with a tail call through the trampoline.
    fn tail_call(&mut self, callee: &str, args: &[String]) {
        let uncharge = self.uncharge();
        self.out.lines(uncharge);
        self.out.line(format!(
            "return new TailCall({callee}, [{}]);",
            args.join(", ")
        ));
        self.reachable = false;
    }

    /// Ends the function returning the result of a call (a direct tail call).
    fn return_value(&mut self, ft: &FuncType, call: &str) {
        let uncharge = self.uncharge();
        self.out.lines(uncharge);
        if ft.results().is_empty() {
            self.out.line(format!("{call};"));
            self.out.line("return null;");
        } else {
            self.out.line(format!("return {call};"));
        }
        self.reachable = false;
    }

    /// Pops the arguments of a call. Entries reading globals or memory are
    /// materialized because the callee may change them. With `reclaim`, the
    /// last argument may be the statement just written (see [`FuncGen::reclaim`]):
    /// only for a call that evaluates its arguments before anything else.
    fn call_args(&mut self, ft: &FuncType, reclaim: bool) -> Vec<String> {
        let mut args = self.popn(ft.params().len());
        self.flush_where(|e| e.deps.globals || e.deps.memory);
        if reclaim {
            if let Some(last) = args.pop() {
                args.push(self.reclaim(last));
            }
        }
        // a split i64 takes two arguments
        args.iter().flat_map(Entry::vals).collect()
    }

    fn call_result(&mut self, ft: &FuncType, call: &str) {
        match ft.results() {
            [] => self.out.line(format!("{call};")),
            [t] => self.push_stmt(call, *t),
            results => self.push_stmt_multi(call, results),
        }
    }
}
