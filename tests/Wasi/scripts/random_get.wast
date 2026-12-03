;; Copyright 2026 Jasper Weyne
;;
;; Licensed under the Apache License, Version 2.0 (the "License");
;; you may not use this file except in compliance with the License.
;; You may obtain a copy of the License at
;;
;;     http://www.apache.org/licenses/LICENSE-2.0
;;
;; Unless required by applicable law or agreed to in writing, software
;; distributed under the License is distributed on an "AS IS" BASIS,
;; WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
;; See the License for the specific language governing permissions and
;; limitations under the License.

;; random_get on the bounds of memory: a buffer out of bounds is EFAULT (21).
;; (Filling buffers: the WASI testsuite's random_get-* and big_random_buf.)
(module
  (import "wasi_snapshot_preview1" "random_get" (func $random_get (param i32 i32) (result i32)))
  (memory (export "memory") 1)
  (func (export "random_get") (param i32 i32) (result i32)
    (call $random_get (local.get 0) (local.get 1))))

(assert_return (invoke "random_get" (i32.const 65528) (i32.const 8)) (i32.const 0))
(assert_return (invoke "random_get" (i32.const 65536) (i32.const 0)) (i32.const 0))

;; past the end
(assert_return (invoke "random_get" (i32.const 65529) (i32.const 8)) (i32.const 21))
(assert_return (invoke "random_get" (i32.const 65537) (i32.const 0)) (i32.const 21))
;; lengths and pointers are u32: -1 is 4 GiB - 1, out of bounds (and nothing
;; that size is made first)
(assert_return (invoke "random_get" (i32.const 0) (i32.const -1)) (i32.const 21))
(assert_return (invoke "random_get" (i32.const -1) (i32.const 1)) (i32.const 21))
