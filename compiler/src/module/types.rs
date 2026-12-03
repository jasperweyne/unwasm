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

//! Looking up the module's types, and their runtime encodings; their canonical
//! keys are computed in [`canon`](super::canon).
//!
//! The types come from validation (`wasmparser::types::Types`), which interns
//! every recursion group: references between types are canonical ids, and equal
//! groups of one module share them.

use wasmparser::types::{CoreTypeId, TypesRef};
use wasmparser::{
    AbstractHeapType, CompositeInnerType, FieldType, FuncType, HeapType, StorageType, SubType,
    UnpackedIndex, ValType,
};

use super::ModuleInfo;

/// What a defined type describes.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum TypeKind {
    Func,
    Struct,
    Array,
}

/// A reference to a defined type: a module type index (as instructions carry),
/// a type reference inside a value type, or a canonical id.
pub(crate) trait TypeIndex: Copy {
    /// The canonical id of the type.
    fn id(self, m: &ModuleInfo<'_>) -> CoreTypeId;
}

impl TypeIndex for CoreTypeId {
    fn id(self, _: &ModuleInfo<'_>) -> CoreTypeId {
        self
    }
}

impl TypeIndex for u32 {
    fn id(self, m: &ModuleInfo<'_>) -> CoreTypeId {
        m.types().core_type_at_in_module(self)
    }
}

impl TypeIndex for UnpackedIndex {
    fn id(self, m: &ModuleInfo<'_>) -> CoreTypeId {
        match self {
            UnpackedIndex::Module(i) => i.id(m),
            UnpackedIndex::Id(id) => id,
            // only parsed (not interned) type definitions have these, and types
            // are only read from validation
            UnpackedIndex::RecGroup(_) => unreachable!("group-relative type reference"),
        }
    }
}

impl ModuleInfo<'_> {
    pub(crate) fn types(&self) -> TypesRef<'_> {
        self.types.as_ref()
    }

    fn sub_type(&self, t: impl TypeIndex) -> &SubType {
        &self.types[t.id(self)]
    }

    pub(crate) fn func_type(&self, t: impl TypeIndex) -> &FuncType {
        self.sub_type(t).unwrap_func()
    }

    pub(crate) fn type_key(&self, t: impl TypeIndex) -> &str {
        &self.type_keys[&t.id(self)]
    }

    /// The canonical key of a type, as a PHP string literal.
    pub(crate) fn key_lit(&self, t: impl TypeIndex) -> String {
        crate::php::str_lit(self.type_key(t).as_bytes())
    }

    pub(crate) fn struct_fields(&self, t: impl TypeIndex) -> &[FieldType] {
        &self.sub_type(t).unwrap_struct().fields
    }

    pub(crate) fn array_field(&self, t: impl TypeIndex) -> FieldType {
        self.sub_type(t).unwrap_array().0
    }

    /// The PHP expression for a value stored in a field (or array element) of
    /// type `f`, from the operand's PHP values (two for a split i64): packed
    /// values are stored unsigned, a split i64 as an `I64` instance.
    pub(crate) fn field_value(f: FieldType, vals: &[String]) -> String {
        match (f.element_type, vals) {
            (StorageType::I8, [v, ..]) => format!("({v} & 255)"),
            (StorageType::I16, [v, ..]) => format!("({v} & 65535)"),
            (_, [lo, hi]) => format!("new I64({lo}, {hi})"),
            (_, [v, ..]) => v.clone(),
            (_, []) => panic!("a value"),
        }
    }

    /// The default value of a field of type `f`.
    pub(crate) fn field_zero(f: FieldType, int32: bool) -> String {
        match f.element_type {
            StorageType::I8 | StorageType::I16 => "0".into(),
            StorageType::Val(ValType::I64) if int32 => "new I64(0, 0)".into(),
            StorageType::Val(t) => crate::php::zero(t).into(),
        }
    }

    /// The runtime code of an array element type for data segment reads (see
    /// `Gc`): `i8`, `i16`, `i32`, `i64` (an `I64` instance when `int32`), `f32`,
    /// `f64` or `v128`.
    pub(crate) fn elem_code(f: FieldType, int32: bool) -> &'static str {
        match f.element_type {
            StorageType::I8 => "i8",
            StorageType::I16 => "i16",
            StorageType::Val(ValType::I32) => "i32",
            StorageType::Val(ValType::I64) if int32 => "I64",
            StorageType::Val(ValType::I64) => "i64",
            StorageType::Val(ValType::F32) => "f32",
            StorageType::Val(ValType::F64) => "f64",
            StorageType::Val(_) => "v128",
        }
    }

    /// Whether a type is final (has no subtypes).
    pub(crate) fn is_final(&self, t: impl TypeIndex) -> bool {
        self.sub_type(t).is_final
    }

    pub(crate) fn type_kind(&self, t: impl TypeIndex) -> TypeKind {
        match self.sub_type(t).composite_type.inner {
            CompositeInnerType::Func(_) => TypeKind::Func,
            CompositeInnerType::Struct(_) => TypeKind::Struct,
            _ => TypeKind::Array,
        }
    }

    /// The runtime signature of a function type: one character per parameter
    /// and result (see [`Self::val_char`]), e.g. `"iI:f"`.
    pub(crate) fn sig(&self, ft: &FuncType) -> String {
        let mut s: String = ft.params().iter().map(|t| self.val_char(*t)).collect();
        s.push(':');
        s.extend(ft.results().iter().map(|t| self.val_char(*t)));
        s
    }

    /// The one-character runtime encoding of a value type, as used in
    /// signatures: `i I f F v` for the numeric types, a letter per abstract
    /// heap type for references (lower case nullable, upper case not), and for
    /// a reference to a defined type the letter of its kind (`r`, `s` or `y`).
    /// Exact for everything but the defined type.
    pub(crate) fn val_char(&self, ty: ValType) -> char {
        match ty {
            ValType::I32 => 'i',
            ValType::I64 => 'I',
            ValType::F32 => 'f',
            ValType::F64 => 'F',
            ValType::V128 => 'v',
            ValType::Ref(r) => {
                let c = match r.heap_type() {
                    HeapType::Abstract { ty, .. } => abstract_char(ty),
                    HeapType::Concrete(i) | HeapType::Exact(i) => match self.type_kind(i) {
                        TypeKind::Func => 'r',
                        TypeKind::Struct => 's',
                        TypeKind::Array => 'y',
                    },
                };
                if r.is_nullable() {
                    c
                } else {
                    c.to_ascii_uppercase()
                }
            }
        }
    }

    /// The exact runtime encoding of a value type, for global and table types:
    /// [`Self::val_char`], except for a reference to a defined type:
    /// `(ref null <key>)` or `(ref <key>)`.
    pub(crate) fn val_desc(&self, ty: ValType) -> String {
        self.val_desc_by(ty, |i| self.type_key(i).to_string())
    }

    /// [`Self::val_desc`] with `key` naming the defined types.
    pub(super) fn val_desc_by(&self, ty: ValType, key: impl Fn(UnpackedIndex) -> String) -> String {
        if let ValType::Ref(r) = ty {
            if let HeapType::Concrete(i) | HeapType::Exact(i) = r.heap_type() {
                let null = if r.is_nullable() { "null " } else { "" };
                return format!("(ref {null}{})", key(i));
            }
        }
        self.val_char(ty).to_string()
    }

    /// [`Self::val_desc`] as a PHP string literal.
    pub(crate) fn val_desc_lit(&self, ty: ValType) -> String {
        crate::php::str_lit(self.val_desc(ty).as_bytes())
    }

    /// The keys of all supertypes (transitively) of a type.
    pub(crate) fn supertype_keys(&self, t: impl TypeIndex) -> Vec<&str> {
        let mut keys = vec![];
        let mut at = t.id(self);
        while let Some(s) = self.types().supertype_of(at) {
            keys.push(self.type_key(s));
            at = s;
        }
        keys
    }
}

/// The letter of a nullable reference to an abstract heap type.
fn abstract_char(ty: AbstractHeapType) -> char {
    match ty {
        AbstractHeapType::Func => 'r',
        AbstractHeapType::Extern => 'e',
        AbstractHeapType::Any => 'a',
        AbstractHeapType::Eq => 'q',
        AbstractHeapType::I31 => 'j',
        AbstractHeapType::Struct => 's',
        AbstractHeapType::Array => 'y',
        AbstractHeapType::None => 'n',
        AbstractHeapType::NoFunc => 'o',
        AbstractHeapType::NoExtern => 'x',
        AbstractHeapType::Exn => 'w',
        AbstractHeapType::NoExn => 'z',
        // stack switching is not part of 3.0 (rejected by validation)
        AbstractHeapType::Cont | AbstractHeapType::NoCont => '?',
    }
}
