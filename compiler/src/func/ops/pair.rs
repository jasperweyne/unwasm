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

//! i64 operators on the portable `Int32` target, and where the rest of that
//! target's i64 handling lives.
//!
//! An i64 is a pair of signed 32-bit ints: every slot, local and parameter has
//! two variables (`$s3`, `$s3h`), and an entry holds the low half in its
//! expression and the high half in [`Entry::hi`], which is assigned first.
//! Bitwise operators, `select`, `eqz` and comparisons work per half inline.
//! Arithmetic, shifts, rotations and conversions call `Target32\I64`, which
//! returns the low half and leaves the high half in `I64::$regHi` for the next
//! statement to copy, so these calls are always statements.
//!
//! Elsewhere:
//! - calls: the split calling convention of the runtime's `FuncRef`, which lets
//!   functions of either target and host functions call each other;
//! - globals and GC fields hold a `Target32\I64` object; linking converts
//!   immutable globals between targets (the runtime's `Linker`);
//! - memory addresses are signed, which limits memories to 2 GiB (see
//!   [`memory`](super::memory)); so are indices and counts, which the runtime
//!   treats as out of bounds when negative;
//! - i32 operators: [`int32`](super::int32).

use wasmparser::{Operator, ValType};

use super::int32::sext;
use crate::func::{Entry, FuncGen};
use crate::php::{self, I32_MIN};

use ValType::{F32, F64, I32, I64};

/// `a < b` for pairs, signed or unsigned (halves may appear twice).
fn less(a: &Entry, b: &Entry, signed: bool) -> String {
    let (al, ah, bl, bh) = (a.val(), a.hi(), b.val(), b.hi());
    let high = if signed {
        format!("{ah} < {bh}")
    } else {
        format!("({ah} ^ {I32_MIN}) < ({bh} ^ {I32_MIN})")
    };
    format!("({high} || ({ah} === {bh} && ({al} ^ {I32_MIN}) < ({bl} ^ {I32_MIN})))")
}

impl FuncGen<'_, '_> {
    /// Handles i64 constants, comparisons, arithmetic and conversions.
    pub(in crate::func) fn pair_op(&mut self, op: &Operator<'_>) -> bool {
        self.pair_compare_op(op) || self.pair_arith_op(op) || self.pair_convert_op(op)
    }

