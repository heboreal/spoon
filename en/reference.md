# Spoon Reference


Japanese · [English](../release/REFERENCE.en.md)

Version 0.0.0. Python 3.12+ / browser ES2022 / Node.js 22+ / Ruby 4.0+ / PHP 8.4+.

For host-specific usage, see the [Node.js guide](usage-nodejs.html), [Ruby guide](usage-ruby.html), [PHP guide](usage-php.html).

## Source and evaluation

JSON arrays represent code. If a document is an array beginning with `"spoon"` or `":"`, the remaining elements are evaluated in order. Other JSON documents are data.

```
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

```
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

```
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

```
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

```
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

See the runnable example [examples/regexp_callback.spoon](../release/examples/regexp_callback.spoon).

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

PHP completes success/failure I/O synchronously and returns null. Async native callbacks and async_function raise UnsupportedOperation. For PHP strings, array references, and named native_import restrictions, see the [PHP guide](usage-php.html).

## Reading arguments and calls

Call a syntax function with ` [name arguments…] `, a type constructor with ` [type @ arguments…] `, and a bound type method with ` [value.method @ arguments…] ` or ` value.method(arguments…); `. A method obtained from a type receives self first, as in `[array length @ [items]]`. Receivers must have the defining base type or a copy type.

Method argument lists omit self. Normal parameters accept positional and named arguments. `…values` and other variadic parameters accept positional arguments only. An omitted parameter selects its default behavior and need not be equivalent to explicit null. Duplicate/unknown named arguments and incorrect argument counts raise TypeError.

Syntax-function parameter names are explanatory. Normal value arguments are evaluated once. “Whole expression” evaluates the remaining elements as one expression; “unevaluated” means interpreted later as declarations or code. Reference variables with `[name]` and wrap an expression passed as a normal argument in `(: …)`.

For native values, `.` accesses host attributes. Call Spoon native type methods using `...` or a type-based call such as `[native to_spoon @ [value]]`. Host function signatures themselves are not listed here.

| Argument | Type and meaning |
|  --- | --- |
| index / position / start / end | Usually a finite integer number. String positions count code points; binary positions count bytes. Negative indices, bounds, and null follow each function’s rules. |
| step | Nonzero integer. Negative values reverse direction. |
| size | Positive integer for chunk; -1 (unlimited) or a nonnegative integer for stream.read/read_line. |
| count / maxsplit | Count. Text/regexp processing uses null for unlimited and zero for no changes/splits. Negative values raise ValueError; nonintegers raise TypeError. |
| sub / old / new / prefix / suffix / separator | String for string methods; binary or a byte_escape string for binary methods. Array search accepts any Spoon value. |
| width / fillchar | Integer width. fillchar is one character/byte; null means a space. |
| callback | Callable Spoon function. Arrays pass one element at a time; deepcopy passes one value at a time. |
| compare | Function taking two values and returning a negative, zero, or positive number. Comparison order and count are unspecified. |
| other / others | Object for object set operations; array for array.extend. |
| types | Content type names, type objects, or lists of them. frozen prevents changes. Namespace constraints use an object keyed by variable name. |
| serialize | Boolean: true for restoration code, false for JSON output code. |
| fmt | hex/oct/bin/unicode for number→string and string→number. Omit for normal conversion. |
| encoding | Character encoding name or supported format. Empty/unknown names raise ValueError; nonstrings raise TypeError. |
| …options (conversion) | number→binary accepts "signed" and "big"/"little", or fixed widths "big16"/"little16"/"big32"/"little32"/"big64"/"little64". binary→number accepts "signed" and "big"/"little". string→binary accepts encoding. Omit unused formats. |

### File and JSON options

| Operation | Main keys and defaults |
|  --- | --- |
| file_open | mode defaults to r for a path and w+ for null. Supports r/w/a/r+/w+/a+ with optional b. encoding="utf-8", newline=null. |
| file_read / file_write | mode defaults to r/w respectively. encoding="utf-8", newline=null. b selects binary. Relative paths resolve from the current source location. |
| file_request | method defaults to GET without data and POST with data; only GET/POST are supported. headers={}, optional data/contentType, timeout=30000 ms. Object data uses the common string/number/boolean/null form-encoding rules. |
| require | cache=true, optional name, drive="". Reads Spoon source only. |
| json_parse | Parse with the dedicated JSON5 reader and evaluate restoration code. Observe quotation rules when keeping values as data. |
| json_stringify | indent controls line breaks and indentation. Uses to_json_code with serialize=false. |
| json_serialize | JSON text (string) containing restoration code. json_parse can restore binary, type constraints, and other supported values. |

I/O accepts `success {…;}` / `failure {…;}` / `catch {…;}` / `finally {…;}`. The operation’s value or error information becomes the previous value `[<>]`. With handlers, the language-level return is null. Await host drain for asynchronous Python/Ruby/JavaScript work; PHP completes handlers synchronously. Exception effects and consumed iterators are not rolled back.

Each example below is an independent program. file_read/file_write create reference-demo.txt. The require helper is reference-helper.spoon containing `spoon; answer = 42;`. file_request needs a local HTTP server. Apart from host-specific native_import, the examples use syntax shared by all five public implementations.

## Syntax function and type method index

57 standard syntax functions and 228 type methods. Constructors, def, gettext, and regexp are also listed. Each link leads to arguments, returns, behavior, and an example.

**Syntax functions**

[Empty string](reference.html#%E6%A7%8B%E6%96%87-01-%E7%A9%BA%E6%96%87%E5%AD%97%E5%88%97) / [//](reference.html#%E6%A7%8B%E6%96%87-02) / [!!](reference.html#%E6%A7%8B%E6%96%87-03) / [%%](reference.html#%E6%A7%8B%E6%96%87-04) / [:](reference.html#%E6%A7%8B%E6%96%87-05) / [::](reference.html#%E6%A7%8B%E6%96%87-06) / [abs](reference.html#%E6%A7%8B%E6%96%87-07-abs) / [pos](reference.html#%E6%A7%8B%E6%96%87-08-pos) / [neg](reference.html#%E6%A7%8B%E6%96%87-09-neg) / [not](reference.html#%E6%A7%8B%E6%96%87-10-not) / [inv](reference.html#%E6%A7%8B%E6%96%87-11-inv) / [int](reference.html#%E6%A7%8B%E6%96%87-12-int) / [alert](reference.html#%E6%A7%8B%E6%96%87-13-alert) / [confirm](reference.html#%E6%A7%8B%E6%96%87-14-confirm) / [input](reference.html#%E6%A7%8B%E6%96%87-15-input) / [bind](reference.html#%E6%A7%8B%E6%96%87-16-bind) / [bind_apply](reference.html#%E6%A7%8B%E6%96%87-17-bind_apply) / [binder](reference.html#%E6%A7%8B%E6%96%87-18-binder) / [unbind_receiver](reference.html#%E6%A7%8B%E6%96%87-19-unbind_receiver) / [compile](reference.html#%E6%A7%8B%E6%96%87-20-compile) / [callable](reference.html#%E6%A7%8B%E6%96%87-21-callable) / [break](reference.html#%E6%A7%8B%E6%96%87-22-break) / [continue](reference.html#%E6%A7%8B%E6%96%87-23-continue) / [return](reference.html#%E6%A7%8B%E6%96%87-24-return) / [deepcopy](reference.html#%E6%A7%8B%E6%96%87-25-deepcopy) / [delete](reference.html#%E6%A7%8B%E6%96%87-26-delete) / [environ](reference.html#%E6%A7%8B%E6%96%87-27-environ) / [eval](reference.html#%E6%A7%8B%E6%96%87-28-eval) / [exec](reference.html#%E6%A7%8B%E6%96%87-29-exec) / [run](reference.html#%E6%A7%8B%E6%96%87-30-run) / [spoon](reference.html#%E6%A7%8B%E6%96%87-31-spoon) / [for](reference.html#%E6%A7%8B%E6%96%87-32-for) / [while](reference.html#%E6%A7%8B%E6%96%87-33-while) / [if](reference.html#%E6%A7%8B%E6%96%87-34-if) / [format](reference.html#%E6%A7%8B%E6%96%87-35-format) / [import](reference.html#%E6%A7%8B%E6%96%87-36-import) / [require](reference.html#%E6%A7%8B%E6%96%87-37-require) / [json_parse](reference.html#%E6%A7%8B%E6%96%87-38-json_parse) / [json_stringify](reference.html#%E6%A7%8B%E6%96%87-39-json_stringify) / [json_serialize](reference.html#%E6%A7%8B%E6%96%87-40-json_serialize) / [native_eval](reference.html#%E6%A7%8B%E6%96%87-41-native_eval) / [native_import](reference.html#%E6%A7%8B%E6%96%87-42-native_import) / [native_callback](reference.html#%E6%A7%8B%E6%96%87-43-native_callback) / [print](reference.html#%E6%A7%8B%E6%96%87-44-print) / [printf](reference.html#%E6%A7%8B%E6%96%87-45-printf) / [sprintf](reference.html#%E6%A7%8B%E6%96%87-46-sprintf) / [product](reference.html#%E6%A7%8B%E6%96%87-47-product) / [range](reference.html#%E6%A7%8B%E6%96%87-48-range) / [zip](reference.html#%E6%A7%8B%E6%96%87-49-zip) / [throw](reference.html#%E6%A7%8B%E6%96%87-50-throw) / [try](reference.html#%E6%A7%8B%E6%96%87-51-try) / [type](reference.html#%E6%A7%8B%E6%96%87-52-type) / [file_open](reference.html#%E6%A7%8B%E6%96%87-53-file_open) / [file_close](reference.html#%E6%A7%8B%E6%96%87-54-file_close) / [file_read](reference.html#%E6%A7%8B%E6%96%87-55-file_read) / [file_write](reference.html#%E6%A7%8B%E6%96%87-56-file_write) / [file_request](reference.html#%E6%A7%8B%E6%96%87-57-file_request)

**Type constructors**

[null()](reference.html#null-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [boolean()](reference.html#boolean-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [number()](reference.html#number-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [string()](reference.html#string-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [binary()](reference.html#binary-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [array()](reference.html#array-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [object()](reference.html#object-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [namespace()](reference.html#namespace-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [function()](reference.html#function-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [type()](reference.html#type-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [native()](reference.html#native-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [iterator()](reference.html#iterator-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF) / [stream()](reference.html#stream-%E3%82%B3%E3%83%B3%E3%82%B9%E3%83%88%E3%83%A9%E3%82%AF%E3%82%BF)

**Function definitions and standard functions**

[def](reference.html#def) / [gettext](reference.html#gettext)

**null methods**

[null.to_string](reference.html#null-to_string) / [null.copy](reference.html#null-copy) / [null.init](reference.html#null-init) / [null.init_type](reference.html#null-init_type) / [null.to_json_code](reference.html#null-to_json_code)

**boolean methods**

[boolean.to_string](reference.html#boolean-to_string) / [boolean.copy](reference.html#boolean-copy) / [boolean.init](reference.html#boolean-init) / [boolean.init_type](reference.html#boolean-init_type) / [boolean.to_json_code](reference.html#boolean-to_json_code) / [boolean.to_number](reference.html#boolean-to_number)

**number methods**

[number.to_string](reference.html#number-to_string) / [number.copy](reference.html#number-copy) / [number.init](reference.html#number-init) / [number.init_type](reference.html#number-init_type) / [number.to_json_code](reference.html#number-to_json_code) / [number.round](reference.html#number-round) / [number.int](reference.html#number-int) / [number.abs](reference.html#number-abs) / [number.to_binary](reference.html#number-to_binary)

**string methods**

[string.to_string](reference.html#string-to_string) / [string.copy](reference.html#string-copy) / [string.length](reference.html#string-length) / [string.is_empty](reference.html#string-is_empty) / [string.init](reference.html#string-init) / [string.init_type](reference.html#string-init_type) / [string.to_json_code](reference.html#string-to_json_code) / [string.to_iterator](reference.html#string-to_iterator) / [string.is_reiterable](reference.html#string-is_reiterable) / [string.to_array](reference.html#string-to_array) / [string.to_binary](reference.html#string-to_binary) / [string.to_number](reference.html#string-to_number) / [string.normalize](reference.html#string-normalize) / [string.encode](reference.html#string-encode) / [string.decode](reference.html#string-decode) / [string.get](reference.html#string-get) / [string.index](reference.html#string-index) / [string.index_last](reference.html#string-index_last) / [string.find](reference.html#string-find) / [string.count](reference.html#string-count) / [string.slice](reference.html#string-slice) / [string.reverse](reference.html#string-reverse) / [string.repeat](reference.html#string-repeat) / [string.chunk](reference.html#string-chunk) / [string.chunk_exact](reference.html#string-chunk_exact) / [string.starts_with](reference.html#string-starts_with) / [string.ends_with](reference.html#string-ends_with) / [string.trim](reference.html#string-trim) / [string.trim_start](reference.html#string-trim_start) / [string.trim_end](reference.html#string-trim_end) / [string.remove_prefix](reference.html#string-remove_prefix) / [string.remove_suffix](reference.html#string-remove_suffix) / [string.replace](reference.html#string-replace) / [string.split](reference.html#string-split) / [string.split_last](reference.html#string-split_last) / [string.partition](reference.html#string-partition) / [string.partition_last](reference.html#string-partition_last) / [string.pad_start](reference.html#string-pad_start) / [string.pad_end](reference.html#string-pad_end) / [string.center](reference.html#string-center) / [string.lower](reference.html#string-lower) / [string.upper](reference.html#string-upper)

**binary methods**

[binary.to_string](reference.html#binary-to_string) / [binary.copy](reference.html#binary-copy) / [binary.length](reference.html#binary-length) / [binary.is_empty](reference.html#binary-is_empty) / [binary.init](reference.html#binary-init) / [binary.init_type](reference.html#binary-init_type) / [binary.to_json_code](reference.html#binary-to_json_code) / [binary.to_iterator](reference.html#binary-to_iterator) / [binary.is_reiterable](reference.html#binary-is_reiterable) / [binary.to_array](reference.html#binary-to_array) / [binary.to_number](reference.html#binary-to_number) / [binary.get](reference.html#binary-get) / [binary.index](reference.html#binary-index) / [binary.index_last](reference.html#binary-index_last) / [binary.find](reference.html#binary-find) / [binary.count](reference.html#binary-count) / [binary.slice](reference.html#binary-slice) / [binary.reverse](reference.html#binary-reverse) / [binary.repeat](reference.html#binary-repeat) / [binary.chunk](reference.html#binary-chunk) / [binary.chunk_exact](reference.html#binary-chunk_exact) / [binary.starts_with](reference.html#binary-starts_with) / [binary.ends_with](reference.html#binary-ends_with) / [binary.trim](reference.html#binary-trim) / [binary.trim_start](reference.html#binary-trim_start) / [binary.trim_end](reference.html#binary-trim_end) / [binary.remove_prefix](reference.html#binary-remove_prefix) / [binary.remove_suffix](reference.html#binary-remove_suffix) / [binary.replace](reference.html#binary-replace) / [binary.split](reference.html#binary-split) / [binary.split_last](reference.html#binary-split_last) / [binary.partition](reference.html#binary-partition) / [binary.partition_last](reference.html#binary-partition_last) / [binary.pad_start](reference.html#binary-pad_start) / [binary.pad_end](reference.html#binary-pad_end) / [binary.center](reference.html#binary-center) / [binary.lower](reference.html#binary-lower) / [binary.upper](reference.html#binary-upper)

**array methods**

[array.to_string](reference.html#array-to_string) / [array.copy](reference.html#array-copy) / [array.length](reference.html#array-length) / [array.is_empty](reference.html#array-is_empty) / [array.set_type](reference.html#array-set_type) / [array.init](reference.html#array-init) / [array.init_type](reference.html#array-init_type) / [array.to_json_code](reference.html#array-to_json_code) / [array.to_iterator](reference.html#array-to_iterator) / [array.is_reiterable](reference.html#array-is_reiterable) / [array.to_object](reference.html#array-to_object) / [array.get](reference.html#array-get) / [array.index](reference.html#array-index) / [array.index_last](reference.html#array-index_last) / [array.find](reference.html#array-find) / [array.count](reference.html#array-count) / [array.slice](reference.html#array-slice) / [array.reverse](reference.html#array-reverse) / [array.repeat](reference.html#array-repeat) / [array.chunk](reference.html#array-chunk) / [array.chunk_exact](reference.html#array-chunk_exact) / [array.sort](reference.html#array-sort) / [array.map](reference.html#array-map) / [array.filter](reference.html#array-filter) / [array.each](reference.html#array-each) / [array.join](reference.html#array-join) / [array.push](reference.html#array-push) / [array.insert](reference.html#array-insert) / [array.remove](reference.html#array-remove) / [array.extend](reference.html#array-extend) / [array.delete](reference.html#array-delete) / [array.pop](reference.html#array-pop) / [array.clear](reference.html#array-clear) / [array.sum](reference.html#array-sum) / [array.min](reference.html#array-min) / [array.max](reference.html#array-max)

**object methods**

[object.to_string](reference.html#object-to_string) / [object.copy](reference.html#object-copy) / [object.length](reference.html#object-length) / [object.is_empty](reference.html#object-is_empty) / [object.set_type](reference.html#object-set_type) / [object.init](reference.html#object-init) / [object.init_type](reference.html#object-init_type) / [object.to_json_code](reference.html#object-to_json_code) / [object.to_iterator](reference.html#object-to_iterator) / [object.is_reiterable](reference.html#object-is_reiterable) / [object.to_array](reference.html#object-to_array) / [object.get](reference.html#object-get) / [object.has_key](reference.html#object-has_key) / [object.set_default](reference.html#object-set_default) / [object.remove](reference.html#object-remove) / [object.delete](reference.html#object-delete) / [object.update](reference.html#object-update) / [object.keys_equal](reference.html#object-keys_equal) / [object.is_subset](reference.html#object-is_subset) / [object.is_superset](reference.html#object-is_superset) / [object.is_disjoint](reference.html#object-is_disjoint) / [object.union](reference.html#object-union) / [object.union_update](reference.html#object-union_update) / [object.intersection](reference.html#object-intersection) / [object.intersection_update](reference.html#object-intersection_update) / [object.difference](reference.html#object-difference) / [object.difference_update](reference.html#object-difference_update) / [object.symmetric_difference](reference.html#object-symmetric_difference) / [object.symmetric_difference_update](reference.html#object-symmetric_difference_update) / [object.keys](reference.html#object-keys) / [object.values](reference.html#object-values) / [object.items](reference.html#object-items) / [object.clear](reference.html#object-clear)

**namespace methods**

[namespace.to_string](reference.html#namespace-to_string) / [namespace.copy](reference.html#namespace-copy) / [namespace.length](reference.html#namespace-length) / [namespace.set_type](reference.html#namespace-set_type) / [namespace.init](reference.html#namespace-init) / [namespace.init_type](reference.html#namespace-init_type) / [namespace.to_json_code](reference.html#namespace-to_json_code) / [namespace.to_iterator](reference.html#namespace-to_iterator) / [namespace.is_reiterable](reference.html#namespace-is_reiterable) / [namespace.to_array](reference.html#namespace-to_array) / [namespace.to_object](reference.html#namespace-to_object)

**function methods**

[function.to_string](reference.html#function-to_string) / [function.init](reference.html#function-init) / [function.init_type](reference.html#function-init_type) / [function.to_json_code](reference.html#function-to_json_code)

**type methods**

[type.to_string](reference.html#type-to_string) / [type.copy](reference.html#type-copy) / [type.set_type](reference.html#type-set_type) / [type.init](reference.html#type-init) / [type.init_type](reference.html#type-init_type) / [type.to_json_code](reference.html#type-to_json_code)

**native methods**

[native.to_string](reference.html#native-to_string) / [native.init](reference.html#native-init) / [native.init_type](reference.html#native-init_type) / [native.to_json_code](reference.html#native-to_json_code) / [native.can_convert](reference.html#native-can_convert) / [native.is_array](reference.html#native-is_array) / [native.is_object](reference.html#native-is_object) / [native.is_callable](reference.html#native-is_callable) / [native.to_spoon](reference.html#native-to_spoon) / [native.to_iterator](reference.html#native-to_iterator)

**iterator methods**

[iterator.to_string](reference.html#iterator-to_string) / [iterator.init](reference.html#iterator-init) / [iterator.init_type](reference.html#iterator-init_type) / [iterator.to_json_code](reference.html#iterator-to_json_code) / [iterator.to_iterator](reference.html#iterator-to_iterator) / [iterator.is_reiterable](reference.html#iterator-is_reiterable) / [iterator.to_array](reference.html#iterator-to_array) / [iterator.to_object](reference.html#iterator-to_object) / [iterator.next](reference.html#iterator-next)

**stream methods**

[stream.to_string](reference.html#stream-to_string) / [stream.init](reference.html#stream-init) / [stream.init_type](reference.html#stream-init_type) / [stream.to_json_code](reference.html#stream-to_json_code) / [stream.to_iterator](reference.html#stream-to_iterator) / [stream.to_array](reference.html#stream-to_array) / [stream.read](reference.html#stream-read) / [stream.read_line](reference.html#stream-read_line) / [stream.write](reference.html#stream-write) / [stream.write_all](reference.html#stream-write_all) / [stream.seek](reference.html#stream-seek) / [stream.truncate](reference.html#stream-truncate) / [stream.read_all](reference.html#stream-read_all) / [stream.flush](reference.html#stream-flush) / [stream.tell](reference.html#stream-tell) / [stream.is_closed](reference.html#stream-is_closed) / [stream.is_readable](reference.html#stream-is_readable) / [stream.is_writable](reference.html#stream-is_writable) / [stream.is_seekable](reference.html#stream-is_seekable)

**regexp module**

[regexp.init](reference.html#regexp-init) / [regexp.match](reference.html#regexp-match) / [regexp.test](reference.html#regexp-test) / [regexp.search](reference.html#regexp-search) / [regexp.exec](reference.html#regexp-exec) / [regexp.last_index](reference.html#regexp-last_index) / [regexp.match_all](reference.html#regexp-match_all) / [regexp.replace](reference.html#regexp-replace) / [regexp.split](reference.html#regexp-split)

### Syntax functions

#### Syntax 01 · Empty string

**Arguments:** value… (zero or more). Evaluate each value and create an array.

**Returns:** array

**Behavior:** Evaluate every argument once to create an array. Also useful for creating data arrays whose first element is a string.

```
spoon;
print ["", "red", "blue"];
```

#### Syntax 02 · //

**Arguments:** Any unevaluated elements. Ignore all arguments and return the previous value. Quote the name in source.

**Returns:** Previous value

**Behavior:** Ignore arguments without evaluating them. Supports both source-level // comments and the quoted syntax-function name.

```
spoon;
: 42;
["//", [throw "Ignored"]];
print;
```

#### Syntax 03 · !!

**Arguments:** command, handler…. command is a code array. Interpret the unevaluated handler only on failure; see the shorthand try forms.

**Returns:** The command result or selected handler result

**Behavior:** Shorthand for try: run command and invoke the handler only if command throws an exception.

```
spoon;
print [!! [throw "ExampleError"] [":", "caught"]];
```

#### Syntax 04 · %%

**Arguments:** template, value…. template is string. Translate through gettext, then apply % formatting.

**Returns:** string

**Behavior:** Translate the template with gettext, then apply % formatting. The default gettext returns its input unchanged.

```
spoon;
print [%% "Hello, %s!", "Spoon"];
```

#### Syntax 05 · :

**Arguments:** Whole expression. Begin evaluation with normal operator precedence.

**Returns:** Expression result

**Behavior:** Evaluate the remaining elements as one expression. Use for expressions beginning with a value or explicit grouping.

```
spoon;
print [: 2 + 3 * 4];
```

#### Syntax 06 · ::

**Arguments:** Unevaluated first value, optional remaining expression. Quote/copy the first value, then evaluate the continuation.

**Returns:** Quoted value or continuation result

**Behavior:** Copy the first value without executing it as code; evaluate any continuation as an expression.

```
spoon;
data = [:: [print "not executed"]];
print [data];
```

#### Syntax 07 · abs

**Arguments:** Optional whole expression (defaults to previous value). Return the number’s absolute value.

**Returns:** number

**Behavior:** Return a number’s absolute value; use the previous value if omitted.

```
spoon;
print [abs 3 - 8];
```

#### Syntax 08 · pos

**Arguments:** Optional whole expression (previous value). Apply unary plus to a number.

**Returns:** number

**Behavior:** Apply unary plus. Use the previous value if omitted.

```
spoon;
print [pos -3];
```

#### Syntax 09 · neg

**Arguments:** Optional whole expression (previous value). Negate a number.

**Returns:** number

**Behavior:** Negate a number. Use the previous value if omitted.

```
spoon;
print [neg 3];
```

#### Syntax 10 · not

**Arguments:** Optional whole expression (previous value). Negate a boolean.

**Returns:** boolean

**Behavior:** Negate a boolean without implicit numeric truth conversion.

```
spoon;
print [not false];
```

#### Syntax 11 · inv

**Arguments:** Optional whole expression (previous value). Invert an integer number’s bits.

**Returns:** number

**Behavior:** Invert the bits of an integer.

```
spoon;
print [inv 3];
```

#### Syntax 12 · int

**Arguments:** Optional whole expression (previous value). Truncate a number toward zero.

**Returns:** number

**Behavior:** Truncate the fractional part of a finite number toward zero. NaN/Infinity raise ValueError.

```
spoon;
print [int -3.8];
```

#### Syntax 13 · alert

**Arguments:** message (string). Display and return the same message.

**Returns:** Displayed message (string)

**Behavior:** Use the host’s interactive display: browser dialog or CLI host facilities.

**Environment:** Displays an interactive message.

```
spoon;
print [alert "Hello, Spoon!"];
```

#### Syntax 14 · confirm

**Arguments:** message (string). Return boolean.

**Returns:** boolean

**Behavior:** Read a confirmation from the host.

**Environment:** Requires interactive input.

```
spoon;
print [confirm "Continue?"];
```

#### Syntax 15 · input

**Arguments:** message (string). Return the input string.

**Returns:** string

**Behavior:** Read interactive host input. Cancellation and interruption follow host rules.

**Environment:** Requires interactive input.

```
spoon;
print [input "Your name?"];
```

#### Syntax 16 · bind

**Arguments:** function_value, value… (zero or more). Fix positional arguments; a container is one value. Also binds receivers for host call hooks.

**Returns:** function

**Behavior:** Create a partially applied Spoon function by fixing its leading positional arguments. Leave the original function unchanged.

```
spoon;
add = def (first, second) {
    return [first] + [second];
};
add10 = [bind [add], 10];
print [add10 @ 5];
```

#### Syntax 17 · bind_apply

**Arguments:** function_value, container… (zero or more). Expand arrays into positional arguments and objects into named arguments, then fix them. Arrays precede objects. Later objects overwrite duplicate keys.

**Returns:** function

**Behavior:** Expand array positional arguments and object named arguments to fix parameters. Arrays must precede objects.

```
spoon;
add = def (first, second) {
    return [first] + [second];
};
add10 = [bind_apply [add], {first: 10}];
print [add10 @ 5];
```

#### Syntax 18 · binder

**Arguments:** function_value, parameter_declaration… (zero or more). Evaluate only the target; leave declarations unevaluated. Declarations may include types/defaults; defaults are evaluated at creation. Variadic parameters cannot be fixed.

**Returns:** function that creates partially applied functions

**Behavior:** Use unevaluated declarations to select parameters to fix. Defaults are evaluated when the factory is created. Variadic parameters themselves cannot be fixed.

```
spoon;
add = def (first, second) {
    return [first] + [second];
};
make_add = [binder [add], first];
add10 = [make_add @ 10];
print [add10 @ 5];
```

#### Syntax 19 · unbind_receiver

**Arguments:** function_value (Spoon function). Remove receiver binding and retain fixed partial arguments.

**Returns:** function

**Behavior:** Remove only a bound receiver, keeping fixed partial arguments.

```
spoon;
multiply = def (self, item) {
    return [self factor] * [item];
};
object_value = {factor: 10, multiply: [multiply]};
bound = [object_value multiply];
plain = [unbind_receiver [bound]];
print [plain @ [object_value], 3];
```

#### Syntax 20 · compile

**Arguments:** function_value. Compile a Spoon function.

**Returns:** Compiled function

**Behavior:** Compile and return a Spoon function. Language-level results match interpreted execution.

```
spoon;
square = def (value) {
    return [value] ** 2;
};
compiled = [compile [square]];
print [compiled @ 4];
```

#### Syntax 21 · callable

**Arguments:** Optional whole expression (previous value). Return whether it is callable without invoking it.

**Returns:** boolean

**Behavior:** Check whether an expression result is callable, without calling it.

```
spoon;
print [callable [number]];
print [callable 42];
```

#### Syntax 22 · break

**Arguments:** Optional whole expression (previous value). End the loop; evaluate once. Cannot cross a function boundary.

**Returns:** Loop result (control transfers immediately)

**Behavior:** End the current loop. Cannot be used outside a loop or across function boundaries.

```
spoon;
for (range 5) => [i] {
    if ([i] == 2) {
        break [i];
    };
    print [i];
};
```

#### Syntax 23 · continue

**Arguments:** Optional whole expression (previous value). Continue the loop; while uses the value for the next condition’s previous value; for does not adopt it as its result.

**Returns:** Continuation value (control transfers to the next iteration)

**Behavior:** Skip the rest of the body. while uses the continuation value for the next condition’s previous value; for does not adopt it as its result.

```
spoon;
for (range 4) => [i] {
    if ([i] == 1) {
        continue;
    };
    print [i];
};
```

#### Syntax 24 · return

**Arguments:** Optional whole expression (previous value). Return from the function, evaluating once. Using it outside a function raises SyntaxError.

**Returns:** Function return value (ends the function)

**Behavior:** Return the following expression and exit the function. Defaults to the previous value. Using it outside a function raises SyntaxError.

```
spoon;
answer = def () {
    return 42;
};
print [answer @];
```

#### Syntax 25 · deepcopy

**Arguments:** value, optional callback. The callback accepts one value and performs the shallow copy.

**Returns:** Deep-copied value

**Behavior:** Recursively copy arrays/objects while preserving sharing and cycles. The callback performs shallow copying and is called for every primitive occurrence. Content constraints are validated.

```
spoon;
original = [[1, 2], [3]];
cloned = [deepcopy [original]];
print [cloned];
```

#### Syntax 26 · delete

**Arguments:** Unevaluated variable reference. local/outer/global are allowed; subscripts are not.

**Returns:** Previous value

**Behavior:** Delete an unevaluated variable reference. Supports local/outer/global, but not subscripts.

```
spoon;
temporary = 3;
delete [temporary];
print "deleted";
```

#### Syntax 27 · environ

**Arguments:** No arguments. Return environment information.

**Returns:** object

**Behavior:** Return version, system, platform, language, source location, and other environment information. Values and additional fields vary by host.

```
spoon;
environment = [environ];
print [environment version];
```

#### Syntax 28 · eval

**Arguments:** code… (zero or more). Execute unevaluated code sequentially in a child namespace.

**Returns:** Last code result

**Behavior:** Evaluate code in a child namespace without adding its local variables outside.

```
spoon;
print [eval {
    temporary = 5;
    : [temporary] * 2;
}];
```

#### Syntax 29 · exec

**Arguments:** document… (zero or more). Evaluate unevaluated JSON documents sequentially in a child namespace.

**Returns:** Last document result

**Behavior:** Evaluate JSON documents in a child namespace, executing arrays beginning with spoon or :.

```
spoon;
print [exec [spoon, [":", 2, "+", 3]]];
```

#### Syntax 30 · run

**Arguments:** code… (zero or more). Execute unevaluated code sequentially in the current namespace.

**Returns:** Last code result

**Behavior:** Execute unevaluated code sequentially in the current namespace.

```
spoon;
run {
    answer = 42;
};
print [answer];
```

#### Syntax 31 · spoon

**Arguments:** code… (zero or more). Execute in the current namespace; also the document entry point.

**Returns:** Last code result

**Behavior:** The document entry point for executing code in the current namespace.

```
spoon;
answer = 42;
print [answer];
```

#### Syntax 32 · for

**Arguments:** iterable, `=>` reference / `=>>` declarations, code. Evaluate iterable once; leave targets and code unevaluated. Wrap an iterator expression in its own command.

**Returns:** Last loop value (or the value supplied to break)

**Behavior:** Evaluate iterable once and iterate it. => receives one value; =>> unpacks it.

```
spoon;
for (range 1, 4) => [i] {
    print [i];
};
```

#### Syntax 33 · while

**Arguments:** condition, code. Evaluate condition each iteration; leave code unevaluated.

**Returns:** Last body value, or break value

**Behavior:** Run the body while the condition is true. Reevaluate it each iteration; a boolean is required.

```
spoon;
count = 0;
while ([count] < 3) {
    print [count];
    count = [count] + 1;
};
```

#### Syntax 34 · if

**Arguments:** condition, code, (`elif`, condition, code)…?, (`else`, code)? Conditions inside parentheses are expressions. Execute only the first true branch.

**Returns:** Last value of the selected branch, or previous value if none matches

**Behavior:** Evaluate if/elif conditions in order and run only the first true branch. else is optional.

```
spoon;
if (3 > 2) {
    print "yes";
} else {
    print "no";
};
```

#### Syntax 35 · format

**Arguments:** template, value…. Evaluate Spoon code inside the template’s `{…}`. Store values in `$1` / `$2` and subsequent numbered variables.

**Returns:** string

**Behavior:** Evaluate {…} in a template as Spoon code. Subsequent arguments are available as $1, $2, and so on.

```
spoon;
print [format "answer={$1 + 1}", 41];
```

#### Syntax 36 · import

**Arguments:** module_path, optional declarations. Evaluate the path only; declarations are unevaluated. Prefer modules/ Spoon sources and native extensions, then fall back to require-style Spoon source loading.

**Returns:** namespace (loaded module)

**Behavior:** Prefer Spoon source in modules/, then a Spoon native extension. If neither exists, resolve Spoon source as require does. Bind declared public exports in the current scope.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

#### Syntax 37 · require

**Arguments:** path, optional options (empty object). Evaluate values and load the module.

**Returns:** namespace

**Behavior:** Load Spoon source only. Supports cache, name, and drive options; native modules are excluded.

**Environment:** Place reference-helper.spoon in the same directory before running.

```
spoon;
module = [require "./reference-helper.spoon", {}];
print [module answer];
```

#### Syntax 38 · json_parse

**Arguments:** text (string), optional options (object). Parse and evaluate restoration code.

**Returns:** Parsed/restored Spoon value

**Behavior:** Parse with the dedicated JSON5 reader and evaluate restoration code. This does not isolate untrusted code.

```
spoon;
item = [json_parse `{"name":"Spoon"}`];
print [item name];
```

#### Syntax 39 · json_stringify

**Arguments:** value, optional options (object). Return a JSON string.

**Returns:** string

**Behavior:** Convert a value to JSON text. Options include indent.

```
spoon;
print [json_stringify {name: "Spoon"}];
```

#### Syntax 40 · json_serialize

**Arguments:** value, optional options (object). Return JSON text containing executable restoration code.

**Returns:** string (JSON restoration text)

**Behavior:** Wrap to_json_code(true) in [spoon, code] and serialize it to text. json_parse restores it. to_json_code itself returns a JSON value structure.

```
spoon;
encoded = [json_serialize [binary @ "abc"]];
restored = [json_parse [encoded]];
print [restored];
```

#### Syntax 41 · native_eval

**Arguments:** source (string). Evaluate a host-language expression.

**Returns:** native

**Behavior:** Evaluate an expression written in the host language. Source is host-specific.

```
spoon;
result = [native_eval "1 + 2"];
print [native to_spoon @ [result]];
```

#### Syntax 42 · native_import

**Arguments:** module_name, optional declarations. Evaluate only module_name; declarations are unevaluated. Use host loading rules.

**Returns:** native (host module)

**Behavior:** Load a module using host rules, without prioritizing modules/. Supports named, default, and namespace forms; unsupported forms raise errors.

**Environment:** Python example. JavaScript, Node.js, Ruby, and PHP require their own host module names and export names.

```
spoon;
native_import "math" [sqrt];
print [sqrt @ 9];
```

#### Syntax 43 · native_callback

**Arguments:** mode?, function_value, (`catch`, code)?, (`finally`, code)? mode is unevaluated sync (default) or async. Evaluate the function value. Clauses are unevaluated; finally must be last.

**Returns:** native (host-callable function)

**Behavior:** Convert a Spoon function to a host callback. Default mode is sync. PHP rejects async with UnsupportedOperation. Normal JavaScript callbacks retain the rule that prepends this.

```
spoon;
identity = def (value) {
    return [value];
};
callback = [native_callback sync [identity]];
print [native is_callable @ [callback]];
```

#### Syntax 44 · print

**Arguments:** value… (defaults to the previous value when empty). Evaluate elements individually as values, not as one expression.

**Returns:** Previous value

**Behavior:** Print space-separated values followed by a newline. With no arguments, print the previous value.

```
spoon;
print "Spoon", 2026;
```

#### Syntax 45 · printf

**Arguments:** template, value…. Evaluate values, apply % formatting, and print a newline. Return the previous value.

**Returns:** Previous value

**Behavior:** Print the % formatted result followed by a newline.

```
spoon;
printf "%s: %d", "answer", 42;
```

#### Syntax 46 · sprintf

**Arguments:** template, value…. Evaluate values and return a % formatted string.

**Returns:** string

**Behavior:** Return the % formatted string without printing.

```
spoon;
print [sprintf "%s: %d", "answer", 42];
```

#### Syntax 47 · product

**Arguments:** iterable… (zero or more). Evaluate each input. Inputs after the first must be reiterable.

**Returns:** iterator

**Behavior:** Return the Cartesian product. Inputs after the first must be reiterable. With no inputs, the iterator yields a single empty array.

```
spoon;
pairs = [product [1, 2], [3, 4]];
print [pairs.to_array @];
```

#### Syntax 48 · range

**Arguments:** stop / start, stop / start, stop, step. Integers; default start=0 and step=1. Zero step is invalid.

**Returns:** Reiterable iterator

**Behavior:** Generate an integer sequence with an exclusive stop bound. With one argument, start=0 and step=1. A zero step raises ValueError.

```
spoon;
values = [range 1, 6, 2];
print [values.to_array @];
```

#### Syntax 49 · zip

**Arguments:** iterable… (zero or more). Evaluate each input and return an array of groups up to the shortest input.

**Returns:** array

**Behavior:** Combine iterables up to the shortest input length. Zero arguments return an empty array.

```
spoon;
print [zip [1, 2], [3, 4]];
```

#### Syntax 50 · throw

**Arguments:** error_name, payload…. Evaluate each value. error_name must be string.

**Returns:** No normal return (throws)

**Behavior:** Throw a string error name with optional payload values. catch can access <!> and <!!>.

```
spoon;
try {
    throw "ExampleError", "details";
} catch {
    print [<!>];
};
```

#### Syntax 51 · try

**Arguments:** code, (`catch`, code)?, (`finally`, code)? All clauses are unevaluated. At least one catch/finally is required; finally must be last.

**Returns:** Body or catch result

**Behavior:** Handle exceptions and cleanup. At least one of catch/finally is required; finally must be last.

```
spoon;
try {
    throw "ExampleError";
} catch {
    print [<!>];
} finally {
    print "finished";
};
```

#### Syntax 52 · type

**Arguments:** value / name, base, definition_code. One argument returns the evaluated value’s type. Three arguments evaluate name/base: name is string, base is a type object or type-name string. Unevaluated definition code returns an object.

**Returns:** type

**Behavior:** One argument returns a value’s type. Three define a named user type. Definition code returns the member object and initially receives a copy of base members as the previous value.

```
spoon;
type "Score", [number], {;};
value = [Score @ 42];
print [[type [value]] type_name];
```

#### Syntax 53 · file_open

**Arguments:** path, options, optional clauses. Evaluate path/options; options must be object. Return stream.

**Returns:** stream; null with handlers

**Behavior:** Open a stream using mode, encoding, and newline options. A null path creates an in-memory temporary stream.

```
spoon;
handle = [file_open null, {mode: "w+"}];
handle.write("Spoon");
handle.seek(0);
print [handle.read @];
file_close [handle];
```

#### Syntax 54 · file_close

**Arguments:** stream, optional clauses. Evaluate the stream; I/O clauses are supported.

**Returns:** null

**Behavior:** Close a stream. Reading/writing after close raises ValueError.

```
spoon;
handle = [file_open null, {mode: "w+"}];
file_close [handle];
print [handle.is_closed @];
```

#### Syntax 55 · file_read

**Arguments:** path, options, optional clauses. Evaluate path/options; options must be object.

**Returns:** string or binary; null with handlers

**Behavior:** Read a whole file. A b in mode selects binary; the default is text.

**Environment:** CLI path example. In the browser, replace the path with LocalStorage:reference-demo.txt.

```
spoon;
file_write "reference-demo.txt", {}, "Spoon";
print [file_read "reference-demo.txt", {}];
```

#### Syntax 56 · file_write

**Arguments:** path, options, data, optional clauses. Evaluate in that order. options must be object.

**Returns:** Written string or binary; null with handlers

**Behavior:** Write data to a file. Options specify mode, encoding, and newline.

**Environment:** CLI path example. In the browser, replace the path with LocalStorage:reference-demo.txt.

```
spoon;
file_write "reference-demo.txt", {}, "Spoon";
print [file_read "reference-demo.txt", {}];
```

#### Syntax 57 · file_request

**Arguments:** path, options, optional clauses. Evaluate path/options; options must be object.

**Returns:** string or binary; null with handlers

**Behavior:** Retrieve an HTTP resource. Supports method, headers, data, contentType, and other options. Browser CORS and related restrictions apply.

**Environment:** Serve reference-data.txt containing Spoon on a local HTTP server before running.

```
spoon;
response = [file_request "http://127.0.0.1:8766/reference-data.txt", {}];
print [response];
```

### Type constructors

#### null() constructor

**Arguments:** Optional value (null)

**Returns:** null

**Behavior:** Convert to null.

```
spoon;
print [null @];
```

#### boolean() constructor

**Arguments:** Optional value (false)

**Returns:** boolean

**Behavior:** Convert a value to boolean.

```
spoon;
print [boolean @ 1];
```

#### number() constructor

**Arguments:** Optional value (0), optional fmt

**Returns:** number

**Behavior:** Convert a value to number.

```
spoon;
print [number @ "42"];
```

#### string() constructor

**Arguments:** Optional value (empty string), optional fmt

**Returns:** string

**Behavior:** Convert a value to string.

```
spoon;
print [string @ 42];
```

#### binary() constructor

**Arguments:** Optional value (empty binary), optional encoding/numeric conversion options

**Returns:** binary

**Behavior:** Convert text, a number, or bytes to binary.

```
spoon;
print [binary @ "Spoon"];
```

#### array() constructor

**Arguments:** Optional value (empty array), optional types

**Returns:** array

**Behavior:** Convert an iterable to an array. Copying an array preserves its constraints; conversion from another container kind creates a mutable value with the any content-type constraint.

```
spoon;
print [array @ "Spoon"];
```

#### object() constructor

**Arguments:** Optional value (empty object), optional types

**Returns:** object

**Behavior:** Create an object from pairs. Same-kind copying retains constraints.

```
spoon;
print [object @ [["", "name", "Spoon"]]];
```

#### namespace() constructor

**Arguments:** parent_or_values=null, constraints (optional)

**Returns:** namespace

**Behavior:** Create a namespace from a parent namespace or an object of initial values.

```
spoon;
space = [namespace @ {answer: 42}];
print [space answer];
```

#### function() constructor

**Arguments:** function_value (required)

**Returns:** function

**Behavior:** Treat an existing function as function. Use def to define a new function.

```
spoon;
identity = def (item) {
    return [item];
};
call = [function @ [identity]];
print [call @ 42];
```

#### type() constructor

**Arguments:** value (required)

**Returns:** type

**Behavior:** Return the value’s type object. Define a new type with the type syntax function.

```
spoon;
meta = [type [number]];
print [[meta @ 42] type_name];
```

#### native() constructor

**Arguments:** value (required)

**Returns:** native

**Behavior:** Wrap a Spoon value as a host value. Functions become host-callable callbacks.

```
spoon;
value = [native @ [1, 2]];
print [native to_spoon @ [value]];
```

#### iterator() constructor

**Arguments:** iterator_value (required)

**Returns:** iterator

**Behavior:** Accept an existing iterator. Use to_iterator to iterate arrays and other values.

```
spoon;
values = [iterator @ [range 1, 3]];
print [values.next @];
```

#### stream() constructor

**Arguments:** stream_value (required)

**Returns:** stream

**Behavior:** Accept an existing stream. Use file_open to open a new file.

```
spoon;
handle = [file_open null, {mode: "w+"}];
copy = [stream @ [handle]];
print [copy.is_readable @];
file_close [handle];
```

### Function definitions and standard functions

#### def

**Arguments:** parameters (unevaluated declarations), optional return_type, code (unevaluated)

**Returns:** function

**Behavior:** An operator defining parameters, return types, defaults, and variadic arguments. Each call creates a new local scope.

```
spoon;
square = def (value :number) :number {
    return [value] ** 2;
};
print [square @ 4];
```

#### gettext

**Arguments:** message（string）

**Returns:** string

**Behavior:** Standard translation function. Defaults to returning message unchanged. %% uses it to translate templates.

```
spoon;
print [gettext @ "Hello, Spoon!"];
```

### null methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### null.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = null;
print [value.to_string @];
```

