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

//! Structured control flow, branches and returns.
//!
//! Only frames something branches to get a PHP construct; the others are a
//! comment. `k` counts the PHP loop constructs between a branch and its target,
//! the target included, and a comment names the target:
//!
//! | Wasm | PHP | Branch to it |
//! |---|---|---|
//! | `block` | `do { … } while (false);` | `break k;` |
//! | `loop` | `while (true) { …; break; }` | `continue k;` |
//! | `if` | `if (…) { … } else { … }`, in a `do { } while (false)` | `break k;` |
//! | `br_table` | a `switch`, one case per distinct target | `break k+1;` / `continue k+1;` |
//!
//! Values carried by a frame (block parameters and results) live in the stack
//! slot variables starting at the frame's height, so a branch only has to move
//! its operands into those slots:
//!
//! ```text
//! (func $sum (export "sum") (param $n i32) (result i32) (local $acc i32)
//!   block $exit
//!     loop $next
//!       (br_if $exit (i32.eqz (local.get $n)))
//!       (local.set $acc (i32.add (local.get $acc) (local.get $n)))
//!       (local.set $n (i32.sub (local.get $n) (i32.const 1)))
//!       br $next
//!     end
//!   end
//!   local.get $acc)
//! ```
//!
//! ```php
//! // func[0] sum
//! private function f0(int $l0): int
//! {
//!     $l1 = 0;
//!     do { // block L0
//!         while (true) { // loop L1
//!             if (($l0 === 0)) {
//!                 break 2; // -> end of block L0
//!             }
//!             $l1 = (($l1 + $l0) << 32 >> 32);
//!             $l0 = (($l0 - 1) << 32 >> 32);
//!             continue; // -> start of loop L1
//!         }
//!     } while (false);
//!     return $l1;
//! }
//! ```
//!
//! A `try_table` is a PHP `try`, whose `catch (WasmException $e)` restores the
//! call stack budget and tries the catch clauses in order; traps are another
//! class, so wasm code cannot catch them.

use wasmparser::{BlockType, BrTable, Catch, Operator, TryTable, ValType};

use crate::Error;
use crate::func::labels::Role;
use crate::func::stack::{Deps, Shape};
use crate::func::{COST, Entry, Frame, FrameKind, FuncGen};

/// `break` / `continue` with a level (omitted when it is 1).
fn kw(word: &str, levels: usize) -> String {
    if levels == 1 {
        word.to_string()
    } else {
        format!("{word} {levels}")
    }
}

impl FuncGen<'_, '_> {
    pub(in crate::func) fn control_op(&mut self, op: &Operator<'_>) -> Result<bool, Error> {
        match op {
            Operator::Nop => {}
            Operator::Unreachable => {
                self.out.line("throw Trap::unreachable();");
                self.reachable = false;
            }
            Operator::Block { blockty } => self.open_block(FrameKind::Block, *blockty),
            Operator::Loop { blockty } => self.open_block(FrameKind::Loop, *blockty),
            Operator::If { blockty } => self.open_if(*blockty),
            Operator::TryTable { try_table } => self.open_try(try_table),
            Operator::Throw { tag_index } => {
                let ft = self.m.func_type(self.m.types().tag_at(*tag_index)).clone();
                let args: Vec<String> = self
                    .popn(ft.params().len())
                    .iter()
                    .flat_map(Entry::vals)
                    .collect();
                let split = self.split_lit(&ft);
                self.out.line(format!(
                    "throw new WasmException($this->tag{tag_index}, [{}], {split});",
                    args.join(", ")
                ));
                self.reachable = false;
            }
            Operator::ThrowRef => {
                let e = self.pop();
                self.out.line(format!(
                    "throw {} ?? throw Trap::nullExceptionReference();",
                    e.val()
                ));
                self.reachable = false;
            }
            Operator::Else => self.else_branch(),
            Operator::End => self.end_frame(),
            Operator::Br { relative_depth } => {
                let stmts = self.branch(*relative_depth, 0);
                self.out.lines(stmts);
                self.reachable = false;
            }
            Operator::BrIf { relative_depth } => {
                let c = self.pop();
                let stmts = self.branch(*relative_depth, 0);
                let c = self.reclaim(c);
                self.out.guarded(&c.cond(), stmts);
            }
            Operator::BrTable { targets } => self.br_table(targets)?,
            Operator::BrOnNull { relative_depth } => {
                // the reference is tested, then kept (non-null) on the stack
                self.ensure_simple(0);
                let r = self.pop();
                let stmts = self.branch(*relative_depth, 0);
                self.out.guarded(&format!("{} === null", r.val()), stmts);
                self.push(r);
            }
            Operator::BrOnNonNull { relative_depth } => {
                // the branch carries the reference; the fall-through drops it
                self.ensure_simple(0);
                let stmts = self.branch(*relative_depth, 0);
                let r = self.pop();
                self.out.guarded(&format!("{} !== null", r.val()), stmts);
            }
            Operator::Return => {
                self.reclaim_result();
                let stmts = self.return_stmts();
                self.out.lines(stmts);
                self.reachable = false;
            }
            _ => return Ok(false),
        }
        Ok(true)
    }

