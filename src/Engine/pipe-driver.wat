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

;; The driver of PipeModuleInstance: a WASI command that serves the requests PHP
;; writes to its standard input, answering on its standard output, for a module
;; instantiated next to it ("lib"), through the thunks module ("thunks", see
;; PipeModules.php). `composer build:driver` converts it with wabt to
;; var/driver/pipe-driver.wasm.
;;
;; A request is a byte and three u32: 0, the function's index, its numbers of
;; parameters (the low 16 bits) and results (the high 16 bits), and 0, then the
;; arguments in 8-byte slots (a call, answered with 1 and the results in 8-byte
;; slots); 1, an offset, a length and the memory's index, then the bytes (a
;; write, answered with 1); 2, an offset, a length and the memory's index (a
;; read, answered with the bytes).
(module
  (import "wasi_snapshot_preview1" "fd_read" (func $fd_read (param i32 i32 i32 i32) (result i32)))
  (import "wasi_snapshot_preview1" "fd_write" (func $fd_write (param i32 i32 i32 i32) (result i32)))
  ;; calls function $index with the arguments at 1024 (8 bytes each); stores the
  ;; results from 17 (8 bytes each)
  (import "thunks" "call" (func $call (param i32)))
  ;; copies length bytes between the module's memory of that index (at libOffset)
  ;; and the driver's (at ownOffset): into the module's if toLib
  (import "thunks" "copy" (func $copy (param $memory i32) (param $toLib i32) (param $libOffset i32) (param $ownOffset i32) (param $length i32)))
  ;; the driver's own memory, which WASI uses: the request header at 0, the
  ;; answer at 16, iovecs at 32 and 48, the arguments from 1024, a chunk of the
  ;; module's memory from 65536
  (import "thunks" "memory" (memory $own 2))
  (export "memory" (memory $own))

  ;; Reads exactly len bytes from stdin to ptr: 0 at the end of the input.
  (func $read (param $ptr i32) (param $len i32) (result i32)
    (block $done
      (loop $more
        (br_if $done (i32.eqz (local.get $len)))
        (i32.store $own (i32.const 32) (local.get $ptr))
        (i32.store $own (i32.const 36) (local.get $len))
        (if (call $fd_read (i32.const 0) (i32.const 32) (i32.const 1) (i32.const 40)) (then (return (i32.const 0))))
        (if (i32.eqz (i32.load $own (i32.const 40))) (then (return (i32.const 0))))
        (local.set $ptr (i32.add (local.get $ptr) (i32.load $own (i32.const 40))))
        (local.set $len (i32.sub (local.get $len) (i32.load $own (i32.const 40))))
        (br $more)))
    (i32.const 1))

  ;; Writes len bytes at ptr to stdout.
  (func $write (param $ptr i32) (param $len i32)
    (block $done
      (loop $more
        (br_if $done (i32.eqz (local.get $len)))
        (i32.store $own (i32.const 48) (local.get $ptr))
        (i32.store $own (i32.const 52) (local.get $len))
        (br_if $done (call $fd_write (i32.const 1) (i32.const 48) (i32.const 1) (i32.const 56)))
        (local.set $ptr (i32.add (local.get $ptr) (i32.load $own (i32.const 56))))
        (local.set $len (i32.sub (local.get $len) (i32.load $own (i32.const 56))))
        (br $more))))

  (func (export "_start") (local $offset i32) (local $length i32) (local $memory i32) (local $n i32)
    (i32.store8 $own (i32.const 16) (i32.const 1))
    (loop $next
      (if (i32.eqz (call $read (i32.const 0) (i32.const 13))) (then (return)))
      (local.set $offset (i32.load $own (i32.const 1)))
      (local.set $length (i32.load $own (i32.const 5)))
      (local.set $memory (i32.load $own (i32.const 9)))
      (if (i32.eqz (i32.load8_u $own (i32.const 0)))
        (then
          ;; a call: the arguments, then the answer (a byte 1 and the results)
          (if (i32.eqz (call $read (i32.const 1024) (i32.shl (i32.and (local.get $length) (i32.const 0xffff)) (i32.const 3))))
            (then (return)))
          (call $call (local.get $offset))
          (call $write (i32.const 16) (i32.add (i32.const 1) (i32.shl (i32.shr_u (local.get $length) (i32.const 16)) (i32.const 3)))))
        (else
          (loop $chunk
            (local.set $n (select (local.get $length) (i32.const 65536) (i32.lt_u (local.get $length) (i32.const 65536))))
            (if (i32.eq (i32.load8_u $own (i32.const 0)) (i32.const 1))
              (then
                (if (i32.eqz (call $read (i32.const 65536) (local.get $n))) (then (return)))
                (call $copy (local.get $memory) (i32.const 1) (local.get $offset) (i32.const 65536) (local.get $n)))
              (else
                (call $copy (local.get $memory) (i32.const 0) (local.get $offset) (i32.const 65536) (local.get $n))
                (call $write (i32.const 65536) (local.get $n))))
            (local.set $offset (i32.add (local.get $offset) (local.get $n)))
            (local.set $length (i32.sub (local.get $length) (local.get $n)))
            (br_if $chunk (local.get $length)))
          (if (i32.eq (i32.load8_u $own (i32.const 0)) (i32.const 1))
            (then (call $write (i32.const 16) (i32.const 1))))))
      (br $next))))
