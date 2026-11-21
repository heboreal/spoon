# Spoon — PHP

[日本語](README.md) · English

The interpreter is provided as a single file, `spoon.php`. The regexp reference implementation is `modules/regexp.php`. Version **0.0.0**; licensed under [MIT](../LICENSE).

## Runtime requirements

PHP 8.4+. Uses mbstring, intl, and iconv. HTTPS follows PHP OpenSSL/CA configuration. No Composer or external packages are required.

```console
php spoon.php ../examples/standalone.spoon
php spoon.php -c 'spoon; print "Hello, Spoon!";'
php spoon.php --parse ../examples/standalone.spoon
php spoon.php -i
php spoon.php --version
```

`--parse` shows the decoded structure without execution. `--indent N` sets indentation width. Without a filename or `-c`, input is read from stdin. A terminal enters interactive mode.

## Embedding in PHP

```php
require 'spoon.php';
$vm = new \Spoon\Interpreter();
$result = $vm->exec('spoon; : 2 + 3;');
echo $result; // 5
```

`exec` evaluates a document; `exec_code` performs one normal evaluation; and `command` accepts command input while preserving the previous value. `eval` / `run` evaluate values/code, and `dumps` returns a restorable Spoon JSON document. `stdin` / `stdout` / `stderr` accept PHP stream resources.

Spoon arrays/objects use `Spoon\ArrayValue` / `Spoon\ObjectValue` to preserve references and keys against PHP value copying and integer conversion of numeric-string keys. `[]`, foreach, and count are available.

number uses PHP int/float. Integer operations are limited to PHP_INT_MIN…PHP_INT_MAX.

## Synchronous I/O and callbacks

Even with success/failure, I/O and handlers complete synchronously and return null. catch/finally follow the shared rules. Completion handlers cannot return to the calling function or break/continue an outer loop.

`native_callback` supports sync only. Async raises UnsupportedOperation before evaluating the target expression. A host function’s async_function argument raises the same error after normal argument evaluation, without invoking the host function body. Neither `drain` nor `host.shutdown` waits for asynchronous work.

## Modules

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`import "name"` searches in the interpreter’s directory in this order: `modules/name.spoon`, `modules/name.php`, `modules/name/index.php`. Failure in an existing candidate does not try the next. If none exists, pass the original request to require-style Spoon source loading.

A Spoon PHP module returns an object implementing spoon_setup from its file.

```php
<?php
return new class {
    public function spoon_setup(\Spoon\NativeInterface $api): void {
        $api->export_function('answer', [], function: static fn($api) => 42);
    }
};
```

`native_import` loads PHP files directly without prioritizing the official modules/. Explicit relative paths resolve from Spoon source; short filenames follow PHP include_path. Extensions are not appended. Ordinary PHP files expose functions/classes/constants by fully qualified name. Ambiguous names across kinds raise ImportError. Select explicitly with native_eval and `Closure::fromCallable(...)` / `ClassName::class` / `constant(...)`.

For non-Spoon modules, default bindings and `* => [name]` raise UnsupportedOperation because PHP has no unified module namespace. Spoon modules support the shared import forms: `$default`, named exports, and namespace bindings.

`native_eval` evaluates expressions in the global PHP namespace. Local variables do not persist across VM calls. Use `$GLOBALS` for shared variables; native_global references that same table.

## Native value boundaries

- PHP strings are treated as UTF-8 text. Invalid UTF-8 raises ValueError. Extensions returning bytes must explicitly use `$api->to_binary($bytes)`.

- List arrays normalize to Spoon array; associative arrays/stdClass normalize to object. Empty PHP arrays are lists. Use to_object explicitly for empty objects or numeric-key objects.

- Automatic conversion of PHP array elements held by reference (`&`) raises TypeError. Build Spoon value objects explicitly for sharing/cycles. Conversion to normal PHP arrays copies values; automatically exporting cyclic Spoon arrays is rejected. stdClass sharing/cycles are preserved.

- Exporting an object key beginning with NUL, which PHP properties cannot represent, raises ValueError. Spoon objects can hold such keys internally.

- `$api->environ` is read-only. Calling conversion APIs without arguments returns the corresponding empty value; explicit values are type-checked.

## Regular expressions and encodings

regexp uses PHP PCRE2 in UTF-8 mode with public i/m flags. Positions count code points; unmatched captures are null. Detailed syntax/flag behavior follows the host engine.

Unicode normalization/case mapping uses intl/mbstring; encoding conversion uses iconv. Invalid or unrepresentable input is not silently replaced. HTML decoding supports nine named character references and numeric character references. string.encode/decode support unicode_escape, html_escape, and percent_encode. No extra data files are needed at runtime.