    fn block_type(&self, ty: BlockType) -> (Vec<ValType>, Vec<ValType>) {
        match ty {
            BlockType::Empty => (vec![], vec![]),
            BlockType::Type(t) => (vec![], vec![t]),
            BlockType::FuncType(idx) => {
                let ft = self.m.func_type(idx);
                (ft.params().to_vec(), ft.results().to_vec())
            }
        }
    }

    /// Pushes a frame whose parameters are on top of the stack; returns whether
    /// it is wrapped, and its label.
    fn open(&mut self, kind: FrameKind, ty: BlockType) -> (bool, usize) {
        let (params, results) = self.block_type(ty);
        let label = self.next_label;
        self.next_label += 1;
        let info = self.labels[label];
        let wrapped = match info.role {
            Role::Plain => info.targeted,
            Role::Root { .. } => true,
            Role::Member { .. } => false,
        };
        let height = self.stack.len() - params.len();
        self.materialize_from(height);
        self.frames.push(Frame {
            kind,
            height,
            params,
            results,
            wrapped,
            role: info.role,
            end_reachable: false,
            has_else: false,
            label,
            bounds: self.bounds.snapshot(),
            catches: vec![],
        });
        // a loop is entered again from its branches: assume nothing there
        if kind == FrameKind::Loop {
            self.bounds.clear();
        }
        (wrapped, label)
    }

    fn open_block(&mut self, kind: FrameKind, blockty: BlockType) {
        self.flush_all();
        let (wrapped, label) = self.open(kind, blockty);
        match self.frames.last().expect("just opened").role {
            Role::Root { .. } => return self.open_region(label),
            Role::Member { .. } => {
                return self.out.line(format!("// block L{label} (region member)"));
            }
            Role::Plain => {}
        }
        let (name, construct) = if kind == FrameKind::Loop {
            ("loop", "while (true)")
        } else {
            ("block", "do")
        };
        if wrapped {
            self.out.line(format!("{construct} {{ // {name} L{label}"));
            self.out.indent();
        } else {
            self.out.line(format!("// {name} L{label}"));
        }
    }

    fn open_if(&mut self, blockty: BlockType) {
        let c = self.pop();
        self.flush_all();
        let (wrapped, label) = self.open(FrameKind::If, blockty);
        let c = self.reclaim(c);
        if wrapped {
            self.out.line(format!("do {{ // if L{label}"));
            self.out.indent();
            self.out.line(format!("if ({}) {{", c.cond()));
        } else {
            self.out
                .line(format!("if ({}) {{ // if L{label}", c.cond()));
        }
        self.out.indent();
    }