#### null.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = null;
print [value.copy @];
```

#### null.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = null;
type "Example", "null", {;};
item = [Example @ null];
print [[type [item]] type_name];
```

#### null.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "null", {;};
print [[Example] type_name];
```

#### null.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = null;
print [value.to_json_code @];
```

### boolean methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### boolean.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = true;
print [value.to_string @];
```

#### boolean.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = true;
print [value.copy @];
```

#### boolean.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = true;
type "Example", "boolean", {;};
item = [Example @ true];
print [[type [item]] type_name];
```

#### boolean.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "boolean", {;};
print [[Example] type_name];
```

#### boolean.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = true;
print [value.to_json_code @];
```

#### boolean.to_number

**Arguments:** No arguments

**Returns:** number

**Behavior:** Convert boolean to 0/1, string using the specified/default numeric format, or up to eight binary bytes to a number. Invalid format/value raises ValueError; invalid types raise TypeError.

```
spoon;
value = true;
print [value.to_number @];
```

### number methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### number.to_string

**Arguments:** fmt (optional)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = -12.5;
print [value.to_string @];
```

#### number.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = -12.5;
print [value.copy @];
```

#### number.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = -12.5;
type "Example", "number", {;};
item = [Example @ 42];
print [[type [item]] type_name];
```

