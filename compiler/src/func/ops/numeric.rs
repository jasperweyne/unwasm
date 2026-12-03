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

//! Numeric operators: those emitted the same on both targets, and the rest on
//! the `Int64` target (on the `Int32` target in [`int32`](super::int32) and
//! [`pair`](super::pair)).
//!
//! i32 values are PHP ints kept sign-extended (results are wrapped with
//! `<< 32 >> 32`); i64 values are PHP ints; f32 values are PHP floats rounded
//! to single precision with `F32::round`. Comparisons produce PHP bools.

use wasmparser::{Operator, ValType};

use crate::func::{Entry, FuncGen};
use crate::php;

use ValType::{F32, F64, I32, I64};

/// The PHP relation of an ordered comparison (`lt`, `gt`, `le` or `ge`, of any
/// type and signedness).
pub(super) fn relation(op: &Operator<'_>) -> &'static str {
    match op {
        Operator::I32LtS
        | Operator::I32LtU
        | Operator::I64LtS
        | Operator::I64LtU
        | Operator::F32Lt
        | Operator::F64Lt => "<",
        Operator::I32GtS
        | Operator::I32GtU
        | Operator::I64GtS
        | Operator::I64GtU
        | Operator::F32Gt
        | Operator::F64Gt => ">",
        Operator::I32LeS
        | Operator::I32LeU
        | Operator::I64LeS
        | Operator::I64LeU
        | Operator::F32Le
        | Operator::F64Le => "<=",
        _ => ">=",
    }
}

impl FuncGen<'_, '_> {
    /// Handles constants, comparisons, arithmetic and conversions.
    pub(in crate::func) fn numeric_op(&mut self, op: &Operator<'_>) -> bool {
        if self.common_op(op) || self.float_op(op) {
            return true;
        }
        if self.int32 {
            self.int32_op(op) || self.pair_op(op)
        } else {
            self.compare_op(op) || self.i32_op(op) || self.i64_op(op) || self.convert_op(op)
        }
    }

    /// The i32 and float operators, and conversions between them, that are
    /// emitted the same on both targets.
    fn common_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I32Const { value } => self.push(Entry::konst(php::i32_lit(*value), I32)),
            Operator::F32Const { value } => {
                self.push(Entry::konst(php::f32_expr(value.bits()), F32));
            }
            Operator::I32Eqz => {
                let a = self.pop();
                let expr = if a.is_bool {
                    format!("(!{})", a.expr)
                } else {
                    format!("({} === 0)", a.expr)
                };
                self.push_expr(expr, I32, true, &[a]);
            }
            Operator::I32Eq | Operator::F32Eq | Operator::F64Eq => {
                // floats compare by value (`==`): -0.0 equals 0.0
                let eq = if matches!(op, Operator::I32Eq) {
                    "==="
                } else {
                    "=="
                };
                self.binop(I32, true, |a, b| format!("({a} {eq} {b})"));
            }
            Operator::I32Ne | Operator::F32Ne | Operator::F64Ne => {
                let ne = if matches!(op, Operator::I32Ne) {
                    "!=="
                } else {
                    "!="
                };
                self.binop(I32, true, |a, b| format!("({a} {ne} {b})"));
            }
            Operator::I32LtS
            | Operator::I32GtS
            | Operator::I32LeS
            | Operator::I32GeS
            | Operator::F32Lt
            | Operator::F32Gt
            | Operator::F32Le
            | Operator::F32Ge
            | Operator::F64Lt
            | Operator::F64Gt
            | Operator::F64Le
            | Operator::F64Ge => {
                let rel = relation(op);
                self.binop(I32, true, |a, b| format!("({a} {rel} {b})"));
            }
            Operator::I32Clz => self.unop(I32, false, |a| format!("I32::clz({a})")),
            Operator::I32Ctz => self.unop(I32, false, |a| format!("I32::ctz({a})")),
            Operator::I32Popcnt => self.unop(I32, false, |a| format!("I32::popcnt({a})")),
            // fast i32: not wrapped (correct while there is no overflow)
            Operator::I32Add if self.precision.fast_i32 => {
                self.binop(I32, false, |a, b| format!("({a} + {b})"));
            }
            Operator::I32Sub if self.precision.fast_i32 => {
                self.binop(I32, false, |a, b| format!("({a} - {b})"));
            }
            Operator::I32DivS => self.trap_binop(I32, |a, b| format!("I32::divS({a}, {b})")),
            Operator::I32DivU => self.trap_binop(I32, |a, b| format!("I32::divU({a}, {b})")),
            Operator::I32RemS => self.trap_binop(I32, |a, b| format!("I32::remS({a}, {b})")),
            Operator::I32RemU => self.trap_binop(I32, |a, b| format!("I32::remU({a}, {b})")),
            Operator::I32Or => self.binop(I32, false, |a, b| format!("({a} | {b})")),
            Operator::I32Xor => self.binop(I32, false, |a, b| format!("({a} ^ {b})")),
            Operator::I32ShrS => self.binop(I32, false, |a, b| format!("({a} >> ({b} & 31))")),
            Operator::I32Rotl => self.binop(I32, false, |a, b| format!("I32::rotl({a}, {b})")),
            Operator::I32Rotr => self.binop(I32, false, |a, b| format!("I32::rotr({a}, {b})")),
            Operator::I32TruncF32S | Operator::I32TruncF64S => {
                self.trap_unop(I32, |a| format!("I32::truncS({a})"));
            }
            Operator::I32TruncF32U | Operator::I32TruncF64U => {
                self.trap_unop(I32, |a| format!("I32::truncU({a})"));
            }
            // non-trapping float-to-int conversions (2.0)
            Operator::I32TruncSatF32S | Operator::I32TruncSatF64S => {
                self.unop(I32, false, |a| format!("I32::truncSatS({a})"));
            }
            Operator::I32TruncSatF32U | Operator::I32TruncSatF64U => {
                self.unop(I32, false, |a| format!("I32::truncSatU({a})"));
            }
            Operator::F32ConvertI32S => self.f32_unop(|a| format!("((float) {a})")),
            Operator::F64ConvertI32S => self.unop(F64, false, |a| format!("((float) {a})")),
            Operator::F32DemoteF64 => self.f32_unop(str::to_string),
            Operator::F64PromoteF32 => self.unop(F64, false, |a| format!("F64::promote({a})")),
            Operator::F32ReinterpretI32 => self.unop(F32, false, |a| format!("F32::fromBits({a})")),
            _ => return false,
        }
        true
    }

    /// i64 and unsigned i32 comparisons (`Int64` target).
    fn compare_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I64Eqz => self.unop(I32, true, |a| format!("({a} === 0)")),
            Operator::I64Eq => self.binop(I32, true, |a, b| format!("({a} === {b})")),
            Operator::I64Ne => self.binop(I32, true, |a, b| format!("({a} !== {b})")),
            Operator::I64LtS | Operator::I64GtS | Operator::I64LeS | Operator::I64GeS => {
                let rel = relation(op);
                self.binop(I32, true, |a, b| format!("({a} {rel} {b})"));
            }
            Operator::I32LtU | Operator::I32GtU | Operator::I32LeU | Operator::I32GeU => {
                let rel = relation(op);
                let (a, b) = self.pop2();
                let expr = format!("({} {rel} {})", self.u32_arg(&a), self.u32_arg(&b));
                self.push_expr(expr, I32, true, &[a, b]);
            }
            // unsigned i64 order: flip the sign bit, then compare signed
            Operator::I64LtU | Operator::I64GtU | Operator::I64LeU | Operator::I64GeU => {
                let rel = relation(op);
                self.binop(I32, true, |a, b| {
                    format!("(({a} ^ \\PHP_INT_MIN) {rel} ({b} ^ \\PHP_INT_MIN))")
                });
            }
            _ => return false,
        }
        true
    }

    /// i32 arithmetic particular to the `Int64` target.
    fn i32_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I32Add => {
                self.wrap_binop(|a, b| format!("({a} + {b})"), |a, b| a.max(b) + 1);
            }
            Operator::I32Sub => {
                self.wrap_binop(|a, b| format!("({a} - {b})"), |a, b| a.max(b) + 1);
            }
            Operator::I32Mul => self.wrap_binop(|a, b| format!("({a} * {b})"), |a, b| a + b),
            Operator::I32And => {
                // under a non-negative mask the unwrapped form gives the same bits
                let (a, b) = self.pop2();
                let pick = |e: &Entry, mask: &Entry| match mask.i32_const() {
                    Some(m) if m >= 0 => e.raw().0,
                    _ => e.val(),
                };
                let expr = format!("({} & {})", pick(&a, &b), pick(&b, &a));
                self.push_expr(expr, I32, false, &[a, b]);
            }
            Operator::I32Shl => match self.stack.last().and_then(Entry::i32_const) {
                Some(c) => {
                    let k = (c & 31).cast_unsigned();
                    let (a, b) = self.pop2();
                    let (raw, bits) = a.raw();
                    let (raw, bits) = if bits + k <= 62 {
                        (raw, bits + k)
                    } else {
                        (a.val(), 31 + k)
                    };
                    self.push_wrapped(format!("({raw} << {k})"), bits, &[a, b]);
                }
                None => {
                    self.wrap_binop(|a, b| format!("({a} << ({b} & 31))"), |a, _| a + 31);
                }
            },
            Operator::I32ShrU => {
                let count = self.stack.last().and_then(Entry::i32_const);
                let (a, b) = self.pop2();
                let expr = match count.map(|c| c & 31) {
                    Some(0) => a.val(),
                    // at most 31 bits remain: no wrap needed
                    Some(k) => format!("({} >> {k})", self.u32_arg(&a)),
                    None => format!("(({} >> ({} & 31)) << 32 >> 32)", self.u32_arg(&a), b.val()),
                };
                self.push_expr(expr, I32, false, &[a, b]);
            }
            Operator::I32Extend8S => self.unop(I32, false, |a| format!("({a} << 56 >> 56)")),
            Operator::I32Extend16S => self.unop(I32, false, |a| format!("({a} << 48 >> 48)")),
            _ => return false,
        }
        true
    }

    /// i64 constants and arithmetic (`Int64` target).
    fn i64_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::I64Const { value } => self.push(Entry::konst(php::i64_lit(*value), I64)),
            Operator::I64Clz => self.unop(I64, false, |a| format!("I64::clz({a})")),
            Operator::I64Ctz => self.unop(I64, false, |a| format!("I64::ctz({a})")),
            Operator::I64Popcnt => self.unop(I64, false, |a| format!("I64::popcnt({a})")),
            // fast i64: native (an overflow becomes a float)
            Operator::I64Add if self.precision.fast_i64 => {
                self.binop(I64, false, |a, b| format!("({a} + {b})"));
            }
            Operator::I64Sub if self.precision.fast_i64 => {
                self.binop(I64, false, |a, b| format!("({a} - {b})"));
            }
            Operator::I64Mul if self.precision.fast_i64 => {
                self.binop(I64, false, |a, b| format!("({a} * {b})"));
            }
            // fast path: PHP int arithmetic overflows to float
            Operator::I64Add => self.binop_simple(I64, |a, b| {
                format!("(\\is_int($t = {a} + {b}) ? $t : I64::add({a}, {b}))")
            }),
            Operator::I64Sub => self.binop_simple(I64, |a, b| {
                format!("(\\is_int($t = {a} - {b}) ? $t : I64::sub({a}, {b}))")
            }),
            Operator::I64Mul => self.binop_simple(I64, |a, b| {
                format!("(\\is_int($t = {a} * {b}) ? $t : I64::mul({a}, {b}))")
            }),
            Operator::I64DivS => self.trap_binop(I64, |a, b| format!("I64::divS({a}, {b})")),
            Operator::I64DivU => self.trap_binop(I64, |a, b| format!("I64::divU({a}, {b})")),
            Operator::I64RemS => self.trap_binop(I64, |a, b| format!("I64::remS({a}, {b})")),
            Operator::I64RemU => self.trap_binop(I64, |a, b| format!("I64::remU({a}, {b})")),
            Operator::I64And => self.binop(I64, false, |a, b| format!("({a} & {b})")),
            Operator::I64Or => self.binop(I64, false, |a, b| format!("({a} | {b})")),
            Operator::I64Xor => self.binop(I64, false, |a, b| format!("({a} ^ {b})")),
            Operator::I64Shl => self.binop(I64, false, |a, b| format!("({a} << ({b} & 63))")),
            Operator::I64ShrS => self.binop(I64, false, |a, b| format!("({a} >> ({b} & 63))")),
            Operator::I64ShrU => self.binop(I64, false, |a, b| format!("I64::shrU({a}, {b})")),
            Operator::I64Rotl => self.binop(I64, false, |a, b| format!("I64::rotl({a}, {b})")),
            Operator::I64Rotr => self.binop(I64, false, |a, b| format!("I64::rotr({a}, {b})")),
            Operator::I64Extend8S => self.unop(I64, false, |a| format!("({a} << 56 >> 56)")),
            Operator::I64Extend16S => self.unop(I64, false, |a| format!("({a} << 48 >> 48)")),
            Operator::I64Extend32S => self.unop(I64, false, |a| format!("({a} << 32 >> 32)")),
            _ => return false,
        }
        true
    }

    /// Float arithmetic (both targets).
    fn float_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::F32Abs => self.unop(F32, false, |a| format!("\\abs({a})")),
            Operator::F32Neg => self.unop(F32, false, |a| format!("F64::neg({a})")),
            Operator::F32Ceil => self.unop(F32, false, |a| format!("F64::ceil({a})")),
            Operator::F32Floor => self.unop(F32, false, |a| format!("F64::floor({a})")),
            Operator::F32Trunc => self.unop(F32, false, |a| format!("F64::trunc({a})")),
            Operator::F32Nearest => self.unop(F32, false, |a| format!("F64::nearest({a})")),
            Operator::F32Sqrt => self.f32_unop(|a| format!("\\sqrt({a})")),
            Operator::F32Add => self.f32_binop(|a, b| format!("({a} + {b})")),
            Operator::F32Sub => self.f32_binop(|a, b| format!("({a} - {b})")),
            Operator::F32Mul => self.f32_binop(|a, b| format!("({a} * {b})")),
            Operator::F32Div => self.f32_binop(|a, b| format!("\\fdiv({a}, {b})")),
            Operator::F32Min => self.binop(F32, false, |a, b| format!("F64::min({a}, {b})")),
            Operator::F32Max => self.binop(F32, false, |a, b| format!("F64::max({a}, {b})")),
            Operator::F32Copysign => {
                self.binop(F32, false, |a, b| format!("F64::copysign({a}, {b})"));
            }
            Operator::F64Abs => self.unop(F64, false, |a| format!("\\abs({a})")),
            Operator::F64Neg => self.unop(F64, false, |a| format!("F64::neg({a})")),
            Operator::F64Ceil => self.unop(F64, false, |a| format!("F64::ceil({a})")),
            Operator::F64Floor => self.unop(F64, false, |a| format!("F64::floor({a})")),
            Operator::F64Trunc => self.unop(F64, false, |a| format!("F64::trunc({a})")),
            Operator::F64Nearest => self.unop(F64, false, |a| format!("F64::nearest({a})")),
            Operator::F64Sqrt => self.unop(F64, false, |a| format!("\\sqrt({a})")),
            Operator::F64Add => self.binop(F64, false, |a, b| format!("({a} + {b})")),
            Operator::F64Sub => self.binop(F64, false, |a, b| format!("({a} - {b})")),
            Operator::F64Mul => self.binop(F64, false, |a, b| format!("({a} * {b})")),
            Operator::F64Div => self.binop(F64, false, |a, b| format!("\\fdiv({a}, {b})")),
            Operator::F64Min => self.binop(F64, false, |a, b| format!("F64::min({a}, {b})")),
            Operator::F64Max => self.binop(F64, false, |a, b| format!("F64::max({a}, {b})")),
            Operator::F64Copysign => {
                self.binop(F64, false, |a, b| format!("F64::copysign({a}, {b})"));
            }
            _ => return false,
        }
        true
    }

    /// Conversions particular to the `Int64` target.
    fn convert_op(&mut self, op: &Operator<'_>) -> bool {
        match op {
            Operator::F64Const { value } => {
                self.push(Entry::konst(php::f64_expr(value.bits()), F64));
            }
            Operator::I32WrapI64 => {
                // the i64 itself is the unwrapped form (63 bits: never composed)
                let a = self.pop();
                self.push_wrapped(a.val(), 63, &[a]);
            }
            Operator::I64ExtendI32S => {
                let a = self.pop();
                let expr = a.val();
                self.push_expr(expr, I64, false, &[a]);
            }
            Operator::I64ExtendI32U => {
                let a = self.pop();
                self.push_expr(self.u32_arg(&a), I64, false, &[a]);
            }
            Operator::I64TruncF32S | Operator::I64TruncF64S => {
                self.trap_unop(I64, |a| format!("I64::truncS({a})"));
            }
            Operator::I64TruncF32U | Operator::I64TruncF64U => {
                self.trap_unop(I64, |a| format!("I64::truncU({a})"));
            }
            Operator::I64TruncSatF32S | Operator::I64TruncSatF64S => {
                self.unop(I64, false, |a| format!("I64::truncSatS({a})"));
            }
            Operator::I64TruncSatF32U | Operator::I64TruncSatF64U => {
                self.unop(I64, false, |a| format!("I64::truncSatU({a})"));
            }
            Operator::F32ConvertI32U => {
                let a = self.pop();
                let expr = self.f32_round(format!("((float) {})", self.u32_arg(&a)));
                self.push_expr(expr, F32, false, &[a]);
            }
            Operator::F32ConvertI64S => self.unop(F32, false, |a| format!("F32::fromI64S({a})")),
            Operator::F32ConvertI64U => self.unop(F32, false, |a| format!("F32::fromU64({a})")),
            Operator::F64ConvertI64S => self.unop(F64, false, |a| format!("((float) {a})")),
            Operator::F64ConvertI32U => {
                let a = self.pop();
                let expr = format!("((float) {})", self.u32_arg(&a));
                self.push_expr(expr, F64, false, &[a]);
            }
            Operator::F64ConvertI64U => self.unop(F64, false, |a| format!("F64::fromU64({a})")),
            Operator::I32ReinterpretF32 => {
                self.unop(I32, false, |a| format!("(F32::toBits({a}) << 32 >> 32)"));
            }
            Operator::I64ReinterpretF64 => self.unop(I64, false, |a| format!("F64::toBits({a})")),
            Operator::F64ReinterpretI64 => self.unop(F64, false, |a| format!("F64::fromBits({a})")),
            _ => return false,
        }
        true
    }
}
