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

;; The threads proposal without threads: a shared memory of the module's own,
;; atomic accesses on it, and a wait and notify with no other thread. Exits
;; with 52: the value left (50), what the wait returns (2, timed out) and how
;; many the notify wakes (0).
(module
  (import "wasi_snapshot_preview1" "proc_exit" (func $exit (param i32)))
  (memory (export "memory") 1 1 shared)
  (func (export "_start")
    (i32.atomic.store (i32.const 0) (i32.const 40))
    (drop (i32.atomic.rmw.add (i32.const 0) (i32.const 2)))
    (drop (i32.atomic.rmw.cmpxchg (i32.const 0) (i32.const 42) (i32.const 50)))
    (call $exit
      (i32.add
        (i32.add
          (i32.atomic.load (i32.const 0))
          (memory.atomic.wait32 (i32.const 0) (i32.const 50) (i64.const 0)))
        (memory.atomic.notify (i32.const 0) (i32.const 1))))))