    /// A `try_table`: a PHP `try` whose `catch` (emitted at the end) runs the
    /// catch clauses (see [`Self::emit_catches`]).
    fn open_try(&mut self, try_table: &TryTable) {
        self.flush_all();
        let (wrapped, label) = self.open(FrameKind::TryTable, try_table.ty);
        self.frames
            .last_mut()
            .expect("just opened")
            .catches
            .clone_from(&try_table.catches);
        if !self.uses_try {
            self.uses_try = true;
            self.extra_vars += 2;
        }
        if wrapped {
            self.out.line(format!("do {{ // try_table L{label}"));
            self.out.indent();
        } else {
            self.out.line(format!("// try_table L{label}"));
        }
        // the stack budget of the frames an exception unwinds is restored
        self.out.line("$st = CallStack::$used;");
        self.out.line("try {");
        self.out.indent();
        self.try_depth += 1;
    }

    /// The `catch` of the `try_table` frame `idx` (on top): each catch clause
    /// in order tests the tag, moves the payload (and the exception, for the
    /// `_ref` forms) to its label's slots and branches; an exception no clause
    /// takes is rethrown.
    fn emit_catches(&mut self, idx: usize) {
        self.try_depth -= 1;
        self.out.outdent();
        self.out.line("} catch (WasmException $e) {");
        self.out.indent();
        self.out.line("CallStack::$used = $st;");
        let height = self.frames[idx].height;
        let mut caught_all = false;
        for catch in self.frames[idx].catches.clone() {
            let (tag, label, with_ref) = match catch {
                Catch::One { tag, label } => (Some(tag), label, false),
                Catch::OneRef { tag, label } => (Some(tag), label, true),
                Catch::All { label } => (None, label, false),
                Catch::AllRef { label } => (None, label, true),
            };
            if let Some(tag) = tag {
                self.out
                    .line(format!("if ($e->tag === $this->tag{tag}) {{"));
                self.out.indent();
                let ft = self.m.func_type(self.m.types().tag_at(tag)).clone();
                let params = ft.params();
                if !params.is_empty() {
                    let split = self.split_lit(&ft);
                    self.push_stmt_multi(&format!("$e->values({split})"), params);
                }
            }
            if with_ref {
                let e = Entry::new("$e".into(), ValType::EXNREF, Shape::Var, Deps::default());
                self.push(e);
            }
            // the label is outside the try_table
            let stmts = self.branch(label + 1, 0);
            self.out.lines(stmts);
            self.stack.truncate(height);
            if tag.is_some() {
                self.out.outdent();
                self.out.line("}");
            } else {
                caught_all = true;
                break;
            }
        }
        if !caught_all {
            self.out.line("throw $e;");
        }
        self.out.outdent();
        self.out.line("}");
    }

    /// Restarts the `if` frame for the else branch, with its parameters back in
    /// their slots (the branches are exclusive, so the slots are intact).
    fn else_branch(&mut self) {
        let idx = self.frames.len() - 1;
        if self.reachable {
            let stmts = self.result_moves(idx);
            self.out.lines(stmts);
            self.frames[idx].end_reachable = true;
        }
        self.bounds.join(&self.frames[idx].bounds);
        let frame = &mut self.frames[idx];
        frame.has_else = true;
        let (height, params) = (frame.height, frame.params.clone());
        self.stack.truncate(height);
        for (i, ty) in params.into_iter().enumerate() {
            let split = self.split(ty);
            self.push(Entry::slot(height + i, ty, split));
        }
        self.reachable = true;
        self.out.outdent();
        self.out.line("} else {");
        self.out.indent();
    }

