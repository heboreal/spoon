# Spoon リファレンス

日本語 · [English](REFERENCE.en.md)

バージョン 0.0.0。Python 3.12+ / ブラウザー ES2022 / Node.js 22+ / Ruby 4.0+ / PHP 8.4+。

ホスト固有の使い方は [Node.js 版](nodejs/README.md)、[Ruby 版](ruby/README.md)、[PHP 版](php/README.md) を参照してください。

## ソースと評価

JSON の配列をコードとして使います。文書の先頭が `"spoon"` または `":"` の配列なら、残りの要素を順に評価します。それ以外の JSON 文書はデータです。

```json
["spoon",
    ["total", "=", 0],
    ["for", ["range", 1, 6], "=>", ["i"], [
        ["total", "=", ["total"], "+", ["i"]]
    ]],
    ["print", ["total"]]
]
```

通常評価中の `["name"]` は変数参照です。文字列を先頭に持つ配列は、構文関数・変数・式として解釈されます。データとして保持する場合は引用 `::` を使います。

専用 JSON5 デコーダーでは、識別子の引用符を省略でき、`[]`・`()`・`{}`、セミコロンの区切りをコード用の配列に読み替えられます。一般の JSON5 実装にそのまま渡すための構文ではありません。

```text
spoon;
total = 0;
for (range 1, 6) => [i] {
    total = [total] + [i];
};
print [total];
```

`[]` はコマンド・参照、`()` は引数定義・直接呼び出し・条件・イテレーター、`{}` はコードブロックに使います。空のコードブロックは `{;}`。ブロック内の最後の文にも `;` を付けます。

## 値と変数

主な型は `null`、`boolean`、`number`、`string`、`array`、`object`、`binary`、`function`、`namespace`、`iterator`、`stream`、`native`、`type` です。暗黙の型変換に依存せず、必要な変換を明示します。文字列の位置は Unicode コードポイント単位です。

文字列と object のキーは Unicode スカラー値の列です。正常なサロゲート対は１文字となり、孤立サロゲートはエラーです。ソース・json_parse ではデコードエラー、ホスト値の取り込みや JSON 出力の検証では ValueError として扱います。

```text
spoon;
name = "Spoon";
count :number = 3;
MAX_COUNT :const = 10;
items = [1, 2, 3];
record = {name: "Spoon", year: 2026};
print [name], [record year];
```

`=` は代入、`=> [name]` は右向き代入、`=>> [a, b]` は展開代入です。変数の値を使うときは `[name]` と書きます。

## 式・関数・制御

数値演算は `+ - * / :/ % :% **`、比較は `== != < <= > >=` などを使用します。条件は boolean。通常の演算子の結合より明示的なグループが必要な場合は `(:...)` を使います。

function の `==` / `!=` は参照同一性で判定します。束縛関数・部分適用関数も同じ規則です。array / object は内容を深く比較し、その要素内の関数も参照同一性で比較します。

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

関数は `def (引数定義) {本体;}`。既定値は `def (value = 1) {...}`、型指定は `value :number` の形で宣言します。`return`、`break`、`continue`、`if`、`while`、`for` を使用できます。`range` の終端は含みません。

`[func @ a, b]` はコマンド末尾までを引数として渡します。直接呼び出しは `[func](a, b)`。結果に演算を続ける場合は、`[func @ a, b] + c` のように呼び出しを包みます。

bind / bind_apply / binder は受け手付きの関数にも使えます。受け手と固定済み引数を保持し、残りの位置引数を通常引数から可変長引数へ順に渡します。名前付き引数も保持し、受け手や固定済み引数の重複指定は TypeError です。unbind_receiver は受け手だけを外し、固定値を保持します。

array.sort の比較関数は負・零・正の number を返し、一貫した順序を定義します。零で同値を表し、逆順で符号を反転させ、順序の推移律と同値の一貫性を満たします。比較の呼び出し順序・回数、不整合な比較関数での並び順は保証しません。同値要素の元の順序は保持します。

array と object の相互変換は、内容型制約と frozen を引き継がない any・変更可能な新しい値を作ります。同じ種類への浅いコピーでは制約と frozen を保持します。コンストラクタの第二引数の制約は、コピーまたは変換の後に適用します。

deepcopy は callback が返す array/object の内容型制約も検査します。再帰変換後の要素が違反すれば TypeError とし、そのコピーの内容を部分更新しません。凍結されたコピーも内容型を検査して再構築し、frozen を保持します。callback の副作用や既に処理を終えた別のコンテナは巻き戻しません。
数値・文字列・boolean・null の callback は出現ごとに呼びます。参照値は同一性で記録し、共有参照と循環を維持します。

