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

//! The atomic instructions of the threads proposal.
//!
//! Threads take turns (see the runtime's `Threads\Scheduler`), switching only
//! where one waits or yields, so an atomic access is a plain one: atomic loads
//! and stores are generated as the plain ones, and `atomic.fence` as nothing.
//! They differ in one check, made before the bounds check, as the testsuites
//! expect: an address (plus offset) that is not a multiple of the access size
//! traps. Read-modify-writes, `cmpxchg`, `wait` and `notify` call the runtime
//! (`Atomic` of the target's math, and `Scheduler::notify()`).
//!
//! Atomic loads, read-modify-writes, `cmpxchg` and `notify` count towards
//! `Scheduler::spin()`, which yields: a thread spinning on a flag (or
//! notifying until a waiter wakes) lets the thread run that sets it (or
//! waits). Where threads may switch (a
//! wait, a spin), entries reading memory and globals (imported ones are
//! shared) are settled first, as for a call.

use wasmparser::{MemArg, Operator, ValType};

use crate::func::FuncGen;
use crate::func::stack::Entry;
use crate::php::int_lit_value;

/// A read-modify-write: the runtime's operation code (`Atomic::ADD`, ...), or
/// a compare-exchange.
#[derive(Clone, Copy)]
enum Rmw {
    Op(u32),
    Cmpxchg,
}

const ADD: Rmw = Rmw::Op(0);
const SUB: Rmw = Rmw::Op(1);
const AND: Rmw = Rmw::Op(2);
const OR: Rmw = Rmw::Op(3);
const XOR: Rmw = Rmw::Op(4);
const XCHG: Rmw = Rmw::Op(5);

impl FuncGen<'_, '_> {
    /// Handles the atomic instructions.
    pub(in crate::func) fn atomic_op(&mut self, op: &Operator<'_>) -> bool {
        if let Some((plain, memarg, bytes, store)) = plain_access(op) {
            if !store {
                self.spin();
            }
            // a store's address is below the value
            self.align_check(&memarg, bytes, usize::from(store));
            return self.memory_op(&plain);
        }
        if let Some((memarg, bytes, ty, rmw)) = read_modify_write(op) {
            self.spin();
            self.rmw(&memarg, bytes, ty, rmw);
            return true;
        }
        match op {
            Operator::AtomicFence { .. } => {}
            Operator::MemoryAtomicNotify { memarg } => {
                self.spin();
                self.flush_where(|e| e.deps.ea);
                let count = self.pop();
                self.align_check(memarg, 4, 0);
                let ea = self.effective_address(memarg, 4, true);
                let call = format!(
                    "Scheduler::notify($this->mem{}, {}, {})",
                    ea.mem,
                    ea.at(0),
                    count.val()
                );
                self.push_stmt(&call, ValType::I32);
            }
            Operator::MemoryAtomicWait32 { memarg } => self.wait(memarg, 4),
            Operator::MemoryAtomicWait64 { memarg } => self.wait(memarg, 8),
            _ => return false,
        }
        true
    }

    /// Counts an atomic operation, yielding every `Scheduler::SPINS`.
    fn spin(&mut self) {
        self.flush_where(|e| e.deps.globals || e.deps.memory);
        self.out.guarded(
            "++Scheduler::$spins === Scheduler::SPINS",
            ["Scheduler::spin();"],
        );
    }

    /// Traps unless the address `depth` below the top, plus the offset, is a
    /// multiple of `bytes`. Its low bits are those of the unsigned address
    /// whatever form it has (a negative int, the low half of a split i64), and
    /// only those of the offset are added, so the sum stays small.
    fn align_check(&mut self, memarg: &MemArg, bytes: u32, depth: usize) {
        if bytes == 1 {
            return;
        }
        let mask = u64::from(bytes - 1);
        let k = memarg.offset & mask;
        let i = self.stack.len() - 1 - depth;
        let cond = if let Some(c) = int_lit_value(&self.stack[i].expr) {
            if c.cast_unsigned().wrapping_add(k) & mask == 0 {
                return;
            }
            "true".to_string()
        } else {
            self.ensure_simple(depth);
            // a split i64's low half
            let a = self.stack[i].val();
            if k == 0 {
                format!("({a} & {mask}) !== 0")
            } else {
                format!("((({a} & {mask}) + {k}) & {mask}) !== 0")
            }
        };
        self.out.guarded(&cond, ["throw Trap::unalignedAtomic();"]);
    }