    fn end_frame(&mut self) {
        let idx = self.frames.len() - 1;
        if self.frames[idx].kind == FrameKind::Func {
            if self.reachable {
                self.reclaim_result();
                let stmts = self.return_stmts();
                self.out.lines(stmts);
            }
            self.frames.pop();
            return;
        }
        if self.reachable {
            let stmts = self.result_moves(idx);
            self.out.lines(stmts);
            self.frames[idx].end_reachable = true;
            if self.frames[idx].kind == FrameKind::Loop && self.frames[idx].wrapped {
                self.out.line("break;");
            }
        }
        if self.frames[idx].kind == FrameKind::TryTable {
            self.stack.truncate(self.frames[idx].height);
            self.emit_catches(idx);
        }
        let frame = self.frames.pop().expect("validated: frame to end");
        self.stack.truncate(frame.height);
        // the end of a block or `if` is also reached by branches (or the
        // missing `else`): keep what held at the start and still holds; a
        // loop's end is reached only by falling through
        if frame.kind != FrameKind::Loop {
            self.bounds.join(&frame.bounds);
        }

        match frame.role {
            Role::Member { case, .. } => self.end_member(frame.label, case),
            Role::Root { exit } => self.end_region(frame.label, exit),
            Role::Plain => self.close_construct(&frame),
        }

        // an `if` without `else` passes its parameters through as results
        self.reachable = frame.end_reachable || (frame.kind == FrameKind::If && !frame.has_else);
        if self.reachable {
            for (i, ty) in frame.results.into_iter().enumerate() {
                let split = self.split(ty);
                self.push(Entry::slot(frame.height + i, ty, split));
            }
        }
    }

    /// Closes the PHP construct of a structured frame.
    fn close_construct(&mut self, frame: &Frame) {
        if frame.kind == FrameKind::If {
            self.out.outdent();
            self.out.line("}");
        }
        if frame.wrapped {
            self.out.outdent();
            self.out.line(if frame.kind == FrameKind::Loop {
                "}"
            } else {
                "} while (false);"
            });
        }
    }

    /// Number of PHP loop constructs from the top down to frame `idx`
    /// (inclusive).
    pub(in crate::func) fn levels(&self, idx: usize) -> usize {
        self.frames[idx..]
            .iter()
            .map(|f| match f.role {
                Role::Root { .. } => 2,
                _ => usize::from(f.wrapped),
            })
            .sum()
    }

    /// Number of values a branch to frame `idx` carries.
    fn arity(&self, idx: usize) -> usize {
        let frame = &self.frames[idx];
        if frame.kind == FrameKind::Loop {
            frame.params.len()
        } else {
            frame.results.len()
        }
    }

    /// Moves the results of frame `idx` into its slots, at its end.
    fn result_moves(&mut self, idx: usize) -> Vec<String> {
        let frame = &self.frames[idx];
        self.moves(frame.height, frame.results.len())
    }

    /// Assignments of the top `n` stack values to `$s{target}`, ... as a
    /// parallel move: when a later value reads a slot written earlier, all
    /// values go through `$x` temporaries first.
    fn moves(&mut self, target: usize, n: usize) -> Vec<String> {
        let base = self.stack.len() - n;
        let pending: Vec<(usize, &Entry)> = (0..n)
            .map(|i| (target + i, &self.stack[base + i]))
            .filter(|(t, e)| e.slot_index() != Some(*t))
            .collect();
        let conflict = pending
            .iter()
            .enumerate()
            .any(|(k, (_, e))| pending[..k].iter().any(|(t, _)| e.deps.slots.contains(t)));
        // a split i64 moves both halves, high half first (see Entry::hi)
        let assign = |target: &str, e: &Entry| {
            let mut stmts = vec![];
            if let Some(hi) = &e.hi {
                stmts.push(format!("{target}h = {hi};"));
            }
            stmts.push(format!("{target} = {};", e.val()));
            stmts
        };
        if !conflict {
            return pending
                .iter()
                .flat_map(|(t, e)| assign(&format!("$s{t}"), e))
                .collect();
        }
        let mut stmts: Vec<String> = pending
            .iter()
            .enumerate()
            .flat_map(|(j, (_, e))| assign(&format!("$x{j}"), e))
            .collect();
        for (j, (t, e)) in pending.iter().enumerate() {
            stmts.push(format!("$s{t} = $x{j};"));
            if e.is_pair() {
                stmts.push(format!("$s{t}h = $x{j}h;"));
            }
        }
        self.max_temps = self.max_temps.max(2 * pending.len());
        stmts
    }

    /// Reclaims a single result for the `return` (unless the stack budget is
    /// charged back first: the result must be evaluated before that).
    fn reclaim_result(&mut self) {
        if !self.ctx.checked && self.frames[0].results.len() == 1 {
            self.reclaim_top();
        }
    }

