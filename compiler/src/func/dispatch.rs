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

//! Dispatch regions: the no-`goto` lowering of block chains nested deeper than
//! PHP's parser accepts (a few thousand levels, which large `switch` statements
//! in real programs reach; roles assigned in [`super::labels`]).
//!
//! ```php
//! $lbl3 = 0;
//! while (true) { // dispatch region L3
//!     switch ($lbl3) {
//!         case 0: // entry of region L3
//!             ...
//!             $lbl3 = 2;
//!             continue 2; // -> end of block L5
//!         case 1: // end of block L6
//!             ...
//!         case 2: // end of block L5
//!             ...
//!         case 3: // end of block L3
//!     }
//!     break;
//! }
//! ```
//!
//! Falling through from one case into the next is the fall-through of the block
//! ends; only branches pay for a jump through the `switch`. `goto` would avoid
//! the dispatch; if regions turn out to matter, an opt-in flag for it can be
//! discussed.

use super::labels::Role;
use super::{FrameKind, FuncGen};

impl FuncGen<'_, '_> {
    /// Opens the `while`/`switch` of a region rooted at `label`.
    pub(super) fn open_region(&mut self, label: usize) {
        self.extra_vars += 1;
        self.out.line(format!("$lbl{label} = 0;"));
        self.out
            .line(format!("while (true) {{ // dispatch region L{label}"));
        self.out.indent();
        self.out.line(format!("switch ($lbl{label}) {{"));
        self.out.indent();
        self.out
            .line(format!("case 0: // entry of region L{label}"));
        self.out.indent();
    }

    /// The case label at the end of a region member block.
    pub(super) fn end_member(&mut self, label: usize, case: usize) {
        self.out.outdent();
        self.out
            .line(format!("case {case}: // end of block L{label}"));
        self.out.indent();
    }

    /// Closes a region: its exit case, the `switch` and the `while`.
    pub(super) fn end_region(&mut self, label: usize, exit: usize) {
        self.out.outdent();
        self.out
            .line(format!("case {exit}: // end of block L{label}"));
        self.out.outdent();
        self.out.line("}");
        self.out.line("break;");
        self.out.outdent();
        self.out.line("}");
    }

    fn frame_index(&self, label: usize) -> usize {
        self.frames
            .iter()
            .rposition(|f| f.label == label)
            .expect("region root is open")
    }

    /// The jump to the end of region member `label`: select its case and
    /// restart the dispatch loop.
    pub(super) fn member_jump(
        &self,
        root: usize,
        case: usize,
        extra: usize,
        label: usize,
    ) -> [String; 2] {
        let levels = self.levels(self.frame_index(root)) + extra;
        [
            format!("$lbl{root} = {case};"),
            format!("continue {levels}; // -> end of block L{label}"),
        ]
    }

    /// A `br_table` whose targets all lie in one region (and carry no values)
    /// becomes a single case lookup; returns whether it applied.
    pub(super) fn region_br_table(&mut self, depths: &[u32], default: u32, index: &str) -> bool {
        let case_of = |this: &Self, depth: u32| {
            let frame = &this.frames[this.frames.len() - 1 - depth as usize];
            match frame.role {
                Role::Member { root, case } if frame.kind == FrameKind::Block => Some((root, case)),
                Role::Root { exit } => Some((frame.label, exit)),
                _ => None,
            }
        };
        let Some((root, default_case)) = case_of(self, default) else {
            return false;
        };
        let mut cases = vec![];
        for &depth in depths {
            match case_of(self, depth) {
                Some((r, case)) if r == root => cases.push(case.to_string()),
                _ => return false,
            }
        }
        for &depth in depths.iter().chain([&default]) {
            let idx = self.frames.len() - 1 - depth as usize;
            self.frames[idx].end_reachable = true;
        }
        let levels = self.levels(self.frame_index(root));
        self.out.line(format!(
            "$lbl{root} = [{}][{index}] ?? {default_case};",
            cases.join(", ")
        ));
        self.out.line(format!(
            "continue {levels}; // -> br_table in region L{root}"
        ));
        true
    }
}