    /// A read-modify-write or compare-exchange of `bytes` bytes, whose result
    /// (the old value) is of type `ty`.
    fn rmw(&mut self, memarg: &MemArg, bytes: u32, ty: ValType, rmw: Rmw) {
        let operands = match rmw {
            Rmw::Op(_) => 1,
            Rmw::Cmpxchg => 2,
        };
        // the next checked access writes `$ea`, and this one memory: the
        // operands (and the address) are evaluated before either
        self.flush_where(|e| e.deps.ea);
        let skip: Vec<usize> = (0..=operands).collect();
        self.flush_except(&skip, |e| e.deps.memory);
        let vals = self.popn(operands);
        self.align_check(memarg, bytes, 0);
        let ea = self.effective_address(memarg, bytes, true);
        let (m, at) = (self.mem(ea.mem), ea.at(0));
        if self.int32 && bytes == 8 {
            let halves: Vec<String> = vals.iter().flat_map(Entry::vals).collect();
            let call = match rmw {
                Rmw::Op(code) => format!("Atomic::rmw64({m}, {at}, {code}, {})", halves.join(", ")),
                Rmw::Cmpxchg => format!("Atomic::cmpxchg64({m}, {at}, {})", halves.join(", ")),
            };
            self.push_stmt(&call, ValType::I64);
            return;
        }
        // a narrow access uses the low half of a split i64
        let args: Vec<String> = vals.iter().map(Entry::val).collect();
        let call = match rmw {
            Rmw::Op(code) => format!("Atomic::rmw({m}, {at}, {bytes}, {code}, {})", args[0]),
            Rmw::Cmpxchg => format!("Atomic::cmpxchg({m}, {at}, {bytes}, {})", args.join(", ")),
        };
        match ty {
            // Int64: the zero-extended old value as an i32
            ValType::I32 if bytes == 4 && !self.int32 => {
                self.push_stmt(&format!("({call} << 32 >> 32)"), ty);
            }
            // Int32: the low half of a narrow i64, zero-extended
            ValType::I64 if self.int32 => self.push_stmt_hi(&call, ty, Some("0")),
            _ => self.push_stmt(&call, ty),
        }
    }

    /// `memory.atomic.wait32` (`bytes` 4) or `wait64` (8).
    fn wait(&mut self, memarg: &MemArg, bytes: u32) {
        self.flush_where(|e| e.deps.ea);
        let vals = self.popn(2);
        // other threads may run meanwhile
        self.flush_where(|e| e.deps.globals || e.deps.memory);
        self.align_check(memarg, bytes, 0);
        let ea = self.effective_address(memarg, bytes, true);
        let args: Vec<String> = vals.iter().flat_map(Entry::vals).collect();
        let call = format!(
            "Atomic::wait{}($this->mem{}, {}, {})",
            bytes * 8,
            ea.mem,
            ea.at(0),
            args.join(", ")
        );
        self.push_stmt(&call, ValType::I32);
    }
}

/// An atomic load or store: the plain access it is, its memarg and size, and
/// whether it is a store.
fn plain_access<'a>(op: &Operator<'a>) -> Option<(Operator<'a>, MemArg, u32, bool)> {
    Some(match *op {
        Operator::I32AtomicLoad { memarg } => (Operator::I32Load { memarg }, memarg, 4, false),
        Operator::I64AtomicLoad { memarg } => (Operator::I64Load { memarg }, memarg, 8, false),
        Operator::I32AtomicLoad8U { memarg } => (Operator::I32Load8U { memarg }, memarg, 1, false),
        Operator::I32AtomicLoad16U { memarg } => {
            (Operator::I32Load16U { memarg }, memarg, 2, false)
        }
        Operator::I64AtomicLoad8U { memarg } => (Operator::I64Load8U { memarg }, memarg, 1, false),
        Operator::I64AtomicLoad16U { memarg } => {
            (Operator::I64Load16U { memarg }, memarg, 2, false)
        }
        Operator::I64AtomicLoad32U { memarg } => {
            (Operator::I64Load32U { memarg }, memarg, 4, false)
        }
        Operator::I32AtomicStore { memarg } => (Operator::I32Store { memarg }, memarg, 4, true),
        Operator::I64AtomicStore { memarg } => (Operator::I64Store { memarg }, memarg, 8, true),
        Operator::I32AtomicStore8 { memarg } => (Operator::I32Store8 { memarg }, memarg, 1, true),
        Operator::I32AtomicStore16 { memarg } => (Operator::I32Store16 { memarg }, memarg, 2, true),
        Operator::I64AtomicStore8 { memarg } => (Operator::I64Store8 { memarg }, memarg, 1, true),
        Operator::I64AtomicStore16 { memarg } => (Operator::I64Store16 { memarg }, memarg, 2, true),
        Operator::I64AtomicStore32 { memarg } => (Operator::I64Store32 { memarg }, memarg, 4, true),
        _ => return None,
    })
}

