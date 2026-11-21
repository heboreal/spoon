# Spoon

日本語 · [English](README.en.md)

JSON の配列で処理を表すプログラミング言語です。JSON のコードと、引用符や括弧を省略できる専用 JSON5 デコーダーのコードを、同じインタープリターで実行します。

バージョン: **0.0.0**。開発中のため、仕様は変更されることがあります。

[Node.js 版](nodejs/README.md) も同梱しています。本体は `nodejs/spoon.mjs` の１ファイルです。
[Ruby 版](ruby/README.md) は `ruby/spoon.rb` の１ファイルです。
[PHP 版](php/README.md) は `php/spoon.php` の１ファイルです。正規表現モジュールも別ファイルで同梱しています。

言語の設計と実装には OpenAI Codex を使用しています。

```json
["spoon",
    ["for", ["range", 1, 4], "=>", ["i"], [
        ["print", ["i"]]
    ]]
]
```

同じ処理を専用デコーダーの記法で書けます。

```text
spoon;
for (range 1, 4) => [i] {
    print [i];
};
```

いずれも `1`、`2`、`3` を出力します。評価順序、型、スコープ、モジュールの規則は [リファレンス](REFERENCE.md) に記載しています。

## ファイル

```text
python/spoon.py           Python インタープリター（単一ファイル）
javascript/spoon.js       ブラウザー用 ES Module（単一ファイル）
nodejs/spoon.mjs          Node.js 用（単一ファイル）
ruby/spoon.rb             Ruby 用（単一ファイル）
php/spoon.php             PHP 用（単一ファイル）
python/modules/regexp.py  Python re による正規表現モジュール
javascript/modules/regexp.mjs JavaScript RegExp による正規表現モジュール
nodejs/modules/regexp.mjs Node.js RegExp による正規表現モジュール
ruby/modules/regexp.rb    Ruby Regexp による正規表現モジュール
php/modules/regexp.php    PHP PCRE2 による正規表現モジュール
examples/standalone.spoon 共通の実行例
javascript/examples/demo.html ブラウザーで動作する実行例
```

本体はそれぞれ１ファイルだけで動作します。正規表現を使う場合だけ、対応する `modules/regexp.*` を本体と同じディレクトリの `modules/` に置きます。自動では import されません。

共通サンプルはルートの `examples/`、ホスト固有のサンプルは各言語ディレクトリの `examples/` に配置します。CLI は最後の評価値も表示します。共通の `standalone.spoon` は `null` で終了します。

## Python

Python 3.12 以上。外部パッケージのインストールは不要です。

`spoon.py` にクラスと関数を直接定義しており、通常の Python ソースとして読む・編集する・デバッグすることができます。

```sh
python python/spoon.py examples/standalone.spoon
python python/spoon.py -c 'spoon; print "Hello, Spoon!";'
python python/spoon.py --parse examples/standalone.spoon
python python/spoon.py -i
```

Python に組み込むときは、`spoon.py` を Python の検索パスに置きます。

```python
from spoon import Interpreter, loads

vm = Interpreter()
try:
    vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon')
    vm.host.drain()
finally:
    vm.host.shutdown()
```

## ブラウザー JavaScript

ES2022 対応のモダンブラウザーで使用します。Node.js 用のファイル・端末アダプターは含みません。ローカルで試す場合は、このディレクトリで HTTP サーバーを起動します。

```sh
python -m http.server 8000 --bind 127.0.0.1
```

`http://127.0.0.1:8000/javascript/examples/demo.html` を開きます。GitHub Pages でも同じファイルを配信できます。`file://` で直接開く方法には対応しません。

```html
<script type="module">
import { Interpreter, loads } from './javascript/spoon.js';

const vm = new Interpreter({ stdout: text => console.log(text) });
await vm.exec('spoon; print "Hello, Spoon!";', 'example.spoon');
await vm.drain();
</script>
```

JavaScript から利用するときも、HTML の `type="module"` または ES Module の `import` を使います。グローバル変数は追加しません。実行時に npm の依存パッケージは不要です。

両版の公開名は `Interpreter`、`loads`、`SpoonError`、`JSON5DecodeError` です。JavaScript 版では追加で `dumps`、`display`、`BrowserHost`、`MemoryStream`、`cli` を公開します。

`display(value)` は Browser JavaScript の実行結果表示と同じ形式の文字列を返します。`exec()` の返値を表示する場合に使用できます。

## モジュール

両版で同じコードを使います。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`2026` を出力します。正規表現の構文はホスト言語に従います。両版で共通のパターンを使うと移植しやすくなります。

`modules/regexp.*` は、公開された `spoon_setup` 登録 API だけを使う拡張モジュールの実装例でもあります。

## ライセンスと公開前の準備

作者・著作権者は Gensou Heboreal です。[LICENSE](LICENSE) に従い、MIT License で公開します。

このディレクトリの内容だけを、新しい GitHub リポジトリのルートに配置できます。GitHub アカウント名やリポジトリ URL を決めてから、紹介文とリンクを追加してください。

LICENSE の名前を変更した場合、SHA256SUMS と配布 ZIP も作り直してください。開発用リポジトリでは `tools/release/LICENSE` を編集してから `python tools/build_release.py` で再生成します。初回は開発用 README のビルド手順で依存ツールを準備してください。