#### number.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "number", {;};
print [[Example] type_name];
```

#### number.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = -12.5;
print [value.to_json_code @];
```

#### number.round

**Arguments:** precision=0, mode="half_away_from_zero"

**Returns:** number

**Behavior:** Round to precision decimal places; a negative precision rounds integer digits. Modes: half_away_from_zero, half_towards_zero, half_even. NaN/Infinity pass through unchanged.

```
spoon;
value = -12.5;
print [value.round @ 0];
```

#### number.int

**Arguments:** No arguments

**Returns:** number

**Behavior:** Truncate toward zero. NaN/Infinity raise ValueError.

```
spoon;
value = -12.5;
print [value.int @];
```

#### number.abs

**Arguments:** No arguments

**Returns:** number

**Behavior:** Return the absolute value.

```
spoon;
value = -12.5;
print [value.abs @];
```

#### number.to_binary

**Arguments:** …options (positional only)

**Returns:** binary

**Behavior:** Convert number or string to binary. Numbers accept signed and big/little or big16/little16/big32/little32/big64/little64 option strings. Default: minimum-width unsigned/little. Strings accept a character encoding name.

```
spoon;
value = 42;
print [value.to_binary @];
```

### string methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### string.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = "Spoon";
print [value.to_string @];
```

#### string.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = "Spoon";
print [value.copy @];
```

