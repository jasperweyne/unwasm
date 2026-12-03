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

//! The symbolic operand stack.
//!
//! Entries are PHP expressions plus what they read (locals, slots, globals,
//! memory, `$ea`), so that a write first materializes the entries reading what
//! it writes: stores, bulk operations, `memory.grow` and calls write memory,
//! the next checked access writes `$ea`. Control flow materializes everything.
//! A statement written for an effectful operation can be taken back into its
//! consumer (see [`FuncGen::reclaim`]).

use wasmparser::ValType;

use super::{FuncGen, LastStmt};

/// Expressions nested deeper than this are stored in their stack slot.
const MAX_NEST: u32 = 16;

/// The form of an entry's expression.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Shape {
    /// A literal: never needs materializing before control flow.
    Const,
    /// Exactly the stack slot variable `$s{d}`.
    Slot(usize),
    /// A local or global variable.
    Var,
    /// A compound expression: not safe to evaluate more than once.
    Expr,
}

/// The mutable state an expression reads.
#[derive(Clone, Debug, Default)]
pub(super) struct Deps {
    pub(super) locals: Vec<u32>,
    pub(super) slots: Vec<usize>,
    pub(super) globals: bool,
    /// Linear memory contents (a load).
    pub(super) memory: bool,
    /// The scratch address `$ea` (a load at a checked address).
    pub(super) ea: bool,
}

impl Deps {
    fn extend(&mut self, other: &Deps) {
        self.locals.extend_from_slice(&other.locals);
        self.slots.extend_from_slice(&other.slots);
        self.globals |= other.globals;
        self.memory |= other.memory;
        self.ea |= other.ea;
    }
}

/// One operand stack value.
#[derive(Clone, Debug)]
pub(super) struct Entry {
    /// PHP expression (atomic: a variable, literal, call or parenthesised); for
    /// a split i64 (Int32 target) the low half.
    pub(super) expr: String,
    /// The high half of a split i64. Low halves never read a high half variable,
    /// so a pair is assigned high half first: the high half may read the
    /// variable the low half is assigned to.
    pub(super) hi: Option<String>,
    pub(super) ty: ValType,
    /// The expression is a PHP bool standing for an i32 0/1.
    pub(super) is_bool: bool,
    pub(super) shape: Shape,
    pub(super) deps: Deps,
    pub(super) nest: u32,
    /// `Int64` target: an i32 result before its `<< 32 >> 32` wrap, which
    /// equals the value modulo 2^32, and a bound `b` on its magnitude
    /// (`|raw| <= 2^b`). Consumers that only use the low 32 bits (addresses,
    /// unsigned operands and comparisons, stores, masks) read this instead,
    /// saving the wrap; unwrapped forms compose while the bound stays at most
    /// 2^62.
    ///
    /// TODO: track unwrapped values through locals and slots too, and skip a
    /// wrap when the consumer wraps again.
    pub(super) unwrapped: Option<(String, u32)>,
}

impl Entry {
    pub(super) fn new(expr: String, ty: ValType, shape: Shape, deps: Deps) -> Self {
        Entry {
            expr,
            hi: None,
            ty,
            is_bool: false,
            shape,
            deps,
            nest: 0,
            unwrapped: None,
        }
    }

    pub(super) fn konst(expr: String, ty: ValType) -> Self {
        Entry::new(expr, ty, Shape::Const, Deps::default())
    }

    /// A split i64 constant.
    pub(super) fn konst_pair(lo: String, hi: String) -> Self {
        Entry {
            hi: Some(hi),
            ..Entry::konst(lo, ValType::I64)
        }
    }

    /// `$s{d}`, and `$s{d}h` for a split i64.
    pub(super) fn slot(d: usize, ty: ValType, split: bool) -> Self {
        let deps = Deps {
            slots: vec![d],
            ..Deps::default()
        };
        let hi = split.then(|| format!("$s{d}h"));
        Entry {
            hi,
            ..Entry::new(format!("$s{d}"), ty, Shape::Slot(d), deps)
        }
    }

    /// `$l{n}`, and `$l{n}h` for a split i64.
    pub(super) fn local(n: u32, ty: ValType, split: bool) -> Self {
        let deps = Deps {
            locals: vec![n],
            ..Deps::default()
        };
        let hi = split.then(|| format!("$l{n}h"));
        Entry {
            hi,
            ..Entry::new(format!("$l{n}"), ty, Shape::Var, deps)
        }
    }

