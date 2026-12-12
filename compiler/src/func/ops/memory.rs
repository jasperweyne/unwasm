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

//! Linear memory access, on the binary string of a runtime `Memory`.
//!
//! Loads use `unpack` with an offset (a byte, the table `Memory::$ord`);
//! integer stores write each byte in place, from the table `Memory::$chr` (see
//! [`ByteTable`]), a constant as literal bytes. Accesses are bounds-checked
//! explicitly, unless a check for the same local address still holds (see
//! [`bounds`](crate::func::bounds)). A function that uses a memory often reads
//! it through a local reference `$m{i}` instead of the property (see
//! [`FuncGen::mem`]).
//!
//! Addresses are unsigned, PHP ints are not. On the `Int64` target a 32-bit
//! address is made unsigned with `& 0xFFFFFFFF` (on its unwrapped form, see
//! [`stack`](crate::func::stack)), and a 64-bit one is out of bounds when
//! negative. On the `Int32` target every address is signed: one of 2^31 or more
//! (or a 64-bit one with a high half) is out of bounds, which limits memories
//! to 2 GiB, PHP's string limit on 32-bit hosts anyway.

use wasmparser::{MemArg, MemArgTarget, Operator, ValType};

use crate::func::stack::{Deps, Shape};
use crate::func::{FrameKind, FuncGen};
use crate::php::int_lit_value;

/// How much a memory use inside a loop counts towards aliasing the memory.
const LOOP_WEIGHT: u32 = 8;

/// Uses (by weight) from which a function reads a memory through a local
/// reference, which costs about as much as two property reads.
pub(in crate::func) const ALIAS_USES: u32 = 3;

/// A table of the runtime's `Memory` that stands in for an internal call on
/// every byte (see [`FuncGen::byte_table`]).
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub(in crate::func) enum ByteTable {
    /// `Memory::$chr`, for `chr`: byte values to one-byte strings.
    Chr = 0,
    /// `Memory::$ord`, for `ord`: one-byte strings to byte values.
    Ord = 1,
}

impl ByteTable {
    pub(in crate::func) const ALL: [Self; 2] = [Self::Chr, Self::Ord];

    /// The name of the property, and of the local copy for a function that
    /// uses the table often.
    pub(in crate::func) fn name(self) -> &'static str {
        match self {
            Self::Chr => "chr",
            Self::Ord => "ord",
        }
    }

    /// The placeholder in the function's text.
    pub(in crate::func) fn token(self) -> String {
        format!("@@{}@@", self.name())
    }
}

/// An unsigned byte read, through the byte table `Memory::$ord`.
const U8: &str = "{ord}[{m}[$ea]]";

/// An unsigned 16-bit read: two bytes through the byte table cost less than
/// `unpack`.
const U16: &str = "({ord}[{m}[$ea]] | {ord}[{m}[{ea1}]] << 8)";

/// A checked effective address.
pub(in crate::func) struct Ea {
    /// The memory index.
    pub(in crate::func) mem: usize,
    /// The address (`$ea`, or a variable or literal) and the offset to add.
    base: String,
    off: u64,
    /// What the address reads.
    pub(in crate::func) deps: Deps,
}

impl Ea {
    /// The address `k` bytes further, as a PHP expression.
    pub(in crate::func) fn at(&self, k: u32) -> String {
        match self.off + u64::from(k) {
            0 => self.base.clone(),
            o => format!("{} + {o}", self.base),
        }
    }

    /// What a load at this address reads.
    pub(in crate::func) fn load_deps(&self) -> Deps {
        Deps {
            memory: true,
            ..self.deps.clone()
        }
    }

    /// `read` with `$ea` replaced by the address.
    pub(in crate::func) fn read(&self, read: &str) -> String {
        if self.base == "$ea" && self.off == 0 {
            read.to_string()
        } else {
            read.replace("$ea", &self.at(0))
        }
    }
}

