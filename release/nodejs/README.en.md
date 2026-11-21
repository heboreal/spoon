# Spoon for Node.js

[日本語](README.md) · English

This implementation requires Node.js 22 or later and supports terminals and local files. Version 0.0.0. `spoon.mjs` is the single-file interpreter. No external packages are required.

```sh
node spoon.mjs examples/host.spoon
node spoon.mjs examples/native_display.spoon
node spoon.mjs ../examples/standalone.spoon
node spoon.mjs -c 'spoon; print "Hello, Spoon!";'
node spoon.mjs --parse ../examples/standalone.spoon
node spoon.mjs -i
```

```javascript
import { Interpreter, loads, SpoonError, JSON5DecodeError } from './spoon.mjs';

const vm = new Interpreter({ stdout: text => process.stdout.write(text) });
await vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon');
await vm.drain();
```

For shared language features, see the parent directory’s [Reference](../REFERENCE.en.md).

## Host features

- `file_read` / `file_write` / `file_open` operate on local files. Relative paths resolve from the running Spoon source.

- Text-stream positions count Unicode code points, and changes are saved on flush/close. Binary files use file descriptors directly.

- `file_request` / `require` support local files and HTTP(S).

- `io.stdin` / `io.stdout` / `io.stderr` connect to the terminal or pipes.

- input reads one line from the terminal; confirm accepts y or yes; alert writes to standard output.

- `environ.system` is JavaScript; platform is Node.js and platform_version is the Node version.

- Browser DOM, LocalStorage, SessionStorage, and OPFS are not provided.

## Modules

`import "regexp"` loads `modules/regexp.mjs` beside the interpreter. A directory module uses `modules/regexp/index.mjs`. A matching `modules/regexp.spoon` takes precedence if present.

`native_import` uses Node module loading and supports built-ins, ES Modules, and CommonJS. Named imports and `*` use the module namespace; a single binding name selects the default export. Missing exports raise KeyError.

```text
spoon;
native_import "node:path" [basename];
print [basename @ "/examples/host.spoon"];
```

Explicit relative paths resolve from the calling Spoon source. Package names are resolved using Node’s ES Module rules, with `spoon.mjs` as the base. `native_import` does not prioritize `modules/`.

MIT License. Author and copyright holder: Gensou Heboreal. See LICENSE in the parent directory.