string.normalize の form は省略時だけ NFC です。明示した string 以外（null を含む）は TypeError、NFC/NFD/NFKC/NFKD 以外は ValueError。空文字列でも検査します。string/binary の center は、埋める総数が奇数で指定幅も奇数なら左に１つ多く、それ以外は右に１つ多く置きます。埋める総数が偶数なら左右同数です。

文字エンコーディングで不正なバイト列や、その文字集合で表現できない文字を変換する場合は ValueError。binary/string の変換、percent_encode の復元、テキストのファイル・ストリーム I/O に共通します。型の誤りは TypeError です。

Base16/32/64 の不正な文字・桁数・padding は ValueError。Base16 は英字の大小を受理し、Base32 は大文字のみ。Base32/64 は必要な padding と未使用ビット０を検査し、空白・改行を受理しません。percent_encode の出力は大文字 %XX、空白は %20、+ は復元時もそのままの文字です。

string.encode/decode は unicode_escape・html_escape・percent_encode に対応し、省略時は unicode_escape。unicode_escape は DEL も \u007f として出力し、不正な JSON エスケープと孤立サロゲートの復元は ValueError。正常なサロゲート対は１文字に復元します。html_escape は９種類の名前付き参照と数値参照を１回だけ復元します。

number.to_string と string.to_number の fmt は位置／名前付きで指定でき、省略時だけ既定変換を使います。hex/oct/bin は符号と接頭辞を扱い、unicode は１コードポイントを変換します。fmt の型違いは TypeError、入力と形式の未対応の組み合わせは ValueError。文字エンコーディング名も、空・未知の名前を明示した場合は ValueError です。

数値から binary への変換は既定 unsigned/little、signed は２の補数。big/little は最小幅、big16/little16/big32/little32/big64/little64 は固定幅です。範囲外は OverflowError、unsigned への負数は ValueError。binary.to_number と number コンストラクタは、引数の評価・束縛後に最大８バイトを先に検査し、長さ超過はオプションの不正より先に ValueError とします。

binary の表示は byte_escape を <…> で囲み、コンテナ内では JSON の文字列として引用します（例：["<abc>"]）。内容型制約のある最外の array/object は、型名・内容・内容型名の一覧を表示します。内側のコンテナの制約は展開しません。表示は復元用のコードとは別です。

array/string/binary の index・find は position の省略時に０を使い、明示した null は要素数を表します。index_last の省略値も null。数値位置は０から要素数の範囲に収めます。末尾からの前方探索では空の sub だけが一致し、string/binary の空 sub の count は length+1。string の sub は string、binary の sub は binary または byte_escape の string が必要です。他の型は空値でも TypeError。array は異種型の要素を不一致として扱います。

array の insert/remove の index は省略時に０を使い、明示した null は TypeError として内容を変更しません。object.set_default は通常の書き込みと同じ内容型制約の検査を使い、組み込み型・ユーザー定義型の値を扱います。新規値が違反すれば格納せず、既存の値と制約を保持します。既存キーなら書き込まず、渡した value の内容型制約を検査しません。

配列への要素代入は、添字の範囲より内容型制約を先に検査します。両方に違反すれば TypeError、添字だけが範囲外なら IndexError。object の delete/remove はキーの有無より凍結を先に検査し、欠如キーや remove の既定値指定でも TypeError。array の pop/remove も凍結を添字・空配列の検査より先に検査し、空の凍結配列は TypeError、空の変更可能な配列は IndexError。失敗した更新は内容・制約・凍結状態・別名参照を保持します。

array.map/filter/each は空配列でも callback の呼び出し可能性を検査し、不正な値には TypeError を返します。正しい callback は空配列では呼び出さず、map/filter は空配列、each は null を返します。反復途中の例外は伝播し、メソッド自身は入力配列を書き換えません。callback の副作用は巻き戻しません。array.join の separator は省略時だけ空文字列を使い、明示した null を含む string 以外は空配列でも TypeError です。

string/binary の starts_with は position の省略時に０を使い、明示した null は TypeError。ends_with は end_position の省略時と明示 null の両方で length を使います。位置の数値は有限な整数を要求し、０から length の範囲に収めます。string はコードポイント、binary はバイト単位です。

split/split_last の maxsplit と replace の count は、省略時と明示 null で無制限です。その他は有限な非負整数が必要で、型違反・NaN・Infinity は TypeError、負の整数は ValueError。split/split_last は回数より空の区切りを先に検査し、空なら回数も不正でも ValueError です。replace の空の old は有効です。

int 構文関数と number.int() はゼロ方向に整数化し、NaN・正負 Infinity には ValueError、数値以外には TypeError を返します。失敗時は元の値・型と代入先の値を保持します。数値のコピー型が継承する int/round/abs も基底格納値を処理して number を返します。有限値の精度・範囲はホストに従います。

