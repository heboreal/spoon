# Spoon for Node.js

日本語 · [English](README.en.md)

Node.js 22 以上の端末・ローカルファイル向け実装です。バージョンは 0.0.0。
`spoon.mjs` が本体の１ファイルです。外部パッケージのインストールは不要です。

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

共通の言語機能は親ディレクトリの [リファレンス](../REFERENCE.md) を参照してください。

## ホスト機能

- `file_read` / `file_write` / `file_open` はローカルファイルを扱います。相対パスは実行中の Spoon ソースを基準にします。
- テキストストリームはコードポイント単位。変更は flush または close で保存します。binary の実ファイルはファイルディスクリプターへ直接入出力します。
- `file_request` / `require` はローカルファイルと HTTP(S) を扱います。
- `io.stdin` / `io.stdout` / `io.stderr` は端末またはパイプに接続します。
- input は端末から一行、confirm は y / yes を肯定、alert は標準出力へ表示します。
- `environ.system` は JavaScript、platform は Node.js、platform_version は Node の版番号です。
- ブラウザーの DOM、LocalStorage、SessionStorage、OPFS は対象外です。

## モジュール

`import "regexp"` は本体隣の `modules/regexp.mjs` を読み込みます。ディレクトリ形式の入口は `modules/regexp/index.mjs` です。先に同名の `modules/regexp.spoon` があれば、それを優先します。

`native_import` は Node のモジュール読み込みを使います。組み込みモジュール、ES Modules、CommonJS モジュールを扱えます。名前付き取得と `*` は読み込まれたモジュール名前空間、単独の登録名は default export に対応します。存在しない export は KeyError。

```text
spoon;
native_import "node:path" [basename];
print [basename @ "/examples/host.spoon"];
```

明示的な相対パスは呼び出し元の Spoon ソースを基準にし、パッケージ名は `spoon.mjs` の場所を基準とする Node の ESM 解決を使います。`native_import` は `modules/` を優先しません。

MIT License。作者・著作権者は Gensou Heboreal です。親ディレクトリの LICENSE を参照してください。