    /// `$this->g{n}`; a split i64 global holds an `I64` instance.
    pub(super) fn global(n: u32, ty: ValType, split: bool) -> Self {
        let deps = Deps {
            globals: true,
            ..Deps::default()
        };
        if split {
            let entry = Entry::new(format!("$this->g{n}->lo"), ty, Shape::Var, deps);
            return Entry {
                hi: Some(format!("$this->g{n}->hi")),
                ..entry
            };
        }
        Entry::new(format!("$this->g{n}"), ty, Shape::Var, deps)
    }

    /// Whether this is a split i64.
    pub(super) fn is_pair(&self) -> bool {
        self.hi.is_some()
    }

    /// The high half of a split i64.
    pub(super) fn hi(&self) -> &str {
        self.hi.as_deref().expect("a split i64")
    }

    /// The value as PHP expressions: one, or the two halves of a split i64.
    pub(super) fn vals(&self) -> Vec<String> {
        match &self.hi {
            Some(hi) => vec![self.expr.clone(), hi.clone()],
            None => vec![self.val()],
        }
    }

    /// The stack slot this entry is exactly, if any.
    pub(super) fn slot_index(&self) -> Option<usize> {
        match self.shape {
            Shape::Slot(d) => Some(d),
            _ => None,
        }
    }

    /// A variable or literal: cheap and safe to evaluate more than once.
    fn is_simple(&self) -> bool {
        self.shape != Shape::Expr
    }

    /// The value as a PHP expression of the WebAssembly type (bools become 0/1).
    pub(super) fn val(&self) -> String {
        if self.is_bool {
            format!("((int) {})", self.expr)
        } else {
            self.expr.clone()
        }
    }

    /// An int equal to the i32 value modulo 2^32, and a bound `b` on its
    /// magnitude (`|raw| <= 2^b`).
    pub(super) fn raw(&self) -> (String, u32) {
        match &self.unwrapped {
            Some((raw, bits)) => (raw.clone(), *bits),
            None => (self.val(), 31),
        }
    }

    /// The value of an i32 constant.
    pub(super) fn i32_const(&self) -> Option<i32> {
        if self.shape != Shape::Const || self.ty != ValType::I32 {
            return None;
        }
        crate::php::int_lit_value(&self.expr).and_then(|v| i32::try_from(v).ok())
    }

    /// The value as a PHP condition.
    pub(super) fn cond(&self) -> String {
        if self.is_bool {
            self.expr.clone()
        } else {
            format!("({} !== 0)", self.expr)
        }
    }
}

impl FuncGen<'_, '_> {
    pub(super) fn push(&mut self, entry: Entry) {
        self.stack.push(entry);
    }

    pub(super) fn pop(&mut self) -> Entry {
        self.stack
            .pop()
            .expect("validated: operand stack underflow")
    }

    /// Pops two operands, returned in push order.
    pub(super) fn pop2(&mut self) -> (Entry, Entry) {
        let b = self.pop();
        let a = self.pop();
        (a, b)
    }

    /// Pops `n` operands, returned in push order.
    pub(super) fn popn(&mut self, n: usize) -> Vec<Entry> {
        let at = self.stack.len() - n;
        self.stack.split_off(at)
    }

    /// Stores the entry at depth `i` into `$s{i}`.
    fn materialize(&mut self, i: usize) {
        if self.stack[i].slot_index() == Some(i) {
            return;
        }
        self.protect_slot(i);
        if let Some(hi) = &self.stack[i].hi {
            let line = format!("$s{i}h = {hi};");
            self.out.line(line);
        }
        let line = format!("$s{i} = {};", self.stack[i].val());
        self.out.line(line);
        let (ty, split) = (self.stack[i].ty, self.stack[i].is_pair());
        self.stack[i] = Entry::slot(i, ty, split);
    }

    /// Materializes the entries below depth `d` that read `$s{d}`, before it is
    /// overwritten.
    fn protect_slot(&mut self, d: usize) {
        for j in 0..d.min(self.stack.len()) {
            if self.stack[j].deps.slots.contains(&d) {
                self.materialize(j);
            }
        }
    }

    /// Materializes every entry from depth `from` up, constants included (block
    /// parameters must sit in their slots).
    pub(super) fn materialize_from(&mut self, from: usize) {
        for i in from..self.stack.len() {
            self.materialize(i);
        }
    }