/// A read-modify-write: its memarg, size, result type and operation.
fn read_modify_write(op: &Operator<'_>) -> Option<(MemArg, u32, ValType, Rmw)> {
    use ValType::{I32, I64};
    let (memarg, bytes, ty, rmw) = match *op {
        Operator::I32AtomicRmwAdd { memarg } => (memarg, 4, I32, ADD),
        Operator::I64AtomicRmwAdd { memarg } => (memarg, 8, I64, ADD),
        Operator::I32AtomicRmw8AddU { memarg } => (memarg, 1, I32, ADD),
        Operator::I32AtomicRmw16AddU { memarg } => (memarg, 2, I32, ADD),
        Operator::I64AtomicRmw8AddU { memarg } => (memarg, 1, I64, ADD),
        Operator::I64AtomicRmw16AddU { memarg } => (memarg, 2, I64, ADD),
        Operator::I64AtomicRmw32AddU { memarg } => (memarg, 4, I64, ADD),
        Operator::I32AtomicRmwSub { memarg } => (memarg, 4, I32, SUB),
        Operator::I64AtomicRmwSub { memarg } => (memarg, 8, I64, SUB),
        Operator::I32AtomicRmw8SubU { memarg } => (memarg, 1, I32, SUB),
        Operator::I32AtomicRmw16SubU { memarg } => (memarg, 2, I32, SUB),
        Operator::I64AtomicRmw8SubU { memarg } => (memarg, 1, I64, SUB),
        Operator::I64AtomicRmw16SubU { memarg } => (memarg, 2, I64, SUB),
        Operator::I64AtomicRmw32SubU { memarg } => (memarg, 4, I64, SUB),
        Operator::I32AtomicRmwAnd { memarg } => (memarg, 4, I32, AND),
        Operator::I64AtomicRmwAnd { memarg } => (memarg, 8, I64, AND),
        Operator::I32AtomicRmw8AndU { memarg } => (memarg, 1, I32, AND),
        Operator::I32AtomicRmw16AndU { memarg } => (memarg, 2, I32, AND),
        Operator::I64AtomicRmw8AndU { memarg } => (memarg, 1, I64, AND),
        Operator::I64AtomicRmw16AndU { memarg } => (memarg, 2, I64, AND),
        Operator::I64AtomicRmw32AndU { memarg } => (memarg, 4, I64, AND),
        Operator::I32AtomicRmwOr { memarg } => (memarg, 4, I32, OR),
        Operator::I64AtomicRmwOr { memarg } => (memarg, 8, I64, OR),
        Operator::I32AtomicRmw8OrU { memarg } => (memarg, 1, I32, OR),
        Operator::I32AtomicRmw16OrU { memarg } => (memarg, 2, I32, OR),
        Operator::I64AtomicRmw8OrU { memarg } => (memarg, 1, I64, OR),
        Operator::I64AtomicRmw16OrU { memarg } => (memarg, 2, I64, OR),
        Operator::I64AtomicRmw32OrU { memarg } => (memarg, 4, I64, OR),
        Operator::I32AtomicRmwXor { memarg } => (memarg, 4, I32, XOR),
        Operator::I64AtomicRmwXor { memarg } => (memarg, 8, I64, XOR),
        Operator::I32AtomicRmw8XorU { memarg } => (memarg, 1, I32, XOR),
        Operator::I32AtomicRmw16XorU { memarg } => (memarg, 2, I32, XOR),
        Operator::I64AtomicRmw8XorU { memarg } => (memarg, 1, I64, XOR),
        Operator::I64AtomicRmw16XorU { memarg } => (memarg, 2, I64, XOR),
        Operator::I64AtomicRmw32XorU { memarg } => (memarg, 4, I64, XOR),
        Operator::I32AtomicRmwXchg { memarg } => (memarg, 4, I32, XCHG),
        Operator::I64AtomicRmwXchg { memarg } => (memarg, 8, I64, XCHG),
        Operator::I32AtomicRmw8XchgU { memarg } => (memarg, 1, I32, XCHG),
        Operator::I32AtomicRmw16XchgU { memarg } => (memarg, 2, I32, XCHG),
        Operator::I64AtomicRmw8XchgU { memarg } => (memarg, 1, I64, XCHG),
        Operator::I64AtomicRmw16XchgU { memarg } => (memarg, 2, I64, XCHG),
        Operator::I64AtomicRmw32XchgU { memarg } => (memarg, 4, I64, XCHG),
        Operator::I32AtomicRmwCmpxchg { memarg } => (memarg, 4, I32, Rmw::Cmpxchg),
        Operator::I64AtomicRmwCmpxchg { memarg } => (memarg, 8, I64, Rmw::Cmpxchg),
        Operator::I32AtomicRmw8CmpxchgU { memarg } => (memarg, 1, I32, Rmw::Cmpxchg),
        Operator::I32AtomicRmw16CmpxchgU { memarg } => (memarg, 2, I32, Rmw::Cmpxchg),
        Operator::I64AtomicRmw8CmpxchgU { memarg } => (memarg, 1, I64, Rmw::Cmpxchg),
        Operator::I64AtomicRmw16CmpxchgU { memarg } => (memarg, 2, I64, Rmw::Cmpxchg),
        Operator::I64AtomicRmw32CmpxchgU { memarg } => (memarg, 4, I64, Rmw::Cmpxchg),
        _ => return None,
    };
    Some((memarg, bytes, ty, rmw))
}
