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

//! SIMD (v128) operations.
//!
//! A v128 is a 16-byte binary string in memory's little-endian layout. The
//! bitwise operations are PHP's string operators, loads and stores copy bytes,
//! and every other operation calls the `V128` runtime method named after the
//! instruction (`i32x4.add` is `V128::i32x4Add`). Apart from memory accesses no
//! SIMD operation can trap, so all of them are pure expressions.

use wasmparser::{MemArg, Operator, ValType};

use crate::func::FuncGen;
use crate::func::stack::{Entry, Shape};
use crate::php::str_lit;

/// The operand and result shape of a runtime method.
#[derive(Clone, Copy)]
enum Sig {
    /// v128 -> v128
    Unary,
    /// v128, v128 -> v128
    Binary,
    /// v128 -> i32
    Test,
    /// v128, i32 -> v128
    Shift,
    /// v128, v128, v128 -> v128
    Ternary,
}

/// The pure operations that map one-to-one to a runtime method, by name.
macro_rules! methods {
    ($op:expr; $($sig:ident: [$($variant:ident),* $(,)?]),* $(,)?) => {
        match $op {
            $($(Operator::$variant => Some((stringify!($variant), Sig::$sig)),)*)*
            _ => None,
        }
    };
}

fn method(op: &Operator<'_>) -> Option<(&'static str, Sig)> {
    methods!(op;
        Unary: [
            I8x16Abs, I8x16Neg, I8x16Popcnt,
            I16x8ExtAddPairwiseI8x16S, I16x8ExtAddPairwiseI8x16U, I16x8Abs, I16x8Neg,
            I16x8ExtendLowI8x16S, I16x8ExtendHighI8x16S, I16x8ExtendLowI8x16U,
            I16x8ExtendHighI8x16U,
            I32x4ExtAddPairwiseI16x8S, I32x4ExtAddPairwiseI16x8U, I32x4Abs, I32x4Neg,
            I32x4ExtendLowI16x8S, I32x4ExtendHighI16x8S, I32x4ExtendLowI16x8U,
            I32x4ExtendHighI16x8U,
            I64x2Abs, I64x2Neg, I64x2ExtendLowI32x4S, I64x2ExtendHighI32x4S,
            I64x2ExtendLowI32x4U, I64x2ExtendHighI32x4U,
            F32x4Ceil, F32x4Floor, F32x4Trunc, F32x4Nearest, F32x4Abs, F32x4Neg, F32x4Sqrt,
            F64x2Ceil, F64x2Floor, F64x2Trunc, F64x2Nearest, F64x2Abs, F64x2Neg, F64x2Sqrt,
            I32x4TruncSatF32x4S, I32x4TruncSatF32x4U, F32x4ConvertI32x4S, F32x4ConvertI32x4U,
            I32x4TruncSatF64x2SZero, I32x4TruncSatF64x2UZero, F64x2ConvertLowI32x4S,
            F64x2ConvertLowI32x4U, F32x4DemoteF64x2Zero, F64x2PromoteLowF32x4,
        ],
        Binary: [
            I8x16Swizzle,
            I8x16Eq, I8x16Ne, I8x16LtS, I8x16LtU, I8x16GtS, I8x16GtU, I8x16LeS, I8x16LeU,
            I8x16GeS, I8x16GeU,
            I16x8Eq, I16x8Ne, I16x8LtS, I16x8LtU, I16x8GtS, I16x8GtU, I16x8LeS, I16x8LeU,
            I16x8GeS, I16x8GeU,
            I32x4Eq, I32x4Ne, I32x4LtS, I32x4LtU, I32x4GtS, I32x4GtU, I32x4LeS, I32x4LeU,
            I32x4GeS, I32x4GeU,
            I64x2Eq, I64x2Ne, I64x2LtS, I64x2GtS, I64x2LeS, I64x2GeS,
            F32x4Eq, F32x4Ne, F32x4Lt, F32x4Gt, F32x4Le, F32x4Ge,
            F64x2Eq, F64x2Ne, F64x2Lt, F64x2Gt, F64x2Le, F64x2Ge,
            I8x16NarrowI16x8S, I8x16NarrowI16x8U, I8x16Add, I8x16AddSatS, I8x16AddSatU,
            I8x16Sub, I8x16SubSatS, I8x16SubSatU, I8x16MinS, I8x16MinU, I8x16MaxS, I8x16MaxU,
            I8x16AvgrU,
            I16x8Q15MulrSatS, I16x8NarrowI32x4S, I16x8NarrowI32x4U, I16x8Add, I16x8AddSatS,
            I16x8AddSatU, I16x8Sub, I16x8SubSatS, I16x8SubSatU, I16x8Mul, I16x8MinS, I16x8MinU,
            I16x8MaxS, I16x8MaxU, I16x8AvgrU, I16x8ExtMulLowI8x16S, I16x8ExtMulHighI8x16S,
            I16x8ExtMulLowI8x16U, I16x8ExtMulHighI8x16U,
            I32x4Add, I32x4Sub, I32x4Mul, I32x4MinS, I32x4MinU, I32x4MaxS, I32x4MaxU,
            I32x4DotI16x8S, I32x4ExtMulLowI16x8S, I32x4ExtMulHighI16x8S, I32x4ExtMulLowI16x8U,
            I32x4ExtMulHighI16x8U,
            I64x2Add, I64x2Sub, I64x2Mul, I64x2ExtMulLowI32x4S, I64x2ExtMulHighI32x4S,
            I64x2ExtMulLowI32x4U, I64x2ExtMulHighI32x4U, I16x8RelaxedDotI8x16I7x16S,
            F32x4Add, F32x4Sub, F32x4Mul, F32x4Div, F32x4Min, F32x4Max, F32x4PMin, F32x4PMax,
            F64x2Add, F64x2Sub, F64x2Mul, F64x2Div, F64x2Min, F64x2Max, F64x2PMin, F64x2PMax,
        ],
        Test: [
            I8x16AllTrue, I8x16Bitmask, I16x8AllTrue, I16x8Bitmask, I32x4AllTrue, I32x4Bitmask,
            I64x2AllTrue, I64x2Bitmask,
        ],
        Ternary: [
            F32x4RelaxedMadd, F32x4RelaxedNmadd, F64x2RelaxedMadd, F64x2RelaxedNmadd,
            I32x4RelaxedDotI8x16I7x16AddS,
        ],
        Shift: [
            I8x16Shl, I8x16ShrS, I8x16ShrU, I16x8Shl, I16x8ShrS, I16x8ShrU, I32x4Shl, I32x4ShrS,
            I32x4ShrU, I64x2Shl, I64x2ShrS, I64x2ShrU,
        ],
    )
}

