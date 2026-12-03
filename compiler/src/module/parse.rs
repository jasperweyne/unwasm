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

//! Collecting [`ModuleInfo`] from a binary module.

use std::collections::HashMap;

use wasmparser::{
    DataKind, ElementItems, ElementKind, ElementSectionReader, ImportSectionReader, KnownCustom,
    Name, Parser, Payload, TableInit, TypeRef, Validator, WasmFeatures,
};

use super::{Data, ElemItem, Element, Global, Import, Mode, ModuleInfo};
use crate::Error;

impl<'a> ModuleInfo<'a> {
    /// Validates a module against WebAssembly 3.0 (which includes 1.0 and 2.0)
    /// and collects its structure; types come from validation.
    pub(crate) fn parse(bytes: &'a [u8]) -> Result<Self, Error> {
        let types = Validator::new_with_features(WasmFeatures::WASM3)
            .validate_all(bytes)
            .map_err(|e| Error::Invalid(e.to_string()))?;
        let mut m = ModuleInfo {
            types,
            type_keys: HashMap::new(),
            imports: vec![],
            num_imported_funcs: 0,
            table_inits: vec![],
            num_imported_tables: 0,
            num_imported_memories: 0,
            globals: vec![],
            num_imported_globals: 0,
            num_imported_tags: 0,
            exports: vec![],
            start: None,
            elements: vec![],
            data: vec![],
            bodies: vec![],
            func_names: HashMap::new(),
        };
        for payload in Parser::new(0).parse_all(bytes) {
            match payload? {
                Payload::ImportSection(reader) => m.parse_imports(reader)?,
                Payload::TableSection(reader) => {
                    for table in reader {
                        m.table_inits.push(match table?.init {
                            TableInit::RefNull => None,
                            TableInit::Expr(expr) => Some(expr),
                        });
                    }
                }
                Payload::GlobalSection(reader) => {
                    for global in reader {
                        let global = global?;
                        m.globals.push(Global {
                            ty: global.ty,
                            init: global.init_expr,
                        });
                    }
                }
                Payload::ExportSection(reader) => {
                    for export in reader {
                        let export = export?;
                        m.exports.push((export.name, export.kind, export.index));
                    }
                }
                Payload::StartSection { func, .. } => m.start = Some(func),
                Payload::ElementSection(reader) => m.parse_elements(reader)?,
                Payload::DataSection(reader) => {
                    for data in reader {
                        let data = data?;
                        let mode = match data.kind {
                            DataKind::Active {
                                memory_index,
                                offset_expr,
                            } => Mode::Active {
                                index: memory_index,
                                offset: offset_expr,
                            },
                            DataKind::Passive => Mode::Passive,
                        };
                        m.data.push(Data {
                            mode,
                            bytes: data.data,
                        });
                    }
                }
                Payload::CodeSectionEntry(body) => m.bodies.push(body),
                Payload::CustomSection(section) => {
                    if let KnownCustom::Name(reader) = section.as_known() {
                        for name in reader {
                            // names are informational: ignore a malformed name section
                            if let Ok(Name::Function(map)) = name {
                                for naming in map.into_iter().flatten() {
                                    m.func_names.insert(naming.index, naming.name);
                                }
                            }
                        }
                    }
                }
                _ => {}
            }
        }
        m.compute_type_keys();
        Ok(m)
    }

    fn parse_imports(&mut self, reader: ImportSectionReader<'a>) -> Result<(), Error> {
        for import in reader.into_imports_with_offsets() {
            let (_, import) = import?;
            *match import.ty {
                TypeRef::Func(_) | TypeRef::FuncExact(_) => &mut self.num_imported_funcs,
                TypeRef::Table(_) => &mut self.num_imported_tables,
                TypeRef::Memory(_) => &mut self.num_imported_memories,
                TypeRef::Global(_) => &mut self.num_imported_globals,
                TypeRef::Tag(_) => &mut self.num_imported_tags,
            } += 1;
            self.imports.push(Import {
                module: import.module,
                name: import.name,
                ty: import.ty,
            });
        }
        Ok(())
    }

    fn parse_elements(&mut self, reader: ElementSectionReader<'a>) -> Result<(), Error> {
        for elem in reader {
            let elem = elem?;
            let mode = match elem.kind {
                ElementKind::Active {
                    table_index,
                    offset_expr,
                } => Mode::Active {
                    index: table_index.unwrap_or(0),
                    offset: offset_expr,
                },
                ElementKind::Passive => Mode::Passive,
                ElementKind::Declared => Mode::Declared,
            };
            let items = match elem.items {
                ElementItems::Functions(r) => r
                    .into_iter()
                    .map(|f| f.map(ElemItem::Func))
                    .collect::<Result<_, _>>(),
                ElementItems::Expressions(_, r) => r
                    .into_iter()
                    .map(|e| e.map(ElemItem::Expr))
                    .collect::<Result<_, _>>(),
            }?;
            self.elements.push(Element { mode, items });
        }
        Ok(())
    }
}
