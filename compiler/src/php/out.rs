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

//! A line writer, indenting PER-CS style (four spaces per level) or not at all
//! (the default: deeply nested code would be mostly indentation).

/// Accumulates PHP source, one line at a time.
pub(crate) struct Out {
    buf: String,
    level: usize,
    /// The text of one indentation level: four spaces, or empty.
    unit: &'static str,
}

impl Out {
    /// A writer at indentation level 0.
    pub(crate) fn new(indent: bool) -> Self {
        Out {
            buf: String::new(),
            level: 0,
            unit: if indent { "    " } else { "" },
        }
    }

    /// A new writer continuing at this writer's level and style, for text that
    /// is generated separately and appended with [`Out::raw`].
    pub(crate) fn nested(&self) -> Self {
        Out {
            buf: String::new(),
            level: self.level,
            unit: self.unit,
        }
    }

    /// Writes one line at the current indentation (empty lines stay empty).
    pub(crate) fn line(&mut self, text: impl AsRef<str>) {
        let text = text.as_ref();
        if !text.is_empty() {
            for _ in 0..self.level {
                self.buf.push_str(self.unit);
            }
            self.buf.push_str(text);
        }
        self.buf.push('\n');
    }

    /// Writes lines at the current indentation.
    pub(crate) fn lines<S: AsRef<str>>(&mut self, lines: impl IntoIterator<Item = S>) {
        for line in lines {
            self.line(line);
        }
    }

    /// Writes `if (cond) {`, the lines (indented) and `}`.
    pub(crate) fn guarded<S: AsRef<str>>(
        &mut self,
        cond: &str,
        lines: impl IntoIterator<Item = S>,
    ) {
        self.line(format!("if ({cond}) {{"));
        self.indent();
        self.lines(lines);
        self.outdent();
        self.line("}");
    }

    pub(crate) fn indent(&mut self) {
        self.level += 1;
    }

    pub(crate) fn outdent(&mut self) {
        self.level -= 1;
    }

    /// The current end of the text, to [`Out::rewind`] to.
    pub(crate) fn mark(&self) -> usize {
        self.buf.len()
    }

    /// Removes the text written since `mark`.
    pub(crate) fn rewind(&mut self, mark: usize) {
        self.buf.truncate(mark);
    }

    /// Appends already indented text.
    pub(crate) fn raw(&mut self, text: &str) {
        self.buf.push_str(text);
    }

    pub(crate) fn into_string(self) -> String {
        self.buf
    }
}

#[cfg(test)]
mod tests {
    use super::Out;

    #[test]
    fn indents_lines() {
        let write = |out: &mut Out| {
            out.indent();
            let mut inner = out.nested();
            inner.line("a {");
            inner.indent();
            inner.line("b;");
            inner.line("");
            inner.outdent();
            inner.line("}");
            out.raw(&inner.into_string());
        };
        let mut out = Out::new(true);
        write(&mut out);
        assert_eq!(out.into_string(), "    a {\n        b;\n\n    }\n");
        let mut out = Out::new(false);
        write(&mut out);
        assert_eq!(out.into_string(), "a {\nb;\n\n}\n");
    }
}