    /// Materializes every non-constant entry (before control flow splits).
    pub(super) fn flush_all(&mut self) {
        self.flush_where(|e| e.shape != Shape::Const);
    }

    /// Materializes every entry matching `pred` (before a write to state the
    /// entries read).
    pub(super) fn flush_where(&mut self, pred: impl Fn(&Entry) -> bool) {
        for i in 0..self.stack.len() {
            if pred(&self.stack[i]) {
                self.materialize(i);
            }
        }
    }

    /// Materializes every entry matching `pred` except those `skip` below the
    /// top (operands consumed before the write the others must precede).
    pub(super) fn flush_except(&mut self, skip: &[usize], pred: impl Fn(&Entry) -> bool) {
        let n = self.stack.len();
        for i in 0..n {
            if !skip.contains(&(n - 1 - i)) && pred(&self.stack[i]) {
                self.materialize(i);
            }
        }
    }

    /// Ensures the entry `from_top` below the top is simple.
    pub(super) fn ensure_simple(&mut self, from_top: usize) {
        let i = self.stack.len() - 1 - from_top;
        if !self.stack[i].is_simple() {
            self.materialize(i);
        }
    }

    /// Pushes a pure expression over `operands`.
    pub(super) fn push_expr(
        &mut self,
        expr: String,
        ty: ValType,
        is_bool: bool,
        operands: &[Entry],
    ) {
        let entry = Entry {
            is_bool,
            ..Self::expr_entry(expr, ty, operands)
        };
        self.push_built(entry);
    }

    fn expr_entry(expr: String, ty: ValType, operands: &[Entry]) -> Entry {
        let mut e = Entry::new(expr, ty, Shape::Expr, Deps::default());
        for op in operands {
            e.deps.extend(&op.deps);
            e.nest = e.nest.max(op.nest + 1);
        }
        e
    }

    /// Adds state the top entry reads besides its operands (memory, for a load),
    /// unless it was already stored in its slot.
    pub(super) fn add_deps(&mut self, deps: &Deps) {
        let top = self.stack.last_mut().expect("an entry was just pushed");
        if top.shape == Shape::Expr {
            top.deps.extend(deps);
        }
    }

    /// Pushes an expression entry, storing it when it nests too deeply.
    fn push_built(&mut self, entry: Entry) {
        let nest = entry.nest;
        self.stack.push(entry);
        if nest > MAX_NEST {
            self.materialize(self.stack.len() - 1);
        }
    }

    /// Pushes an i32 (`Int64` target) computed as the int `raw`, which equals
    /// it modulo 2^32 and has magnitude at most `2^bits`, wrapped.
    pub(super) fn push_wrapped(&mut self, raw: String, bits: u32, operands: &[Entry]) {
        let expr = format!("({raw} << 32 >> 32)");
        let entry = Entry {
            unwrapped: Some((raw, bits)),
            ..Self::expr_entry(expr, ValType::I32, operands)
        };
        self.push_built(entry);
    }

    /// An i32 operation (`Int64` target) whose result is wrapped. `f` builds
    /// the unwrapped result and `bits` bounds its magnitude; the operands'
    /// unwrapped forms are used while that stays far from the PHP int range.
    pub(super) fn wrap_binop(
        &mut self,
        f: impl Fn(&str, &str) -> String,
        bits: impl Fn(u32, u32) -> u32,
    ) {
        let (a, b) = self.pop2();
        let ((ra, ba), (rb, bb)) = (a.raw(), b.raw());
        let (raw, n) = if bits(ba, bb) <= 62 {
            (f(&ra, &rb), bits(ba, bb))
        } else {
            (f(&a.val(), &b.val()), bits(31, 31))
        };
        self.push_wrapped(raw, n, &[a, b]);
    }

    /// Whether values of a type are split into two halves (i64 on the Int32
    /// target).
    pub(super) fn split(&self, ty: ValType) -> bool {
        self.int32 && ty == ValType::I64
    }

    /// Pushes a pure split i64 from expressions for its halves.
    pub(super) fn push_pair(&mut self, lo: String, hi: String, operands: &[Entry]) {
        let entry = Entry {
            hi: Some(hi),
            ..Self::expr_entry(lo, ValType::I64, operands)
        };
        self.push_built(entry);
    }

