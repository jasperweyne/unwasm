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

//! PHP representations of `.wast` actions, arguments and expected results.
//!
//! Values are `[type, value]` arrays; f32/f64 values are given as their bit
//! patterns so NaN payloads survive. No int outside the i32 range is used, so
//! plans load on 32-bit PHP: i64 values and f64 bit patterns are written as
//! `[type, low half, high half]`, and f32 bit patterns as signed ints.

use wast::core::{NanPattern, V128Const, V128Pattern, WastArgCore, WastRetCore};
use wast::token::Id;
use wast::{WastArg, WastExecute, WastInvoke, WastRet};

use crate::php::{i32_lit, split_i64, str_lit};

/// A module name, or `null` for the most recent module.
pub(super) fn id(id: Option<Id<'_>>) -> String {
    match id {
        Some(id) => str_lit(id.name().as_bytes()),
        None => "null".into(),
    }
}

/// An `invoke` or `get` action; `None` for a module.
pub(super) fn action(exec: &WastExecute<'_>) -> Option<String> {
    match exec {
        WastExecute::Invoke(invoke) => Some(invoke_action(invoke)),
        WastExecute::Get { module, global, .. } => Some(format!(
            "['get', {}, {}]",
            id(*module),
            str_lit(global.as_bytes())
        )),
        WastExecute::Wat(_) => None,
    }
}

pub(super) fn invoke_action(invoke: &WastInvoke<'_>) -> String {
    let args: Vec<String> = invoke.args.iter().map(arg).collect();
    format!(
        "['invoke', {}, {}, [{}]]",
        id(invoke.module),
        str_lit(invoke.name.as_bytes()),
        args.join(", ")
    )
}

fn arg(arg: &WastArg<'_>) -> String {
    match arg {
        WastArg::Core(core) => match core {
            WastArgCore::I32(v) => format!("['i32', {}]", i32_lit(*v)),
            WastArgCore::I64(v) => format!("['i64', {}]", halves(*v)),
            WastArgCore::F32(f) => format!("['f32', {}]", i32_lit(f.bits.cast_signed())),
            WastArgCore::F64(f) => format!("['f64', {}]", halves(f.bits.cast_signed())),
            WastArgCore::RefNull(_) => "['ref.null']".into(),
            WastArgCore::RefExtern(n) => format!("['ref.extern', {n}]"),
            WastArgCore::RefHost(n) => format!("['ref.host', {n}]"),
            WastArgCore::V128(v) => format!("['v128', {}]", str_lit(&v.to_le_bytes())),
        },
        #[allow(unreachable_patterns)]
        _ => "['unsupported', 'component value']".into(),
    }
}

/// An expected result.
pub(super) fn result(ret: &WastRet<'_>) -> String {
    match ret {
        WastRet::Core(core) => core_result(core),
        #[allow(unreachable_patterns)]
        _ => "['unsupported', 'component value']".into(),
    }
}

fn core_result(core: &WastRetCore<'_>) -> String {
    match core {
        WastRetCore::I32(v) => format!("['i32', {}]", i32_lit(*v)),
        WastRetCore::I64(v) => format!("['i64', {}]", halves(*v)),
        WastRetCore::F32(p) => float_pattern("f32", p, |f| i32_lit(f.bits.cast_signed())),
        WastRetCore::F64(p) => float_pattern("f64", p, |f| halves(f.bits.cast_signed())),
        WastRetCore::RefNull(_) => "['ref.null']".into(),
        WastRetCore::RefExtern(Some(n)) => format!("['ref.extern', {n}]"),
        WastRetCore::RefExtern(None) => "['ref.extern']".into(),
        WastRetCore::RefHost(n) => format!("['ref.host', {n}]"),
        WastRetCore::RefFunc(_) => "['ref.func']".into(),
        WastRetCore::RefAny => "['ref.any']".into(),
        WastRetCore::RefEq => "['ref.eq']".into(),
        WastRetCore::RefStruct => "['ref.struct']".into(),
        WastRetCore::RefArray => "['ref.array']".into(),
        WastRetCore::RefI31 => "['ref.i31']".into(),
        WastRetCore::V128(pattern) => v128_pattern(pattern),
        WastRetCore::Either(options) => {
            let options: Vec<String> = options.iter().map(core_result).collect();
            format!("['either', [{}]]", options.join(", "))
        }
        other => unsupported(other),
    }
}

fn float_pattern<T>(ty: &str, pattern: &NanPattern<T>, bits: fn(&T) -> String) -> String {
    match pattern {
        NanPattern::CanonicalNan => format!("['{ty}', 'nan:canonical']"),
        NanPattern::ArithmeticNan => format!("['{ty}', 'nan:arithmetic']"),
        NanPattern::Value(f) => format!("['{ty}', {}]", bits(f)),
    }
}

/// A v128 result: exact bytes for integer lanes, per-lane f32/f64 patterns (NaN
/// classes included) for float lanes.
fn v128_pattern(pattern: &V128Pattern) -> String {
    let bytes = |v: V128Const| format!("['v128', 'bytes', {}]", str_lit(&v.to_le_bytes()));
    match pattern {
        V128Pattern::I8x16(v) => bytes(V128Const::I8x16(*v)),
        V128Pattern::I16x8(v) => bytes(V128Const::I16x8(*v)),
        V128Pattern::I32x4(v) => bytes(V128Const::I32x4(*v)),
        V128Pattern::I64x2(v) => bytes(V128Const::I64x2(*v)),
        V128Pattern::F32x4(lanes) => {
            let lanes: Vec<String> = lanes
                .iter()
                .map(|p| float_pattern("f32", p, |f| i32_lit(f.bits.cast_signed())))
                .collect();
            format!("['v128', 'f32x4', [{}]]", lanes.join(", "))
        }
        V128Pattern::F64x2(lanes) => {
            let lanes: Vec<String> = lanes
                .iter()
                .map(|p| float_pattern("f64", p, |f| halves(f.bits.cast_signed())))
                .collect();
            format!("['v128', 'f64x2', [{}]]", lanes.join(", "))
        }
    }
}

/// The low and high halves of a 64-bit value, as two array elements.
fn halves(v: i64) -> String {
    let (lo, hi) = split_i64(v);
    format!("{}, {}", i32_lit(lo), i32_lit(hi))
}

fn unsupported(value: &impl std::fmt::Debug) -> String {
    format!(
        "['unsupported', {}]",
        str_lit(format!("{value:?}").as_bytes())
    )
}
