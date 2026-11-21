# Spoon

[日本語](README.md) · English

Spoon is a programming language that represents programs as JSON arrays. The same interpreter runs both JSON code and code written in Spoon’s extended JSON5 notation, which allows some quotes and brackets to be omitted.

Version: **0.0.0**. The language is under development and its specification may change.

The [Node.js implementation](nodejs/README.en.md) is also included as the single file `nodejs/spoon.mjs`.
The [Ruby implementation](ruby/README.en.md) is the single file `ruby/spoon.rb`.
The [PHP implementation](php/README.en.md) is the single file `php/spoon.php`. Regular-expression modules are included as separate files.

OpenAI Codex was used to design and implement the language.

```json
["spoon",
    ["for", ["range", 1, 4], "=>", ["i"], [
        ["print", ["i"]]
    ]]
]
```

The same program can be written in Spoon’s extended notation.

```text
spoon;
for (range 1, 4) => [i] {
    print [i];
};
```

Both examples print `1`, `2`, and `3`. Evaluation order, types, scopes, and module rules are described in the [Reference](REFERENCE.en.md).

## Files

```text
python/spoon.py           Python interpreter (single file)
javascript/spoon.js       Browser ES Module (single file)
nodejs/spoon.mjs          Node.js interpreter (single file)
ruby/spoon.rb             Ruby interpreter (single file)
php/spoon.php             PHP interpreter (single file)
python/modules/regexp.py  Regular-expression module using Python re
javascript/modules/regexp.mjs Regular-expression module using JavaScript RegExp
nodejs/modules/regexp.mjs Regular-expression module using Node.js RegExp
ruby/modules/regexp.rb    Regular-expression module using Ruby Regexp
php/modules/regexp.php    Regular-expression module using PHP PCRE2
examples/standalone.spoon Shared example
javascript/examples/demo.html Browser example
```

Each interpreter runs as a single file. To use regular expressions, place the corresponding `modules/regexp.*` in `modules/` next to the interpreter. The module is not imported automatically.

Shared examples are in the root `examples/`; host-specific examples are in `examples/` inside each language directory. The CLI also displays the final evaluated value. The shared `standalone.spoon` ends with `null` as its final value.

## Python

Python 3.12 or later. No external packages are required.

`spoon.py` defines classes and functions directly, so it can be read, edited, and debugged as normal Python source.

```sh
python python/spoon.py examples/standalone.spoon
python python/spoon.py -c 'spoon; print "Hello, Spoon!";'
python python/spoon.py --parse examples/standalone.spoon
python python/spoon.py -i
```

When embedding in Python, add `spoon.py` to Python’s module search path.

```python
from spoon import Interpreter, loads

vm = Interpreter()
try:
    vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon')
    vm.host.drain()
finally:
    vm.host.shutdown()
```

## Browser JavaScript

Use a modern ES2022 browser. This implementation does not include Node.js file/terminal adapters. To try it locally, start an HTTP server in this directory.

```sh
python -m http.server 8000 --bind 127.0.0.1
```

Open `http://127.0.0.1:8000/javascript/examples/demo.html`. The same files can be hosted on GitHub Pages. `file://` is not supported.

```html
<script type="module">
import { Interpreter, loads } from './javascript/spoon.js';

const vm = new Interpreter({ stdout: text => console.log(text) });
await vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon');
await vm.drain();
</script>
```

To use Spoon from JavaScript, use an HTML script with `type="module"` or an ES Module `import`. No globals are added and no npm dependencies are needed at runtime.

Both implementations export `Interpreter`, `loads`, `SpoonError`, and `JSON5DecodeError`. JavaScript additionally exports `dumps`, `display`, `BrowserHost`, `MemoryStream`, `cli`.

`display(value)` returns a string in the same format used for browser execution results. Use it to display the value returned by `exec()`.

## Modules

The same code works in both implementations.

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`2026` is printed. Regular expression syntax follows the host. Use patterns supported by both engines for portability.

`modules/regexp.*` is also a reference extension using only the public `spoon_setup` registration API.

## License and preparation for publication

Author and copyright holder: Gensou Heboreal. Spoon is released under the MIT License; see [LICENSE](LICENSE).

You can place just the contents of this directory at the root of a new GitHub repository. Add an introduction and links after choosing the GitHub account and repository URL.

If you change the name in LICENSE, regenerate SHA256SUMS and the distribution ZIP too. In the development repository, edit `tools/release/LICENSE` and then run `python tools/build_release.py` to rebuild. For the first build, prepare the dependencies following the development README.