組み込みメソッドの self は定義元の基底型に限定し、そのコピー型も許可します。異種型への流用は TypeError です。例えば `[array length]` を string に適用することはできません。引数評価・束縛後、本体の実行前に受け手を検査し、失敗時は受け手の内容・制約・凍結を保持します。引数評価の副作用は残ります。init/init_type は既存の初期化対象・定義元の検査を使い、native のメソッドは native を基底に持つ登録型にも使えます。型変換コンストラクタの入力規則とユーザー定義関数の引数定義はそれぞれに従います。

## モジュール

| コマンド | 対象と探索順 |
|---|---|
| `import "name"` | 単純な識別子名なら、本体隣の `modules/name.spoon` → Spoon 用 native モジュール → `require` と同じ Spoon ソース解決 |
| `require "path"` | Spoon ソースのみ。呼び出し元を基準にファイルまたは URL を解決 |
| `native_import "name"` | ホストの通常の native import。`modules/` の優先探索はしない |

`import` の native 候補は、Python では `modules/name.py` または `modules/name/__init__.py`（Python の探索規則）、JavaScript では `modules/name.mjs` → `modules/name/index.mjs` です。必ず callable な `spoon_setup` が必要です。

パス・URL を指定した `import` は `modules/` の探索を省略します。候補が存在しない場合だけ次に進みます。構文・依存関係・初期化のエラーはそのまま通知します。最後の `require` 相当の探索では native コードを読みません。`.spoon` の暗黙補完も行いません。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

`* => [rx]` は公開 Namespace を受け取ります。名前付きエクスポートは `import "name" [export_name]`。単独の束縛名は `$default` を受け取ります。宣言がなければ初期化のみ行います。

`native_import` の対応範囲はホスト言語に従います。名前付き指定はホスト側で指定名を取得します。モジュール全体やデフォルト値に相当する対象がないホストでは、その登録形式はエラーになります。

同じ Spoon ソースの `import` / `require` はキャッシュを共有します。同じ native 実体の `import` / `native_import` は VM 単位で `spoon_setup` を一度だけ実行します。

ブラウザーの公式モジュール探索には HTTP HEAD を使います。404 のみを「存在しない」と扱います。配信サーバーは HEAD と ES Modules の MIME タイプに対応する必要があります。

## regexp

`[rx regexp @ pattern, flags]` でパターンを生成します。フラグは `i`、`m`。Python は `re`、JavaScript は `RegExp` の構文に従うため、複雑なパターンの互換性は保証しません。

| メソッド | 主な引数 | 結果 |
|---|---|---|
| `match` | text, index = 0 | 一致文字列、なければ null |
| `test` | text, index = 0 | boolean |
| `search` | text, index = 0 | 一致位置、なければ -1 |
| `exec` | text, index = null | match / capture / index / groups の object、なければ null |
| `last_index` | なし | 次の検索位置 |
| `match_all` | text, count = null | 一致文字列の array |
| `replace` | replacement, text, count = null | 置換後の string |
| `split` | text, maxsplit = null | 分割した array |

`exec` の index を省略すると、同じ文字列では前回の検索位置から継続します。count / maxsplit の null は無制限、0 は処理なし、負数はエラーです。

## 拡張の登録 API

native モジュールに `spoon_setup(api)` を定義します。`api.export_function`、`api.export_type`、`api.export_syntax` で公開する名前を登録します。関数の引数は Spoon の引数定義配列で宣言します。Python はデコレーター、JavaScript はコールバックを使用します。

公開 API には `api.SpoonError`、`api.to_array`、`api.to_object`、`api.run`、`api.eval`、`api.environ` などもあります。実際の宣言、メソッド、型の登録方法は、対応する `modules/regexp.py` / `modules/regexp.mjs` を参照してください。これらの実装は本体の非公開モジュールを import しません。

`api.call(callback, ...args)` は拡張へ渡された callback を位置引数で呼びます。JavaScript の `this` を追加せず、`api.to_array` / `api.to_object` で作った Spoon 値を保持します。返値は通常の callback と同じホスト値で、呼び出せない値は TypeError です。regexp.replace の callback は全版で `match, capture, index, text, groups` の５引数です。capture/groups は Spoon array/object、不一致 capture は null、返値は string に限ります。例外は伝搬し、callback の副作用は保持します。replace 自身は検索位置を更新しません。通常の native_callback のホスト固有の規則は維持します。

実行例は [examples/regexp_callback.spoon](examples/regexp_callback.spoon) です。

## ホスト API と制約

両版の入口は `Interpreter` と `loads`。`loads(source)` は専用デコーダーの読み取り結果を返します。`Interpreter.exec(source, label)` は JSON 評価を行います。JavaScript の実行・drain は Promise、Python は同期 API です。Python は利用終了時に `host.shutdown()` を呼びます。

### 公開５版のホスト API

