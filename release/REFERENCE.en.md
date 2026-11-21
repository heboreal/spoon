# Spoon Reference

[日本語](REFERENCE.md) · English

Version 0.0.0. Python 3.12+ / browser ES2022 / Node.js 22+ / Ruby 4.0+ / PHP 8.4+.

For host-specific usage, see the [Node.js guide](nodejs/README.en.md), [Ruby guide](ruby/README.en.md), [PHP guide](php/README.en.md).

## Source and evaluation

JSON arrays represent code. If a document is an array beginning with `"spoon"` or `":"`, the remaining elements are evaluated in order. Other JSON documents are data.

```json
["spoon",
    ["total", "=", 0],
    ["for", ["range", 1, 6], "=>", ["i"], [
        ["total", "=", ["total"], "+", ["i"]]
    ]],
    ["print", ["total"]]
]
```

During normal evaluation, `["name"]` references a variable. An array beginning with a string is interpreted as a syntax function, variable, or expression. To keep it as data, quote it with `::`.

The dedicated JSON5 reader can omit identifier quotes and interpret `[]` / `()` / `{}` and semicolons as code-array delimiters. These extensions cannot be passed directly to a standard JSON5 implementation.

```text
spoon;
total = 0;
for (range 1, 6) => [i] {
    total = [total] + [i];
};
print [total];
```

`[]` denotes a command or reference; `()` denotes parameters, direct-call arguments, conditions, or iterators; `{}` denotes a code block. An empty code block is `{;}`. End the final statement in each block with `;`.

## Values and variables

The main types are `null`, `boolean`, `number`, `string`, `array`, `object`, `binary`, `function`, `namespace`, `iterator`, `stream`, `native`, `type`. Conversions are explicit rather than implicit. String positions count Unicode code points.

Strings and object keys are sequences of Unicode scalar values. A valid surrogate pair is one character; an isolated surrogate is an error. Source and json_parse report a decoding error. Importing host values or validating JSON output reports ValueError.

```text
spoon;
name = "Spoon";
count :number = 3;
MAX_COUNT :const = 10;
items = [1, 2, 3];
record = {name: "Spoon", year: 2026};
print [name], [record year];
```

`=` assigns a value; `=> [name]` assigns to a target on the right; `=>> [a, b]` unpacks values into targets. Read a variable with `[name]`.

## Expressions, functions, and control flow

Numeric operators include `+ - * / :/ % :% **` and comparison operators include `== != < <= > >=`. Conditions must be boolean. Use an explicit group when normal operator precedence is insufficient: `(:...)`.

For functions, `==` / `!=` compare reference identity, including bound and partially applied functions. Arrays and objects compare deeply; functions inside them still compare by identity.

```text
spoon;

square = def (value :number) :number {
    return [value] ** 2;
};

for (range 1, 4) => [i] {
    if ([i] > 1) {
        print [square @ [i]];
    };
};
```

Define a function with `def (parameters) {body;}`. Declare defaults with `def (value = 1) {...}` and types with `value :number`. `return`, `break`, `continue`, `if`, `while`, `for` are available. `range` excludes its upper bound.

`[func @ a, b]` takes arguments through the end of the command. A direct call uses `[func](a, b)`. To continue an expression after a call, wrap it as `[func @ a, b] + c`.

bind, bind_apply, and binder also accept functions with a receiver. They retain the receiver and fixed arguments, then pass remaining positional arguments to normal and variadic parameters in order. Named arguments are retained. Supplying a receiver or fixed argument twice raises TypeError. unbind_receiver removes only the receiver.

array.sort comparators return a negative, zero, or positive number and must define a consistent order: equality returns zero, reversed arguments reverse the sign, and ordering and equivalence must be transitive and consistent. Comparison order, call count, and results from inconsistent comparators are unspecified. Equal elements retain their original order.

Converting between array and object creates a new mutable value with the any content-type constraint; existing content-type constraints and the frozen flag are not inherited. Shallow copies of the same kind retain their content-type constraints and frozen flag. A constructor applies its second-argument constraints after copying or conversion.

deepcopy validates content constraints on arrays and objects returned by its callback. Invalid recursively transformed elements raise TypeError without partially updating that copy. Frozen copies are rebuilt with validation and retain frozen. Callback effects and already processed containers are not rolled back. The callback runs for each occurrence of numbers, strings, booleans, and null. Reference values are tracked by identity to preserve sharing and cycles.

