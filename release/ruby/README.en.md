# Spoon — Ruby

[日本語](README.md) · English

The interpreter is provided as a single file, `spoon.rb`. Use Ruby 4.0+ (tested on Ruby 4.0.9 / Windows). No additional gems are required.

In the tested Windows Ruby environment, long command-line strings containing many parentheses could delay Ruby before the script started. Save long Spoon programs as UTF-8 files and run those instead; the same programs ran normally from files.

```sh
ruby spoon.rb ../examples/standalone.spoon
ruby spoon.rb -c 'spoon; print "Hello, Spoon!";'
ruby spoon.rb --parse ../examples/standalone.spoon
ruby spoon.rb -i
```

Embedding in Ruby:

```ruby
require_relative 'spoon'

vm = Spoon::Interpreter.new
begin
  vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon')
  vm.drain
ensure
  vm.host.shutdown
end
```

`Spoon.loads(source)` reads source without execution, and `Spoon.dumps(value, indent: 2)` writes JSON data. `Interpreter.exec` performs JSON evaluation; `command` / `exec_code` execute decoded code directly; `eval` evaluates a decoded value; `run(*code)` executes a statement sequence; and `dumps(value)` converts a Spoon value to restorable code.

## Modules

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`import "name"` searches beside the interpreter in this order: `modules/name.spoon`, `modules/name.rb`, `modules/name/index.rb`. Ruby candidates must explicitly register `spoon_setup`. If no candidate exists, use the same Spoon-source resolution as `require`. `require` loads only Spoon source, resolving relative to the calling source.

`native_import` uses Ruby `require` without prioritizing `modules/`. Named imports explicitly select top-level constants or public class methods exposed by the loaded library.

```text
spoon;
native_import "json" [JSON];
print [JSON.generate @ [1, 2, 3]];
```

Ruby `require` does not return a module object, so default/ `*` bindings on ordinary libraries raise ImportError. With no bindings, only load the library and return null. Registered Spoon modules support `*` bindings and use the `$default` export for default bindings. Constant names are not guessed from filenames.

## Ruby extensions

Register an object implementing `spoon_setup(api)` using `Spoon.register_module(__FILE__, implementation)`. Inside it, register exports with `api.export_function(name, arguments, result: []) { |api, ...| ... }`, `export_type(name, base) { |api, members| ... }`, `export_syntax(name) { |api, raw_arguments| ... }`. Ordinary arguments are passed to the block in Spoon parameter-declaration order. `*` / `**` parameters receive Ruby’s variadic positional and keyword arguments.

`api.to_array` / `to_object` and related APIs normalize host values. `api.call(callback, *args)` calls an extension callback with positional arguments. The API also provides `api.run`, `eval`, `json_parse`, `json_stringify`, `json_serialize`, the read-only `environ`, and `api.SpoonError`. See [modules/regexp.rb](modules/regexp.rb).

## Host-specific behavior

- `environ.version` is `"0.0.0"`; `system` is `"Ruby"`.

- A Ruby `String` with ASCII-8BIT encoding becomes a Spoon binary value; other strings are converted to UTF-8 Spoon strings. Strings sent to the host are copied.

- Ruby arrays/hashes normally remain native values. Extension return values and `to_spoon` normalize them into Spoon array/object. Object keys must be strings.

- Supports files, HTTP(S), code-point text streams, and byte streams. Asynchronous I/O returns null and completion clauses run on the VM side. Before finishing, call `drain` and, on interruption, `host.shutdown`.

- `native_callback async` returns a Ruby Thread. Normal callbacks run synchronously.

- regexp uses Ruby Regexp pattern and capture rules. `i` ignores case; Ruby `m` allows `.` to match newlines. `^` / `$` follow Ruby line-boundary rules.

- HTML decoding supports the same nine named references and numeric references as the other implementations. printf numeric formatting follows Ruby.

Spoon is distributed under the MIT License.

Base32/Base64 require the appropriate `=` padding and zero unused trailing bits. Nonzero unused bits raise ValueError.
