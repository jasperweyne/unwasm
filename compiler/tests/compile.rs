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

//! Tests of the public compiler API.

use unwasm_compiler::{CODE_VERSION, Error, Options, Precision, Target};

/// The files of a module, one after another.
fn compile(input: &[u8], fqcn: &str, options: &Options) -> Result<String, Error> {
    unwasm_compiler::compile(input, fqcn, options)
        .map(|files| files.into_iter().map(|f| f.contents).collect())
}

const ADD: &str = r#"(module
  (func $add (export "add") (param i32 i32) (result i32)
    local.get 0
    local.get 1
    i32.add))"#;

#[test]
fn compiles_text_to_a_php_class() {
    let php = compile(ADD.as_bytes(), "App\\Wasm\\Adder", &Options::default()).expect("compiles");
    assert!(php.starts_with("<?php\n"));
    assert!(php.contains("namespace App\\Wasm;\n"));
    assert!(php.contains("class Adder extends CompiledModule"));
    assert!(php.contains("abstract class AdderChunk0 extends Adder"));
    assert!(php.contains("public static function f0($self, int $l0, int $l1): int"));
    assert!(php.contains("\"add\" => ['func', 0],"));
    assert!(php.contains("// func[0] add"));
    assert!(php.contains("return (($l0 + $l1) << 32 >> 32);"));
}

#[test]
fn records_the_code_version() {
    let php = compile(ADD.as_bytes(), "M", &Options::default()).expect("compiles");
    assert!(php.contains(&format!("public const CODE_VERSION = {CODE_VERSION};")));
}

#[test]
fn compiles_binary_like_text() {
    let binary = wat::parse_str(ADD).expect("valid wat");
    let from_text = compile(ADD.as_bytes(), "Adder", &Options::default()).expect("compiles");
    let from_binary = compile(&binary, "Adder", &Options::default()).expect("compiles");
    assert_eq!(from_text, from_binary);
}

#[test]
fn branches_use_native_blocks() {
    let wat = r"(module (func (param i32)
        (block (br_if 0 (local.get 0)) (unreachable))))";
    let php = compile(wat.as_bytes(), "M", &Options::default()).expect("compiles");
    assert!(php.contains("do { // block L0"));
    assert!(php.contains("break; // -> end of block L0"));
    assert!(php.contains("} while (false);"));
    assert!(!php.contains("goto"));
}

#[test]
fn reports_errors() {
    let options = Options::default();
    assert!(matches!(
        compile(b"(module", "M", &options),
        Err(Error::Malformed(_))
    ));
    let invalid = "(module (func (result i32)))";
    assert!(matches!(
        compile(invalid.as_bytes(), "M", &options),
        Err(Error::Invalid(_))
    ));
    assert!(matches!(
        compile(ADD.as_bytes(), "Trap", &options),
        Err(Error::Usage(_))
    ));
}

#[test]
fn indents_only_when_asked() {
    let plain = compile(ADD.as_bytes(), "M", &Options::default()).expect("compiles");
    assert!(plain.lines().all(|l| !l.starts_with(' ')));
    assert!(plain.contains("\npublic const TARGET = 'int64';\n"));
    let indent = Options {
        indent: true,
        ..Options::default()
    };
    let indented = compile(ADD.as_bytes(), "M", &indent).expect("compiles");
    assert!(indented.contains("\n    public const TARGET = 'int64';\n"));
    assert!(indented.contains("\n        return "));
    // the same code, apart from the indentation
    let stripped: Vec<&str> = indented.lines().map(str::trim_start).collect();
    assert_eq!(stripped, plain.lines().collect::<Vec<_>>());
}

