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

;; What the threads proposal's scripts (tests/spec/threads) leave to unwasm's
;; code generation and runtime: operands and pending loads that read the memory
;; a read-modify-write writes, which shared memories link, and a wait that
;; nothing can end.

(module
  (memory 1 1 shared)
  ;; the operand is read before the write
  (func (export "add-self") (param i32) (result i32 i32)
    (i32.store (i32.const 8) (local.get 0))
    (i32.atomic.rmw.add (i32.const 8) (i32.load (i32.const 8)))
    (i32.load (i32.const 8)))
  ;; a load left pending is read before the write
  (func (export "pending") (param i32) (result i32)
    (i32.store (i32.const 8) (local.get 0))
    (i32.load (i32.const 8))
    (drop (i32.atomic.rmw.xchg (i32.const 8) (i32.const 5))))
  (func (export "pending64") (param i64) (result i64)
    (i64.store (i32.const 8) (local.get 0))
    (i64.load (i32.const 8))
    (drop (i64.atomic.rmw.cmpxchg (i32.const 8) (local.get 0) (i64.const 5))))
  (func (export "pending-narrow") (param i64) (result i64 i64)
    (i64.store (i32.const 8) (local.get 0))
    (i64.load (i32.const 8))
    (i64.atomic.rmw32.sub_u (i32.const 8) (i64.const 1)))
  (func (export "wait-forever") (result i32)
    (memory.atomic.wait32 (i32.const 8) (i32.const 0) (i64.const -1)))
  (func (export "zero") (i64.store (i32.const 8) (i64.const 0)))
)

(assert_return (invoke "add-self" (i32.const 0x40000001)) (i32.const 0x40000001) (i32.const 0x80000002))
(assert_return (invoke "pending" (i32.const 0xF0F0F0F0)) (i32.const 0xF0F0F0F0))
(assert_return (invoke "pending64" (i64.const 0xF0F0F0F0F0F0F0F0)) (i64.const 0xF0F0F0F0F0F0F0F0))
(assert_return (invoke "pending-narrow" (i64.const 0xF0F0F0F000000000)) (i64.const 0xF0F0F0F000000000) (i64.const 0))

;; no other thread runs, so nothing can notify: a native runtime would hang
(invoke "zero")
(assert_trap (invoke "wait-forever") "deadlock")

;; a shared memory imports only as shared, and the other way round
(module $shared (memory (export "m") 1 1 shared))
(register "shared" $shared)
(module $unshared (memory (export "m") 1 1))
(register "unshared" $unshared)
(module (import "shared" "m" (memory 1 1 shared)))
(module (import "unshared" "m" (memory 1 1)))
(assert_unlinkable (module (import "shared" "m" (memory 1 1))) "incompatible import type")
(assert_unlinkable (module (import "unshared" "m" (memory 1 1 shared))) "incompatible import type")
