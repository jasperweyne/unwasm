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

//! Canonical type keys, so that the runtime compares types with `===`.
//!
//! A type's key is equal for two types (of any modules) exactly when
//! WebAssembly considers them the same type: types are compared by the
//! structure of their whole recursion group and their position in it
//! (iso-recursive equivalence). A final function type alone in its group whose
//! parameters and results refer to no defined type is identified by its
//! signature (`"iI:f"`); any other type by a hash of its group's canonical text:
//! `<signature>#<hash>` for function types, `struct#<hash>` and `array#<hash>`.

use std::collections::HashMap;

use sha2::{Digest, Sha256};
use wasmparser::types::CoreTypeId;
use wasmparser::{
    CompositeInnerType, FieldType, HeapType, StorageType, SubType, UnpackedIndex, ValType,
};

use super::ModuleInfo;
use super::types::TypeIndex;

/// Bytes of the SHA-256 group hash in a key (128 bits, as hex).
const HASH_BYTES: usize = 16;

/// The first [`HASH_BYTES`] bytes of the SHA-256 digest of `text`, as hex.
fn hash(text: &str) -> String {
    use std::fmt::Write;
    Sha256::digest(text.as_bytes())[..HASH_BYTES]
        .iter()
        .fold(String::new(), |mut s, b| {
            let _ = write!(s, "{b:02x}");
            s
        })
}

impl ModuleInfo<'_> {
    /// Computes the canonical key of every type, group by group in module order
    /// (a group refers only to itself and to earlier groups).
    pub(super) fn compute_type_keys(&mut self) {
        let mut keys = HashMap::new();
        for idx in 0..self.types().core_type_count_in_module() {
            let id = idx.id(self);
            if keys.contains_key(&id) {
                // an earlier group equal to this one
                continue;
            }
            let group = self.types().rec_group_id_of(id);
            let members: Vec<CoreTypeId> = self.types().rec_group_elements(group).collect();
            let canon = Canon {
                m: self,
                keys: &keys,
                members: &members,
            };
            let text = canon.group_text();
            let group_keys: Vec<(CoreTypeId, String)> = members
                .iter()
                .enumerate()
                .map(|(k, &id)| {
                    let ty = &self.types[id];
                    let key = match &ty.composite_type.inner {
                        CompositeInnerType::Func(ft) if canon.is_simple(ty) => self.sig(ft),
                        inner => {
                            let hash = hash(&format!("{text}#{k}"));
                            match inner {
                                CompositeInnerType::Func(ft) => {
                                    format!("{}#{hash}", self.sig(ft))
                                }
                                CompositeInnerType::Struct(_) => format!("struct#{hash}"),
                                _ => format!("array#{hash}"),
                            }
                        }
                    };
                    (id, key)
                })
                .collect();
            keys.extend(group_keys);
        }
        self.type_keys = keys;
    }
}

/// The canonical text of one recursion group: its types with references into
/// the group as relative indices and references out of it as the keys of the
/// earlier types they name.
struct Canon<'c, 'a> {
    m: &'c ModuleInfo<'a>,
    /// The keys of the earlier groups.
    keys: &'c HashMap<CoreTypeId, String>,
    members: &'c [CoreTypeId],
}

impl Canon<'_, '_> {
    fn group_text(&self) -> String {
        self.members
            .iter()
            .map(|&id| self.sub_text(&self.m.types[id]))
            .collect::<Vec<_>>()
            .join(" ")
    }

    /// Whether a type is identified by its signature: a final function type
    /// without supertypes, alone in its group, not referring to defined types.
    fn is_simple(&self, ty: &SubType) -> bool {
        let concrete = |t: &ValType| matches!(t, ValType::Ref(r) if !matches!(r.heap_type(), HeapType::Abstract { .. }));
        match &ty.composite_type.inner {
            CompositeInnerType::Func(ft) => {
                self.members.len() == 1
                    && ty.is_final
                    && ty.supertype_idxs.is_empty()
                    && !ft.params().iter().chain(ft.results()).any(concrete)
            }
            _ => false,
        }
    }

    fn type_ref(&self, idx: UnpackedIndex) -> String {
        let id = idx.id(self.m);
        match self.members.iter().position(|&m| m == id) {
            Some(k) => format!("r{k}"),
            None => self.keys[&id].clone(),
        }
    }

    fn sub_text(&self, ty: &SubType) -> String {
        let supers: Vec<String> = ty
            .supertype_idxs
            .iter()
            .map(|s| self.type_ref(s.unpack()))
            .collect();
        let body = match &ty.composite_type.inner {
            CompositeInnerType::Func(ft) => {
                let params: Vec<String> = ft.params().iter().map(|t| self.val_text(*t)).collect();
                let results: Vec<String> = ft.results().iter().map(|t| self.val_text(*t)).collect();
                format!("func({};{})", params.join(","), results.join(","))
            }
            CompositeInnerType::Struct(st) => {
                let fields: Vec<String> = st.fields.iter().map(|f| self.field_text(f)).collect();
                format!("struct({})", fields.join(","))
            }
            CompositeInnerType::Array(at) => format!("array({})", self.field_text(&at.0)),
            CompositeInnerType::Cont(_) => "cont".to_string(),
        };
        let fin = if ty.is_final { " final" } else { "" };
        format!("(sub{fin} [{}] {body})", supers.join(","))
    }

    fn field_text(&self, f: &FieldType) -> String {
        let storage = match f.element_type {
            StorageType::I8 => "i8".to_string(),
            StorageType::I16 => "i16".to_string(),
            StorageType::Val(t) => self.val_text(t),
        };
        if f.mutable {
            format!("mut {storage}")
        } else {
            storage
        }
    }

    fn val_text(&self, ty: ValType) -> String {
        self.m.val_desc_by(ty, |i| self.type_ref(i))
    }
}