/// The relaxed operations whose result may be the one of a strict operation (as
/// the spec allows), mapped to that operation: a fixed choice, so results are
/// deterministic.
fn strict(op: &Operator<'_>) -> Option<Operator<'static>> {
    Some(match op {
        Operator::I8x16RelaxedSwizzle => Operator::I8x16Swizzle,
        Operator::I32x4RelaxedTruncF32x4S => Operator::I32x4TruncSatF32x4S,
        Operator::I32x4RelaxedTruncF32x4U => Operator::I32x4TruncSatF32x4U,
        Operator::I32x4RelaxedTruncF64x2SZero => Operator::I32x4TruncSatF64x2SZero,
        Operator::I32x4RelaxedTruncF64x2UZero => Operator::I32x4TruncSatF64x2UZero,
        Operator::I8x16RelaxedLaneselect
        | Operator::I16x8RelaxedLaneselect
        | Operator::I32x4RelaxedLaneselect
        | Operator::I64x2RelaxedLaneselect => Operator::V128Bitselect,
        Operator::F32x4RelaxedMin => Operator::F32x4Min,
        Operator::F32x4RelaxedMax => Operator::F32x4Max,
        Operator::F64x2RelaxedMin => Operator::F64x2Min,
        Operator::F64x2RelaxedMax => Operator::F64x2Max,
        Operator::I16x8RelaxedQ15mulrS => Operator::I16x8Q15MulrSatS,
        _ => return None,
    })
}

/// `V128::` and the instruction's name in lower camel case.
fn runtime(variant: &str) -> String {
    let mut chars = variant.chars();
    let first = chars
        .next()
        .map_or(String::new(), |c| c.to_lowercase().to_string());
    format!("V128::{first}{}", chars.as_str())
}

impl FuncGen<'_, '_> {
    pub(in crate::func) fn simd_op(&mut self, op: &Operator<'_>) -> bool {
        use ValType::{I32, V128};
        if let Some(op) = strict(op) {
            return self.simd_op(&op);
        }
        if self.simd_special(op) || self.simd_lane(op) || self.simd_memory(op) {
            return true;
        }
        let Some((variant, sig)) = method(op) else {
            return false;
        };
        let f = runtime(variant);
        match sig {
            Sig::Unary => self.unop(V128, false, |a| format!("{f}({a})")),
            Sig::Binary | Sig::Shift => self.binop(V128, false, |a, b| format!("{f}({a}, {b})")),
            Sig::Test => self.unop(I32, false, |a| format!("{f}({a})")),
            Sig::Ternary => {
                let ops = self.popn(3);
                let (a, b, c) = (ops[0].val(), ops[1].val(), ops[2].val());
                self.push_expr(format!("{f}({a}, {b}, {c})"), V128, false, &ops);
            }
        }
        true
    }

    /// Constants, the bitwise operations (PHP string operators) and shuffles.
    fn simd_special(&mut self, op: &Operator<'_>) -> bool {
        use ValType::{I32, V128};
        match op {
            Operator::V128Const { value } => {
                self.push(Entry::konst(str_lit(value.bytes()), V128));
            }
            Operator::V128Not => self.unop(V128, false, |a| format!("(~{a})")),
            Operator::V128And => self.binop(V128, false, |a, b| format!("({a} & {b})")),
            Operator::V128AndNot => self.binop(V128, false, |a, b| format!("({a} & ~{b})")),
            Operator::V128Or => self.binop(V128, false, |a, b| format!("({a} | {b})")),
            Operator::V128Xor => self.binop(V128, false, |a, b| format!("({a} ^ {b})")),
            Operator::V128Bitselect => {
                // the mask is read twice
                self.ensure_simple(0);
                let ops = self.popn(3);
                let (a, b, c) = (ops[0].val(), ops[1].val(), ops[2].val());
                self.push_expr(format!("(({a} & {c}) | ({b} & ~{c}))"), V128, false, &ops);
            }
            Operator::V128AnyTrue => {
                self.unop(I32, true, |a| format!("({a} !== V128::ZERO)"));
            }
            Operator::I8x16Shuffle { lanes } => {
                let lanes = str_lit(lanes);
                self.binop(V128, false, |a, b| {
                    format!("V128::i8x16Shuffle({a}, {b}, {lanes})")
                });
            }
            _ => return false,
        }
        true
    }

    /// Splats, lane extraction and replacement. An i64 scalar is an int on the
    /// `Int64` target and two halves on the `Int32` target, where an i64 lane
    /// is read as two i32 lanes.
    fn simd_lane(&mut self, op: &Operator<'_>) -> bool {
        use ValType::{F32, F64, I32, I64, V128};
        let (variant, lane) = match op {
            Operator::I8x16ExtractLaneS { lane } => ("I8x16ExtractLaneS", *lane),
            Operator::I8x16ExtractLaneU { lane } => ("I8x16ExtractLaneU", *lane),
            Operator::I16x8ExtractLaneS { lane } => ("I16x8ExtractLaneS", *lane),
            Operator::I16x8ExtractLaneU { lane } => ("I16x8ExtractLaneU", *lane),
            Operator::I32x4ExtractLane { lane } => ("I32x4ExtractLane", *lane),
            Operator::I64x2ExtractLane { lane } => ("I64x2ExtractLane", *lane),
            Operator::F32x4ExtractLane { lane } => ("F32x4ExtractLane", *lane),
            Operator::F64x2ExtractLane { lane } => ("F64x2ExtractLane", *lane),
            Operator::I8x16ReplaceLane { lane } => ("I8x16ReplaceLane", *lane),
            Operator::I16x8ReplaceLane { lane } => ("I16x8ReplaceLane", *lane),
            Operator::I32x4ReplaceLane { lane } => ("I32x4ReplaceLane", *lane),
            Operator::I64x2ReplaceLane { lane } => ("I64x2ReplaceLane", *lane),
            Operator::F32x4ReplaceLane { lane } => ("F32x4ReplaceLane", *lane),
            Operator::F64x2ReplaceLane { lane } => ("F64x2ReplaceLane", *lane),
            Operator::I8x16Splat => ("I8x16Splat", 0),
            Operator::I16x8Splat => ("I16x8Splat", 0),
            Operator::I32x4Splat => ("I32x4Splat", 0),
            Operator::I64x2Splat => ("I64x2Splat", 0),
            Operator::F32x4Splat => ("F32x4Splat", 0),
            Operator::F64x2Splat => ("F64x2Splat", 0),
            _ => return false,
        };
        let f = runtime(variant);
        if variant.ends_with("Splat") {
            if self.int32 && variant == "I64x2Splat" {
                let x = self.pop();
                let expr = format!("V128::i64x2SplatPair({}, {})", x.val(), x.hi());
                self.push_expr(expr, V128, false, &[x]);
            } else {
                self.unop(V128, false, |x| format!("{f}({x})"));
            }
        } else if variant.contains("Extract") {
            let ty = match &variant[..3] {
                "I64" => I64,
                "F32" => F32,
                "F64" => F64,
                _ => I32,
            };
            if self.int32 && ty == I64 {
                // the halves are i32 lanes 2k and 2k + 1
                self.ensure_simple(0);
                let v = self.pop();
                let (lo, hi) = (2 * lane, 2 * lane + 1);
                let lo = format!("V128::i32x4ExtractLane({}, {lo})", v.val());
                let hi = format!("V128::i32x4ExtractLane({}, {hi})", v.val());
                self.push_pair(lo, hi, &[v]);
            } else {
                self.unop(ty, false, |v| format!("{f}({v}, {lane})"));
            }
        } else if self.int32 && variant == "I64x2ReplaceLane" {
            let (v, x) = self.pop2();
            let expr = format!(
                "V128::i64x2ReplaceLanePair({}, {lane}, {}, {})",
                v.val(),
                x.val(),
                x.hi()
            );
            self.push_expr(expr, V128, false, &[v, x]);
        } else {
            self.binop(V128, false, |v, x| format!("{f}({v}, {lane}, {x})"));
        }
        true
    }

    /// v128 loads and stores.
    fn simd_memory(&mut self, op: &Operator<'_>) -> bool {
        use ValType::V128;
        match op {
            Operator::V128Load { memarg } => self.load(memarg, 16, V128, "\\substr({m}, $ea, 16)"),
            Operator::V128Load8x8S { memarg } => self.load_extend(memarg, "I16x8ExtendLowI8x16S"),
            Operator::V128Load8x8U { memarg } => self.load_extend(memarg, "I16x8ExtendLowI8x16U"),
            Operator::V128Load16x4S { memarg } => self.load_extend(memarg, "I32x4ExtendLowI16x8S"),
            Operator::V128Load16x4U { memarg } => self.load_extend(memarg, "I32x4ExtendLowI16x8U"),
            Operator::V128Load32x2S { memarg } => self.load_extend(memarg, "I64x2ExtendLowI32x4S"),
            Operator::V128Load32x2U { memarg } => self.load_extend(memarg, "I64x2ExtendLowI32x4U"),
            Operator::V128Load8Splat { memarg } => {
                self.load(memarg, 1, V128, "\\str_repeat({m}[$ea], 16)");
            }
            Operator::V128Load16Splat { memarg } => self.load_splat(memarg, 2),
            Operator::V128Load32Splat { memarg } => self.load_splat(memarg, 4),
            Operator::V128Load64Splat { memarg } => self.load_splat(memarg, 8),
            Operator::V128Load32Zero { memarg } => {
                self.load(
                    memarg,
                    4,
                    V128,
                    "\\str_pad(\\substr({m}, $ea, 4), 16, \"\\0\")",
                );
            }
            Operator::V128Load64Zero { memarg } => {
                self.load(
                    memarg,
                    8,
                    V128,
                    "\\str_pad(\\substr({m}, $ea, 8), 16, \"\\0\")",
                );
            }
            Operator::V128Load8Lane { memarg, lane } => self.load_lane(memarg, 1, *lane),
            Operator::V128Load16Lane { memarg, lane } => self.load_lane(memarg, 2, *lane),
            Operator::V128Load32Lane { memarg, lane } => self.load_lane(memarg, 4, *lane),
            Operator::V128Load64Lane { memarg, lane } => self.load_lane(memarg, 8, *lane),
            Operator::V128Store { memarg } => self.store_v128(memarg, 16, 0),
            Operator::V128Store8Lane { memarg, lane } => self.store_v128(memarg, 1, *lane),
            Operator::V128Store16Lane { memarg, lane } => self.store_v128(memarg, 2, *lane),
            Operator::V128Store32Lane { memarg, lane } => self.store_v128(memarg, 4, *lane),
            Operator::V128Store64Lane { memarg, lane } => self.store_v128(memarg, 8, *lane),
            _ => return false,
        }
        true
    }

    /// An extending load: 8 bytes widened by the extend-low operation (which
    /// reads only the first 8 bytes).
    fn load_extend(&mut self, memarg: &MemArg, variant: &str) {
        let read = format!("{}(\\substr({{m}}, $ea, 8))", runtime(variant));
        self.load(memarg, 8, ValType::V128, &read);
    }

    fn load_splat(&mut self, memarg: &MemArg, bytes: u32) {
        let read = format!(
            "\\str_repeat(\\substr({{m}}, $ea, {bytes}), {})",
            16 / bytes
        );
        self.load(memarg, bytes, ValType::V128, &read);
    }

    /// `v128.loadN_lane`: the vector is on top of the address.
    fn load_lane(&mut self, memarg: &MemArg, bytes: u32, lane: u8) {
        // the vector is read after `$ea` is written
        self.flush_except(&[1], |e| e.deps.ea);
        let v = self.pop();
        let ea = self.effective_address(memarg, bytes, true);
        let m = self.mem(ea.mem);
        let at = bytes * u32::from(lane);
        let expr = format!(
            "\\substr_replace({}, \\substr({m}, {}, {bytes}), {at}, {bytes})",
            v.val(),
            ea.at(0)
        );
        self.push_expr(expr, ValType::V128, false, &[v]);
        self.add_deps(&ea.load_deps());
    }

    /// Stores `bytes` bytes of the popped vector, from lane `lane` (all 16 for
    /// `v128.store`), byte by byte in place.
    fn store_v128(&mut self, memarg: &MemArg, bytes: u32, lane: u8) {
        self.before_store();
        let value = self.pop();
        let ea = self.effective_address(memarg, bytes, bytes == 1);
        let simple = matches!(value.shape, Shape::Var | Shape::Slot(_));
        self.store_string(&ea, &value.val(), simple, bytes * u32::from(lane), bytes);
    }
}
