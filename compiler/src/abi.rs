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

//! The wasm32 build's exports: a minimal C-like ABI, so the compiler can be
//! compiled to PHP by itself. The module has no imports (no WASI).
//!
//! The host:
//! 1. reserves buffers with [`unwasm_alloc`] and writes the arguments (the
//!    command line without the input path, NUL-separated, e.g.
//!    `compile\0--class\0Ns\\Mod`) and the input bytes into them;
//! 2. calls [`unwasm_run`], which returns 0 on success and 1 on failure;
//! 3. reads the output (the generated PHP, or the error message) from
//!    [`unwasm_output_ptr`] / [`unwasm_output_len`];
//! 4. releases the buffers with [`unwasm_free`].
//!
//! Built with `cargo rustc --lib --target wasm32-unknown-unknown --crate-type cdylib`
//! (`composer build:wasm`). Exporting unmangled symbols and turning host
//! pointers into slices is `unsafe`; it is confined to this module.
#![allow(unsafe_code)]

use std::sync::Mutex;

use crate::cli::execute;

/// The output of the last [`unwasm_run`].
static OUTPUT: Mutex<Vec<u8>> = Mutex::new(Vec::new());

/// Reserves `len` bytes for the host to write into.
#[unsafe(no_mangle)]
pub extern "C" fn unwasm_alloc(len: usize) -> *mut u8 {
    let mut buf = Vec::<u8>::with_capacity(len);
    let ptr = buf.as_mut_ptr();
    std::mem::forget(buf);
    ptr
}

/// Releases a buffer reserved with [`unwasm_alloc`].
///
/// # Safety
///
/// `ptr` and `len` must come from one call to [`unwasm_alloc`].
#[unsafe(no_mangle)]
pub unsafe extern "C" fn unwasm_free(ptr: *mut u8, len: usize) {
    // SAFETY: the caller passes a buffer from `alloc` with its capacity
    drop(unsafe { Vec::from_raw_parts(ptr, 0, len) });
}

/// Runs a compiler command; returns 0 on success, 1 on failure.
///
/// # Safety
///
/// The two buffers must be valid for reads of the given lengths.
#[unsafe(no_mangle)]
pub unsafe extern "C" fn unwasm_run(
    args: *const u8,
    args_len: usize,
    input: *const u8,
    input_len: usize,
) -> i32 {
    // SAFETY: guaranteed by the caller
    let (args, input) = unsafe {
        (
            std::slice::from_raw_parts(args, args_len),
            std::slice::from_raw_parts(input, input_len),
        )
    };
    let (status, output) = match execute(args, input) {
        Ok(php) => (0, php),
        Err(msg) => (1, msg),
    };
    *OUTPUT
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner) = output.into_bytes();
    status
}

/// Address of the output of the last [`unwasm_run`].
#[unsafe(no_mangle)]
pub extern "C" fn unwasm_output_ptr() -> *const u8 {
    OUTPUT
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner)
        .as_ptr()
}

/// Length of the output of the last [`unwasm_run`].
#[unsafe(no_mangle)]
pub extern "C" fn unwasm_output_len() -> usize {
    OUTPUT
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner)
        .len()
}