#[test]
fn int32_target_splits_i64() {
    let int32 = Options {
        target: Target::Int32,
        ..Options::default()
    };
    let wat = "(module (func (export \"add\") (param i64 i64) (result i64)\n\
               (i64.add (local.get 0) (local.get 1))))";
    let php = compile(wat.as_bytes(), "M", &int32).expect("compiles");
    assert!(php.contains("use UnWasm\\Runtime\\Math\\Target32\\I64;"));
    assert!(php.contains("public const TARGET = 'int32';"));
    assert!(php.contains("new FuncRef(\"II:I\", fn ($l0, $l0h, $l1, $l1h) => MChunk0::f0($this, $l0, $l0h, $l1, $l1h), true)"));
    assert!(
        php.contains("public static function f0($self, int $l0, int $l0h, int $l1, int $l1h): int")
    );
    assert!(php.contains("I64::$regHi = $s0h;"));
    // no int literal outside the i32 range
    let wide = "(module (func (result i64) (i64.const 0x123456789)))";
    let php = compile(wide.as_bytes(), "M", &int32).expect("compiles");
    assert!(php.contains("I64::$regHi = 1;"));
    assert!(php.contains("return 591751049;"));
}

#[cfg(feature = "wast")]
#[test]
fn compiles_wast_scripts_to_plans() {
    use unwasm_compiler::wast::compile_wast;

    let script = format!(
        "{ADD}\n(assert_return (invoke \"add\" (i32.const 1) (i32.const 2)) (i32.const 3))\n\
         (assert_invalid (module (func (result i32))) \"type mismatch\")"
    );
    let plan = compile_wast(&script, "Spec\\T", &Options::default()).expect("compiles");
    assert!(plan.contains("namespace Spec\\T {"));
    assert!(plan.contains("class M0 extends CompiledModule"));
    assert!(plan.contains(
        "['type' => 'assert_return', 'line' => 6, 'action' => ['invoke', null, \"add\", \
         [['i32', 1], ['i32', 2]]], 'expected' => [['i32', 3]]],"
    ));
    assert!(plan.contains(
        "['type' => 'assert_invalid', 'line' => 7, 'text' => \"type mismatch\", 'rejected' => true"
    ));
}

const FIB: &str = r#"(module
  (memory 1)
  (func $fib (export "fib") (param i32) (result i32)
    (if (result i32) (i32.lt_u (local.get 0) (i32.const 2))
      (then (local.get 0))
      (else (i32.add (call $fib (i32.sub (local.get 0) (i32.const 1)))
                     (call $fib (i32.sub (local.get 0) (i32.const 2)))))))
  (func $leaf (export "leaf") (param i32) (result i32)
    (i32.store (local.get 0) (i32.const 7))
    (i32.store8 offset=1 (local.get 0) (i32.const 1))
    (i32.load offset=2 (local.get 0))))"#;

#[test]
fn checks_the_stack_only_in_recursive_functions() {
    let php = compile(FIB.as_bytes(), "M", &Options::default()).expect("compiles");
    let (fib, leaf) = php.split_once("// func[1]").expect("two functions");
    assert!(fib.contains("if ((CallStack::$used += "));
    assert!(fib.contains("CallStack::$used -= "));
    assert!(!leaf.contains("CallStack::"));
}

#[test]
fn reuses_bounds_checks_and_aliases_memory() {
    let php = compile(FIB.as_bytes(), "M", &Options::default()).expect("compiles");
    let leaf = php.split_once("// func[1]").expect("two functions").1;
    // the first store checks 4 bytes; the store at offset 1 is covered, the
    // load at offset 2 (to byte 6) is not
    assert_eq!(leaf.matches("memoryOutOfBounds").count(), 2);
    assert!(leaf.contains("$m0 = &$self->m0;"));
    assert!(leaf.contains("$m0[$ea] = \"\\x07\";"));
}

#[test]
fn rechecks_bounds_after_a_branch_past_a_write() {
    // the branch leaves the block after the write, before the new check
    let wat = r#"(module
      (memory 1)
      (func (export "f") (param i32 i32) (result i32)
        (drop (i32.load (local.get 0)))
        (block
          (local.set 0 (local.get 1))
          (br_if 0 (local.get 1))
          (drop (i32.load (local.get 0))))
        (i32.load (local.get 0))))"#;
    let php = compile(wat.as_bytes(), "M", &Options::default()).expect("compiles");
    assert_eq!(php.matches("memoryOutOfBounds").count(), 3);
}