#### string.length

**Arguments:** No arguments

**Returns:** number (integer)

**Behavior:** Return the element count. String counts Unicode code points; binary counts bytes; object/namespace count public items.

```
spoon;
value = "Spoon";
print [value.length @];
```

#### string.is_empty

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return true if the element count is zero.

```
spoon;
value = "Spoon";
print [value.is_empty @];
```

#### string.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = "Spoon";
type "Example", "string", {;};
item = [Example @ "Spoon"];
print [[type [item]] type_name];
```

#### string.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "string", {;};
print [[Example] type_name];
```

#### string.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = "Spoon";
print [value.to_json_code @];
```

#### string.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = "Spoon";
print [[value.to_iterator @].to_array @];
```

#### string.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = "Spoon";
print [value.is_reiterable @];
```

#### string.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = "Spoon";
print [value.to_array @];
```

#### string.to_binary

**Arguments:** …options (positional only)

**Returns:** binary

**Behavior:** Convert number or string to binary. Numbers accept signed and big/little or big16/little16/big32/little32/big64/little64 option strings. Default: minimum-width unsigned/little. Strings accept a character encoding name.

```
spoon;
value = "Spoon";
print [value.to_binary @];
```

#### string.to_number

**Arguments:** fmt (optional)

**Returns:** number

