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

//! Compiler options.

/// The PHP integer model generated code is emitted for. Classes record it, and
/// the runtime refuses one the host cannot run.
///
/// | | `Int64` | `Int32` |
/// |---|---|---|
/// | i32 | `int`, sign-extended; wrapped with `<< 32 >> 32` | `int`; add and sub checked inline (`$t <= 2147483647 && $t >= (-2147483647 - 1)` holds for an int or a float), else `I32::wrap()` |
/// | i64 | `int`; add, sub and mul check for overflow | two i32 halves (see `func::ops::pair`) |
/// | Unsigned ops | runtime helpers | sign-flipped compares inline, helpers on halves |
/// | Literals | any | only in the i32 range (on 32-bit PHP `0xFFFFFFFF` is a float) |
/// | i64 at the host boundary | `int` | `int` when it fits, else a `Target32\I64` |
///
/// i64-heavy code (hashing, crypto) is slow in exact mode, and slower on
/// `Int32`. The CLI defaults to `Int64`.
///
/// TODO: measure the speed of `Int32` code on 64-bit PHP, to see whether it can
/// be the default for portable output.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Target {
    /// Requires 64-bit PHP (`PHP_INT_SIZE === 8`).
    Int64,
    /// Portable: runs on 32-bit and 64-bit PHP; i64s are split into halves.
    Int32,
}

impl Target {
    /// The name used in generated code and by the PHP `Target` enum.
    #[must_use]
    pub fn as_str(self) -> &'static str {
        match self {
            Target::Int64 => "int64",
            Target::Int32 => "int32",
        }
    }
}

/// What generated code may give up for speed. The default is exact WebAssembly
/// semantics.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
#[allow(clippy::struct_excessive_bools)]
pub struct Precision {
    /// i32 `add` and `sub` results are not wrapped to 32 bits: correct while
    /// they do not overflow. Unsafe on 32-bit PHP for a program that does
    /// overflow: the float is converted back at the next `int` parameter, with
    /// a deprecation each time.
    pub fast_i32: bool,
    /// i64 `add`, `sub` and `mul` use PHP's native arithmetic (Int64 target;
    /// the Int32 target always wraps): correct while they do not overflow. That
    /// breaks most Rust programs (the `SipHash` of `HashMap` relies on wrapping
    /// adds), and gains little: exact code uses the native result when it is an
    /// int.
    pub fast_i64: bool,
    /// f32 arithmetic in double precision; values are rounded to single
    /// precision only when their bits are needed (stores, reinterpret).
    pub fast_f32: bool,
    /// Bounds-check memory accesses. Turning this off is unsafe: an out of
    /// bounds access is undefined (it may silently grow the memory). Off, it
    /// gives the largest gain and the smallest code.
    pub bounds_checks: bool,
}

impl Default for Precision {
    fn default() -> Self {
        Precision {
            fast_i32: false,
            fast_i64: false,
            fast_f32: false,
            bounds_checks: true,
        }
    }
}

/// Options controlling code generation.
#[derive(Clone, Debug)]
pub struct Options {
    /// The PHP integer model to emit code for.
    pub target: Target,
    /// Chains of nested blocks deeper than this are lowered to dispatch regions,
    /// as PHP's parser fails on very deep nesting (a few thousand levels). 0
    /// lowers every branch-targeted block.
    pub dispatch_depth: usize,
    /// Indent generated code PER-CS style. Off by default: blocks can nest
    /// hundreds of levels deep, and indentation then makes up most of the
    /// output.
    pub indent: bool,
    /// Precision settings: exact by default.
    pub precision: Precision,
}

impl Default for Options {
    fn default() -> Self {
        Options {
            target: Target::Int64,
            dispatch_depth: 512,
            indent: false,
            precision: Precision::default(),
        }
    }
}