const ARITH: &str = r#"(module
  (memory 1)
  (func (export "f") (param i32 i64 f32) (result f32)
    (local.set 0 (i32.add (local.get 0) (i32.const 1)))
    (i32.store (local.get 0) (i32.const 2))
    (i64.store (i32.const 8) (i64.add (local.get 1) (local.get 1)))
    (f32.add (local.get 2) (local.get 2))))"#;

#[test]
fn precision_settings_change_the_code() {
    let exact = compile(ARITH.as_bytes(), "M", &Options::default()).expect("compiles");
    assert!(exact.contains("F32::round("));
    assert!(exact.contains("I64::add("));
    assert!(exact.contains("<< 32 >> 32"));
    assert!(exact.contains("memoryOutOfBounds"));

    let fast = Options {
        precision: Precision {
            fast_i32: true,
            fast_i64: true,
            fast_f32: true,
            bounds_checks: false,
        },
        ..Options::default()
    };
    let fast = compile(ARITH.as_bytes(), "M", &fast).expect("compiles");
    for exact_only in [
        "F32::round(",
        "I64::add(",
        "<< 32 >> 32",
        "memoryOutOfBounds",
    ] {
        assert!(!fast.contains(exact_only), "{exact_only} in fast code");
    }
}

#[test]
fn simd_lowers_to_strings() {
    let wat = "(module (memory 1)\n\
               (func (export \"f\") (param v128 v128) (result v128)\n\
                 (v128.and (i32x4.add (local.get 0) (local.get 1)) (local.get 1)))\n\
               (func (export \"g\") (param i32) (result i64)\n\
                 (i64x2.extract_lane 1 (v128.load (local.get 0)))))";
    let php = compile(wat.as_bytes(), "M", &Options::default()).expect("compiles");
    assert!(php.contains("use UnWasm\\Runtime\\Math\\V128;"));
    assert!(php.contains("public static function f0($self, string $l0, string $l1): string"));
    assert!(php.contains("return (V128::i32x4Add($l0, $l1) & $l1);"));
    assert!(php.contains("\\substr($self->m0, $ea, 16)"));
    assert!(php.contains("return V128::i64x2ExtractLane(\\substr($self->m0, $ea, 16), 1);"));
    // the int32 target reads an i64 lane as two i32 lanes
    let int32 = Options {
        target: Target::Int32,
        ..Options::default()
    };
    let php = compile(wat.as_bytes(), "M", &int32).expect("compiles");
    assert!(php.contains("I64::$regHi = V128::i32x4ExtractLane($s0, 3);"));
    assert!(php.contains("return V128::i32x4ExtractLane($s0, 2);"));
}

const FOLD: &str = r#"(module
  (memory 1)
  (func $f (param i32) (result i32)
    (i32.store (local.get 0) (i32.const 1))
    (local.get 0))
  (func (export "g") (param i32 i32) (result i32)
    (local.set 1 (i32.load offset=4 (local.get 0)))
    (local.set 0 (call $f (call $f (local.get 0))))
    (if (i32.eq (call $f (local.get 0)) (i32.const 5)) (then (unreachable)))
    ;; read before the call writes memory
    (local.set 1 (i32.add (i32.load (local.get 1)) (call $f (local.get 0))))
    ;; the call writes memory: not folded into the load of its result
    (i32.load (call $f (local.get 0)))))"#;

#[test]
fn folds_single_use_values_in_order() {
    let php = compile(FOLD.as_bytes(), "M", &Options::default()).expect("compiles");
    let g = php.split_once("// func[1]").expect("two functions").1;
    // a load folds into its use
    assert!(g.contains("$l1 = (\\unpack('V', $m0, $ea)[1] << 32 >> 32);"));
    // so do call results, into the next statement
    assert!(g.contains("$l0 = self::f0($self, self::f0($self, $l0));"));
    assert!(g.contains("if ((self::f0($self, $l0) === 5)) {"));
    // a pending load is evaluated before a call
    assert!(g.contains(
        "$s0 = (\\unpack('V', $m0, $ea)[1] << 32 >> 32);\n$l1 = (($s0 + self::f0($self, $l0)) << 32 >> 32);"
    ));
    assert!(g.contains("$s0 = self::f0($self, $l0);\n$ea = ($s0 & 0xFFFFFFFF);"));
}
