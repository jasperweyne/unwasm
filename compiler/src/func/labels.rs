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

//! Label analysis: a pre-pass over a function body that finds which labels are
//! branch targets and which block chains are lowered to dispatch regions.
//!
//! Directly nested blocks form a chain; each targeted block in it adds one
//! level of PHP nesting. When a chain is deeper than the configured limit, its
//! outermost block becomes a region: a `while (true) { switch ($lblN) }` in
//! which the end of every targeted block in the chain is a `case`, so the
//! nesting no longer grows with the number of blocks.

use wasmparser::{Catch, FunctionBody, Operator};

use crate::Error;

/// How a label is emitted.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) enum Role {
    /// A structured construct (wrapped only when targeted).
    Plain,
    /// The outermost block of a dispatch region; `exit` is the case number of
    /// its end.
    Root { exit: usize },
    /// A targeted block inside a region: its end is case `case` of the region
    /// rooted at label `root`.
    Member { root: usize, case: usize },
}

/// What the pre-pass found out about one label.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct Label {
    pub(super) targeted: bool,
    pub(super) role: Role,
}

/// Per label (in order of appearance) whether it is targeted, and its role.
/// Block chains deeper than `dispatch_depth` become dispatch regions.
pub(super) fn analyze(body: &FunctionBody<'_>, dispatch_depth: usize) -> Result<Vec<Label>, Error> {
    let mut is_block = vec![];
    let mut parent: Vec<Option<usize>> = vec![];
    let mut targeted = vec![];
    let mut end_order = vec![];
    let mut open: Vec<Option<usize>> = vec![None];
    let mark = |open: &[Option<usize>], targeted: &mut [bool], depth: u32| {
        if let Some(Some(id)) = open.len().checked_sub(1 + depth as usize).map(|i| open[i]) {
            targeted[id] = true;
        }
    };
    for op in body.get_operators_reader()? {
        match op? {
            Operator::TryTable { try_table } => {
                // catch labels are outside the try_table's own
                for catch in &try_table.catches {
                    let label = match *catch {
                        Catch::One { label, .. }
                        | Catch::OneRef { label, .. }
                        | Catch::All { label }
                        | Catch::AllRef { label } => label,
                    };
                    mark(&open, &mut targeted, label);
                }
                is_block.push(false);
                parent.push(*open.last().expect("function frame"));
                open.push(Some(targeted.len()));
                targeted.push(false);
            }
            op @ (Operator::Block { .. } | Operator::Loop { .. } | Operator::If { .. }) => {
                is_block.push(matches!(op, Operator::Block { .. }));
                parent.push(*open.last().expect("function frame"));
                open.push(Some(targeted.len()));
                targeted.push(false);
            }
            Operator::End => {
                if let Some(Some(label)) = open.pop() {
                    end_order.push(label);
                }
            }
            Operator::Br { relative_depth }
            | Operator::BrIf { relative_depth }
            | Operator::BrOnNull { relative_depth }
            | Operator::BrOnNonNull { relative_depth }
            | Operator::BrOnCast { relative_depth, .. }
            | Operator::BrOnCastFail { relative_depth, .. } => {
                mark(&open, &mut targeted, relative_depth);
            }
            Operator::BrTable { targets } => {
                for depth in targets.targets() {
                    mark(&open, &mut targeted, depth?);
                }
                mark(&open, &mut targeted, targets.default());
            }
            _ => {}
        }
    }

    let chain_parent = |i: usize| parent[i].filter(|p| is_block[i] && is_block[*p]);
    // depth of each block's chain below and including itself (children appear
    // after their parents, so go backwards)
    let mut depth = vec![0; targeted.len()];
    let mut below = vec![0; targeted.len()];
    for i in (0..targeted.len()).rev() {
        depth[i] = usize::from(targeted[i]) + below[i];
        if let Some(p) = chain_parent(i) {
            below[p] = below[p].max(depth[i]);
        }
    }
    let mut roles = vec![Role::Plain; targeted.len()];
    let mut root_of: Vec<Option<usize>> = vec![None; targeted.len()];
    for i in 0..targeted.len() {
        root_of[i] = match chain_parent(i) {
            Some(p) => root_of[p],
            None if is_block[i] && depth[i] > dispatch_depth => Some(i),
            None => None,
        };
    }
    // number the cases of each region in the order the block ends appear
    let mut cases = vec![0; targeted.len()];
    for &label in &end_order {
        match root_of[label] {
            Some(root) if root == label => {
                roles[label] = Role::Root {
                    exit: cases[root] + 1,
                }
            }
            Some(root) if targeted[label] => {
                cases[root] += 1;
                roles[label] = Role::Member {
                    root,
                    case: cases[root],
                };
            }
            _ => {}
        }
    }
    Ok(targeted
        .into_iter()
        .zip(roles)
        .map(|(targeted, role)| Label { targeted, role })
        .collect())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::module::ModuleInfo;

    fn labels(wat: &str, dispatch_depth: usize) -> Vec<Label> {
        let binary = wat::parse_str(wat).expect("valid wat");
        let info = ModuleInfo::parse(&binary).expect("parses");
        analyze(&info.bodies[0], dispatch_depth).expect("analyzes")
    }

    #[test]
    fn finds_branch_targets() {
        let wat = "(module (func
            (block (loop (br 1)))
            (block (br_table 0 0 (i32.const 0)))
            (if (i32.const 1) (then))))";
        let targeted: Vec<bool> = labels(wat, 512).iter().map(|l| l.targeted).collect();
        assert_eq!(targeted, [true, false, true, false]);
        assert!(labels(wat, 512).iter().all(|l| l.role == Role::Plain));
    }

    #[test]
    fn lowers_deep_block_chains() {
        // $d contains $c contains $b contains $a; the loop is not a block
        let wat = "(module (func (param i32)
            (block $d (block $c (block $b (block $a
              (br_table $a $b $c $d (local.get 0)))
              (loop $l (br $l))) ) )))";
        let roles: Vec<Role> = labels(wat, 3).iter().map(|l| l.role).collect();
        assert_eq!(
            roles,
            [
                Role::Root { exit: 4 },
                Role::Member { root: 0, case: 3 },
                Role::Member { root: 0, case: 2 },
                Role::Member { root: 0, case: 1 },
                Role::Plain,
            ]
        );
        assert!(labels(wat, 4).iter().all(|l| l.role == Role::Plain));
    }
}
