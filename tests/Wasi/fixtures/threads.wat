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

;; wasi-threads: spawns ten threads, the n-th adding n to a sum, and waits for
;; them as pthread_join does (memory.atomic.wait32 on a counter); exits with
;; the sum (55). A thread is an instance of its own: its globals (wasi-libc's
;; stack pointer) are its own, which each thread checks across a wait.
(module
  (import "wasi" "thread-spawn" (func $spawn (param i32) (result i32)))
  (import "wasi_snapshot_preview1" "proc_exit" (func $exit (param i32)))
  (import "env" "memory" (memory 1 1 shared))
  (export "memory" (memory 0))
  (global $tid (mut i32) (i32.const 0))
  ;; 0: the sum, 4: the threads done, 8 + 4 * tid: what the thread's global held
  (func (export "wasi_thread_start") (param $tid i32) (param $n i32)
    (global.set $tid (local.get $tid))
    (drop (memory.atomic.wait32 (i32.const 4) (i32.const -1) (i64.const 1)))
    (drop (memory.atomic.wait32 (i32.const 0) (i32.atomic.load (i32.const 0)) (i64.const 1)))
    (i32.atomic.store (i32.add (i32.const 8) (i32.shl (local.get $tid) (i32.const 2))) (global.get $tid))
    (drop (i32.atomic.rmw.add (i32.const 0) (local.get $n)))
    (drop (i32.atomic.rmw.add (i32.const 4) (i32.const 1)))
    (drop (memory.atomic.notify (i32.const 4) (i32.const -1))))
  (func (export "_start") (local $n i32) (local $done i32)
    (loop $spawn
      (local.set $n (i32.add (local.get $n) (i32.const 1)))
      (if (i32.le_s (call $spawn (local.get $n)) (i32.const 0))
        (then (call $exit (i32.const 100))))
      (br_if $spawn (i32.lt_u (local.get $n) (i32.const 10))))
    (block $joined
      (loop $join
        (local.set $done (i32.atomic.load (i32.const 4)))
        (br_if $joined (i32.eq (local.get $done) (i32.const 10)))
        (drop (memory.atomic.wait32 (i32.const 4) (local.get $done) (i64.const -1)))
        (br $join)))
    ;; the main instance's global is its own too
    (if (global.get $tid) (then (call $exit (i32.const 101))))
    (call $exit (i32.atomic.load (i32.const 0)))))