    /// Charges the stack budget back before the function returns.
    pub(in crate::func) fn uncharge(&self) -> Option<String> {
        self.ctx
            .checked
            .then(|| format!("CallStack::$used -= {COST};"))
    }

    fn return_stmts(&self) -> Vec<String> {
        let n = self.frames[0].results.len();
        let results = &self.stack[self.stack.len() - n..];
        let mut stmts: Vec<String> = self.uncharge().into_iter().collect();
        match results {
            [] => stmts.push(if self.tail { "return null;" } else { "return;" }.to_string()),
            // a split i64 result: the high half goes through I64::$regHi
            [r] if r.is_pair() => {
                stmts.push(format!("I64::$regHi = {};", r.hi()));
                stmts.push(format!("return {};", r.val()));
            }
            [r] => stmts.push(format!("return {};", r.val())),
            _ => {
                let values: Vec<String> = results.iter().flat_map(Entry::vals).collect();
                stmts.push(format!("return [{}];", values.join(", ")));
            }
        }
        stmts
    }

    /// Statements that branch to the label `depth` levels up. `extra` counts
    /// additional PHP constructs (a `switch`) between the branch and the frames.
    pub(in crate::func) fn branch(&mut self, depth: u32, extra: usize) -> Vec<String> {
        let idx = self.frames.len() - 1 - depth as usize;
        let levels = self.levels(idx) + extra;
        let (kind, label) = (self.frames[idx].kind, self.frames[idx].label);
        match kind {
            FrameKind::Func => self.return_stmts(),
            FrameKind::Loop => {
                let mut stmts = self.moves(self.frames[idx].height, self.arity(idx));
                stmts.push(format!(
                    "{}; // -> start of loop L{label}",
                    kw("continue", levels)
                ));
                stmts
            }
            FrameKind::Block | FrameKind::If | FrameKind::TryTable => {
                let what = match kind {
                    FrameKind::If => "if",
                    FrameKind::TryTable => "try_table",
                    _ => "block",
                };
                let mut stmts = self.moves(self.frames[idx].height, self.arity(idx));
                if let Role::Member { root, case } = self.frames[idx].role {
                    stmts.extend(self.member_jump(root, case, extra, label));
                } else {
                    stmts.push(format!(
                        "{}; // -> end of {what} L{label}",
                        kw("break", levels)
                    ));
                }
                self.frames[idx].end_reachable = true;
                stmts
            }
        }
    }

    /// A `switch` with one case group per distinct target.
    fn br_table(&mut self, targets: &BrTable<'_>) -> Result<(), Error> {
        let depths = targets.targets().collect::<Result<Vec<u32>, _>>()?;
        let default = targets.default();
        // the branch values are repeated in every case
        let arity = self.arity(self.frames.len() - 1 - default as usize);
        for from_top in 1..=arity {
            self.ensure_simple(from_top);
        }
        let idx = self.pop();
        self.reachable = false;
        if depths.iter().all(|d| *d == default) {
            let stmts = self.branch(default, 0);
            self.out.lines(stmts);
            return Ok(());
        }
        if arity == 0 && self.region_br_table(&depths, default, &idx.val()) {
            return Ok(());
        }

        self.out.line(format!("switch ({}) {{", idx.val()));
        self.out.indent();
        let mut done = vec![false; depths.len()];
        for i in 0..depths.len() {
            if done[i] || depths[i] == default {
                continue;
            }
            for j in i..depths.len() {
                if depths[j] == depths[i] {
                    done[j] = true;
                    self.out.line(format!("case {j}:"));
                }
            }
            self.case_body(depths[i]);
        }
        self.out.line("default:");
        self.case_body(default);
        self.out.outdent();
        self.out.line("}");
        Ok(())
    }

    fn case_body(&mut self, depth: u32) {
        self.out.indent();
        let stmts = self.branch(depth, 1);
        self.out.lines(stmts);
        self.out.outdent();
    }
}