各版は `exec`、`exec_code`、`command`、`eval`、`run`、`Interpreter.dumps` を提供します。`eval` はデコード済みの値、`run` は文の列を受け取ります。トップレベルの `dumps` は JSON 値の出力、`Interpreter.dumps` は Spoon 値を復元するコードの出力です。`loads` の不正ソースは JSON5DecodeError、実行時の言語エラーは SpoonError で通知します。

| 公開版 | 読み取り／JSON 出力 | 実行 | I/O 完了と終了 |
|---|---|---|---|
| Python | `loads` / `dumps` | 同期 | `vm.host.drain()`、最後に `vm.host.shutdown()` |
| ブラウザー JavaScript | `loads` / `dumps` | Promise を await | `await vm.drain()`。host.shutdown は提供しない |
| Node.js | `loads` / `dumps` | Promise を await | `await vm.drain()`。host.shutdown は提供しない |
| Ruby | `Spoon.loads` / `Spoon.dumps` | 同期 | `vm.drain`、最後に `vm.host.shutdown` |
| PHP | `Spoon\loads` / `Spoon\dumps` | 同期 | `$vm->drain()`、最後に `$vm->host->shutdown()` |

PHP の success/failure 付き I/O はハンドラーまで同期で完了して null を返します。native_callback async と async_function は UnsupportedOperation です。ブラウザーの storage・OPFS・dialog はブラウザーの利用可能な機能に依存します。ホームページの jQuery 連携例は同梱ライブラリを使います。CLI の利用手順とホスト固有の制限は各版の README を参照してください。

`environ.version` は両版とも `"0.0.0"`。`environ.system` などの環境情報、ファイル・対話・native の処理はホスト環境に依存します。ブラウザー版のストレージやダイアログにはブラウザーの権限制約があります。

Spoon のコードはホスト機能を呼び出せるため、信頼できないソースを隔離して実行するためのサンドボックスではありません。

native の表示はホストの文字列をバッククォートで囲みます。通常の文字列化が例外で失敗した場合も汎用表現で続行します。JavaScript は `[object Module]` / `[object Object]` などの型表示を使い、それも取得不能なら typeof に応じて `[object Function]` / `[object Object]`、Python・Ruby は `<native>`、PHP はホストの型名を使います。外側のバッククォートは維持し、print・CLI の最終値・string 変換・native.to_string に適用します。文字列化は再試行せず、副作用は巻き戻しません。Python/Ruby の終了・割り込みなど通常の例外でない制御は抑止しません。表示文字列のホスト間一致や値の復元性は保証しません。

## HTML 文字参照の復元

html_escape の decode は、名前付き参照 `&lt;`・`&gt;`・`&amp;`・`&quot;`・`&apos;`・`&nbsp;`・`&copy;`・`&reg;`・`&yen;` の９種類と数値参照を復元する。名前は大文字・小文字を区別し、末尾のセミコロンは必須。未知の名前・セミコロンのない名前はそのまま残し、接頭辞だけの復元はしない。`&nbsp;` は通常の空白ではなく U+00A0（改行されない空白）となる。数値参照は十進 `&#60;` と十六進 `&#x3C;` / `&#X3C;` を扱い、セミコロンは省略可能。数字のない参照はそのまま残す。復元は一回だけで、復元結果を再解釈しない。0・サロゲート・Unicode 範囲外の数値は U+FFFD（�）へ置換する。数値参照の旧 Windows-1252 対応表は維持し、それ以外の制御文字・非文字コードポイントは保持する。HTML 文書や属性値の解析は行わない。

string.encode / decode の対応形式は unicode_escape・html_escape・percent_encode。その他の形式は ValueError。

Base32 / Base64 の復元では、末尾の未使用ビット０を必須とします。非ゼロなら全版で `ValueError` です。

## べき乗と HTTP フォーム

組み込み number の `**` は、0 の負数乗を ZeroDivisionError、負の基数の有限・非整数乗を ValueError とします。独自の演算メンバーを定義した型は、その定義を優先します。

HTTP の file_request で data に object を指定した場合、値は string / number / boolean / null のみです。boolean は `true` / `false`、null は `null`。有限数は指数表記を十進表記へ展開して不要な小数部末尾の 0 を除き、負の 0 は `0` とします。非有限数は `NaN` / `Infinity` / `-Infinity`。数値の精度・範囲は各処理系に従います。

array / object / binary などのフィールド値は TypeError。キーと値は UTF-8、空白は `+`、英数字と `-._~` 以外は大文字の `%HH` で符号化します。明示指定がなければ Content-Type は application/x-www-form-urlencoded。GET と POST に共通で、キーの送信順には依存しません。複合データは json_stringify と contentType を明示して送れます。

PHP 版は同期 I/O で success/failure を完了して null を返します。native_callback async と async_function は UnsupportedOperation。PHP string・配列参照・名前付き native_import の制約は [PHP 版](php/README.md) を参照してください。
