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

//! The memory bounds checks known to hold, so a repeated access through the
//! same local address needs no new check.
//!
//! A fact says that memory `mem` has at least `end` bytes past the address in a
//! local, as of the local's `write`-th write. Memory never shrinks, so it holds
//! until the local is written again. Where control flow joins, only facts that
//! hold on every path are kept (see [`Bounds::join`]).
//!
//! Each fact carries the token of the check that established it, which can
//! keep the unsigned address it computes for the accesses the fact covers.

/// One bounds check that holds.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(super) struct Bound {
    mem: usize,
    local: u32,
    end: u64,
    write: u32,
    token: usize,
}

/// The bounds checks that hold at the current point of a function.
#[derive(Debug)]
pub(super) struct Bounds {
    facts: Vec<Bound>,
    /// Per local, how often it has been written so far.
    local_writes: Vec<u32>,
}

impl Bounds {
    pub(super) fn new(num_locals: usize) -> Self {
        Bounds {
            facts: vec![],
            local_writes: vec![0; num_locals],
        }
    }

    /// Whether `end` bytes past the address in `local` are known to be in
    /// bounds of memory `mem`: the token of the check that made it so. If not,
    /// they are from here on (after the check `token` the caller emits); a new
    /// fact is recorded only when `record`.
    pub(super) fn holds(
        &mut self,
        mem: usize,
        local: u32,
        end: u64,
        record: bool,
        token: usize,
    ) -> Option<usize> {
        match self
            .facts
            .iter_mut()
            .find(|b| b.mem == mem && b.local == local)
        {
            Some(b) if b.end >= end => return Some(b.token),
            Some(b) => b.end = end,
            None if record => self.facts.push(Bound {
                mem,
                local,
                end,
                write: self.local_writes[local as usize],
                token,
            }),
            None => {}
        }
        None
    }

    /// Forgets the facts about a local that is written.
    pub(super) fn local_written(&mut self, local: u32) {
        self.facts.retain(|b| b.local != local);
        self.local_writes[local as usize] += 1;
    }

    /// The facts at this point, to [`Self::join`] later.
    pub(super) fn snapshot(&self) -> Vec<Bound> {
        self.facts.clone()
    }

    /// Forgets every fact (at the start of a loop, which its branches enter
    /// again).
    pub(super) fn clear(&mut self) {
        self.facts.clear();
    }

    /// Keeps the facts that hold where the paths from an earlier point (with
    /// the facts `start`) and from the current point join. A fact from the
    /// start holds only if its local has not been written since: a branch
    /// between the write and a new check would arrive without one.
    pub(super) fn join(&mut self, start: &[Bound]) {
        self.facts = start
            .iter()
            .filter(|x| x.write == self.local_writes[x.local as usize])
            .filter_map(|x| {
                self.facts
                    .iter()
                    .find(|y| y.mem == x.mem && y.local == x.local)
                    .map(|y| Bound {
                        end: x.end.min(y.end),
                        ..*x
                    })
            })
            .collect();
    }
}

#[cfg(test)]
mod tests {
    use super::Bounds;

    #[test]
    fn facts_last_until_the_local_is_written() {
        let mut b = Bounds::new(2);
        assert_eq!(b.holds(0, 1, 8, true, 7), None);
        assert_eq!(b.holds(0, 1, 4, true, 8), Some(7));
        assert_eq!(b.holds(0, 1, 12, true, 9), None);
        assert_eq!(b.holds(0, 1, 12, true, 9), Some(7), "extended");
        assert_eq!(b.holds(1, 1, 4, true, 0), None, "another memory");
        b.local_written(1);
        assert_eq!(b.holds(0, 1, 4, false, 0), None);
    }

    #[test]
    fn joins_keep_what_holds_on_both_paths() {
        let mut b = Bounds::new(2);
        b.holds(0, 0, 16, true, 1);
        b.holds(0, 1, 16, true, 2);
        let start = b.snapshot();
        b.local_written(1);
        b.holds(0, 1, 32, true, 3);
        b.holds(0, 0, 32, true, 4);
        b.join(&start);
        assert_eq!(
            b.holds(0, 0, 16, true, 5),
            Some(1),
            "the smaller end, from the start"
        );
        assert_eq!(b.holds(0, 0, 17, false, 5), None);
        assert_eq!(b.holds(0, 1, 1, false, 5), None, "written since the start");
    }
}
