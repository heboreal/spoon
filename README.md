# Spoon

[ホームページ / Website](https://heboreal.github.io/spoon/) · [English website](https://heboreal.github.io/spoon/en/) · [Download ZIP](https://heboreal.github.io/spoon/downloads/spoon-0.0.0.zip)

[日本語](#日本語) / [English](#english)

## 日本語

Spoon は、JSON の配列・文字列・数値などの値構造をコードとして解釈するプログラミング言語です。条件分岐、繰り返し、関数、型、例外、モジュールを備えています。

Python・ブラウザー JavaScript・Node.js・Ruby・PHP の５つの実装で、共通の Spoon コードを実行できます。JSON に加え、引用符や区切りを省略できる Spoon 独自の拡張記法にも対応します。ネイティブ連携や I/O などには実行環境による違いがあります。

**バージョン：0.0.0** — 開発中のため、仕様は変更されることがあります。

インストールせず試すには、[ホームページの実行サンプル](https://heboreal.github.io/spoon/#playground)をご覧ください。コードの編集・実行と、JSON への読み取り結果の表示ができます。

## English

Spoon is a programming language that interprets JSON value structures—arrays, strings, numbers, and other values—as code. It supports conditionals, loops, functions, types, exceptions, and modules.

Five implementations run shared Spoon code: Python, browser JavaScript, Node.js, Ruby, and PHP. Alongside JSON, Spoon provides its own extended notation that allows some quotes and separators to be omitted. Native integration and I/O have host-specific behavior.

**Version: 0.0.0** — The language is under development, and its specification may change.

Try the [live examples](https://heboreal.github.io/spoon/en/#playground) without installing anything. You can edit and run code and inspect its parsed JSON structure.

## JSON example

```json
["spoon",
    ["if", [3, ">", 2], [
        ["print", "Hello, Spoon!"]
    ]]
]
```

## 使い方 / Usage

各版の本体は１ファイルです。正規表現を使う場合は、対応する `modules/regexp.*` も配置してください。配布 ZIP には配置済みです。

Each interpreter is a single file. To use regular expressions, also install its matching `modules/regexp.*` module. The distribution ZIP already includes the correct layout.

| 実装 / Implementation | ソース / Source | 日本語ガイド | English guide |
| --- | --- | --- | --- |
| Python | [spoon.py](release/python/spoon.py) | [使い方](https://heboreal.github.io/spoon/usage-python.html) | [Usage](https://heboreal.github.io/spoon/en/usage-python.html) |
| Browser JavaScript | [spoon.js](release/javascript/spoon.js) | [使い方](https://heboreal.github.io/spoon/usage-javascript.html) | [Usage](https://heboreal.github.io/spoon/en/usage-javascript.html) |
| Node.js | [spoon.mjs](release/nodejs/spoon.mjs) | [使い方](https://heboreal.github.io/spoon/usage-nodejs.html) | [Usage](https://heboreal.github.io/spoon/en/usage-nodejs.html) |
| Ruby | [spoon.rb](release/ruby/spoon.rb) | [使い方](https://heboreal.github.io/spoon/usage-ruby.html) | [Usage](https://heboreal.github.io/spoon/en/usage-ruby.html) |
| PHP | [spoon.php](release/php/spoon.php) | [使い方](https://heboreal.github.io/spoon/usage-php.html) | [Usage](https://heboreal.github.io/spoon/en/usage-php.html) |

- リファレンス / Reference: [日本語](https://heboreal.github.io/spoon/reference.html) · [English](https://heboreal.github.io/spoon/en/reference.html)
- 配布 README / Distribution README: [日本語](release/README.md) · [English](release/README.en.md)

## ダウンロード / Download

**[spoon-0.0.0.zip — 公開５版をダウンロード / Download all five implementations](https://heboreal.github.io/spoon/downloads/spoon-0.0.0.zip)**

５版のインタープリター、regexp モジュール、日英の README・リファレンス、実行サンプルを同梱しています。

Includes all five interpreters, regexp modules, Japanese and English READMEs and references, and runnable examples.

## 制作 / Credits

作者 / Author: **Gensou Heboreal**

License: **[MIT](LICENSE)**

Spoon の設計・実装には OpenAI Codex を使用しています。制作の経緯は [制作について](https://heboreal.github.io/spoon/about.html) をご覧ください。

OpenAI Codex was used to design and implement Spoon. Read the [story behind the project](https://heboreal.github.io/spoon/en/about.html).

[サイトの配置・更新手順 / Website publishing and maintenance](PUBLISHING.md)
