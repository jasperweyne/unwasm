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

;; Linking a module to WASI. The script's Wasi is one process: it serves the
;; first instance that links to it.

;; WASI works on the importer's memory, which it must export as "memory".
(assert_unlinkable
  (module
    (import "wasi_snapshot_preview1" "proc_exit" (func (param i32))))
  "a WASI module must export its memory")

;; WASI is linked before the start function runs: random_get can write to
;; memory from it.
(module $process
  (import "wasi_snapshot_preview1" "random_get" (func $random_get (param i32 i32) (result i32)))
  (memory (export "memory") 1)
  (global $errno (mut i32) (i32.const -1))
  (func $init
    (global.set $errno (call $random_get (i32.const 0) (i32.const 16))))
  (start $init)
  (func (export "errno") (result i32) (global.get $errno)))
(assert_return (invoke $process "errno") (i32.const 0))

;; Another instance, with another memory, would be another process.
(assert_unlinkable
  (module
    (import "wasi_snapshot_preview1" "random_get" (func (param i32 i32) (result i32)))
    (memory (export "memory") 1))
  "linked to another instance")
