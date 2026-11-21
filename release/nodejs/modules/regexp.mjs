/*
MIT License

Copyright (c) 2026 Gensou Heboreal

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
*/
// Portable regexp reference extension. JavaScript RegExp syntax is host-specific.
export function spoon_setup(api) {
  const fail = (name, message) => { throw new api.SpoonError(name, message); };
  const integer = (value) => {
    if (typeof value !== "number" || !Number.isFinite(value) || !Number.isInteger(value))
      fail("TypeError", "Expected integer");
    return value;
  };
  const object = (entries = {}) => api.to_object(entries);
  const limit = (n) => {
    if (n === null) return Infinity;
    if (integer(n) < 0) fail("ValueError", "Negative count");
    return n;
  };
  const utf16 = (s, n) => [...s].slice(0, n).join("").length,
    point = (s, n) => [...s.slice(0, n)].length;
  function search(state, text, index, resume) {
    if (resume && index === null) {
      if (state.subject === text && state.done) return null;
      index = state.subject === text ? (state.last ?? 0) : 0;
    }
    integer(index);
    if (index < 0) fail("ValueError", "Negative index");
    const re = new RegExp(state.pattern, state.flags + "ug");
    re.lastIndex = utf16(text, index);
    const m = index > [...text].length ? null : re.exec(text);
    state.subject = text;
    state.done = !m;
    state.last = m
      ? point(text, m.index + m[0].length) + (m[0].length === 0 ? 1 : 0)
      : null;
    return m;
  }
  function* matches(state, text) {
    const re = new RegExp(state.pattern, state.flags + "ug");
    let m;
    while ((m = re.exec(text))) {
      yield m;
      if (!m[0].length) {
        if (re.lastIndex >= text.length) return;
        re.lastIndex += text.codePointAt(re.lastIndex) > 0xffff ? 2 : 1;
      }
    }
  }
  const methods = object();
  const register = (name, spec, fn) =>
    (methods[name] = api.export_function(
      "regexp_" + name,
      spec,
      [],
      {},
      (_, args) => fn(...args),
    ));
  register(
    "init",
    ["self", "pattern", ":", "string", "flags", ":", "string", "=", ""],
    (self, pattern, flags) => {
      if (/[^im]/.test(flags) || new Set(flags).size !== flags.length)
        fail("ValueError", "Invalid flags");
      new RegExp(pattern, flags + "u");
      self.payload = { pattern, flags, last: null, subject: null, done: false };
      return null;
    },
  );
  for (const name of ["match", "test", "search", "exec"])
    register(
      name,
      ["self", "text", ":", "string", "index", "=", name === "exec" ? null : 0],
      (self, text, index) => {
        const m = search(self.payload, text, index, name === "exec");
        if (name === "test") return !!m;
        if (name === "search") return m ? point(text, m.index) : -1;
        if (name === "match") return m?.[0] ?? null;
        return m
          ? {
              match: m[0],
              capture: m.slice(1).map((x) => x ?? null),
              index: point(text, m.index),
              groups: object(
                Object.fromEntries(
                  Object.entries(m.groups ?? {}).map(([k, v]) => [
                    k,
                    v ?? null,
                  ]),
                ),
              ),
            }
          : null;
      },
    );
  register("last_index", ["self"], (self) => self.payload.last);
  register(
    "match_all",
    ["self", "text", ":", "string", "count", "=", null],
    (self, text, count) => {
      const out = [],
        max = limit(count);
      for (const m of matches(self.payload, text)) {
        if (out.length >= max) break;
        out.push(m[0]);
      }
      return out;
    },
  );
  register(
    "split",
    ["self", "text", ":", "string", "maxsplit", "=", null],
    (self, text, maxsplit) => {
      const max = limit(maxsplit),
        out = [];
      let end = 0;
      for (const m of matches(self.payload, text)) {
        if (out.length >= max) break;
        out.push(text.slice(end, m.index));
        end = m.index + m[0].length;
      }
      out.push(text.slice(end));
      return out;
    },
  );
  register(
    "replace",
    ["self", "replacement", "text", ":", "string", "count", "=", null],
    (self, replacement, text, count) => {
      const max = limit(count);
      let out = "",
        end = 0,
        n = 0;
      for (const m of matches(self.payload, text)) {
        if (n++ >= max) break;
        const value =
          typeof replacement === "function"
            ? api.call(replacement,
                m[0],
                api.to_array(m.slice(1).map((x) => x ?? null)),
                point(text, m.index),
                text,
                api.to_object(m.groups ?? {}),
              )
            : replacement;
        if (typeof value !== "string")
          fail("TypeError", "Replacement must be string");
        out += text.slice(end, m.index) + value;
        end = m.index + m[0].length;
      }
      return out + text.slice(end);
    },
  );
  api.export_type("regexp", "native", (spoon, members) => Object.assign(members, methods));
}