**Behavior:** Convert boolean to 0/1, string using the specified/default numeric format, or up to eight binary bytes to a number. Invalid format/value raises ValueError; invalid types raise TypeError.

```
spoon;
value = "42";
print [value.to_number @];
```

#### string.normalize

**Arguments:** form="NFC"

**Returns:** string

**Behavior:** Normalize Unicode with NFC/NFD/NFKC/NFKD. Only omission defaults to NFC. Validate form even for empty strings: nonstrings raise TypeError; unknown forms raise ValueError.

```
spoon;
value = "e\u0301";
print [value.normalize @ "NFC"];
```

#### string.encode

**Arguments:** encoding="unicode_escape"

**Returns:** string

**Behavior:** Encode text with unicode_escape, html_escape, or percent_encode. HTML escaping writes syntax characters and non-ASCII characters as numeric references.

```
spoon;
value = "<Spoon>";
print [value.encode @ "html_escape"];
```

#### string.decode

**Arguments:** encoding="unicode_escape"

**Returns:** string

**Behavior:** Decode unicode_escape, html_escape, or percent_encode. HTML supports nine named references and numeric references. Unknown names remain; invalid numeric references become U+FFFD.

```
spoon;
value = "&lt;Spoon&gt;";
print [value.decode @ "html_escape"];
```

#### string.get

**Arguments:** index (required), default=null

**Returns:** Element value or default

**Behavior:** Get an element. Negative array/string/binary indices are relative to the end. Out-of-range indices and missing keys return default; an existing null remains null. Binary elements are one-byte binary values.

```
spoon;
value = "Spoon";
print [value.get @ 1];
```

#### string.index

**Arguments:** sub (required), position=0

**Returns:** number (position, or -1)

**Behavior:** Search forward from position. Arrays use deep equality; strings/binary use substring matching. Null position means the end.

```
spoon;
value = "Spoon";
print [value.index @ "o"];
```

#### string.index_last

**Arguments:** sub (required), position=null

**Returns:** number (position, or -1)

**Behavior:** Find the final match whose start is at or before position. Null means the end. Positions count string code points or binary bytes.

```
spoon;
value = "Spoon";
print [value.index_last @ "o"];
```

#### string.find

**Arguments:** sub (required), position=0

**Returns:** boolean

**Behavior:** Return whether there is a match at or after position. Arrays use deep equality; strings/binary use substring matching.

```
spoon;
value = "Spoon";
print [value.find @ "o"];
```

#### string.count

**Arguments:** sub (required)

**Returns:** number (integer)

**Behavior:** Count matches. String/binary matches do not overlap; an empty search value has count length+1.

```
spoon;
value = "Spoon";
print [value.count @ "o"];
```

#### string.slice

**Arguments:** start=null, end=null, step=1

**Returns:** New value of the same kind

**Behavior:** Extract start-inclusive, end-exclusive items using step. Negative bounds and steps are supported; bounds are clamped. A zero step raises ValueError.

```
spoon;
value = "Spoon";
print [value.slice @ 1, 4];
```

#### string.reverse

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Reverse elements, characters, or bytes into a new value without modifying the original.

```
spoon;
value = "Spoon";
print [value.reverse @];
```

#### string.repeat

**Arguments:** count (required)

**Returns:** New value of the same kind

**Behavior:** Repeat an integer count times; nonpositive counts return empty. Array elements remain shared.

```
spoon;
value = "Spoon";
print [value.repeat @ 2];
```

#### string.chunk

**Arguments:** size (required), padding (optional)

**Returns:** array

**Behavior:** Split into positive-integer size chunks. Retain the final partial chunk and optionally pad it. String padding is one character; binary padding is one byte; arrays accept any padding value.

```
spoon;
value = "Spoon";
print [value.chunk @ 2];
```

#### string.chunk_exact

**Arguments:** size (required)

**Returns:** array

**Behavior:** Split into positive-integer size chunks, discarding the final partial chunk.

```
spoon;
value = "Spoon";
print [value.chunk_exact @ 2];
```

#### string.starts_with

**Arguments:** prefix (required), position=0

**Returns:** boolean

**Behavior:** Return whether prefix matches starting at position. Requires a finite integer; explicit null raises TypeError.

```
spoon;
value = "Spoon";
print [value.starts_with @ "Sp"];
```

#### string.ends_with

**Arguments:** suffix (required), end_position=null

**Returns:** boolean

**Behavior:** Return whether suffix matches just before end_position. Null means the full length.

```
spoon;
value = "Spoon";
print [value.ends_with @ "on"];
```

#### string.trim

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at both ends. Null selects the default whitespace set.

```
spoon;
value = "Spoon";
print [value.trim @];
```

#### string.trim_start

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at the beginning. Null selects default whitespace.

```
spoon;
value = "Spoon";
print [value.trim_start @];
```

#### string.trim_end

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at the end. Null selects default whitespace.

```
spoon;
value = "Spoon";
print [value.trim_end @];
```

#### string.remove_prefix

**Arguments:** prefix (required)

**Returns:** New value of the same kind

**Behavior:** Remove one fully matching prefix. If it does not match, preserve the content.

```
spoon;
value = "Spoon";
print [value.remove_prefix @ "Sp"];
```

#### string.remove_suffix

**Arguments:** suffix (required)

**Returns:** New value of the same kind

**Behavior:** Remove one fully matching suffix. If it does not match, preserve the content.

```
spoon;
value = "Spoon";
print [value.remove_suffix @ "on"];
```

#### string.replace

**Arguments:** old (required), new (required), count=null

**Returns:** New value of the same kind

**Behavior:** Replace literal old with new. Null count means all, zero means unchanged, otherwise a nonnegative integer. Does not use regular expressions.

```
spoon;
value = "Spoon";
print [value.replace @ "o", "0"];
```

#### string.split

**Arguments:** separator (required), maxsplit=null

**Returns:** array

**Behavior:** Split from the left on a nonempty separator. Null maxsplit is unlimited; zero returns a one-element array of the original value.

```
spoon;
value = "Spoon";
print [value.split @ "o", 1];
```

#### string.split_last

**Arguments:** separator (required), maxsplit=null

**Returns:** array

**Behavior:** Split from the right on a nonempty separator, returning parts in original order. maxsplit limits the number of splits.

```
spoon;
value = "Spoon";
print [value.split_last @ "o", 1];
```

#### string.partition

**Arguments:** separator (required)

**Returns:** array (three elements)

**Behavior:** Split at the first separator into [before, separator, after]. If absent, return [original, empty, empty].

```
spoon;
value = "Spoon";
print [value.partition @ "o"];
```

#### string.partition_last

**Arguments:** separator (required)

**Returns:** array (three elements)

**Behavior:** Split at the last separator into [before, separator, after]. If absent, return [empty, empty, original].

```
spoon;
value = "Spoon";
print [value.partition_last @ "o"];
```

#### string.pad_start

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Pad the beginning to width using fillchar. Null means a space. fillchar must be one character/byte.