string.normalize defaults to NFC only when form is omitted. Explicit non-string values, including null, raise TypeError; unknown forms raise ValueError. Only NFC, NFD, NFKC, and NFKD are valid, including for empty input. For string/binary.center, an odd amount of padding with an odd width puts one extra unit on the left; otherwise the extra unit goes on the right. Even padding is split equally.

Invalid encoded bytes or characters not representable in an encoding raise ValueError. This applies to binary/string conversion, percent decoding, and text file/stream I/O. Incorrect argument types raise TypeError.

Invalid Base16/32/64 characters, lengths, or padding raise ValueError. Base16 accepts either case; Base32 accepts uppercase only. Base32/64 require canonical padding and zero unused bits, and reject whitespace and newlines. Percent encoding uses uppercase %XX and %20 for spaces; a plus sign remains a plus sign when decoded.

string.encode/decode support unicode_escape, html_escape, and percent_encode; the default is unicode_escape. Unicode escaping writes DEL as \u007f. Invalid JSON escapes or isolated surrogates raise ValueError; valid surrogate pairs decode to one character. HTML decoding handles nine named references and numeric references in a single pass.

number.to_string and string.to_number accept fmt by position or name. Only omission selects the default conversion. hex/oct/bin support signs and prefixes; unicode converts one code point. A non-string fmt raises TypeError; unsupported value/format combinations raise ValueError. Explicit empty or unknown character encoding names also raise ValueError.

Number-to-binary conversion defaults to unsigned/little; signed uses two’s complement. big/little use the minimum width; big16/little16/big32/little32/big64/little64 use fixed widths. Overflow raises OverflowError; negative unsigned input raises ValueError. After argument evaluation and binding, binary.to_number and the number constructor check the eight-byte maximum before validating options, raising ValueError first for excessive length.

Binary values are displayed as byte_escape text enclosed in <…>. Within containers it is quoted as a JSON string, for example ["<abc>"]. An outer array/object with content constraints displays the type name, content, and content type list. Nested container constraints are not expanded. Display text is separate from restoration code.

array/string/binary.index and find default position to zero; explicit null means the length. index_last also defaults to null. Numeric positions are clamped to the valid length range. Forward search from the end matches only an empty sub; an empty string/binary sub has count length+1. String sub must be string; binary sub may be binary or a byte_escape string. Other types raise TypeError even when empty. Arrays treat different element types as nonmatches.

array.insert/remove default index to zero. Explicit null raises TypeError without changing content. object.set_default checks new values against the same content constraints as a normal write, including built-in and user types. Invalid new values are not stored and existing values and constraints remain. An existing key is neither overwritten nor checked against the proposed value’s type.

Array element assignment validates content constraints before index bounds: both invalid gives TypeError; only an invalid index gives IndexError. object.delete/remove check frozen before key existence, even for missing keys or remove defaults. array.pop/remove also check frozen first: an empty frozen array raises TypeError; an empty mutable array raises IndexError. Failed updates preserve contents, constraints, frozen state, and aliases.

array.map/filter/each check callback callability even on empty arrays and raise TypeError for invalid callbacks. Valid callbacks are not called on empty input; map/filter return an empty array and each returns null. Iteration errors propagate. The methods do not modify the input array or roll back callback effects. array.join defaults separator to an empty string only when omitted; other types, including null, raise TypeError even for an empty array.

string/binary.starts_with defaults position to zero and rejects explicit null with TypeError. ends_with uses length for omitted or null end_position. Numeric positions must be finite integers and are clamped to 0…length. String positions count code points; binary positions count bytes.

split/split_last.maxsplit and replace.count use unlimited processing when omitted or null. Otherwise they require a finite nonnegative integer. Wrong types, NaN, and Infinity raise TypeError; negative integers raise ValueError. split/split_last reject an empty separator before checking the count, so ValueError takes precedence. An empty old value is valid for replace.

The int syntax function and number.int() truncate toward zero. NaN and either Infinity raise ValueError; nonnumbers raise TypeError. Failure preserves the original value, type, and assignment target. Copy types based on number inherit int/round/abs; these methods operate on the underlying number and return a number value. Finite precision and range follow the host.

