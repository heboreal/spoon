# Spoon — Ruby

日本語 · [English](README.en.md)

本体は `spoon.rb` の１ファイルです。Ruby 4.0 以降を使用します（Ruby 4.0.9 / Windows で検証）。外部 gem の追加は不要です。

検証した Windows の Ruby では、括弧を多数含む長い文字列をコマンド引数に渡すと、Ruby スクリプトの開始前に遅延する場合がありました。長い Spoon コードは UTF-8 ファイルに保存して実行してください。同じ入力はファイル経由で正常に実行できています。

```sh
ruby spoon.rb ../examples/standalone.spoon
ruby spoon.rb -c 'spoon; print "Hello, Spoon!";'
ruby spoon.rb --parse ../examples/standalone.spoon
ruby spoon.rb -i
```

Ruby に組み込む場合：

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

`Spoon.loads(source)` は実行せず読み取り、`Spoon.dumps(value, indent: 2)` は JSON データを書き出します。`Interpreter.exec` は JSON 評価、`command` / `exec_code` は読み取ったコードを直接実行、`eval` はデコード済みの値を評価します。`run(*code)` は文の列を実行し、`dumps(value)` は Spoon 値を保存可能なコードへ変換します。

## モジュール

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`import "name"` は本体の隣の `modules/name.spoon`、`modules/name.rb`、`modules/name/index.rb` の順で探します。Ruby の候補には明示的に登録された `spoon_setup` が必要です。候補がなければ `require` と同じ Spoon ソースの解決を行います。`require` は Spoon ソース専用で、呼び出し元ソースから相対解決します。

`native_import` は Ruby の `require` を使用し、`modules/` を優先しません。名前付き指定ではロードされたライブラリーが公開するトップレベルの定数・公開クラスメソッドを明示します。

```text
spoon;
native_import "json" [JSON];
print [JSON.generate @ [1, 2, 3]];
```

Ruby の `require` はモジュールオブジェクトを返さないため、通常のライブラリーに対する default / `*` 束縛は ImportError です。束縛なしではロードだけを行って null を返します。Spoon 用として登録されたモジュールは `*` 束縛に対応し、default 束縛には `$default` エクスポートを使用します。ファイル名から定数名を推測しません。

## Ruby 用拡張

`spoon_setup(api)` を持つオブジェクトを `Spoon.register_module(__FILE__, implementation)` で登録します。`api.export_function(name, arguments, result: []) { |api, ...| ... }`、`export_type(name, base) { |api, members| ... }`、`export_syntax(name) { |api, raw_arguments| ... }` を使用します。通常引数は Spoon の宣言順の位置引数、`*` / `**` は Ruby の可変位置・キーワード引数としてブロックへ渡します。

`api.to_array` / `to_object` などでホスト値を正規化できます。`api.call(callback, *args)` は拡張へ渡された callback を位置引数で呼びます。`api.run`、`eval`、`json_parse`、`json_stringify`、`json_serialize`、読み取り専用の `environ`、`api.SpoonError` も提供します。具体例は [modules/regexp.rb](modules/regexp.rb) です。

## ホスト固有の動作

- `environ.version` は `"0.0.0"`、`system` は `"Ruby"` です。
- Ruby の `String` は、ASCII-8BIT なら binary、それ以外は UTF-8 に変換した string として受け取ります。ホストへ渡す文字列はコピーします。
- Ruby の array / hash は通常 native 値です。拡張関数の戻り値や `to_spoon` では Spoon の array / object に正規化します。object のキーは string に限ります。
- ファイルと HTTP(S)、コードポイント単位のテキストストリーム、バイト単位のバイナリストリームに対応します。非同期 I/O は null を返し、完了節は VM 側で実行します。利用終了前に `drain`、中断時は `host.shutdown` を呼びます。
- `native_callback async` の Ruby 側の返値は Thread です。通常のコールバックは同期実行します。
- regexp は Ruby Regexp の構文・キャプチャ規則を使用します。`i` は大文字小文字の無視、Ruby の `m` は `.` が改行にも一致する指定です。`^` / `$` は Ruby の行境界の規則に従います。
- HTML 文字参照は他版と同じ９種類の名前付き参照と数値参照を復元します。printf の数値の書式結果は Ruby の書式処理に依存します。

Spoon 本体は MIT License です。

Base32 / Base64 は、必要な `=` と末尾の未使用ビット０を必須とします。未使用ビットが非ゼロの入力は ValueError です。