```
spoon;
value = "Spoon";
print [value.pad_start @ 8, "."];
```

#### string.pad_end

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Pad the end to width using fillchar. A smaller width does not truncate the original.

```
spoon;
value = "Spoon";
print [value.pad_end @ 8, "."];
```

#### string.center

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Center within width. For odd padding and odd width, place the extra unit on the left; otherwise on the right.

```
spoon;
value = "Spoon";
print [value.center @ 8, "."];
```

#### string.lower

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Convert to lowercase. Strings use Unicode; binary changes ASCII A–Z only.

```
spoon;
value = "Spoon";
print [value.lower @];
```

#### string.upper

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Convert to uppercase. Strings use Unicode; binary changes ASCII a–z only.

```
spoon;
value = "Spoon";
print [value.upper @];
```

### binary methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### binary.to_string

**Arguments:** encoding="byte_escape"

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [binary @ "Spoon"];
print [value.to_string @];
```

#### binary.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = [binary @ "Spoon"];
print [value.copy @];
```

#### binary.length

**Arguments:** No arguments

**Returns:** number (integer)

**Behavior:** Return the element count. String counts Unicode code points; binary counts bytes; object/namespace count public items.

```
spoon;
value = [binary @ "Spoon"];
print [value.length @];
```

#### binary.is_empty

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return true if the element count is zero.

```
spoon;
value = [binary @ "Spoon"];
print [value.is_empty @];
```

#### binary.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [binary @ "Spoon"];
type "Example", "binary", {;};
item = [Example @ "abc"];
print [[type [item]] type_name];
```

#### binary.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "binary", {;};
print [[Example] type_name];
```

#### binary.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [binary @ "Spoon"];
print [value.to_json_code @];
```

#### binary.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [binary @ "Spoon"];
print [[value.to_iterator @].to_array @];
```

#### binary.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = [binary @ "Spoon"];
print [value.is_reiterable @];
```

#### binary.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = [binary @ "Spoon"];
print [value.to_array @];
```

#### binary.to_number

**Arguments:** …options (positional only)

**Returns:** number

**Behavior:** Convert boolean to 0/1, string using the specified/default numeric format, or up to eight binary bytes to a number. Invalid format/value raises ValueError; invalid types raise TypeError.

```
spoon;
value = [binary @ "\x2a"];
print [value.to_number @];
```

#### binary.get

**Arguments:** index (required), default=null

**Returns:** Element value or default

**Behavior:** Get an element. Negative array/string/binary indices are relative to the end. Out-of-range indices and missing keys return default; an existing null remains null. Binary elements are one-byte binary values.

```
spoon;
value = [binary @ "Spoon"];
print [value.get @ 1];
```

#### binary.index

**Arguments:** sub (required), position=0

**Returns:** number (position, or -1)

**Behavior:** Search forward from position. Arrays use deep equality; strings/binary use substring matching. Null position means the end.

```
spoon;
value = [binary @ "Spoon"];
print [value.index @ "o"];
```

#### binary.index_last

**Arguments:** sub (required), position=null

**Returns:** number (position, or -1)

**Behavior:** Find the final match whose start is at or before position. Null means the end. Positions count string code points or binary bytes.

```
spoon;
value = [binary @ "Spoon"];
print [value.index_last @ "o"];
```

#### binary.find

**Arguments:** sub (required), position=0

**Returns:** boolean

**Behavior:** Return whether there is a match at or after position. Arrays use deep equality; strings/binary use substring matching.

```
spoon;
value = [binary @ "Spoon"];
print [value.find @ "o"];
```

#### binary.count

**Arguments:** sub (required)

**Returns:** number (integer)

**Behavior:** Count matches. String/binary matches do not overlap; an empty search value has count length+1.

```
spoon;
value = [binary @ "Spoon"];
print [value.count @ "o"];
```

#### binary.slice

**Arguments:** start=null, end=null, step=1

**Returns:** New value of the same kind

**Behavior:** Extract start-inclusive, end-exclusive items using step. Negative bounds and steps are supported; bounds are clamped. A zero step raises ValueError.

```
spoon;
value = [binary @ "Spoon"];
print [value.slice @ 1, 4];
```

#### binary.reverse

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Reverse elements, characters, or bytes into a new value without modifying the original.

```
spoon;
value = [binary @ "Spoon"];
print [value.reverse @];
```

#### binary.repeat

**Arguments:** count (required)

**Returns:** New value of the same kind

**Behavior:** Repeat an integer count times; nonpositive counts return empty. Array elements remain shared.

```
spoon;
value = [binary @ "Spoon"];
print [value.repeat @ 2];
```

#### binary.chunk

**Arguments:** size (required), padding (optional)

**Returns:** array

**Behavior:** Split into positive-integer size chunks. Retain the final partial chunk and optionally pad it. String padding is one character; binary padding is one byte; arrays accept any padding value.

```
spoon;
value = [binary @ "Spoon"];
print [value.chunk @ 2];
```

#### binary.chunk_exact

**Arguments:** size (required)

**Returns:** array

**Behavior:** Split into positive-integer size chunks, discarding the final partial chunk.

```
spoon;
value = [binary @ "Spoon"];
print [value.chunk_exact @ 2];
```

#### binary.starts_with

**Arguments:** prefix (required), position=0

**Returns:** boolean

**Behavior:** Return whether prefix matches starting at position. Requires a finite integer; explicit null raises TypeError.

```
spoon;
value = [binary @ "Spoon"];
print [value.starts_with @ "Sp"];
```

#### binary.ends_with

**Arguments:** suffix (required), end_position=null

**Returns:** boolean

**Behavior:** Return whether suffix matches just before end_position. Null means the full length.

```
spoon;
value = [binary @ "Spoon"];
print [value.ends_with @ "on"];
```

#### binary.trim

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at both ends. Null selects the default whitespace set.

```
spoon;
value = [binary @ "Spoon"];
print [value.trim @];
```

#### binary.trim_start

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at the beginning. Null selects default whitespace.

```
spoon;
value = [binary @ "Spoon"];
print [value.trim_start @];
```

#### binary.trim_end

**Arguments:** chars=null

**Returns:** New value of the same kind

**Behavior:** Remove characters from the chars set at the end. Null selects default whitespace.

```
spoon;
value = [binary @ "Spoon"];
print [value.trim_end @];
```

#### binary.remove_prefix

**Arguments:** prefix (required)

**Returns:** New value of the same kind

**Behavior:** Remove one fully matching prefix. If it does not match, preserve the content.

```
spoon;
value = [binary @ "Spoon"];
print [value.remove_prefix @ "Sp"];
```

#### binary.remove_suffix

**Arguments:** suffix (required)

**Returns:** New value of the same kind

**Behavior:** Remove one fully matching suffix. If it does not match, preserve the content.

```
spoon;
value = [binary @ "Spoon"];
print [value.remove_suffix @ "on"];
```

#### binary.replace

**Arguments:** old (required), new (required), count=null

**Returns:** New value of the same kind

**Behavior:** Replace literal old with new. Null count means all, zero means unchanged, otherwise a nonnegative integer. Does not use regular expressions.

```
spoon;
value = [binary @ "Spoon"];
print [value.replace @ "o", "0"];
```

#### binary.split

**Arguments:** separator (required), maxsplit=null

**Returns:** array

**Behavior:** Split from the left on a nonempty separator. Null maxsplit is unlimited; zero returns a one-element array of the original value.

```
spoon;
value = [binary @ "Spoon"];
print [value.split @ "o", 1];
```

#### binary.split_last

**Arguments:** separator (required), maxsplit=null

**Returns:** array

**Behavior:** Split from the right on a nonempty separator, returning parts in original order. maxsplit limits the number of splits.

```
spoon;
value = [binary @ "Spoon"];
print [value.split_last @ "o", 1];
```

#### binary.partition

**Arguments:** separator (required)

**Returns:** array (three elements)

**Behavior:** Split at the first separator into [before, separator, after]. If absent, return [original, empty, empty].

```
spoon;
value = [binary @ "Spoon"];
print [value.partition @ "o"];
```

#### binary.partition_last

**Arguments:** separator (required)

**Returns:** array (three elements)

**Behavior:** Split at the last separator into [before, separator, after]. If absent, return [empty, empty, original].

```
spoon;
value = [binary @ "Spoon"];
print [value.partition_last @ "o"];
```

#### binary.pad_start

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Pad the beginning to width using fillchar. Null means a space. fillchar must be one character/byte.

```
spoon;
value = [binary @ "Spoon"];
print [value.pad_start @ 8, "."];
```

#### binary.pad_end

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Pad the end to width using fillchar. A smaller width does not truncate the original.

```
spoon;
value = [binary @ "Spoon"];
print [value.pad_end @ 8, "."];
```

#### binary.center

**Arguments:** width (required), fillchar=null

**Returns:** New value of the same kind

**Behavior:** Center within width. For odd padding and odd width, place the extra unit on the left; otherwise on the right.

```
spoon;
value = [binary @ "Spoon"];
print [value.center @ 8, "."];
```

#### binary.lower

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Convert to lowercase. Strings use Unicode; binary changes ASCII A–Z only.

```
spoon;
value = [binary @ "Spoon"];
print [value.lower @];
```

#### binary.upper

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Convert to uppercase. Strings use Unicode; binary changes ASCII a–z only.

```
spoon;
value = [binary @ "Spoon"];
print [value.upper @];
```

### array methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### array.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [3, 1, 2];
print [value.to_string @];
```

#### array.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = [3, 1, 2];
print [value.copy @];
```

#### array.length

**Arguments:** No arguments

**Returns:** number (integer)

**Behavior:** Return the element count. String counts Unicode code points; binary counts bytes; object/namespace count public items.

```
spoon;
value = [3, 1, 2];
print [value.length @];
```

#### array.is_empty

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return true if the element count is zero.

```
spoon;
value = [3, 1, 2];
print [value.is_empty @];
```

#### array.set_type

**Arguments:** …types (positional only)

**Returns:** self

**Behavior:** Set array/object content constraints or frozen, namespace per-variable constraints, or user-type frozen. Validate existing content; failure preserves old constraints and contents.

```
spoon;
value = [3, 1, 2];
value.set_type("number");
print "constraint set";
```

#### array.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [3, 1, 2];
type "Example", "array", {;};
item = [Example @ [1, 2]];
print [[type [item]] type_name];
```

#### array.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "array", {;};
print [[Example] type_name];
```

#### array.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [3, 1, 2];
print [value.to_json_code @];
```

#### array.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [3, 1, 2];
print [[value.to_iterator @].to_array @];
```