Built-in methods require self to have the defining base type or one of its copy types. Applying them to another type raises TypeError. For example, `[array length]` cannot be applied to a string. Receiver validation follows argument evaluation/binding and precedes the method body. Failure preserves receiver content, constraints, and frozen state, but argument effects remain. init/init_type use their initialization-frame and owner checks. Native methods also accept registered native-based types. Constructor input rules and user-defined parameter declarations are independent.

## Modules

| Command | Targets and lookup order |
|  --- | --- |
| `import "name"` | For a simple identifier, search beside the interpreter: `modules/name.spoon` → Spoon native extension → `require` lookup for Spoon source |
| `require "path"` | Spoon source only. Resolve a file or URL relative to the calling source. |
| `native_import "name"` | Normal host native import. No priority is given to `modules/`. |

For `import`, Python native candidates are `modules/name.py` or `modules/name/__init__.py`, following Python lookup rules. In JavaScript they are `modules/name.mjs` → `modules/name/index.mjs`. Each module must provide a callable `spoon_setup`.

An `import` request specifying a path or URL skips the official `modules/` lookup. Continue only when a candidate is absent. Syntax, dependency, and initialization errors propagate. The final `require` lookup never loads native code. `.spoon` is not appended implicitly.

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`* => [rx]` receives the public namespace. Import named exports with `import "name" [export_name]`. A single binding name receives `$default`. Without declarations, only initialization runs.

`native_import` support depends on the host language. Named imports retrieve explicit host names. If the host has no module-namespace or default value, that binding form raises an error.

For the same Spoon source, `import` / `require` share a cache. For the same native module, `import` / `native_import` run `spoon_setup` once per VM.

In the browser, the official module directory is searched using HTTP HEAD requests. Only a 404 response means that a candidate is absent. The server must support HEAD and the appropriate ES Modules MIME types.

## regexp

`[rx regexp @ pattern, flags]` creates a pattern. Supported flags are `i`, `m`. Python follows `re` and JavaScript follows `RegExp` syntax, so complex-pattern portability is not guaranteed.

| Method | Main arguments | Result |
|  --- | --- | --- |
| `match` | text, index = 0 | Matched string, or null |
| `test` | text, index = 0 | boolean |
| `search` | text, index = 0 | Match position, or -1 |
| `exec` | text, index = null | Object with match / capture / index / groups, or null |
| `last_index` | None | Next search position |
| `match_all` | text, count = null | Array of matched strings |
| `replace` | replacement, text, count = null | String after replacement |
| `split` | text, maxsplit = null | Array of split parts |

When index is omitted, `exec` continues from the previous position for the same string. A null count/maxsplit means no limit; zero performs no replacements or splits, and negative counts raise an error.

## Extension registration API

Define `spoon_setup(api)` in a native module. Use `api.export_function`, `api.export_type`, and `api.export_syntax` to register exported names. Function parameters are described using Spoon parameter-declaration arrays. Python uses decorators; JavaScript uses callbacks.

The public API also includes `api.SpoonError`, `api.to_array`, `api.to_object`, `api.run`, `api.eval`, `api.environ`. See the matching `modules/regexp.py` / `modules/regexp.mjs` for concrete function, method, and type declarations. These implementations do not import private interpreter modules.

`api.call(callback, ...args)` invokes an extension callback with positional arguments. It does not add JavaScript `this` and preserves Spoon values created by `api.to_array` / `api.to_object`. Return values follow the usual host callback conversion rules; a non-callable target raises TypeError. regexp.replace callbacks take `match, capture, index, text, groups` as five arguments in every implementation. capture/groups are Spoon array/object; unmatched captures are null and the return must be string. Exceptions propagate and callback effects remain. replace itself does not update the search position. The usual host-specific rules for native_callback still apply.

See the runnable example [examples/regexp_callback.spoon](examples/regexp_callback.spoon).

## Host APIs and limitations

The entry points are `Interpreter` and `loads`. `loads(source)` returns the dedicated reader’s decoded structure. `Interpreter.exec(source, label)` performs JSON evaluation. JavaScript execution and drain return Promises; Python APIs are synchronous. At the end of a Python VM’s lifetime, call `host.shutdown()`.

### Host APIs of the five public implementations