impl FuncGen<'_, '_> {
    /// Handles loads, stores, `memory.size` and `memory.grow`.
    pub(in crate::func) fn memory_op(&mut self, op: &Operator<'_>) -> bool {
        use ValType::{F32, F64, I32, I64};
        const S8: &str = "({ord}[{m}[$ea]] << 56 >> 56)";
        // the sign comes with the high byte
        const S16: &str = "({ord}[{m}[$ea]] | {ord}[{m}[{ea1}]] << 56 >> 48)";
        if self.int32 && self.access_op32(op) {
            return true;
        }
        match op {
            Operator::I32Load { memarg } => {
                // the unsigned value is the raw form of the sign-extended one
                let ea = self.effective_address(memarg, 4, true);
                let raw = ea.read(&format!("\\unpack('V', {}, $ea)[1]", self.mem(ea.mem)));
                self.push_wrapped(raw, 32, &[]);
                self.add_deps(&ea.load_deps());
            }
            Operator::I64Load { memarg } => self.load(memarg, 8, I64, "\\unpack('P', {m}, $ea)[1]"),
            Operator::F32Load { memarg } => {
                self.load(memarg, 4, F32, "F32::fromBits(\\unpack('V', {m}, $ea)[1])");
            }
            Operator::F64Load { memarg } => self.load(memarg, 8, F64, "\\unpack('e', {m}, $ea)[1]"),
            Operator::I32Load8S { memarg } => self.load(memarg, 1, I32, S8),
            Operator::I32Load8U { memarg } => self.load(memarg, 1, I32, U8),
            Operator::I32Load16S { memarg } => self.load(memarg, 2, I32, S16),
            Operator::I32Load16U { memarg } => self.load(memarg, 2, I32, U16),
            Operator::I64Load8S { memarg } => self.load(memarg, 1, I64, S8),
            Operator::I64Load8U { memarg } => self.load(memarg, 1, I64, U8),
            Operator::I64Load16S { memarg } => self.load(memarg, 2, I64, S16),
            Operator::I64Load16U { memarg } => self.load(memarg, 2, I64, U16),
            Operator::I64Load32S { memarg } => {
                self.load(memarg, 4, I64, "(\\unpack('V', {m}, $ea)[1] << 32 >> 32)");
            }
            Operator::I64Load32U { memarg } => {
                self.load(memarg, 4, I64, "\\unpack('V', {m}, $ea)[1]");
            }
            Operator::I32Store8 { memarg } | Operator::I64Store8 { memarg } => {
                self.store_int(memarg, 1);
            }
            Operator::I32Store16 { memarg } | Operator::I64Store16 { memarg } => {
                self.store_int(memarg, 2);
            }
            Operator::I32Store { memarg } | Operator::I64Store32 { memarg } => {
                self.store_int(memarg, 4);
            }
            Operator::I64Store { memarg } => self.store_int(memarg, 8),
            Operator::F32Store { memarg } => self.store_float(memarg, 4),
            Operator::F64Store { memarg } => self.store_float(memarg, 8),
            Operator::MemorySize { mem } => {
                let m = self.mem(*mem as usize);
                let expr = format!("\\intdiv(\\strlen({m}), 65536)");
                self.push_index_result(&expr, self.mem64(*mem));
            }
            Operator::MemoryGrow { mem } => {
                let n = self.pop();
                self.flush_where(|e| e.deps.memory);
                let is64 = self.mem64(*mem);
                let expr = format!("$this->mem{mem}->grow({})", self.index_arg(&n, is64));
                self.push_index_result(&expr, is64);
            }
            // bulk memory (2.0): bounds are checked before anything is written
            Operator::MemoryFill { mem } => {
                let (n, v, d) = (self.pop(), self.pop(), self.pop());
                self.flush_where(|e| e.deps.memory);
                let is64 = self.mem64(*mem);
                self.out.line(format!(
                    "$this->mem{mem}->fill({}, {}, {});",
                    self.index_arg(&d, is64),
                    v.val(),
                    self.index_arg(&n, is64)
                ));
            }
            Operator::MemoryCopy { dst_mem, src_mem } => {
                let (d64, s64) = (self.mem64(*dst_mem), self.mem64(*src_mem));
                let args = self.range_args(d64, s64, d64 && s64);
                self.flush_where(|e| e.deps.memory);
                self.out.line(format!(
                    "$this->mem{dst_mem}->copyFrom($this->mem{src_mem}, {args});"
                ));
            }
            Operator::MemoryInit { data_index, mem } => {
                let args = self.range_args(self.mem64(*mem), false, false);
                self.flush_where(|e| e.deps.memory);
                self.out.line(format!(
                    "$this->mem{mem}->init($this->data{data_index}, {args});"
                ));
            }
            Operator::DataDrop { data_index } => {
                self.out.line(format!("$this->data{data_index} = '';"));
            }
            _ => return false,
        }
        true
    }

