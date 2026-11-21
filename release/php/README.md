# Spoon — PHP

日本語 · [English](README.en.md)

本体は `spoon.php` の１ファイル、正規表現の参照実装は `modules/regexp.php` です。バージョンは **0.0.0**、ライセンスは [MIT](../LICENSE) です。

## 実行環境

PHP 8.4 以上。mbstring / intl / iconv を使用します。HTTPS は PHP の OpenSSL / CA 設定に従います。Composer や外部パッケージは不要です。

```console
php spoon.php ../examples/standalone.spoon
php spoon.php -c 'spoon; print "Hello, Spoon!";'
php spoon.php --parse ../examples/standalone.spoon
php spoon.php -i
php spoon.php --version
```

`--parse` は実行せず読み取り結果を表示します。`--indent N` で字下げ幅を指定できます。ファイルも `-c` も指定しなければ標準入力を読みます。端末の場合は対話モードになります。

## PHP から使う

```php
require 'spoon.php';
$vm = new \Spoon\Interpreter();
$result = $vm->exec('spoon; : 2 + 3;');
echo $result; // 5
```

`exec` は文書、`exec_code` は単一の通常評価、`command` は直前値を保持するコマンド入力です。`eval` / `run` は値・コードを評価し、`dumps` は復元用 Spoon JSON 文書を返します。`stdin` / `stdout` / `stderr` には PHP のストリームリソースを渡せます。

Spoon の array / object は `Spoon\ArrayValue` / `Spoon\ObjectValue` です。PHP の配列コピーと数値文字列キーの整数化から、参照関係とキーを守ります。`[]`・foreach・count を利用できます。

number は PHP の int / float を使います。整数として扱う処理は PHP_INT_MIN～PHP_INT_MAX の範囲です。

## 同期 I/O とコールバック

I/O に success / failure を指定した場合も、処理とハンドラーをその場で完了し、返値は null になります。catch / finally の役割は共通仕様どおりです。完了ハンドラーから呼び出し元の関数へ return したり、外側ループへ break / continue したりはできません。

`native_callback` は sync のみ対応します。async は対象式の評価前に UnsupportedOperation、ホスト関数の async_function 引数は通常の引数評価後に同じエラーとなり、ホスト関数本体は呼び出しません。`drain` / `host.shutdown` は待機処理を行いません。

## モジュール

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`import "name"` は本体のあるディレクトリの `modules/name.spoon`、`modules/name.php`、`modules/name/index.php` の順で探します。存在する候補で失敗したときに次の候補へ切り替えません。候補がなければ元の指定を require と同じ Spoon ソース読み込みへ渡します。

Spoon 用 PHP モジュールは、spoon_setup メソッドを持つオブジェクトをファイルから return します。

```php
<?php
return new class {
    public function spoon_setup(\Spoon\NativeInterface $api): void {
        $api->export_function('answer', [], function: static fn($api) => 42);
    }
};
```

`native_import` は PHP ファイルを直接読み、公式 modules/ を優先しません。明示的な相対パスは Spoon ソースを基準とし、短いファイル名は PHP の include_path に従います。拡張子は補完しません。通常の PHP ファイルからは、PHP の完全修飾名で関数・クラス・定数を取得できます。同名の種類が重複したら ImportError。native_eval と `Closure::fromCallable(...)`・`ClassName::class`・`constant(...)` で対象を明示できます。

Spoon 用モジュール以外の default / `* => [name]` は、統一されたモジュール名前空間がないため UnsupportedOperation です。Spoon 用モジュールは共通仕様の `$default` / 名前付き / 名前空間取得を使えます。

`native_eval` はグローバルな PHP 名前空間の式を評価します。ローカル変数は VM 呼び出し間で持ち越しません。共有する変数には `$GLOBALS` を使い、native_global もその変数表を参照します。

## ネイティブ値の境界

- PHP string は UTF-8 テキスト。不正な UTF-8 は ValueError。バイト列を返す拡張では `$api->to_binary($bytes)` を明示します。
- list array は Spoon array、連想 array / stdClass は Spoon object へ正規化します。空 array は list です。空 object・数値キーの object は to_object を明示できます。
- PHP array の参照要素（`&`）の自動変換は TypeError。共有・循環は Spoon の値オブジェクトを明示して組み立てます。通常の PHP array への変換は値コピーで、循環する Spoon array の自動書き出しも拒否します。stdClass の共有・循環は保持します。
- PHP object のプロパティとして表せない NUL 始まりのキーの書き出しは ValueError。Spoon 内部の object はそのキーを扱えます。
- `$api->environ` は読み取り専用です。型変換 API の無引数時は対応する空の値を返し、明示的な値は型検査します。

## 正規表現と文字コード

regexp のパターンは PHP の PCRE2。UTF-8 モードを使い、公開フラグは i / m。位置はコードポイント単位、未一致キャプチャーは null です。構文・フラグの細部はホストの正規表現エンジンに従います。

Unicode 正規化・大小文字変換には intl / mbstring、文字コード変換には iconv を使います。不正・表現不能な変換で文字を黙って置換しません。HTML は９種類の名前付き参照と数値参照を復元します。string.encode / decode の対応形式は unicode_escape・html_escape・percent_encode です。実行時に追加のデータファイルは不要です。