    /// Evaluates an expression with side effects or traps now, into its slot.
    /// For a split i64 the expression gives the low half and leaves the high
    /// half in `I64::$regHi`.
    pub(super) fn push_stmt(&mut self, expr: &str, ty: ValType) {
        let hi = self.split(ty).then_some("I64::$regHi");
        self.push_stmt_hi(expr, ty, hi);
    }

    /// Like [`Self::push_stmt`], with an explicit expression for the high half,
    /// in which `{lo}` stands for the low half's slot.
    pub(super) fn push_stmt_hi(&mut self, expr: &str, ty: ValType, hi: Option<&str>) {
        let d = self.stack.len();
        self.protect_slot(d);
        let start = self.out.mark();
        self.out.line(format!("$s{d} = {expr};"));
        self.last_stmt = hi.is_none().then(|| LastStmt {
            slot: d,
            expr: expr.to_string(),
            start,
            end: self.out.mark(),
        });
        if let Some(hi) = hi {
            self.out.line(format!(
                "$s{d}h = {};",
                hi.replace("{lo}", &format!("$s{d}"))
            ));
        }
        self.stack.push(Entry::slot(d, ty, hi.is_some()));
    }

    /// Evaluates an expression returning an array of values now, into
    /// consecutive slots (split i64s take two array elements).
    pub(super) fn push_stmt_multi(&mut self, expr: &str, types: &[ValType]) {
        let d = self.stack.len();
        let mut targets = vec![];
        for (i, ty) in types.iter().enumerate() {
            self.protect_slot(d + i);
            targets.push(format!("$s{}", d + i));
            if self.split(*ty) {
                targets.push(format!("$s{}h", d + i));
            }
        }
        self.out.line(format!("[{}] = {expr};", targets.join(", ")));
        for (i, ty) in types.iter().enumerate() {
            let split = self.split(*ty);
            self.stack.push(Entry::slot(d + i, *ty, split));
        }
    }

    /// When the last line written assigned a slot that only `e` reads, once and
    /// unconditionally, removes that line and puts its expression in place of
    /// the slot, for a consumer that evaluates `e` right away (first among
    /// anything with effects, and unconditionally). The expression then moves
    /// past only pure ones, which do not depend on its effects: those pushed
    /// before it that would were materialized before it was written, and the
    /// rest of `e` reads no globals or memory.
    pub(super) fn reclaim(&mut self, e: Entry) -> Entry {
        if e.is_pair() {
            return e;
        }
        if e.slot_index().is_some() {
            return match self.take_stmt(&e) {
                Some(expr) => Entry::new(atomic(expr), e.ty, Shape::Expr, Deps::default()),
                None => e,
            };
        }
        // the rest of `e` was pushed after the statement, but may be evaluated
        // before it: it must not read what the statement may write
        let Some(last) = self.last_stmt.take_if(|last| {
            e.shape == Shape::Expr
                && !e.deps.globals
                && !e.deps.memory
                && e.deps.slots.contains(&last.slot)
                && self.out.mark() == last.end
                && reads_once(&e.expr, last.slot)
        }) else {
            return e;
        };
        self.out.rewind(last.start);
        let slot = format!("$s{}", last.slot);
        let at = slot_uses(&e.expr, &slot)[0];
        let expr = format!(
            "{}{}{}",
            &e.expr[..at],
            atomic(last.expr),
            &e.expr[at + slot.len()..]
        );
        Entry {
            expr,
            unwrapped: None,
            deps: Deps::default(),
            ..e
        }
    }

    /// For a consumer of exactly the slot `e` (such as `drop`): when the last
    /// line written assigned it, removes the line and returns its expression.
    pub(super) fn take_stmt(&mut self, e: &Entry) -> Option<String> {
        let last = self.last_stmt.take_if(|last| {
            e.slot_index() == Some(last.slot) && !e.is_pair() && self.out.mark() == last.end
        })?;
        self.out.rewind(last.start);
        Some(last.expr)
    }

    /// [`Self::reclaim`] for the top entry, in place.
    pub(super) fn reclaim_top(&mut self) {
        let e = self.pop();
        let e = self.reclaim(e);
        self.stack.push(e);
    }

    pub(super) fn unop(&mut self, ty: ValType, is_bool: bool, f: impl Fn(&str) -> String) {
        let a = self.pop();
        let expr = f(&a.val());
        self.push_expr(expr, ty, is_bool, &[a]);
    }

    pub(super) fn binop(&mut self, ty: ValType, is_bool: bool, f: impl Fn(&str, &str) -> String) {
        let (a, b) = self.pop2();
        let expr = f(&a.val(), &b.val());
        self.push_expr(expr, ty, is_bool, &[a, b]);
    }