#### array.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = [3, 1, 2];
print [value.is_reiterable @];
```

#### array.to_object

**Arguments:** No arguments

**Returns:** New object

**Behavior:** Convert [key,value] pairs to an object. Namespaces copy their values. Conversion from another container kind creates a mutable object with the any content-type constraint.

```
spoon;
value = [["", "a", 1], ["", "b", 2]];
print [value.to_object @];
```

#### array.get

**Arguments:** index (required), default=null

**Returns:** Element value or default

**Behavior:** Get an element. Negative array/string/binary indices are relative to the end. Out-of-range indices and missing keys return default; an existing null remains null. Binary elements are one-byte binary values.

```
spoon;
value = [3, 1, 2];
print [value.get @ 1];
```

#### array.index

**Arguments:** value (required), position=0

**Returns:** number (position, or -1)

**Behavior:** Search forward from position. Arrays use deep equality; strings/binary use substring matching. Null position means the end.

```
spoon;
value = [3, 1, 2];
print [value.index @ 1];
```

#### array.index_last

**Arguments:** value (required), position=null

**Returns:** number (position, or -1)

**Behavior:** Find the final match whose start is at or before position. Null means the end. Positions count string code points or binary bytes.

```
spoon;
value = [3, 1, 2];
print [value.index_last @ 1];
```

#### array.find

**Arguments:** value (required), position=0

**Returns:** boolean

**Behavior:** Return whether there is a match at or after position. Arrays use deep equality; strings/binary use substring matching.

```
spoon;
value = [3, 1, 2];
print [value.find @ 1];
```

#### array.count

**Arguments:** value (required)

**Returns:** number (integer)

**Behavior:** Count matches. String/binary matches do not overlap; an empty search value has count length+1.

```
spoon;
value = [3, 1, 2];
print [value.count @ 1];
```

#### array.slice

**Arguments:** start=null, end=null, step=1

**Returns:** New value of the same kind

**Behavior:** Extract start-inclusive, end-exclusive items using step. Negative bounds and steps are supported; bounds are clamped. A zero step raises ValueError.

```
spoon;
value = [3, 1, 2];
print [value.slice @ 1, 4];
```

#### array.reverse

**Arguments:** No arguments

**Returns:** New value of the same kind

**Behavior:** Reverse elements, characters, or bytes into a new value without modifying the original.

```
spoon;
value = [3, 1, 2];
print [value.reverse @];
```

#### array.repeat

**Arguments:** count (required)

**Returns:** New value of the same kind

**Behavior:** Repeat an integer count times; nonpositive counts return empty. Array elements remain shared.

```
spoon;
value = [3, 1, 2];
print [value.repeat @ 2];
```

#### array.chunk

**Arguments:** size (required), padding (optional)

**Returns:** array

**Behavior:** Split into positive-integer size chunks. Retain the final partial chunk and optionally pad it. String padding is one character; binary padding is one byte; arrays accept any padding value.

```
spoon;
value = [3, 1, 2];
print [value.chunk @ 2];
```

#### array.chunk_exact

**Arguments:** size (required)

**Returns:** array

**Behavior:** Split into positive-integer size chunks, discarding the final partial chunk.

```
spoon;
value = [3, 1, 2];
print [value.chunk_exact @ 2];
```

#### array.sort

**Arguments:** compare (optional)

**Returns:** New array

**Behavior:** Return a stable sorted array. compare takes two arguments and returns a negative/zero/positive number defining a consistent order. Defaults to <=>. Does not modify the original.

```
spoon;
value = [3, 1, 2];
print [value.sort @];
```

#### array.map

**Arguments:** callback (required)

**Returns:** New array

**Behavior:** Call callback once per element and collect its return values.

```
spoon;
value = [3, 1, 2];
callback = def (item) {
    return [item] * 2;
};
print [value.map @ [callback]];
```

#### array.filter

**Arguments:** callback (required)

**Returns:** New array

**Behavior:** Keep elements whose callback returns boolean true.

```
spoon;
value = [3, 1, 2];
callback = def (item) {
    return [item] > 1;
};
print [value.filter @ [callback]];
```

#### array.each

**Arguments:** callback (required)

**Returns:** Last callback result, or null for empty input

**Behavior:** Call callback for each element without updating the array itself.

```
spoon;
value = [3, 1, 2];
callback = def (item) {
    print [item];
};
print [value.each @ [callback]];
```

#### array.join

**Arguments:** separator=""

**Returns:** string

**Behavior:** Join display strings of elements using separator. It must be string; only omission selects an empty string.

```
spoon;
value = [3, 1, 2];
print [value.join @ ","];
```

#### array.push

**Arguments:** value (required)

**Returns:** self

**Behavior:** Append value, validating constraints and frozen state.

```
spoon;
value = [3, 1, 2];
print [value.push @ 4];
```

#### array.insert

**Arguments:** value (required), index=0

**Returns:** self

**Behavior:** Insert value at index. index=length appends; default index is zero.

```
spoon;
value = [3, 1, 2];
print [value.insert @ 9, 1];
```

#### array.remove

**Arguments:** index=0

**Returns:** Removed value; default for a missing object key

**Behavior:** Remove and return the array item at index or object value at key. Check frozen first; failure leaves contents unchanged.

```
spoon;
value = [3, 1, 2];
print [value.remove @ 1];
```

#### array.extend

**Arguments:** other (required), index=null

**Returns:** self

**Behavior:** Insert other’s elements at index; null appends. Validate all adopted elements before committing.

```
spoon;
value = [3, 1, 2];
print [value.extend @ [4, 5]];
```

#### array.delete

**Arguments:** start=null, end=null

**Returns:** self

**Behavior:** Delete array items from start up to end, or an object key. A missing object key raises KeyError. Frozen objects raise TypeError before checking key existence.

```
spoon;
value = [3, 1, 2];
print [value.delete @ 0, 1];
```

#### array.pop

**Arguments:** No arguments

**Returns:** Removed final value

**Behavior:** Remove and return the final element. Frozen raises TypeError; an empty mutable array raises IndexError.

```
spoon;
value = [3, 1, 2];
print [value.pop @];
```

#### array.clear

**Arguments:** No arguments

**Returns:** self

**Behavior:** Remove all items. Frozen values raise TypeError.

```
spoon;
value = [3, 1, 2];
print [value.clear @];
```

#### array.sum

**Arguments:** No arguments

**Returns:** number

**Behavior:** Sum the numeric elements; an empty array returns zero.

```
spoon;
value = [3, 1, 2];
print [value.sum @];
```

#### array.min

**Arguments:** No arguments

**Returns:** number

**Behavior:** Smallest numeric element; an empty array raises ValueError.

```
spoon;
value = [3, 1, 2];
print [value.min @];
```

#### array.max

**Arguments:** No arguments

**Returns:** number

**Behavior:** Largest numeric element; an empty array raises ValueError.

```
spoon;
value = [3, 1, 2];
print [value.max @];
```

### object methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### object.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_string @];
```

#### object.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.copy @];
```

#### object.length

**Arguments:** No arguments

**Returns:** number (integer)

**Behavior:** Return the element count. String counts Unicode code points; binary counts bytes; object/namespace count public items.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.length @];
```

#### object.is_empty

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return true if the element count is zero.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_empty @];
```

#### object.set_type

**Arguments:** …types (positional only)

**Returns:** self

**Behavior:** Set array/object content constraints or frozen, namespace per-variable constraints, or user-type frozen. Validate existing content; failure preserves old constraints and contents.

```
spoon;
value = {name: "Spoon", year: 2026};
value.set_type(["", "string", "number"]);
print "constraint set";
```

#### object.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = {name: "Spoon", year: 2026};
type "Example", "object", {;};
item = [Example @ {a: 1}];
print [[type [item]] type_name];
```

#### object.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "object", {;};
print [[Example] type_name];
```

#### object.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_json_code @];
```

#### object.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = {name: "Spoon", year: 2026};
print [[value.to_iterator @].to_array @];
```

#### object.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_reiterable @];
```

#### object.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_array @];
```

#### object.get

**Arguments:** key (required), default=null

**Returns:** Element value or default

**Behavior:** Get an element. Negative array/string/binary indices are relative to the end. Out-of-range indices and missing keys return default; an existing null remains null. Binary elements are one-byte binary values.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.get @ "name"];
```

#### object.has_key

**Arguments:** key (required)

**Returns:** boolean

**Behavior:** Return whether the string key exists.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.has_key @ "name"];
```

#### object.set_default

**Arguments:** key (required), value (required)

**Returns:** Existing value or the inserted value

**Behavior:** Store value only when key is absent. Existing null counts as defined. Existing keys skip validation and writing of the new value, but the value expression is always evaluated.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.set_default @ "language", "JSON"];
```

#### object.remove

**Arguments:** key (required), default=null

**Returns:** Removed value; default for a missing object key

**Behavior:** Remove and return the array item at index or object value at key. Check frozen first; failure leaves contents unchanged.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.remove @ "name"];
```

#### object.delete

**Arguments:** key (required)

**Returns:** self

**Behavior:** Delete array items from start up to end, or an object key. A missing object key raises KeyError. Frozen objects raise TypeError before checking key existence.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.delete @ "name"];
```

#### object.update

**Arguments:** iterable (required)

**Returns:** self

**Behavior:** Update from an iterable of pairs or string keys. Bare keys get null; later values win. Validate before committing. Consumed input and side effects are not rolled back.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.update @ {year: 2027}];
```

#### object.keys_equal

**Arguments:** other (required)

**Returns:** boolean

**Behavior:** Compare key sets while ignoring values and order.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.keys_equal @ {name: null, year: null}];
```

#### object.is_subset

**Arguments:** other (required)

**Returns:** boolean

**Behavior:** Return whether all self keys occur in other.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_subset @ {name: null, year: null, other: null}];
```

#### object.is_superset

**Arguments:** other (required)

**Returns:** boolean

**Behavior:** Return whether all other keys occur in self.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_superset @ {name: null}];
```

#### object.is_disjoint

**Arguments:** other (required)

**Returns:** boolean

**Behavior:** Return whether there are no shared keys.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_disjoint @ {other: null}];
```

#### object.union

**Arguments:** …others (positional only)

**Returns:** New object

**Behavior:** Return the key union. Left values win for duplicate keys.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.union @ {other: 1}];
```

#### object.union_update

**Arguments:** …others (positional only)

**Returns:** self

**Behavior:** Update with the union, preferring existing values. Validate adopted values before committing.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.union_update @ {other: 1}];
```

#### object.intersection

**Arguments:** …others (positional only)

**Returns:** New object

**Behavior:** Return keys common to all inputs, retaining self values.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.intersection @ {name: null}];
```

#### object.intersection_update

**Arguments:** …others (positional only)

**Returns:** self

**Behavior:** Retain only keys common to all inputs.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.intersection_update @ {name: null}];
```

#### object.difference

**Arguments:** …others (positional only)

**Returns:** New object

**Behavior:** Return values excluding keys in the other inputs.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.difference @ {name: null}];
```

#### object.difference_update

**Arguments:** …others (positional only)

**Returns:** self

**Behavior:** Remove keys present in the other inputs.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.difference_update @ {name: null}];
```

#### object.symmetric_difference

**Arguments:** other (required)

**Returns:** New object

**Behavior:** Return keys present in exactly one side.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.symmetric_difference @ {year: null, other: 1}];
```

#### object.symmetric_difference_update

**Arguments:** other (required)

**Returns:** self

**Behavior:** Update to retain keys present in exactly one side.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.symmetric_difference_update @ {year: null, other: 1}];
```

#### object.keys

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Return a new array of keys, not a live view.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.keys @];
```

#### object.values

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Return a new array of values, not a live view.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.values @];
```

#### object.items

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Return a new array of [key,value] pairs, not a live view.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.items @];
```

#### object.clear

**Arguments:** No arguments

**Returns:** self

**Behavior:** Remove all items. Frozen values raise TypeError.

```
spoon;
value = {name: "Spoon", year: 2026};
print [value.clear @];
```

### namespace methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### namespace.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_string @];
```

#### namespace.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.copy @];
```

#### namespace.length

**Arguments:** No arguments

**Returns:** number (integer)

