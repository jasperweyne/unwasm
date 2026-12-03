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

//! PHP literals for WebAssembly values.
//!
//! Every literal is atomic: negative numbers are parenthesised, so they can be
//! placed into any expression.

use std::fmt::Write;

/// The PHP expression for `i32::MIN`, which on 32-bit PHP has no literal form
/// (`-2147483648` negates the float `2147483648`).
pub(crate) const I32_MIN: &str = "(-2147483647 - 1)";

/// `true` or `false`.
pub(crate) fn bool_lit(b: bool) -> &'static str {
    if b { "true" } else { "false" }
}

/// An i32 literal.
pub(crate) fn i32_lit(v: i32) -> String {
    if v == i32::MIN {
        I32_MIN.to_string()
    } else if v < 0 {
        format!("({v})")
    } else {
        v.to_string()
    }
}

/// An i64 literal. `i64::MIN` has no literal form in PHP
/// (`-9223372036854775808` parses as a float), so it is written as
/// `\PHP_INT_MIN`.
pub(crate) fn i64_lit(v: i64) -> String {
    if v == i64::MIN {
        "\\PHP_INT_MIN".to_string()
    } else if v < 0 {
        format!("({v})")
    } else {
        v.to_string()
    }
}

/// The value of an int literal as written by [`i32_lit`] or [`i64_lit`].
pub(crate) fn int_lit_value(expr: &str) -> Option<i64> {
    match expr {
        I32_MIN => Some(i64::from(i32::MIN)),
        "\\PHP_INT_MIN" => Some(i64::MIN),
        _ => expr
            .trim_start_matches('(')
            .trim_end_matches(')')
            .parse()
            .ok(),
    }
}

/// A float literal for a non-NaN value, in shortest round-trip form.
fn float_lit(v: f64) -> String {
    debug_assert!(!v.is_nan());
    if v.is_infinite() {
        return if v > 0.0 { "\\INF" } else { "(-\\INF)" }.to_string();
    }
    let s = format!("{v:?}");
    if s.starts_with('-') {
        format!("({s})")
    } else {
        s
    }
}

/// A PHP expression for an f32 constant given its bit pattern. NaNs go through
/// `F32::fromBits` so their payload is preserved, with the bit pattern as a
/// signed decimal that fits a 32-bit PHP int.
pub(crate) fn f32_expr(bits: u32) -> String {
    let v = f32::from_bits(bits);
    if v.is_nan() {
        format!("F32::fromBits({})", i32_lit(bits.cast_signed()))
    } else {
        float_lit(f64::from(v))
    }
}

/// Like [`f64_expr`], with NaN bit patterns as two signed 32-bit halves
/// (`Int32` target).
pub(crate) fn f64_expr32(bits: u64) -> String {
    if f64::from_bits(bits).is_nan() {
        let (lo, hi) = split_i64(bits.cast_signed());
        format!("F64::fromBits({}, {})", i32_lit(lo), i32_lit(hi))
    } else {
        f64_expr(bits)
    }
}

/// The low and high halves of an i64, as signed 32-bit values.
pub(crate) fn split_i64(v: i64) -> (i32, i32) {
    #[expect(clippy::cast_possible_truncation, reason = "splitting into halves")]
    (v as i32, (v >> 32) as i32)
}

/// A PHP expression for an f64 constant given its bit pattern.
pub(crate) fn f64_expr(bits: u64) -> String {
    let v = f64::from_bits(bits);
    if v.is_nan() {
        // bit patterns above PHP_INT_MAX must be written as negative ints
        format!("F64::fromBits({})", i64_lit(bits.cast_signed()))
    } else {
        float_lit(v)
    }
}

/// A double-quoted PHP string literal for arbitrary bytes.
pub(crate) fn str_lit(bytes: &[u8]) -> String {
    let mut s = String::with_capacity(bytes.len() + 2);
    s.push('"');
    for &b in bytes {
        match b {
            b'"' | b'\\' | b'$' => {
                s.push('\\');
                s.push(char::from(b));
            }
            0x20..=0x7e => s.push(char::from(b)),
            _ => {
                let _ = write!(s, "\\x{b:02x}");
            }
        }
    }
    s.push('"');
    s
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn integer_literals_are_atomic() {
        assert_eq!(i32_lit(5), "5");
        assert_eq!(i32_lit(-5), "(-5)");
        assert_eq!(i32_lit(i32::MIN), "(-2147483647 - 1)");
        assert_eq!(i64_lit(i64::MIN), "\\PHP_INT_MIN");
        assert_eq!(i64_lit(i64::MAX), "9223372036854775807");
    }

    #[test]
    fn integer_literals_parse_back() {
        for v in [0, 5, -5, i64::from(i32::MIN), i64::MIN, i64::MAX] {
            assert_eq!(int_lit_value(&i64_lit(v)), Some(v));
        }
        assert_eq!(int_lit_value(&i32_lit(i32::MIN)), Some(i64::from(i32::MIN)));
        assert_eq!(int_lit_value("$l0"), None);
    }

    #[test]
    fn float_literals_round_trip() {
        assert_eq!(f64_expr(1.0f64.to_bits()), "1.0");
        assert_eq!(f64_expr((-0.0f64).to_bits()), "(-0.0)");
        assert_eq!(f64_expr(f64::INFINITY.to_bits()), "\\INF");
        assert_eq!(f64_expr(1e-7f64.to_bits()), "1e-7");
        assert_eq!(f32_expr(0.1f32.to_bits()), "0.10000000149011612");
    }

    #[test]
    fn nan_literals_keep_their_payload() {
        assert_eq!(f32_expr(0x7FA0_0000), "F32::fromBits(2141192192)");
        assert_eq!(f32_expr(0xFFC0_0000), "F32::fromBits((-4194304))");
        assert_eq!(
            f64_expr32(0xFFF8_0000_0000_0001),
            "F64::fromBits(1, (-524288))"
        );
        assert_eq!(
            f64_expr(0xFFF8_0000_0000_0000),
            "F64::fromBits((-2251799813685248))"
        );
    }

    #[test]
    fn strings_are_escaped() {
        assert_eq!(str_lit(b"a\"b\\c$d"), "\"a\\\"b\\\\c\\$d\"");
        assert_eq!(str_lit(&[0, 0x7f, 0xff]), "\"\\x00\\x7f\\xff\"");
    }
}
