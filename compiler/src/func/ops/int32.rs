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

//! i32 operators on the portable `Int32` target, where they differ from the
//! `Int64` target (the others are shared, in [`numeric`](super::numeric)).
//!
//! i32 values are signed 32-bit PHP ints on any host. Arithmetic that can leave
//! that range (into a wider int on 64-bit PHP, a float on 32-bit PHP) is
//! brought back with `I32::wrap`, after an inline range check for the common
//! case. No literal outside the i32 range is ever emitted.

use wasmparser::{Operator, ValType};

use super::numeric::relation;
use crate::func::{Entry, FuncGen};
use crate::php::{self, I32_MIN};

use ValType::{F64, I32};

/// An expression for `a OP b` with the result wrapped to i32 (`a` and `b`
/// appear once each).
fn wrapped(a: &str, op: &str, b: &str) -> String {
    format!("((($t = {a} {op} {b}) <= 2147483647 && $t >= {I32_MIN}) ? $t : I32::wrap($t))")
}

/// Sign-extends the low `bits` bits of an i32.
pub(in crate::func) fn sext(a: &str, bits: u32) -> String {
    let mask = (1u32 << bits) - 1;
    let sign = 1u32 << (bits - 1);
    format!("((({a} & {mask}) ^ {sign}) - {sign})")
}

impl FuncGen<'_, '_> {
    /// Handles the i32 operators and conversions particular to this target.
    pub(in crate::func) fn int32_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            // unsigned order: flip the sign bit, then compare signed
            Operator::I32LtU | Operator::I32GtU | Operator::I32LeU | Operator::I32GeU => {
                let rel = relation(op);
                self.binop(I32, true, |a, b| {
                    format!("(({a} ^ {I32_MIN}) {rel} ({b} ^ {I32_MIN}))")
                });
            }
            Operator::I32Add => self.binop(I32, false, |a, b| wrapped(a, "+", b)),
            Operator::I32Sub => self.binop(I32, false, |a, b| wrapped(a, "-", b)),
            Operator::I32Mul => self.binop(I32, false, |a, b| format!("I32::mul({a}, {b})")),
            Operator::I32And => self.binop(I32, false, |a, b| format!("({a} & {b})")),
            Operator::I32Shl | Operator::I32ShrU => {
                let shl = matches!(op, Operator::I32Shl);
                let count = self.stack.last().and_then(Entry::i32_const);
                let Some(k) = count.map(|c| c & 31) else {
                    let func = if shl { "I32::shl" } else { "I32::shrU" };
                    self.binop(I32, false, |a, b| format!("{func}({a}, {b})"));
                    return true;
                };
                let (a, b) = self.pop2();
                let expr = match (k, shl) {
                    (0, _) => a.val(),
                    // keep the bits that stay, sign-extended, then shift: no overflow
                    (k, true) => format!("({} << {k})", sext(&a.val(), 32 - k.cast_unsigned())),
                    (k, false) => format!("(({} >> {k}) & {})", a.val(), (1u32 << (32 - k)) - 1),
                };
                self.push_expr(expr, I32, false, &[a, b]);
            }
            Operator::I32Extend8S => self.unop(I32, false, |a| sext(a, 8)),
            Operator::I32Extend16S => self.unop(I32, false, |a| sext(a, 16)),
            Operator::F32ConvertI32U => {
                self.unop(ValType::F32, false, |a| format!("F32::fromU32({a})"));
            }
            Operator::F64ConvertI32U => self.unop(F64, false, |a| format!("F64::fromU32({a})")),
            Operator::I32ReinterpretF32 => self.unop(I32, false, |a| format!("F32::toBits({a})")),
            Operator::F64Const { value } => {
                self.push(Entry::konst(php::f64_expr32(value.bits()), F64));
            }
            _ => return false,
        }
        true
    }
}
