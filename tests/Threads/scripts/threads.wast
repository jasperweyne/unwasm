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

;; Threads of scripts (`thread`, `wait`) as unwasm runs them, in turns: what
;; the threads proposal's scripts allow but do not require. A thread runs once
;; the main thread waits for it, until it waits or spins.

(module $Mem
  (memory (export "m") 1 1 shared)
  (func (export "get") (param i32) (result i32) (i32.atomic.load (local.get 0))))
(register "mem" $Mem)

;; what a thread writes is there once it is waited for
(thread $Writer (shared (module $Mem))
  (register "mem" $Mem)
  (module
    (memory (import "mem" "m") 1 1 shared)
    (func (export "run") (i32.atomic.store (i32.const 0) (i32.const 42))))
  (invoke "run"))
(assert_return (invoke $Mem "get" (i32.const 0)) (i32.const 0))
(wait $Writer)
(assert_return (invoke $Mem "get" (i32.const 0)) (i32.const 42))

;; a thread notifying until a waiter wakes lets it wait, one spinning on a flag
;; lets the thread run that sets it: both give up after a million tries (0)
(thread $Spinner (shared (module $Mem))
  (register "mem" $Mem)
  (module
    (memory (import "mem" "m") 1 1 shared)
    (func (export "notify") (result i32) (local $tries i32)
      (local.set $tries (i32.const 1000000))
      (loop $again
        (if (memory.atomic.notify (i32.const 8) (i32.const 1)) (then (return (i32.const 1))))
        (br_if $again (local.tee $tries (i32.sub (local.get $tries) (i32.const 1)))))
      (i32.const 0))
    (func (export "spin") (result i32) (local $tries i32)
      (local.set $tries (i32.const 1000000))
      (loop $again
        (if (i32.atomic.load (i32.const 4)) (then (return (i32.const 1))))
        (br_if $again (local.tee $tries (i32.sub (local.get $tries) (i32.const 1)))))
      (i32.const 0)))
  (assert_return (invoke "notify") (i32.const 1))
  (assert_return (invoke "spin") (i32.const 1)))
(thread $Setter (shared (module $Mem))
  (register "mem" $Mem)
  (module
    (memory (import "mem" "m") 1 1 shared)
    (func (export "wait") (result i32)
      (memory.atomic.wait32 (i32.const 8) (i32.const 0) (i64.const -1)))
    (func (export "set") (i32.atomic.store (i32.const 4) (i32.const 1))))
  (assert_return (invoke "wait") (i32.const 0))
  (invoke "set"))
(wait $Spinner)
(wait $Setter)

;; a thread of a thread; a wait that times out
(thread $Outer (shared (module $Mem))
  (thread $Inner (shared (module $Mem))
    (register "mem" $Mem)
    (module
      (memory (import "mem" "m") 1 1 shared)
      (func (export "run") (result i32)
        (i32.atomic.store (i32.const 12) (i32.const 7))
        (memory.atomic.wait32 (i32.const 16) (i32.const 0) (i64.const 1000))))
    (assert_return (invoke "run") (i32.const 2)))
  (assert_return (invoke $Mem "get" (i32.const 12)) (i32.const 0))
  (wait $Inner)
  (assert_return (invoke $Mem "get" (i32.const 12)) (i32.const 7)))
(wait $Outer)