    /// Pops the address and checks that `bytes` bytes at it are in bounds;
    /// returns the effective address. It is computed into `$ea`, unless no
    /// check is needed and the address is a variable or literal, which is then
    /// used in place (when it is used `once`, or needs no conversion). The
    /// check is left out when one for the same local address, as far or further,
    /// still holds.
    pub(in crate::func) fn effective_address(
        &mut self,
        memarg: &MemArg,
        bytes: u32,
        once: bool,
    ) -> Ea {
        let addr = self.pop();
        let index = match memarg.target {
            MemArgTarget::Memory(m) => m,
            MemArgTarget::Array(_) => 0,
        };
        let mem = index as usize;
        let off = memarg.offset;
        let is64 = self.mem64(index);
        // the address as an int, negative when it is out of range
        let mut base = self.index_arg(&addr, is64);
        let local = match addr.deps.locals[..] {
            [n] if addr.shape == Shape::Var && addr.expr == format!("$l{n}") => Some(n),
            _ => None,
        };
        let end = off.saturating_add(u64::from(bytes));
        let mut checked = self.precision.bounds_checks;
        if let (Some(n), true) = (local, checked) {
            // a known check means in bounds, so not negative and the sum fits
            let record = !self.int32 || i32::try_from(off).is_ok();
            // an i32 address made unsigned (Int64 target): the check keeps it
            // in `$u{n}` when an access it covers uses it, through the
            // placeholder `@@U{token}@@` (see `resolve_unsigned`)
            let masked = base == format!("($l{n} & 0xFFFFFFFF)");
            let token = self.unsigned.len();
            if let Some(t) = self.bounds.holds(mem, n, end, record, token) {
                checked = false;
                if masked {
                    self.unsigned[t].1 = true;
                    base = format!("$u{n}");
                }
            } else {
                self.unsigned.push((n, false));
                if masked {
                    base = format!("(@@U{token}@@$l{n} & 0xFFFFFFFF)");
                }
            }
        }
        let plain = base
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '$' || c == '_');
        if !checked && addr.shape != Shape::Expr && (once || plain) {
            return Ea {
                mem,
                base,
                off,
                deps: addr.deps,
            };
        }
        // `$ea` is overwritten: settle the loads still reading it
        self.flush_where(|e| e.deps.ea);
        let ea = Ea {
            mem,
            base: "$ea".to_string(),
            off: 0,
            deps: Deps {
                ea: true,
                ..Deps::default()
            },
        };
        if !checked {
            // unsafe, opt-in (or known in bounds): only the address
            let sum = if off == 0 {
                base
            } else {
                format!("{base} + {off}")
            };
            self.out.line(format!("$ea = {sum};"));
            return ea;
        }
        let limit = format!("\\strlen({}) - {bytes}", self.mem(mem));
        let cond = if self.int32 || is64 {
            // Int32: memory is at most 2 GiB, so the int literal range suffices
            let max = if self.int32 {
                i32::MAX as u64
            } else {
                i64::MAX as u64
            };
            self.signed_address_check(&base, off, max, &limit)
        } else {
            let sum = match addr.i32_const() {
                Some(c) => (u64::from(c.cast_unsigned()) + off).to_string(),
                None if off == 0 => base,
                None => format!("{base} + {off}"),
            };
            self.out.line(format!("$ea = {sum};"));
            format!("$ea > {limit}")
        };
        self.out
            .guarded(&cond, ["throw Trap::memoryOutOfBounds();"]);
        ea
    }

    /// The bounds check condition for an address that is a negative int when
    /// out of range (any address on the `Int32` target, a 64-bit one on the
    /// `Int64` target): the sign is checked before the offset is added, and a
    /// sum past the int range becomes a float, which is too large. An address
    /// or offset past `max`, the largest int literal, is out of bounds.
    fn signed_address_check(&mut self, base: &str, off: u64, max: u64, limit: &str) -> String {
        if off > max {
            return "true".to_string();
        }
        if let Some(c) = int_lit_value(base) {
            return match u64::try_from(c).map(|c| c + off) {
                Ok(ea) if ea <= max => {
                    self.out.line(format!("$ea = {ea};"));
                    format!("$ea > {limit}")
                }
                _ => "true".to_string(),
            };
        }
        if off == 0 {
            format!("($ea = {base}) < 0 || $ea > {limit}")
        } else {
            format!("($ea = {base}) < 0 || ($ea += {off}) > {limit}")
        }
    }

    /// `read` is the load expression, with `{m}` standing for the memory,
    /// `$ea` for the address and `{ea1}` for the address of the next byte.
    pub(in crate::func) fn load(&mut self, memarg: &MemArg, bytes: u32, ty: ValType, read: &str) {
        self.load_hi(memarg, bytes, ty, read, None);
    }

    /// Like [`Self::load`], with an explicit high half expression for a split
    /// i64 (see [`Self::push_stmt_hi`]). Other loads are pure expressions,
    /// evaluated where they are used: they read memory, which stores and calls
    /// first settle (and `$ea`, which the next checked access settles).
    fn load_hi(&mut self, memarg: &MemArg, bytes: u32, ty: ValType, read: &str, hi: Option<&str>) {
        let ea = self.effective_address(memarg, bytes, !read.contains("{ea1}"));
        let mut read = read.replace("{m}", &self.mem(ea.mem));
        if read.contains("{ord}") {
            read = read.replace("{ord}", &self.byte_table(ByteTable::Ord));
        }
        let expr = ea.read(&read).replace("{ea1}", &ea.at(1));
        match hi {
            Some(hi) => self.push_stmt_hi(&expr, ty, Some(hi)),
            None if self.split(ty) => self.push_stmt(&expr, ty),
            None => {
                self.push_expr(expr, ty, false, &[]);
                self.add_deps(&ea.load_deps());
            }
        }
    }

    /// The PHP variable for memory `mem`: a token replaced at the end of the
    /// function by the local alias `$m{mem}` or by `$this->m{mem}`, depending
    /// on how often (and whether in a loop) the function uses it.
    pub(in crate::func) fn mem(&mut self, mem: usize) -> String {
        self.mem_uses[mem] += self.use_weight();
        format!("@@M{mem}@@")
    }

    /// A byte table (indexed as an array): a token replaced at the end of the
    /// function by its local copy, which costs a statement once and is then
    /// cheaper to index than the property, or by the property (see [`Self::mem`]).
    /// Indexing either costs less than calling `chr` or `ord`.
    pub(in crate::func) fn byte_table(&mut self, table: ByteTable) -> String {
        self.table_uses[table as usize] += self.use_weight();
        table.token()
    }

    /// How much a use counts towards a local alias: more inside a loop.
    fn use_weight(&self) -> u32 {
        if self.frames.iter().any(|f| f.kind == FrameKind::Loop) {
            LOOP_WEIGHT
        } else {
            1
        }
    }

    /// Before a store with the value on top of the address: settles what reads
    /// memory or `$ea`, except the address, which is consumed before anything
    /// is written (into `$ea`), and the value, unless it is split (and stored
    /// half by half) or reads `$ea`. Single values are evaluated before the
    /// first byte is written.
    pub(in crate::func) fn before_store(&mut self) {
        let v = self.stack.last().expect("validated: a value to store");
        let skip: &[usize] = if v.is_pair() || v.deps.ea {
            &[1]
        } else {
            &[0, 1]
        };
        self.flush_except(skip, |e| e.deps.memory || e.deps.ea);
    }

    /// An integer store of the low `bytes` bytes of the popped value (on the
    /// `Int32` target, an i64 is stored from its two halves).
    fn store_int(&mut self, memarg: &MemArg, bytes: u32) {
        self.before_store();
        let value = self.pop();
        let ea = self.effective_address(memarg, bytes, bytes == 1);
        let simple = value.shape != Shape::Expr;
        let parts = if value.is_pair() && bytes == 8 {
            vec![
                (value.val(), simple, 0, 4),
                (value.hi().to_string(), simple, 4, 4),
            ]
        } else if value.ty == ValType::I32 && !value.is_bool {
            vec![(value.raw().0, simple && value.unwrapped.is_none(), 0, bytes)]
        } else {
            vec![(value.val(), simple && !value.is_bool, 0, bytes)]
        };
        self.store_bytes(&ea, &parts);
    }

    /// An f32 (`bytes` 4) or f64 (8) store.
    fn store_float(&mut self, memarg: &MemArg, bytes: u32) {
        self.before_store();
        let value = self.pop();
        let ea = self.effective_address(memarg, bytes, false);
        if bytes == 4 {
            let bits = format!("F32::toBits({})", value.val());
            self.store_bytes(&ea, &[(bits, false, 0, 4)]);
        } else {
            self.store_string(&ea, &format!("\\pack('e', {})", value.val()), false, 0, 8);
        }
    }

    /// Writes `bytes` bytes of the binary string `s` from byte `from`, byte by
    /// byte in place; `s` is evaluated into `$v` first unless `simple`.
    pub(in crate::func) fn store_string(
        &mut self,
        ea: &Ea,
        s: &str,
        simple: bool,
        from: u32,
        bytes: u32,
    ) {
        let v = if simple {
            s.to_string()
        } else {
            self.out.line(format!("$v = {s};"));
            "$v".to_string()
        };
        let m = self.mem(ea.mem);
        for k in 0..bytes {
            self.out
                .line(format!("{m}[{}] = {v}[{}];", ea.at(k), from + k));
        }
    }

    /// Writes `(int, simple, at, bytes)` parts: the low `bytes` bytes of an int
    /// at `at` past the address. A literal is split at compile time, a variable
    /// is shifted in place and any other expression is evaluated into `$v`.
    fn store_bytes(&mut self, ea: &Ea, parts: &[(String, bool, u32, u32)]) {
        let m = self.mem(ea.mem);
        for (int, simple, at, bytes) in parts {
            if let Some(c) = int_lit_value(int) {
                for k in 0..*bytes {
                    let byte = (c >> (8 * k)) & 255;
                    self.out
                        .line(format!("{m}[{}] = \"\\x{byte:02X}\";", ea.at(at + k)));
                }
                continue;
            }
            let v = if *simple || *bytes == 1 {
                int.clone()
            } else {
                self.out.line(format!("$v = {int};"));
                "$v".to_string()
            };
            for k in 0..*bytes {
                let byte = match k {
                    0 => format!("{v} & 255"),
                    k => format!("{v} >> {} & 255", 8 * k),
                };
                let chr = self.byte_table(ByteTable::Chr);
                self.out
                    .line(format!("{m}[{}] = {chr}[{byte}];", ea.at(at + k)));
            }
        }
    }

    /// Loads and stores on the `Int32` target, where `unpack` results above
    /// `2^31 - 1` (64-bit PHP) are brought back to signed values, and i64s are
    /// read and written as halves.
    fn access_op32(&mut self, op: &Operator<'_>) -> bool {
        use ValType::{I32, I64};
        // a sign-extended 32-bit read; `$v` holds the unsigned value
        const U32: &str =
            "(($v = \\unpack('V', {m}, $ea)[1]) > 2147483647 ? $v | (-2147483647 - 1) : $v)";
        const S8: &str = "((({ord}[{m}[$ea]]) ^ 128) - 128)";
        const S16: &str = "({ord}[{m}[$ea]] | (({ord}[{m}[{ea1}]] ^ 128) - 128) << 8)";
        const SIGN: Option<&str> = Some("({lo} >> 31)");
        const ZERO: Option<&str> = Some("0");
        match op {
            Operator::I32Load { memarg } => self.load(memarg, 4, I32, U32),
            Operator::I32Load8S { memarg } => self.load(memarg, 1, I32, S8),
            Operator::I32Load8U { memarg } => self.load(memarg, 1, I32, U8),
            Operator::I32Load16S { memarg } => self.load(memarg, 2, I32, S16),
            Operator::I32Load16U { memarg } => self.load(memarg, 2, I32, U16),
            Operator::I64Load { memarg } => self.load(memarg, 8, I64, "I64::load({m}, $ea)"),
            Operator::I64Load8S { memarg } => self.load_hi(memarg, 1, I64, S8, SIGN),
            Operator::I64Load8U { memarg } => self.load_hi(memarg, 1, I64, U8, ZERO),
            Operator::I64Load16S { memarg } => self.load_hi(memarg, 2, I64, S16, SIGN),
            Operator::I64Load16U { memarg } => self.load_hi(memarg, 2, I64, U16, ZERO),
            Operator::I64Load32S { memarg } => self.load_hi(memarg, 4, I64, U32, SIGN),
            Operator::I64Load32U { memarg } => self.load_hi(memarg, 4, I64, U32, ZERO),
            _ => return false,
        }
        true
    }
}