    /// A binary operation whose expression repeats its operands.
    pub(super) fn binop_simple(&mut self, ty: ValType, f: impl Fn(&str, &str) -> String) {
        self.ensure_simple(0);
        self.ensure_simple(1);
        self.binop(ty, false, f);
    }

    /// An f32 result: rounded to single precision unless f32 is fast.
    pub(super) fn f32_round(&self, expr: String) -> String {
        if self.precision.fast_f32 {
            expr
        } else {
            format!("F32::round({expr})")
        }
    }

    /// A unary f32 operation, rounded (see [`Self::f32_round`]).
    pub(super) fn f32_unop(&mut self, f: impl Fn(&str) -> String) {
        let a = self.pop();
        let expr = self.f32_round(f(&a.val()));
        self.push_expr(expr, ValType::F32, false, &[a]);
    }

    /// A binary f32 operation, rounded (see [`Self::f32_round`]).
    pub(super) fn f32_binop(&mut self, f: impl Fn(&str, &str) -> String) {
        let (a, b) = self.pop2();
        let expr = self.f32_round(f(&a.val(), &b.val()));
        self.push_expr(expr, ValType::F32, false, &[a, b]);
    }

    /// A unary operation that may trap.
    pub(super) fn trap_unop(&mut self, ty: ValType, f: impl Fn(&str) -> String) {
        let a = self.pop();
        self.push_stmt(&f(&a.val()), ty);
    }

    /// A binary operation that may trap.
    pub(super) fn trap_binop(&mut self, ty: ValType, f: impl Fn(&str, &str) -> String) {
        let (a, b) = self.pop2();
        self.push_stmt(&f(&a.val(), &b.val()), ty);
    }
}

/// The expression, parenthesized unless it is atomic.
fn atomic(expr: String) -> String {
    if is_atomic(&expr) {
        expr
    } else {
        format!("({expr})")
    }
}

/// The positions of the variable `slot` (`$s{d}`, not `$s{d}h` or a longer
/// number) in `expr`.
fn slot_uses(expr: &str, slot: &str) -> Vec<usize> {
    expr.match_indices(slot)
        .map(|(at, _)| at)
        .filter(|at| !expr[at + slot.len()..].starts_with(|c: char| c.is_ascii_digit() || c == 'h'))
        .collect()
}

/// Whether `expr` reads the slot `d` once, and unconditionally: without
/// conditional operators, every part of an expression is evaluated.
fn reads_once(expr: &str, d: usize) -> bool {
    !expr.contains('?')
        && !expr.contains("&&")
        && !expr.contains("||")
        && slot_uses(expr, &format!("$s{d}")).len() == 1
}

/// Whether a PHP expression as generated is atomic: binary operators are
/// written with spaces around them, so it is when it has no space outside
/// brackets and string literals.
fn is_atomic(expr: &str) -> bool {
    let mut depth = 0u32;
    let mut quote = None;
    let mut escaped = false;
    for c in expr.chars() {
        if let Some(q) = quote {
            if escaped {
                escaped = false;
            } else if c == '\\' {
                escaped = true;
            } else if c == q {
                quote = None;
            }
            continue;
        }
        match c {
            '"' | '\'' => quote = Some(c),
            '(' | '[' | '{' => depth += 1,
            ')' | ']' | '}' => depth -= 1,
            ' ' if depth == 0 => return false,
            _ => {}
        }
    }
    true
}

#[cfg(test)]
mod tests {
    use super::{is_atomic, reads_once};

    #[test]
    fn atomic_expressions() {
        assert!(is_atomic("$this->f1($l0, 2)"));
        assert!(is_atomic("I32::divS($l0, ($l1 + 1))"));
        assert!(is_atomic("\\strlen(\"a ) b\")"));
        assert!(!is_atomic("$l0 + 1"));
        assert!(!is_atomic("new I64($l0, 0)"));
        assert!(!is_atomic("(int) $l0"));
    }

    #[test]
    fn single_unconditional_reads() {
        assert!(reads_once("(($s1 + $s10) << 32 >> 32)", 1));
        assert!(!reads_once("($s1h + $s12)", 1));
        assert!(!reads_once("($s1 * $s1)", 1));
        assert!(!reads_once("($l0 !== 0 ? $s1 : 2)", 1));
    }
}