**Behavior:** Return the element count. String counts Unicode code points; binary counts bytes; object/namespace count public items.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.length @];
```

#### namespace.set_type

**Arguments:** …types (positional only)

**Returns:** self

**Behavior:** Set array/object content constraints or frozen, namespace per-variable constraints, or user-type frozen. Validate existing content; failure preserves old constraints and contents.

```
spoon;
value = [namespace @ {name: "Spoon"}];
value.set_type({name: "string"});
print "constraint set";
```

#### namespace.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [namespace @ {name: "Spoon"}];
type "Example", "namespace", {;};
item = [Example @ {a: 1}];
print [[type [item]] type_name];
```

#### namespace.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "namespace", {;};
print [[Example] type_name];
```

#### namespace.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_json_code @];
```

#### namespace.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [[value.to_iterator @].to_array @];
```

#### namespace.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.is_reiterable @];
```

#### namespace.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_array @];
```

#### namespace.to_object

**Arguments:** No arguments

**Returns:** New object

**Behavior:** Convert [key,value] pairs to an object. Namespaces copy their values. Conversion from another container kind creates a mutable object with the any content-type constraint.

```
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_object @];
```

### function methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### function.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = def (item) {
    return [item];
};
print [value.to_string @];
```

#### function.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = def (item) {
    return [item];
};
type "Example", "function", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### function.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "function", {;};
print [[Example] type_name];
```

#### function.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = def (item) {
    return [item];
};
print [value.to_json_code @];
```

### type methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### type.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
type "Score", [number], {;};
value = [Score];
print [value.to_string @];
```

#### type.copy

**Arguments:** No arguments

**Returns:** Shallow copy of the same type as self

**Behavior:** Create a shallow copy. Container elements remain shared; copies of the same kind retain their content-type constraints and frozen flag.

```
spoon;
type "Score", [number], {;};
value = [Score];
print [value.copy @];
```

#### type.set_type

**Arguments:** type_spec (required)

**Returns:** self

**Behavior:** Set array/object content constraints or frozen, namespace per-variable constraints, or user-type frozen. Validate existing content; failure preserves old constraints and contents.

```
spoon;
type "Score", [number], {;};
value = [Score];
value.set_type("frozen");
print "constraint set";
```

#### type.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
type "Score", [number], {;};
value = [Score];
type "Example", "type", {;};
item = [Example @ [number]];
print [[type [item]] type_name];
```

#### type.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "type", {;};
print [[Example] type_name];
```

#### type.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
type "Score", [number], {;};
value = [Score];
print [value.to_json_code @];
```

### native methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### native.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [native @ [1, 2, 3]];
print [native to_string @ [value]];
```

#### native.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [native @ [1, 2, 3]];
type "Example", "native", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### native.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "native", {;};
print [[Example] type_name];
```

#### native.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [native @ [1, 2, 3]];
print [native to_json_code @ [value]];
```

#### native.can_convert

**Arguments:** …types (positional only)

**Returns:** boolean

**Behavior:** Check whether the native value can convert to the specified Spoon types. Supply types positionally.

```
spoon;
value = [native @ [1, 2, 3]];
print [native can_convert @ [value], "array"];
```

#### native.is_array

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether the wrapped host value is an array.

```
spoon;
value = [native @ [1, 2, 3]];
print [native is_array @ [value]];
```

#### native.is_object

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether the wrapped host value is object-like.

```
spoon;
value = [native @ [1, 2, 3]];
print [native is_object @ [value]];
```

#### native.is_callable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether the wrapped host value is callable.

```
spoon;
value = [native @ [1, 2, 3]];
print [native is_callable @ [value]];
```

#### native.to_spoon

**Arguments:** No arguments

**Returns:** Converted Spoon value

**Behavior:** Convert a host value to its corresponding Spoon value. Unsupported values raise an error. See each host guide for text and array-reference restrictions.

```
spoon;
value = [native @ [1, 2, 3]];
print [native to_spoon @ [value]];
```

#### native.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [native @ [1, 2, 3]];
print [[native to_iterator @ [value]].to_array @];
```

### iterator methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### iterator.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [range 1, 4];
print [value.to_string @];
```

#### iterator.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [range 1, 4];
type "Example", "iterator", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### iterator.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "iterator", {;};
print [[Example] type_name];
```

#### iterator.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [range 1, 4];
print [value.to_json_code @];
```

#### iterator.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [range 1, 4];
print [[value.to_iterator @].to_array @];
```

#### iterator.is_reiterable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether iteration can restart. range is true; one-shot iterators are false.

```
spoon;
value = [range 1, 4];
print [value.is_reiterable @];
```

#### iterator.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = [range 1, 4];
print [value.to_array @];
```

#### iterator.to_object

**Arguments:** No arguments

**Returns:** New object

**Behavior:** Convert [key,value] pairs to an object. Namespaces copy their values. Conversion from another container kind creates a mutable object with the any content-type constraint.

```
spoon;
value = [["", "a", 1], ["", "b", 2]].to_iterator();
print [value.to_object @];
```

#### iterator.next

**Arguments:** No arguments

**Returns:** Next value

**Behavior:** Get the next item; exhaustion raises StopIteration. Consumption is not rolled back.

```
spoon;
value = [range 1, 4];
print [value.next @];
```

### stream methods

Methods in this section take self first unless otherwise noted. Examples use bound calls.

#### stream.to_string

**Arguments:** …options (positional only)

**Returns:** string

**Behavior:** Convert to display text or a specified format. Binary uses encoding; number uses fmt. Other types reject unsupported conversion options. Native conversion failures fall back to a generic display.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_string @];
file_close [value];
```

#### stream.init

**Arguments:** …values (positional only)

**Returns:** The initialized receiver (self)

**Behavior:** Initialization hook called automatically within a constructor’s initialization frame. Cannot reinitialize an existing value; calling outside a frame or twice raises TypeError. The example constructs a copy type to run its inherited hook.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
type "Example", "stream", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
file_close [value];
```

#### stream.init_type

**Arguments:** No arguments

**Returns:** Initialized type object

**Behavior:** Initialization hook called once during type definition. It cannot be called directly on an ordinary value. The example defines a type to run its inherited hook.

```
spoon;
type "Example", "stream", {;};
print [[Example] type_name];
```

#### stream.to_json_code

**Arguments:** serialize=true

**Returns:** JSON-compatible value

**Behavior:** serialize=true returns restoration code; false returns JSON output code. function/type/iterator/stream/native become display strings and cannot restore their original values. Cyclic containers raise ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_json_code @];
file_close [value];
```

#### stream.to_iterator

**Arguments:** No arguments

**Returns:** iterator

**Behavior:** Return an iterator over values. object/namespace iterate [key,value] pairs; streams iterate lines. This does not make a one-shot input reiterable.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [[value.to_iterator @].to_array @];
file_close [value];
```

#### stream.to_array

**Arguments:** No arguments

**Returns:** New array

**Behavior:** Convert strings to characters, binary to bytes, and object/namespace to [key,value] pairs. Iterators consume remaining items; streams read remaining lines. Conversion from another container kind creates a mutable array with the any content-type constraint.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_array @];
file_close [value];
```

#### stream.read

**Arguments:** size=-1

**Returns:** string or binary

**Behavior:** Read size units from the current position and advance. -1 reads the remainder. Text counts characters; binary counts bytes.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read @ 5];
file_close [value];
```

#### stream.read_line

**Arguments:** size=-1

**Returns:** string

**Behavior:** Read one line, including its newline. size=-1 has no limit. Binary streams also decode to text using encoding.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read_line @];
file_close [value];
```

#### stream.write

**Arguments:** data (required)

**Returns:** number (characters or bytes written)

**Behavior:** Write data at the current position and advance. Read-only streams raise UnsupportedOperation.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.write @ "Hello"];
file_close [value];
```

#### stream.write_all

**Arguments:** data (required)

**Returns:** number (characters or bytes written)

**Behavior:** Replace all contents with data and reset position to zero. Not supported in append mode.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.write_all @ "Hello"];
file_close [value];
```

#### stream.seek

**Arguments:** offset (required)

**Returns:** number (new position)

**Behavior:** Move to offset from the beginning. Negative offsets raise ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.seek @ 2];
file_close [value];
```

#### stream.truncate

**Arguments:** size (required)

**Returns:** number (resulting length)

**Behavior:** Resize the contents to size. Requires a writable stream.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.truncate @ 5];
file_close [value];
```

#### stream.read_all

**Arguments:** No arguments

**Returns:** string or binary

**Behavior:** Read the entire stream from the beginning, preserving the current position.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read_all @];
file_close [value];
```

#### stream.flush

**Arguments:** No arguments

**Returns:** null

**Behavior:** Flush the host buffer. A closed stream raises ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.flush @];
file_close [value];
```

#### stream.tell

**Arguments:** No arguments

**Returns:** number (current position)

**Behavior:** Return the current character or byte position.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.tell @];
file_close [value];
```

#### stream.is_closed

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether the stream is closed. This check remains available after closing.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_closed @];
file_close [value];
```

#### stream.is_readable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether reading is supported. A closed stream raises ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_readable @];
file_close [value];
```

#### stream.is_writable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether writing is supported. A closed stream raises ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_writable @];
file_close [value];
```

#### stream.is_seekable

**Arguments:** No arguments

**Returns:** boolean

**Behavior:** Return whether seeking is supported. A closed stream raises ValueError.

```
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_seekable @];
file_close [value];
```

### regexp module

#### regexp.init

**Arguments:** pattern（string）, flags=""（i/m）

**Returns:** self

**Behavior:** Construct a regular expression. Flags: i for case-insensitive matching, m for multiline behavior. Pattern syntax follows the host.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.test @ "Spoon 2026"];
```

#### regexp.match

**Arguments:** text（string）, index=0

**Returns:** string or null

**Behavior:** Find the first match at or after index. Return null on failure.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

#### regexp.test

**Arguments:** text（string）, index=0

**Returns:** boolean

**Behavior:** Return whether there is a match.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.test @ "Spoon 2026"];
```

#### regexp.search

**Arguments:** text（string）, index=0

**Returns:** number

**Behavior:** Return the match position in Unicode code points, or -1.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.search @ "Spoon 2026"];
```

#### regexp.exec

**Arguments:** text（string）, index=null

**Returns:** object or null

**Behavior:** Return an object with match, capture, index, and groups. A null index resumes from the previous position for the same text; different text restarts from the beginning.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.exec @ "Spoon 2026"];
```

#### regexp.last_index

**Arguments:** No arguments

**Returns:** number or null

**Behavior:** Return the next search position, or null after failure. A zero-width match advances one code point.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
pattern.test("Spoon 2026");
print [pattern.last_index @];
```

#### regexp.match_all

**Arguments:** text（string）, count=null

**Returns:** array

**Behavior:** Collect at most count matched strings. Null means all; zero returns an empty array.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match_all @ "12 and 34"];
```

#### regexp.replace

**Arguments:** replacement (string or function), text (string), count=null

**Returns:** string

**Behavior:** Replace matches. The callback takes (match, capture, index, text, groups); capture/groups are Spoon array/object and the return must be string. replace itself does not change the search position.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.replace @ "#", "Spoon 2026"];
```

#### regexp.split

**Arguments:** text（string）, maxsplit=null

**Returns:** array

**Behavior:** Split at matches. Null means unlimited; zero returns the original string as one element.

```
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.split @ "a12b34c"];
```

[Back to top ↑](reference.html#)