    fn pair_compare_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I64Const { value } => {
                let (lo, hi) = php::split_i64(*value);
                self.push(Entry::konst_pair(php::i32_lit(lo), php::i32_lit(hi)));
            }
            Operator::I64Eqz => {
                let a = self.pop();
                let expr = format!("(({} | {}) === 0)", a.val(), a.hi());
                self.push_expr(expr, I32, true, &[a]);
            }
            Operator::I64Eq | Operator::I64Ne => {
                let (a, b) = self.pop2();
                let expr = if matches!(op, Operator::I64Eq) {
                    format!("({} === {} && {} === {})", a.val(), b.val(), a.hi(), b.hi())
                } else {
                    format!("({} !== {} || {} !== {})", a.val(), b.val(), a.hi(), b.hi())
                };
                self.push_expr(expr, I32, true, &[a, b]);
            }
            Operator::I64LtS
            | Operator::I64LtU
            | Operator::I64GtS
            | Operator::I64GtU
            | Operator::I64LeS
            | Operator::I64LeU
            | Operator::I64GeS
            | Operator::I64GeU => {
                let signed = matches!(
                    op,
                    Operator::I64LtS | Operator::I64GtS | Operator::I64LeS | Operator::I64GeS
                );
                self.ensure_simple(0);
                self.ensure_simple(1);
                let (a, b) = self.pop2();
                // a > b is b < a; a <= b is !(b < a); a >= b is !(a < b)
                let expr = match op {
                    Operator::I64LtS | Operator::I64LtU => less(&a, &b, signed),
                    Operator::I64GtS | Operator::I64GtU => less(&b, &a, signed),
                    Operator::I64LeS | Operator::I64LeU => format!("(!{})", less(&b, &a, signed)),
                    _ => format!("(!{})", less(&a, &b, signed)),
                };
                self.push_expr(expr, I32, true, &[a, b]);
            }
            _ => return false,
        }
        true
    }

    /// A binary operation through a `Target32\I64` helper taking both pairs.
    /// The result's high half is read from `I64::$regHi` right away, so even
    /// the helpers that cannot trap are evaluated as statements.
    fn pair_call2(&mut self, func: &str) {
        let (a, b) = self.pop2();
        let expr = format!(
            "I64::{func}({}, {}, {}, {})",
            a.val(),
            a.hi(),
            b.val(),
            b.hi()
        );
        self.push_stmt(&expr, I64);
    }

    /// A shift or rotation through a `Target32\I64` helper (the count's high
    /// half does not matter).
    fn pair_shift(&mut self, func: &str) {
        let (a, b) = self.pop2();
        let expr = format!("I64::{func}({}, {}, {})", a.val(), a.hi(), b.val());
        self.push_stmt(&expr, I64);
    }

    /// A bitwise operation, per half.
    fn pair_bitwise(&mut self, op: &str) {
        let (a, b) = self.pop2();
        let lo = format!("({} {op} {})", a.val(), b.val());
        let hi = format!("({} {op} {})", a.hi(), b.hi());
        self.push_pair(lo, hi, &[a, b]);
    }

    /// A count (`clz`, `ctz`, `popcnt`): the result's high half is 0.
    fn pair_count(&mut self, func: &str) {
        let a = self.pop();
        let lo = format!("I64::{func}({}, {})", a.val(), a.hi());
        self.push_pair(lo, "0".into(), &[a]);
    }

    /// Sign-extends an i32 expression of the simple entry `a` to a pair; the
    /// high half repeats bit `sign_bit` of `a`.
    fn pair_sext(&mut self, lo: String, sign_bit: u32) {
        let a = self.pop();
        let hi = if sign_bit == 31 {
            format!("({} >> 31)", a.val())
        } else {
            format!("(-(({} >> {sign_bit}) & 1))", a.val())
        };
        self.push_pair(lo, hi, &[a]);
    }

    fn pair_arith_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I64Clz => self.pair_count("clz"),
            Operator::I64Ctz => self.pair_count("ctz"),
            Operator::I64Popcnt => self.pair_count("popcnt"),
            Operator::I64Add => self.pair_call2("add"),
            Operator::I64Sub => self.pair_call2("sub"),
            Operator::I64Mul => self.pair_call2("mul"),
            Operator::I64DivS => self.pair_call2("divS"),
            Operator::I64DivU => self.pair_call2("divU"),
            Operator::I64RemS => self.pair_call2("remS"),
            Operator::I64RemU => self.pair_call2("remU"),
            Operator::I64And => self.pair_bitwise("&"),
            Operator::I64Or => self.pair_bitwise("|"),
            Operator::I64Xor => self.pair_bitwise("^"),
            Operator::I64Shl => self.pair_shift("shl"),
            Operator::I64ShrS => self.pair_shift("shrS"),
            Operator::I64ShrU => self.pair_shift("shrU"),
            Operator::I64Rotl => self.pair_shift("rotl"),
            Operator::I64Rotr => self.pair_shift("rotr"),
            Operator::I64Extend8S | Operator::I64Extend16S | Operator::I64Extend32S => {
                let bits = match op {
                    Operator::I64Extend8S => 8,
                    Operator::I64Extend16S => 16,
                    _ => 32,
                };
                // only the low half matters: wrap, then extend as from an i32
                let a = self.pop();
                self.push(Entry {
                    hi: None,
                    ty: I32,
                    ..a
                });
                self.ensure_simple(0);
                let lo = match bits {
                    32 => self.stack[self.stack.len() - 1].val(),
                    bits => sext(&self.stack[self.stack.len() - 1].val(), bits),
                };
                self.pair_sext(lo, bits - 1);
            }
            _ => return false,
        }
        true
    }

    fn pair_convert_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I32WrapI64 => {
                let a = self.pop();
                self.push_expr(a.val(), I32, false, &[a]);
            }
            Operator::I64ExtendI32S => {
                self.ensure_simple(0);
                let lo = self.stack[self.stack.len() - 1].val();
                self.pair_sext(lo, 31);
            }
            Operator::I64ExtendI32U => {
                let a = self.pop();
                self.push_pair(a.val(), "0".into(), &[a]);
            }
            Operator::I64TruncF32S | Operator::I64TruncF64S => {
                self.trap_unop(I64, |a| format!("I64::truncS({a})"));
            }
            Operator::I64TruncF32U | Operator::I64TruncF64U => {
                self.trap_unop(I64, |a| format!("I64::truncU({a})"));
            }
            Operator::I64TruncSatF32S | Operator::I64TruncSatF64S => {
                self.trap_unop(I64, |a| format!("I64::truncSatS({a})"));
            }
            Operator::I64TruncSatF32U | Operator::I64TruncSatF64U => {
                self.trap_unop(I64, |a| format!("I64::truncSatU({a})"));
            }
            Operator::I64ReinterpretF64 => self.trap_unop(I64, |a| format!("F64::toBits({a})")),
            Operator::F32ConvertI64S
            | Operator::F32ConvertI64U
            | Operator::F64ConvertI64S
            | Operator::F64ConvertI64U
            | Operator::F64ReinterpretI64 => {
                let (ty, func) = match op {
                    Operator::F32ConvertI64S => (F32, "F32::fromI64S"),
                    Operator::F32ConvertI64U => (F32, "F32::fromU64"),
                    Operator::F64ConvertI64S => (F64, "F64::fromI64S"),
                    Operator::F64ConvertI64U => (F64, "F64::fromU64"),
                    _ => (F64, "F64::fromBits"),
                };
                let a = self.pop();
                let expr = format!("{func}({}, {})", a.val(), a.hi());
                self.push_expr(expr, ty, false, &[a]);
            }
            _ => return false,
        }
        true
    }
}