Every implementation provides `exec`, `exec_code`, `command`, `eval`, `run`, `Interpreter.dumps`. `eval` accepts decoded values; `run` accepts a sequence of statements. Top-level `dumps` writes JSON values, while `Interpreter.dumps` writes code that restores Spoon values. `loads` reports JSON5DecodeError for invalid source; execution reports SpoonError for language errors.

| Implementation | Reading / JSON output | Execution | I/O completion and shutdown |
|  --- | --- | --- | --- |
| Python | `loads` / `dumps` | Synchronous | `vm.host.drain()` and finally `vm.host.shutdown()` |
| Browser JavaScript | `loads` / `dumps` | Await the Promise | `await vm.drain()`. No host.shutdown API |
| Node.js | `loads` / `dumps` | Await the Promise | `await vm.drain()`. No host.shutdown API |
| Ruby | `Spoon.loads` / `Spoon.dumps` | Synchronous | `vm.drain` and finally `vm.host.shutdown` |
| PHP | `Spoon\loads` / `Spoon\dumps` | Synchronous | `$vm->drain()` and finally `$vm->host->shutdown()` |

PHP completes I/O and success/failure handlers synchronously, returning null. native_callback async and async_function raise UnsupportedOperation. Browser storage, OPFS, and dialogs depend on available browser features. The homepage’s jQuery demo bundles its library locally. See each implementation’s guide for CLI usage and host-specific limitations.

`environ.version` is `"0.0.0"`. `environ.system` and other environment data, file operations, dialogs, and native integration depend on the host. Browser storage and dialogs are subject to browser permissions.

Spoon can invoke host capabilities; it is not a sandbox for isolating untrusted source.

Native display wraps the host string in backticks. If normal string conversion throws, display continues with a generic representation. JavaScript uses `[object Module]` / `[object Object]` and similar type labels, falling back to a typeof-based `[object Function]` / `[object Object]`. Python/Ruby use `<native>` and PHP uses the host type name. Backticks are retained for print, CLI final values, string conversion, and native.to_string. Conversion is not retried and effects are not rolled back. Host termination/interrupt signals outside normal Python/Ruby exceptions are not suppressed. The displayed text may differ between hosts and cannot be used to restore the original value.

## Decoding HTML character references

html_escape decoding restores the nine named references `&lt;` / `&gt;` / `&amp;` / `&quot;` / `&apos;` / `&nbsp;` / `&copy;` / `&reg;` / `&yen;` and numeric references. Names are case-sensitive and require semicolons. Unknown names or names without semicolons remain unchanged; partial-prefix decoding is not performed. `&nbsp;` becomes U+00A0 (nonbreaking space), not an ordinary space. Numeric references support decimal `&#60;` and hexadecimal `&#x3C;` / `&#X3C;` with optional semicolons. References with no digits remain unchanged. Decode once without reinterpreting the result. Zero, surrogates, and out-of-range values become U+FFFD. The legacy Windows-1252 mapping is retained; other controls and noncharacters are preserved. This is not an HTML document or attribute parser.

string.encode/decode support unicode_escape, html_escape, and percent_encode. Other formats raise ValueError.

Base32/Base64 decoding requires unused trailing bits to be zero. Nonzero bits raise `ValueError`.

## Exponentiation and HTTP forms

For built-in number, `**` raises ZeroDivisionError for zero to a negative power, and ValueError for a negative base with a finite noninteger exponent. User-defined operator members take precedence.

When file_request data is an object, values must be string/number/boolean/null. Booleans use `true` / `false` and null uses `null`. Finite numbers expand exponent notation into decimal, remove unnecessary trailing fractional zeroes, and convert negative zero to `0`. Nonfinite numbers use `NaN` / `Infinity` / `-Infinity`. Numeric precision and range follow the host.

array/object/binary and similar field values raise TypeError. Keys and values use UTF-8; spaces become `+` and characters other than ASCII alphanumerics and `-._~` are encoded with uppercase `%HH`. Unless specified, Content-Type is application/x-www-form-urlencoded. The rules apply to GET and POST; field order is not significant. Send compound data explicitly with json_stringify and contentType.

PHP completes success/failure I/O synchronously and returns null. Async native callbacks and async_function raise UnsupportedOperation. For PHP strings, array references, and named native_import restrictions, see the [PHP guide](php/README.en.md).
