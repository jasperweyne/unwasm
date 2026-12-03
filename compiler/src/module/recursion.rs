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

//! Which functions may recurse, and so must charge the call stack budget.
//!
//! A function that is not part of any cycle of the call graph appears at most
//! once on the call stack, so only the functions in a cycle can make it grow
//! without bound. The graph is conservative: besides direct calls, an indirect
//! call (`call_indirect`, `call_ref`) or a call to an import (which may call
//! back through an export) may reach any function whose reference can escape:
//! exported functions, table elements and `ref.func` operands. These calls go
//! through one extra node standing for "anything outside".

use wasmparser::{ConstExpr, ExternalKind, Operator};

use super::{ElemItem, ModuleInfo};
use crate::Error;

/// Per defined function (in body order), whether it may take part in recursion.
pub(crate) fn recursive_functions(m: &ModuleInfo<'_>) -> Result<Vec<bool>, Error> {
    let imported = m.num_imported_funcs as usize;
    let defined = m.bodies.len();
    // nodes: defined functions, then the outside node
    let outside = defined;
    let mut edges: Vec<Vec<usize>> = vec![vec![]; defined + 1];
    // functions whose reference may escape
    let mut escaped: Vec<u32> = vec![];

    for (i, body) in m.bodies.iter().enumerate() {
        for op in body.get_operators_reader()? {
            match op? {
                Operator::Call { function_index } | Operator::ReturnCall { function_index } => {
                    let target = function_index as usize;
                    edges[i].push(target.checked_sub(imported).unwrap_or(outside));
                }
                Operator::CallIndirect { .. }
                | Operator::ReturnCallIndirect { .. }
                | Operator::CallRef { .. }
                | Operator::ReturnCallRef { .. } => edges[i].push(outside),
                Operator::RefFunc { function_index } => escaped.push(function_index),
                _ => {}
            }
        }
    }
    for &(_, kind, index) in &m.exports {
        if kind == ExternalKind::Func {
            escaped.push(index);
        }
    }
    for element in &m.elements {
        for item in &element.items {
            match item {
                ElemItem::Func(f) => escaped.push(*f),
                ElemItem::Expr(expr) => const_refs(expr, &mut escaped)?,
            }
        }
    }
    for global in &m.globals {
        const_refs(&global.init, &mut escaped)?;
    }
    let mut taken = vec![false; defined];
    for f in escaped {
        if let Some(i) = (f as usize).checked_sub(imported) {
            taken[i] = true;
        }
    }
    edges[outside] = (0..defined).filter(|&i| taken[i]).collect();

    let cyclic = in_cycles(&edges);
    Ok(cyclic[..defined].to_vec())
}

/// Adds the functions a constant expression takes a reference to.
fn const_refs(expr: &ConstExpr<'_>, escaped: &mut Vec<u32>) -> Result<(), Error> {
    for op in expr.get_operators_reader() {
        if let Operator::RefFunc { function_index } = op? {
            escaped.push(function_index);
        }
    }
    Ok(())
}

/// Per node, whether it lies on a cycle: in a strongly connected component of
/// more than one node, or with an edge to itself. Tarjan's algorithm, without
/// recursion (the compiler may run with a small stack when self-hosted).
fn in_cycles(edges: &[Vec<usize>]) -> Vec<bool> {
    const UNVISITED: usize = usize::MAX;
    let n = edges.len();
    let mut index = vec![UNVISITED; n];
    let mut low = vec![0; n];
    let mut on_stack = vec![false; n];
    let mut stack = vec![];
    let mut cyclic = vec![false; n];
    let mut next = 0;

    for root in 0..n {
        if index[root] != UNVISITED {
            continue;
        }
        // (node, position in its edge list)
        let mut work = vec![(root, 0)];
        index[root] = next;
        low[root] = next;
        next += 1;
        stack.push(root);
        on_stack[root] = true;
        while let Some(&mut (v, ref mut pos)) = work.last_mut() {
            if let Some(&w) = edges[v].get(*pos) {
                *pos += 1;
                if index[w] == UNVISITED {
                    index[w] = next;
                    low[w] = next;
                    next += 1;
                    stack.push(w);
                    on_stack[w] = true;
                    work.push((w, 0));
                } else if on_stack[w] {
                    low[v] = low[v].min(index[w]);
                }
                continue;
            }
            work.pop();
            if let Some(&(parent, _)) = work.last() {
                low[parent] = low[parent].min(low[v]);
            }
            if low[v] == index[v] {
                let mut component = vec![];
                loop {
                    let w = stack.pop().expect("the component's nodes are on the stack");
                    on_stack[w] = false;
                    component.push(w);
                    if w == v {
                        break;
                    }
                }
                let cycle = component.len() > 1 || edges[v].contains(&v);
                for w in component {
                    cyclic[w] = cycle;
                }
            }
        }
    }
    cyclic
}

#[cfg(test)]
mod tests {
    use super::in_cycles;

    #[test]
    fn finds_cycles() {
        // 0 -> 1 -> 2 -> 1, 3 -> 3, 4 -> 0
        let edges = vec![vec![1], vec![2], vec![1], vec![3], vec![0]];
        assert_eq!(in_cycles(&edges), vec![false, true, true, true, false]);
    }

    #[test]
    fn acyclic_chain() {
        let edges = vec![vec![1, 2], vec![2], vec![]];
        assert_eq!(in_cycles(&edges), vec![false; 3]);
    }
}
