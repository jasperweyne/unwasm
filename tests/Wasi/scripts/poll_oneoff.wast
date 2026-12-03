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

;; poll_oneoff on a descriptor that is not open: an event of the
;; subscription's type (1, read) with EBADF (8). (Ready descriptors and
;; clocks: the WASI testsuite's poll_oneoff_stdio, and SocketTest.)
;;
;; The subscription (48 bytes) at 0: read on fd 99 (userdata 3). The event
;; (32 bytes) at 512, the count at 1024.
(module
  (import "wasi_snapshot_preview1" "poll_oneoff" (func $poll (param i32 i32 i32 i32) (result i32)))
  (memory (export "memory") 1)
  (data (i32.const 0) "\03\00\00\00\00\00\00\00\01")
  (data (i32.const 16) "\63")
  (func (export "poll") (result i32)
    (call $poll (i32.const 0) (i32.const 512) (i32.const 1) (i32.const 1024)))
  (func (export "nevents") (result i32) (i32.load (i32.const 1024)))
  (func (export "userdata") (result i32) (i32.load (i32.const 512)))
  (func (export "error") (result i32) (i32.load16_u (i32.const 520)))
  (func (export "type") (result i32) (i32.load8_u (i32.const 522))))

(assert_return (invoke "poll") (i32.const 0))
(assert_return (invoke "nevents") (i32.const 1))
(assert_return (invoke "userdata") (i32.const 3))
(assert_return (invoke "error") (i32.const 8))
(assert_return (invoke "type") (i32.const 1))
