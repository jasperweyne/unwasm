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

;; The socket functions on descriptors that are not sockets: the standard
;; streams are ENOTSOCK (57), a descriptor that is not open EBADF (8).
;; (sock_shutdown: the WASI testsuite's sock_shutdown-not_sock and
;; sock_shutdown-invalid_fd.)
(module
  (import "wasi_snapshot_preview1" "sock_accept" (func $accept (param i32 i32 i32) (result i32)))
  (import "wasi_snapshot_preview1" "sock_recv" (func $recv (param i32 i32 i32 i32 i32 i32) (result i32)))
  (import "wasi_snapshot_preview1" "sock_send" (func $send (param i32 i32 i32 i32 i32) (result i32)))
  (memory (export "memory") 1)
  (func (export "accept") (param i32) (result i32)
    (call $accept (local.get 0) (i32.const 0) (i32.const 0)))
  (func (export "recv") (param i32) (result i32)
    (call $recv (local.get 0) (i32.const 0) (i32.const 0) (i32.const 0) (i32.const 16) (i32.const 20)))
  (func (export "send") (param i32) (result i32)
    (call $send (local.get 0) (i32.const 0) (i32.const 0) (i32.const 0) (i32.const 16))))

(assert_return (invoke "accept" (i32.const 0)) (i32.const 57))
(assert_return (invoke "recv" (i32.const 0)) (i32.const 57))
(assert_return (invoke "send" (i32.const 1)) (i32.const 57))
(assert_return (invoke "accept" (i32.const 99)) (i32.const 8))
(assert_return (invoke "recv" (i32.const 99)) (i32.const 8))
(assert_return (invoke "send" (i32.const 99)) (i32.const 8))
