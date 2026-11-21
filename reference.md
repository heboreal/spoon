# Spoon リファレンス

日本語 · [English](./release/REFERENCE.en.md)

バージョン 0.0.0。Python 3.12+ / ブラウザー ES2022 / Node.js 22+ / Ruby 4.0+ / PHP 8.4+。

ホスト固有の使い方は [Node.js 版](./release/nodejs/README.md)、[Ruby 版](./release/ruby/README.md)、[PHP 版](./release/php/README.md) を参照してください。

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

実行例は [examples/regexp_callback.spoon](./release/examples/regexp_callback.spoon) です。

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

PHP 版は同期 I/O で success/failure を完了して null を返します。native_callback async と async_function は UnsupportedOperation。PHP string・配列参照・名前付き native_import の制約は [PHP 版](./release/php/README.md) を参照してください。

## 引数・呼び出しの読み方

構文関数は `[名前 引数…]`、型コンストラクタは `[型 @ 引数…]`、値に束縛された型メソッドは `[value.method @ 引数…]` または `value.method(引数…);` で呼びます。型から取り出すメソッドは `[array length @ [items]]` のように先頭へ self を渡します。受け手は定義元の基底型またはそのコピー型に限定します。

各メソッドの引数一覧では self を省略しています。通常引数は位置指定と名前付き指定を使えます。`…values` 等の可変長引数は位置指定のみです。「省略可」は実装の省略動作を選び、明示した null と同じとは限りません。名前付き引数の重複・未知の名前・引数数の違反は TypeError です。

構文関数の引数名は説明用です。通常の値引数は一度評価します。「式全体」は残りを一つの式として評価し、「未評価」は宣言やコードとして必要な時にだけ解釈します。変数の値は `[name]` で参照し、式を通常引数に渡す場合は `(: …)` で一値に包みます。

native の `.` はホストの属性を意味します。Spoon の native 型メソッドは `...`、または本書の例のような `[native to_spoon @ [value]]` で呼びます。ホストの関数自体のシグネチャはこの一覧の対象外です。

| 引数 | 型・意味 |
|---|---|
| index / position / start / end | 原則有限の整数 number。string はコードポイント、binary はバイト。負の添字・境界と null の扱いは各関数の説明に従う |
| step | ０でない整数。負数は逆向き |
| size | chunk は正の整数。stream.read/read_line は -1（無制限）または０以上の整数 |
| count / maxsplit | 回数。text 加工・regexp は null で無制限、０で変更なし／分割なし。負数は ValueError、整数以外は TypeError |
| sub / old / new / prefix / suffix / separator | string では string、binary では binary または byte_escape の string。array の検索値は任意の Spoon 値 |
| width / fillchar | width は整数。fillchar は１文字／１バイト、null はスペース |
| callback | Spoon の呼び出し可能な関数。array は１要素ずつ、deepcopy は一値ずつ渡す |
| compare | ２値を受け取り負・零・正の number を返す関数。比較順序・回数は保証しない |
| other / others | object の集合操作では object、array.extend では array |
| types | 内容型の名前・型オブジェクト・その一覧。frozen は変更禁止。namespace では変数名ごとの制約 object |
| serialize | boolean。true は復元用コード、false は JSON 出力用コード |
| fmt | number→string は hex/oct/bin/unicode、string→number は hex/oct/bin/unicode。省略時は通常変換 |
| encoding | 文字エンコーディング名または対応する変換形式。空・未知の名前は ValueError、string 以外は TypeError |
| …options（変換） | number→binary は "signed" と "big"/"little"、または固定幅の "big16"/"little16"/"big32"/"little32"/"big64"/"little64"。binary→number は "signed" と "big"/"little"。string→binary は encoding。不要な形式は明示しない |

### ファイルと JSON の options

| 操作 | 主なキー・既定値 |
|---|---|
| file_open | mode はパス指定時 r、null パスでは w+。r/w/a/r+/w+/a+ と b を使用可能。encoding="utf-8"、newline=null |
| file_read / file_write | mode はそれぞれ r/w。encoding="utf-8"、newline=null。b は binary。相対パスは実行中ソースの場所を基準にする |
| file_request | method は data がなければ GET、あれば POST。GET/POST のみ。headers={}、data 省略可、contentType 省略可、timeout=30000（ミリ秒）。data が object の場合は string/number/boolean/null を共通規則でフォーム化する |
| require | cache=true、name 省略可、drive=""。Spoon ソースだけを読む |
| json_parse | 専用 JSON5 で解析し復元コードを評価する。JSON のデータとしてだけ保存したい値は引用規則に注意する |
| json_stringify | indent で改行と字下げを指定可能。serialize=false の to_json_code に基づく |
| json_serialize | 復元コードを含む JSON テキスト（string）。binary・型制約等を含めて json_parse で復元できる |

I/O には `success {…;}`・`failure {…;}`・`catch {…;}`・`finally {…;}` を指定できます。処理値またはエラー情報を直前値 `[<>]` として受け取ります。ハンドラー付きでは言語上 null を返します。Python・Ruby・JavaScript の非同期処理はホスト側で drain を待ち、PHP はハンドラーまで同期で完了します。例外の副作用や既に消費した iterator は巻き戻しません。

以下のサンプルはそれぞれ独立したプログラムです。file_read/file_write は reference-demo.txt を作成します。require の補助ファイルは `spoon; answer = 42;` を内容とする reference-helper.spoon です。file_request はローカル HTTP サーバーが必要です。ホスト固有の native_import 以外は公開５版の共通記法を使います。

## 構文関数・型メソッドの一覧

標準構文関数 57 件、型メソッド 228 件。型コンストラクタ・def・gettext・regexp も掲載します。リンク先に引数・返値・機能・サンプルがあります。

**構文関数**

[空文字列](#構文-01-空文字列) / [//](#構文-02) / [!!](#構文-03) / [%%](#構文-04) / [:](#構文-05) / [::](#構文-06) / [abs](#構文-07-abs) / [pos](#構文-08-pos) / [neg](#構文-09-neg) / [not](#構文-10-not) / [inv](#構文-11-inv) / [int](#構文-12-int) / [alert](#構文-13-alert) / [confirm](#構文-14-confirm) / [input](#構文-15-input) / [bind](#構文-16-bind) / [bind_apply](#構文-17-bind_apply) / [binder](#構文-18-binder) / [unbind_receiver](#構文-19-unbind_receiver) / [compile](#構文-20-compile) / [callable](#構文-21-callable) / [break](#構文-22-break) / [continue](#構文-23-continue) / [return](#構文-24-return) / [deepcopy](#構文-25-deepcopy) / [delete](#構文-26-delete) / [environ](#構文-27-environ) / [eval](#構文-28-eval) / [exec](#構文-29-exec) / [run](#構文-30-run) / [spoon](#構文-31-spoon) / [for](#構文-32-for) / [while](#構文-33-while) / [if](#構文-34-if) / [format](#構文-35-format) / [import](#構文-36-import) / [require](#構文-37-require) / [json_parse](#構文-38-json_parse) / [json_stringify](#構文-39-json_stringify) / [json_serialize](#構文-40-json_serialize) / [native_eval](#構文-41-native_eval) / [native_import](#構文-42-native_import) / [native_callback](#構文-43-native_callback) / [print](#構文-44-print) / [printf](#構文-45-printf) / [sprintf](#構文-46-sprintf) / [product](#構文-47-product) / [range](#構文-48-range) / [zip](#構文-49-zip) / [throw](#構文-50-throw) / [try](#構文-51-try) / [type](#構文-52-type) / [file_open](#構文-53-file_open) / [file_close](#構文-54-file_close) / [file_read](#構文-55-file_read) / [file_write](#構文-56-file_write) / [file_request](#構文-57-file_request)

**型コンストラクタ**

[null()](#null-コンストラクタ) / [boolean()](#boolean-コンストラクタ) / [number()](#number-コンストラクタ) / [string()](#string-コンストラクタ) / [binary()](#binary-コンストラクタ) / [array()](#array-コンストラクタ) / [object()](#object-コンストラクタ) / [namespace()](#namespace-コンストラクタ) / [function()](#function-コンストラクタ) / [type()](#type-コンストラクタ) / [native()](#native-コンストラクタ) / [iterator()](#iterator-コンストラクタ) / [stream()](#stream-コンストラクタ)

**関数定義と標準関数**

[def](#def) / [gettext](#gettext)

**null メソッド**

[null.to_string](#null-to_string) / [null.copy](#null-copy) / [null.init](#null-init) / [null.init_type](#null-init_type) / [null.to_json_code](#null-to_json_code)

**boolean メソッド**

[boolean.to_string](#boolean-to_string) / [boolean.copy](#boolean-copy) / [boolean.init](#boolean-init) / [boolean.init_type](#boolean-init_type) / [boolean.to_json_code](#boolean-to_json_code) / [boolean.to_number](#boolean-to_number)

**number メソッド**

[number.to_string](#number-to_string) / [number.copy](#number-copy) / [number.init](#number-init) / [number.init_type](#number-init_type) / [number.to_json_code](#number-to_json_code) / [number.round](#number-round) / [number.int](#number-int) / [number.abs](#number-abs) / [number.to_binary](#number-to_binary)

**string メソッド**

[string.to_string](#string-to_string) / [string.copy](#string-copy) / [string.length](#string-length) / [string.is_empty](#string-is_empty) / [string.init](#string-init) / [string.init_type](#string-init_type) / [string.to_json_code](#string-to_json_code) / [string.to_iterator](#string-to_iterator) / [string.is_reiterable](#string-is_reiterable) / [string.to_array](#string-to_array) / [string.to_binary](#string-to_binary) / [string.to_number](#string-to_number) / [string.normalize](#string-normalize) / [string.encode](#string-encode) / [string.decode](#string-decode) / [string.get](#string-get) / [string.index](#string-index) / [string.index_last](#string-index_last) / [string.find](#string-find) / [string.count](#string-count) / [string.slice](#string-slice) / [string.reverse](#string-reverse) / [string.repeat](#string-repeat) / [string.chunk](#string-chunk) / [string.chunk_exact](#string-chunk_exact) / [string.starts_with](#string-starts_with) / [string.ends_with](#string-ends_with) / [string.trim](#string-trim) / [string.trim_start](#string-trim_start) / [string.trim_end](#string-trim_end) / [string.remove_prefix](#string-remove_prefix) / [string.remove_suffix](#string-remove_suffix) / [string.replace](#string-replace) / [string.split](#string-split) / [string.split_last](#string-split_last) / [string.partition](#string-partition) / [string.partition_last](#string-partition_last) / [string.pad_start](#string-pad_start) / [string.pad_end](#string-pad_end) / [string.center](#string-center) / [string.lower](#string-lower) / [string.upper](#string-upper)

**binary メソッド**

[binary.to_string](#binary-to_string) / [binary.copy](#binary-copy) / [binary.length](#binary-length) / [binary.is_empty](#binary-is_empty) / [binary.init](#binary-init) / [binary.init_type](#binary-init_type) / [binary.to_json_code](#binary-to_json_code) / [binary.to_iterator](#binary-to_iterator) / [binary.is_reiterable](#binary-is_reiterable) / [binary.to_array](#binary-to_array) / [binary.to_number](#binary-to_number) / [binary.get](#binary-get) / [binary.index](#binary-index) / [binary.index_last](#binary-index_last) / [binary.find](#binary-find) / [binary.count](#binary-count) / [binary.slice](#binary-slice) / [binary.reverse](#binary-reverse) / [binary.repeat](#binary-repeat) / [binary.chunk](#binary-chunk) / [binary.chunk_exact](#binary-chunk_exact) / [binary.starts_with](#binary-starts_with) / [binary.ends_with](#binary-ends_with) / [binary.trim](#binary-trim) / [binary.trim_start](#binary-trim_start) / [binary.trim_end](#binary-trim_end) / [binary.remove_prefix](#binary-remove_prefix) / [binary.remove_suffix](#binary-remove_suffix) / [binary.replace](#binary-replace) / [binary.split](#binary-split) / [binary.split_last](#binary-split_last) / [binary.partition](#binary-partition) / [binary.partition_last](#binary-partition_last) / [binary.pad_start](#binary-pad_start) / [binary.pad_end](#binary-pad_end) / [binary.center](#binary-center) / [binary.lower](#binary-lower) / [binary.upper](#binary-upper)

**array メソッド**

[array.to_string](#array-to_string) / [array.copy](#array-copy) / [array.length](#array-length) / [array.is_empty](#array-is_empty) / [array.set_type](#array-set_type) / [array.init](#array-init) / [array.init_type](#array-init_type) / [array.to_json_code](#array-to_json_code) / [array.to_iterator](#array-to_iterator) / [array.is_reiterable](#array-is_reiterable) / [array.to_object](#array-to_object) / [array.get](#array-get) / [array.index](#array-index) / [array.index_last](#array-index_last) / [array.find](#array-find) / [array.count](#array-count) / [array.slice](#array-slice) / [array.reverse](#array-reverse) / [array.repeat](#array-repeat) / [array.chunk](#array-chunk) / [array.chunk_exact](#array-chunk_exact) / [array.sort](#array-sort) / [array.map](#array-map) / [array.filter](#array-filter) / [array.each](#array-each) / [array.join](#array-join) / [array.push](#array-push) / [array.insert](#array-insert) / [array.remove](#array-remove) / [array.extend](#array-extend) / [array.delete](#array-delete) / [array.pop](#array-pop) / [array.clear](#array-clear) / [array.sum](#array-sum) / [array.min](#array-min) / [array.max](#array-max)

**object メソッド**

[object.to_string](#object-to_string) / [object.copy](#object-copy) / [object.length](#object-length) / [object.is_empty](#object-is_empty) / [object.set_type](#object-set_type) / [object.init](#object-init) / [object.init_type](#object-init_type) / [object.to_json_code](#object-to_json_code) / [object.to_iterator](#object-to_iterator) / [object.is_reiterable](#object-is_reiterable) / [object.to_array](#object-to_array) / [object.get](#object-get) / [object.has_key](#object-has_key) / [object.set_default](#object-set_default) / [object.remove](#object-remove) / [object.delete](#object-delete) / [object.update](#object-update) / [object.keys_equal](#object-keys_equal) / [object.is_subset](#object-is_subset) / [object.is_superset](#object-is_superset) / [object.is_disjoint](#object-is_disjoint) / [object.union](#object-union) / [object.union_update](#object-union_update) / [object.intersection](#object-intersection) / [object.intersection_update](#object-intersection_update) / [object.difference](#object-difference) / [object.difference_update](#object-difference_update) / [object.symmetric_difference](#object-symmetric_difference) / [object.symmetric_difference_update](#object-symmetric_difference_update) / [object.keys](#object-keys) / [object.values](#object-values) / [object.items](#object-items) / [object.clear](#object-clear)

**namespace メソッド**

[namespace.to_string](#namespace-to_string) / [namespace.copy](#namespace-copy) / [namespace.length](#namespace-length) / [namespace.set_type](#namespace-set_type) / [namespace.init](#namespace-init) / [namespace.init_type](#namespace-init_type) / [namespace.to_json_code](#namespace-to_json_code) / [namespace.to_iterator](#namespace-to_iterator) / [namespace.is_reiterable](#namespace-is_reiterable) / [namespace.to_array](#namespace-to_array) / [namespace.to_object](#namespace-to_object)

**function メソッド**

[function.to_string](#function-to_string) / [function.init](#function-init) / [function.init_type](#function-init_type) / [function.to_json_code](#function-to_json_code)

**type メソッド**

[type.to_string](#type-to_string) / [type.copy](#type-copy) / [type.set_type](#type-set_type) / [type.init](#type-init) / [type.init_type](#type-init_type) / [type.to_json_code](#type-to_json_code)

**native メソッド**

[native.to_string](#native-to_string) / [native.init](#native-init) / [native.init_type](#native-init_type) / [native.to_json_code](#native-to_json_code) / [native.can_convert](#native-can_convert) / [native.is_array](#native-is_array) / [native.is_object](#native-is_object) / [native.is_callable](#native-is_callable) / [native.to_spoon](#native-to_spoon) / [native.to_iterator](#native-to_iterator)

**iterator メソッド**

[iterator.to_string](#iterator-to_string) / [iterator.init](#iterator-init) / [iterator.init_type](#iterator-init_type) / [iterator.to_json_code](#iterator-to_json_code) / [iterator.to_iterator](#iterator-to_iterator) / [iterator.is_reiterable](#iterator-is_reiterable) / [iterator.to_array](#iterator-to_array) / [iterator.to_object](#iterator-to_object) / [iterator.next](#iterator-next)

**stream メソッド**

[stream.to_string](#stream-to_string) / [stream.init](#stream-init) / [stream.init_type](#stream-init_type) / [stream.to_json_code](#stream-to_json_code) / [stream.to_iterator](#stream-to_iterator) / [stream.to_array](#stream-to_array) / [stream.read](#stream-read) / [stream.read_line](#stream-read_line) / [stream.write](#stream-write) / [stream.write_all](#stream-write_all) / [stream.seek](#stream-seek) / [stream.truncate](#stream-truncate) / [stream.read_all](#stream-read_all) / [stream.flush](#stream-flush) / [stream.tell](#stream-tell) / [stream.is_closed](#stream-is_closed) / [stream.is_readable](#stream-is_readable) / [stream.is_writable](#stream-is_writable) / [stream.is_seekable](#stream-is_seekable)

**regexp モジュール**

[regexp.init](#regexp-init) / [regexp.match](#regexp-match) / [regexp.test](#regexp-test) / [regexp.search](#regexp-search) / [regexp.exec](#regexp-exec) / [regexp.last_index](#regexp-last_index) / [regexp.match_all](#regexp-match_all) / [regexp.replace](#regexp-replace) / [regexp.split](#regexp-split)

### 構文関数

#### 構文 01 · 空文字列

**引数：** value…（０個可）。各値を評価し array にする

**返値：** array

**機能：** 各引数を一度評価して配列を作ります。先頭が文字列の配列をデータとして作る場合にも使います。

```text
spoon;
print ["", "red", "blue"];
```

#### 構文 02 · //

**引数：** 任意の未評価要素…。すべて無視。直前値を返す。ソースでは名前を引用する

**返値：** 直前値

**機能：** 引数を評価せず無視します。拡張記法の // コメントと、引用した構文名によるコメントを使えます。

```text
spoon;
: 42;
["//", [throw "Ignored"]];
print;
```

#### 構文 03 · !!

**引数：** command, handler…。command はコード配列。失敗時だけ未評価の handler を解釈する。ハンドラー形式は REFERENCE の簡易 try を参照

**返値：** command の値、または選択されたハンドラーの値

**機能：** command を実行し、例外時だけハンドラーを実行する簡易 try です。

```text
spoon;
print [!! [throw "ExampleError"] [":", "caught"]];
```

#### 構文 04 · %%

**引数：** template, value…。template は string。gettext による翻訳後、% 書式に値を渡す

**返値：** string

**機能：** gettext でテンプレートを翻訳してから % 書式を適用します。gettext の既定動作は入力文字列をそのまま返します。

```text
spoon;
print [%% "Hello, %s!", "Spoon"];
```

#### 構文 05 · :

**引数：** 式全体。評価開始。通常の演算子優先順位を使う

**返値：** 式の結果

**機能：** 後続全体を一つの式として評価します。値を先頭にした式や明示的なグループに使います。

```text
spoon;
print [: 2 + 3 * 4];
```

#### 構文 06 · ::

**引数：** 未評価の先頭値, 式の続き?。先頭値を引用・コピーし、続きは式として評価する

**返値：** 引用した値、または後続式の結果

**機能：** 最初の値をコードとして実行せずコピーします。続きがあれば式として評価します。

```text
spoon;
data = [:: [print "not executed"]];
print [data];
```

#### 構文 07 · abs

**引数：** 式全体?（直前値）。結果は number。絶対値を返す

**返値：** number

**機能：** 数値の絶対値を返します。省略時は直前値を使います。

```text
spoon;
print [abs 3 - 8];
```

#### 構文 08 · pos

**引数：** 式全体?（直前値）。number。正符号を適用する

**返値：** number

**機能：** 数値に正符号を適用します。省略時は直前値を使います。

```text
spoon;
print [pos -3];
```

#### 構文 09 · neg

**引数：** 式全体?（直前値）。number。符号を反転する

**返値：** number

**機能：** 数値の符号を反転します。省略時は直前値を使います。

```text
spoon;
print [neg 3];
```

#### 構文 10 · not

**引数：** 式全体?（直前値）。boolean。論理否定する

**返値：** boolean

**機能：** boolean を否定します。数値の暗黙の真偽変換は行いません。

```text
spoon;
print [not false];
```

#### 構文 11 · inv

**引数：** 式全体?（直前値）。整数の number。ビット反転する

**返値：** number

**機能：** 整数のビットを反転します。

```text
spoon;
print [inv 3];
```

#### 構文 12 · int

**引数：** 式全体?（直前値）。結果は number。小数を０方向へ切り捨てる

**返値：** number

**機能：** 有限数の小数部を０方向に切り捨てます。NaN・Infinity は ValueError です。

```text
spoon;
print [int -3.8];
```

#### 構文 13 · alert

**引数：** message。string。表示して同じ message を返す

**返値：** 表示した message（string）

**機能：** ホストの対話表示を使います。ブラウザーはダイアログ、CLI はホストの対話機能を使います。

**実行環境：** 対話表示を行います。

```text
spoon;
print [alert "Hello, Spoon!"];
```

#### 構文 14 · confirm

**引数：** message。string。boolean を返す

**返値：** boolean

**機能：** ホストの確認入力を取得します。

**実行環境：** 対話入力が必要です。

```text
spoon;
print [confirm "Continue?"];
```

#### 構文 15 · input

**引数：** message。string。入力 string を返す

**返値：** string

**機能：** ホストの対話入力を取得します。キャンセル・中断はホストの規則に従います。

**実行環境：** 対話入力が必要です。

```text
spoon;
print [input "Your name?"];
```

#### 構文 16 · bind

**引数：** function_value, value…（０個可）。位置引数を固定。コンテナも一値。ホスト呼び出しフックに対する受け手の束縛にも使用する

**返値：** function

**機能：** Spoon 関数の先頭から位置引数を固定した部分適用関数を作ります。元の関数は変更しません。

```text
spoon;
add = def (first, second) {
    return [first] + [second];
};
add10 = [bind [add], 10];
print [add10 @ 5];
```

#### 構文 17 · bind_apply

**引数：** function_value, container…（０個可）。評価済み array を位置引数、object を名前付き引数に展開して固定。array は object より前。同名キーは後の object が上書き

**返値：** function

**機能：** array を位置引数、object を名前付き引数として展開し、引数を固定します。array は object より前に指定します。

```text
spoon;
add = def (first, second) {
    return [first] + [second];
};
add10 = [bind_apply [add], {first: 10}];
print [add10 @ 5];
```

#### 構文 18 · binder

**引数：** function_value, parameter_declaration…（０個可）。対象だけ評価。宣言は未評価で型・既定値を含められる。既定値は作成時に評価。固定対象に可変長仮引数は不可

**返値：** function（部分適用関数を作るファクトリー）

**機能：** 未評価の宣言で固定する引数を選びます。宣言の既定値はファクトリー作成時に評価します。可変長引数自体の固定はできません。

```text
spoon;
add = def (first, second) {
    return [first] + [second];
};
make_add = [binder [add], first];
add10 = [make_add @ 10];
print [add10 @ 5];
```

#### 構文 19 · unbind_receiver

**引数：** function_value。Spoon 関数。受け手の束縛を解除し、部分適用の固定値は維持

**返値：** function

**機能：** 束縛関数の受け手だけを解除し、部分適用の固定値を保持します。

```text
spoon;
multiply = def (self, item) {
    return [self factor] * [item];
};
object_value = {factor: 10, multiply: [multiply]};
bound = [object_value multiply];
plain = [unbind_receiver [bound]];
print [plain @ [object_value], 3];
```

#### 構文 20 · compile

**引数：** function_value。Spoon 関数をコンパイル

**返値：** コンパイル済み function

**機能：** Spoon 関数をコンパイルして返します。言語上の評価結果は通常実行と同じです。

```text
spoon;
square = def (value) {
    return [value] ** 2;
};
compiled = [compile [square]];
print [compiled @ 4];
```

#### 構文 21 · callable

**引数：** 式全体?（直前値）。式の結果の呼び出し可否を boolean で返す。対象は呼び出さない

**返値：** boolean

**機能：** 式の結果が呼び出し可能かを調べます。対象は呼び出しません。

```text
spoon;
print [callable [number]];
print [callable 42];
```

#### 構文 22 · break

**引数：** 式全体?（直前値）。ループを終了。式は一度評価。関数境界を越えてループを終了できない

**返値：** ループに渡す値（その場から制御を移す）

**機能：** 現在のループを終了します。ループ外や関数境界を越える終了はできません。

```text
spoon;
for (range 5) => [i] {
    if ([i] == 2) {
        break [i];
    };
    print [i];
};
```

#### 構文 23 · continue

**引数：** 式全体?（直前値）。次の反復へ。while では結果を次の条件の直前値にする。for では継続値を結果に採用しない

**返値：** 継続値（次の反復へ制御を移す）

**機能：** 本体の残りを飛ばします。while では継続値を次の条件の直前値にし、for では結果に採用しません。

```text
spoon;
for (range 4) => [i] {
    if ([i] == 1) {
        continue;
    };
    print [i];
};
```

#### 構文 24 · return

**引数：** 式全体?（直前値）。関数を終了。式は一度評価。関数外では SyntaxError

**返値：** 関数の返値（関数を終了）

**機能：** 後続式の値を返して関数を終了します。省略時は直前値。関数外は SyntaxError です。

```text
spoon;
answer = def () {
    return 42;
};
print [answer @];
```

#### 構文 25 · deepcopy

**引数：** value, callback?。callback は浅いコピーを行う関数。一引数で値を受け取る

**返値：** 再帰コピーした値

**機能：** array/object の共有と循環を維持して再帰コピーします。callback は浅いコピーを担当し、プリミティブ値には出現ごとに呼ばれます。内容型制約も検査します。

```text
spoon;
original = [[1, 2], [3]];
cloned = [deepcopy [original]];
print [cloned];
```

#### 構文 26 · delete

**引数：** reference。未評価の変数参照。local・outer・global 可。添え字不可

**返値：** 直前値

**機能：** 未評価の変数参照を削除します。local・outer・global を指定でき、添え字は対象外です。

```text
spoon;
temporary = 3;
delete [temporary];
print "deleted";
```

#### 構文 27 · environ

**引数：** なし。環境情報を返す

**返値：** object

**機能：** version・system・platform・言語・ソース位置などの実行環境情報を返します。ホストにより値や追加項目が異なります。

```text
spoon;
environment = [environ];
print [environment version];
```

#### 構文 28 · eval

**引数：** code…（０個可）。未評価コードを子名前空間で順次実行

**返値：** 最後のコードの値

**機能：** 子名前空間でコード列を評価します。局所変数は外へ追加しません。

```text
spoon;
print [eval {
    temporary = 5;
    : [temporary] * 2;
}];
```

#### 構文 29 · exec

**引数：** document…（０個可）。未評価 JSON 文書を子名前空間で順次実行

**返値：** 最後の文書の評価結果

**機能：** 子名前空間で JSON 文書を評価します。spoon または : で始まる配列を実行入口として扱います。

```text
spoon;
print [exec [spoon, [":", 2, "+", 3]]];
```

#### 構文 30 · run

**引数：** code…（０個可）。未評価コードを現在の名前空間で順次実行

**返値：** 最後のコードの値

**機能：** 現在の名前空間で未評価コードを順に実行します。

```text
spoon;
run {
    answer = 42;
};
print [answer];
```

#### 構文 31 · spoon

**引数：** code…（０個可）。未評価コードを現在の名前空間で順次実行。文書の実行入口

**返値：** 最後のコードの値

**機能：** 現在の名前空間でコードを実行する文書の入口です。

```text
spoon;
answer = 42;
print [answer];
```

#### 構文 32 · for

**引数：** iterable, `=>` reference / `=>>` declarations, code。iterable を一度評価。受け取り指定と code は未評価。イテレータの式は独立した command に包む

**返値：** ループの最後の値（break 時は指定値）

**機能：** iterable を一度評価して走査します。=> は一値の受け取り、=>> は展開受け取りです。

```text
spoon;
for (range 1, 4) => [i] {
    print [i];
};
```

#### 構文 33 · while

**引数：** condition, code。condition を毎反復評価。code は未評価。詳細は下記

**返値：** 最後の本体の値、または break の指定値

**機能：** 条件が true の間だけ本体を実行します。条件は毎反復評価し、boolean が必要です。

```text
spoon;
count = 0;
while ([count] < 3) {
    print [count];
    count = [count] + 1;
};
```

#### 構文 34 · if

**引数：** condition, code, (`elif`, condition, code)…?, (`else`, code)?。条件の括弧内は式。最初に真になった code のみ実行。詳細は下記

**返値：** 選択した枝の最後の値。該当しない場合は直前値

**機能：** if/elif の条件を順に評価し、最初に真となった枝だけ実行します。else は省略できます。

```text
spoon;
if (3 > 2) {
    print "yes";
} else {
    print "no";
};
```

#### 構文 35 · format

**引数：** template, value…。string の template 内の `{…}` をコードとして評価。値は `$1`・`$2`… に格納

**返値：** string

**機能：** テンプレートの {…} を Spoon コードとして評価します。後続の値は $1・$2… で参照できます。

```text
spoon;
print [format "answer={$1 + 1}", 41];
```

#### 構文 36 · import

**引数：** module_path, declarations?。path のみ評価。名前宣言は未評価。modules/のSpoon・Spoon用nativeを優先し、なければrequire相当のSpoon読み込み

**返値：** namespace（読み込んだモジュール）

**機能：** modules/ の Spoon ソースを優先し、なければ Spoon 用 native モジュールを探します。見つからない場合は require と同じ方法で Spoon ソースを解決します。宣言した公開値を現在のスコープへ取り込みます。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

#### 構文 37 · require

**引数：** path, options?（空 object）。値を評価してモジュールを読み込む

**返値：** namespace

**機能：** Spoon ソースだけを読み込みます。options の cache・name・drive を指定できます。native モジュールは対象外です。

**実行環境：** 同じディレクトリに reference-helper.spoon を配置して実行します。

```text
spoon;
module = [require "./reference-helper.spoon", {}];
print [module answer];
```

#### 構文 38 · json_parse

**引数：** text, options?。string と省略可能な object。解析した復元コードを評価

**返値：** 解析・復元した Spoon 値

**機能：** 専用 JSON5 デコーダーで解析した復元コードを評価します。信頼できないコードを隔離する機能ではありません。

```text
spoon;
item = [json_parse `{"name":"Spoon"}`];
print [item name];
```

#### 構文 39 · json_stringify

**引数：** value, options?。値と省略可能な object。JSON string を返す

**返値：** string

**機能：** 値を JSON 文字列にします。options で indent 等を指定します。

```text
spoon;
print [json_stringify {name: "Spoon"}];
```

#### 構文 40 · json_serialize

**引数：** value, options?。値と省略可能な object。再評価可能なコードを含む JSON テキスト（string）を返す

**返値：** string（復元コードの JSON テキスト）

**機能：** to_json_code(true) の結果を [spoon, code] で囲んでテキスト化します。json_parse で復元できます。to_json_code 自体の返値は JSON の値構造です。

```text
spoon;
encoded = [json_serialize [binary @ "abc"]];
restored = [json_parse [encoded]];
print [restored];
```

#### 構文 41 · native_eval

**引数：** source。string。ホスト言語の式を評価

**返値：** native

**機能：** ホスト言語の式を評価します。ソースはホスト固有です。

```text
spoon;
result = [native_eval "1 + 2"];
print [native to_spoon @ [result]];
```

#### 構文 42 · native_import

**引数：** module_name, declarations?。module_name のみ評価。宣言は未評価。ホストの読み込み規則を使う

**返値：** native（ホストモジュール）

**機能：** ホストの規則でモジュールを読み込みます。modules/ を優先しません。名前指定・既定値・名前空間形式を使い、ホストが未対応の形式はエラーになります。

**実行環境：** Python の例。JavaScript・Node.js・Ruby・PHP は各ホストのモジュール名と公開対象を指定します。

```text
spoon;
native_import "math" [sqrt];
print [sqrt @ 9];
```

#### 構文 43 · native_callback

**引数：** mode?, function_value, (`catch`, code)?, (`finally`, code)?。mode は未評価の sync（既定）/async。関数値を評価。節は未評価で finally は最後

**返値：** native（ホストから呼べる関数）

**機能：** Spoon 関数をホストのコールバックに変換します。sync が既定。PHP の async は UnsupportedOperation。JavaScript の通常コールバックは this を先頭に追加する規則を維持します。

```text
spoon;
identity = def (value) {
    return [value];
};
callback = [native_callback sync [identity]];
print [native is_callable @ [callback]];
```

#### 構文 44 · print

**引数：** value…（０個なら直前値）。各要素を値として評価。引数全体を式としては扱わない

**返値：** 直前値

**機能：** 値を空白で区切り改行付きで出力します。引数なしなら直前値を表示します。

```text
spoon;
print "Spoon", 2026;
```

#### 構文 45 · printf

**引数：** template, value…。% 書式。各値を評価し、改行付き出力。直前値を返す

**返値：** 直前値

**機能：** % 書式の結果を改行付きで出力します。

```text
spoon;
printf "%s: %d", "answer", 42;
```

#### 構文 46 · sprintf

**引数：** template, value…。% 書式。各値を評価して string を返す

**返値：** string

**機能：** % 書式の結果を文字列で返します。出力は行いません。

```text
spoon;
print [sprintf "%s: %d", "answer", 42];
```

#### 構文 47 · product

**引数：** iterable…（０個可）。各入力を評価。２番目以降は再走査可能でなければならない

**返値：** iterator

**機能：** 直積を返します。２番目以降は再走査可能な入力が必要です。０引数では空の組を１件生成します。

```text
spoon;
pairs = [product [1, 2], [3, 4]];
print [pairs.to_array @];
```

#### 構文 48 · range

**引数：** stop / start, stop / start, stop, step。整数。start の既定は０、step の既定は１。step は０不可

**返値：** 再走査可能な iterator

**機能：** 整数列を stop 未満まで生成します。１引数は start=0、step=1。step=0 は ValueError。

```text
spoon;
values = [range 1, 6, 2];
print [values.to_array @];
```

#### 構文 49 · zip

**引数：** iterable…（０個可）。各入力を評価。最短入力までの組の array を返す

**返値：** array

**機能：** 複数の iterable を最短入力の長さまで組み合わせます。０引数では空配列です。

```text
spoon;
print [zip [1, 2], [3, 4]];
```

#### 構文 50 · throw

**引数：** error_name, payload…。各値を評価。error_name は string

**返値：** 通常の返値なし（例外）

**機能：** string の例外名と任意の payload を投げます。catch 内では <!> と <!!> で参照できます。

```text
spoon;
try {
    throw "ExampleError", "details";
} catch {
    print [<!>];
};
```

#### 構文 51 · try

**引数：** code, (`catch`, code)?, (`finally`, code)?。すべて未評価コード。catch/finally の少なくとも一つが必要、finally は最後

**返値：** 本体または catch の値

**機能：** 例外処理と後処理を行います。catch/finally の少なくとも一方が必要で、finally は最後です。

```text
spoon;
try {
    throw "ExampleError";
} catch {
    print [<!>];
} finally {
    print "finished";
};
```

#### 構文 52 · type

**引数：** value / name, base, definition_code。一引数は評価した値の型オブジェクトを返す。三引数は name・base を評価。name は string、base は型オブジェクトまたは型名 string。未評価定義コードは object を返す

**返値：** type

**機能：** １引数は値の型、３引数は名前付きユーザー型を定義します。定義コードはメンバー object を返し、既定の直前値は基底型メンバーのコピーです。

```text
spoon;
type "Score", [number], {;};
value = [Score @ 42];
print [[type [value]] type_name];
```

#### 構文 53 · file_open

**引数：** path, options, clause…?。path・options を評価。options は object。stream を返す

**返値：** stream。ハンドラー付きでは null

**機能：** options の mode・encoding・newline でストリームを開きます。path=null はメモリ上の一時ストリームです。

```text
spoon;
handle = [file_open null, {mode: "w+"}];
handle.write("Spoon");
handle.seek(0);
print [handle.read @];
file_close [handle];
```

#### 構文 54 · file_close

**引数：** stream, clause…?。stream を評価。後述の I/O 節を指定可能

**返値：** null

**機能：** ストリームを閉じます。閉じた後の読み書きは ValueError です。

```text
spoon;
handle = [file_open null, {mode: "w+"}];
file_close [handle];
print [handle.is_closed @];
```

#### 構文 55 · file_read

**引数：** path, options, clause…?。path・options を評価。options は object

**返値：** string または binary。ハンドラー付きでは null

**機能：** ファイル全体を読みます。mode の b で binary、既定はテキストです。

**実行環境：** CLI のパス指定例。ブラウザーではパスを LocalStorage:reference-demo.txt に置き換えます。

```text
spoon;
file_write "reference-demo.txt", {}, "Spoon";
print [file_read "reference-demo.txt", {}];
```

#### 構文 56 · file_write

**引数：** path, options, data, clause…?。この順序で値を評価。options は object

**返値：** 書き込んだ string または binary。ハンドラー付きでは null

**機能：** 指定したファイルへ data を書きます。mode・encoding・newline を options で指定します。

**実行環境：** CLI のパス指定例。ブラウザーではパスを LocalStorage:reference-demo.txt に置き換えます。

```text
spoon;
file_write "reference-demo.txt", {}, "Spoon";
print [file_read "reference-demo.txt", {}];
```

#### 構文 57 · file_request

**引数：** path, options, clause…?。path・options を評価。options は object

**返値：** string または binary。ハンドラー付きでは null

**機能：** HTTP リソースを取得します。method・headers・data・contentType 等を指定できます。ブラウザーでは CORS 等の制約があります。

**実行環境：** ローカル HTTP サーバーに reference-data.txt（内容 Spoon）を配置して実行します。

```text
spoon;
response = [file_request "http://127.0.0.1:8766/reference-data.txt", {}];
print [response];
```

### 型コンストラクタ

#### null() コンストラクタ

**引数：** value省略可（null）

**返値：** null

**機能：** null に変換します。

```text
spoon;
print [null @];
```

#### boolean() コンストラクタ

**引数：** value省略可（false）

**返値：** boolean

**機能：** 値を boolean に変換します。

```text
spoon;
print [boolean @ 1];
```

#### number() コンストラクタ

**引数：** value省略可（0）, fmt省略可

**返値：** number

**機能：** 値を数値に変換します。

```text
spoon;
print [number @ "42"];
```

#### string() コンストラクタ

**引数：** value省略可（空文字列）, fmt省略可

**返値：** string

**機能：** 値を文字列に変換します。

```text
spoon;
print [string @ 42];
```

#### binary() コンストラクタ

**引数：** value省略可（空binary）, encoding/数値変換オプション省略可

**返値：** binary

**機能：** 文字列・数値・バイト列を binary に変換します。

```text
spoon;
print [binary @ "Spoon"];
```

#### array() コンストラクタ

**引数：** value省略可（空array）, types省略可

**返値：** array

**機能：** iterable を配列に変換します。同種コピーは制約を保持し、異種変換は any・変更可能です。

```text
spoon;
print [array @ "Spoon"];
```

#### object() コンストラクタ

**引数：** value省略可（空object）, types省略可

**返値：** object

**機能：** ペア列から object を作ります。同種コピーは制約を保持します。

```text
spoon;
print [object @ [["", "name", "Spoon"]]];
```

#### namespace() コンストラクタ

**引数：** parent_or_values=null, constraints省略可

**返値：** namespace

**機能：** 親 namespace または初期値 object から名前空間を作ります。

```text
spoon;
space = [namespace @ {answer: 42}];
print [space answer];
```

#### function() コンストラクタ

**引数：** function_value（必須）

**返値：** function

**機能：** 関数値を function として扱います。関数の新規定義には def を使います。

```text
spoon;
identity = def (item) {
    return [item];
};
call = [function @ [identity]];
print [call @ 42];
```

#### type() コンストラクタ

**引数：** value（必須）

**返値：** type

**機能：** 値の型オブジェクトを返します。新しい型の定義は type 構文関数です。

```text
spoon;
meta = [type [number]];
print [[meta @ 42] type_name];
```

#### native() コンストラクタ

**引数：** value（必須）

**返値：** native

**機能：** Spoon 値をホスト値で包みます。関数ならホストから呼べる値へ変換します。

```text
spoon;
value = [native @ [1, 2]];
print [native to_spoon @ [value]];
```

#### iterator() コンストラクタ

**引数：** iterator_value（必須）

**返値：** iterator

**機能：** 既存 iterator を受け取ります。array 等の走査は to_iterator を使います。

```text
spoon;
values = [iterator @ [range 1, 3]];
print [values.next @];
```

#### stream() コンストラクタ

**引数：** stream_value（必須）

**返値：** stream

**機能：** 既存 stream を受け取ります。新規ファイルは file_open で開きます。

```text
spoon;
handle = [file_open null, {mode: "w+"}];
copy = [stream @ [handle]];
print [copy.is_readable @];
file_close [handle];
```

### 関数定義と標準関数

#### def

**引数：** parameters（未評価の宣言）, return_type省略可, code（未評価）

**返値：** function

**機能：** 引数・返値の型、既定値、可変長引数を宣言して関数を定義する演算子です。呼び出し時に新しい局所スコープを作ります。

```text
spoon;
square = def (value :number) :number {
    return [value] ** 2;
};
print [square @ 4];
```

#### gettext

**引数：** message（string）

**返値：** string

**機能：** 翻訳用の標準関数。既定では message をそのまま返します。%% がテンプレートの翻訳に使います。

```text
spoon;
print [gettext @ "Hello, Spoon!"];
```

### null メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### null.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = null;
print [value.to_string @];
```

#### null.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = null;
print [value.copy @];
```

#### null.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = null;
type "Example", "null", {;};
item = [Example @ null];
print [[type [item]] type_name];
```

#### null.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "null", {;};
print [[Example] type_name];
```

#### null.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = null;
print [value.to_json_code @];
```

### boolean メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### boolean.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = true;
print [value.to_string @];
```

#### boolean.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = true;
print [value.copy @];
```

#### boolean.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = true;
type "Example", "boolean", {;};
item = [Example @ true];
print [[type [item]] type_name];
```

#### boolean.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "boolean", {;};
print [[Example] type_name];
```

#### boolean.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = true;
print [value.to_json_code @];
```

#### boolean.to_number

**引数：** 引数なし

**返値：** number

**機能：** boolean は 0/1、string は指定形式または既定の数値文字列、binary は最大８バイトを数値へ変換します。形式・変換不能な入力は ValueError、型違反は TypeError です。

```text
spoon;
value = true;
print [value.to_number @];
```

### number メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### number.to_string

**引数：** fmt（省略可）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = -12.5;
print [value.to_string @];
```

#### number.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = -12.5;
print [value.copy @];
```

#### number.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = -12.5;
type "Example", "number", {;};
item = [Example @ 42];
print [[type [item]] type_name];
```

#### number.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "number", {;};
print [[Example] type_name];
```

#### number.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = -12.5;
print [value.to_json_code @];
```

#### number.round

**引数：** precision=0, mode="half_away_from_zero"

**返値：** number

**機能：** 小数点以下 precision 桁に丸めます。負の precision は整数部の桁を丸めます。mode は half_away_from_zero・half_towards_zero・half_even。NaN/Infinity はそのまま返します。

```text
spoon;
value = -12.5;
print [value.round @ 0];
```

#### number.int

**引数：** 引数なし

**返値：** number

**機能：** 小数部を０方向へ切り捨てます。NaN/Infinity は ValueError です。

```text
spoon;
value = -12.5;
print [value.int @];
```

#### number.abs

**引数：** 引数なし

**返値：** number

**機能：** 数値の絶対値を返します。

```text
spoon;
value = -12.5;
print [value.abs @];
```

#### number.to_binary

**引数：** …options（位置引数のみ）

**返値：** binary

**機能：** number または string を binary に変換します。number は signed と big/little または big16/little16/big32/little32/big64/little64 のオプション文字列を指定します。既定は unsigned/little の最小幅。string は文字エンコーディング名を指定します。

```text
spoon;
value = 42;
print [value.to_binary @];
```

### string メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### string.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = "Spoon";
print [value.to_string @];
```

#### string.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = "Spoon";
print [value.copy @];
```

#### string.length

**引数：** 引数なし

**返値：** number（整数）

**機能：** 要素数を返します。string は Unicode コードポイント数、binary はバイト数、object/namespace は公開された項目数です。

```text
spoon;
value = "Spoon";
print [value.length @];
```

#### string.is_empty

**引数：** 引数なし

**返値：** boolean

**機能：** 要素数が０なら true を返します。

```text
spoon;
value = "Spoon";
print [value.is_empty @];
```

#### string.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = "Spoon";
type "Example", "string", {;};
item = [Example @ "Spoon"];
print [[type [item]] type_name];
```

#### string.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "string", {;};
print [[Example] type_name];
```

#### string.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = "Spoon";
print [value.to_json_code @];
```

#### string.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = "Spoon";
print [[value.to_iterator @].to_array @];
```

#### string.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = "Spoon";
print [value.is_reiterable @];
```

#### string.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = "Spoon";
print [value.to_array @];
```

#### string.to_binary

**引数：** …options（位置引数のみ）

**返値：** binary

**機能：** number または string を binary に変換します。number は signed と big/little または big16/little16/big32/little32/big64/little64 のオプション文字列を指定します。既定は unsigned/little の最小幅。string は文字エンコーディング名を指定します。

```text
spoon;
value = "Spoon";
print [value.to_binary @];
```

#### string.to_number

**引数：** fmt（省略可）

**返値：** number

**機能：** boolean は 0/1、string は指定形式または既定の数値文字列、binary は最大８バイトを数値へ変換します。形式・変換不能な入力は ValueError、型違反は TypeError です。

```text
spoon;
value = "42";
print [value.to_number @];
```

#### string.normalize

**引数：** form="NFC"

**返値：** string

**機能：** NFC/NFD/NFKC/NFKD で Unicode 正規化します。省略時のみ NFC。空文字列でも form を検査し、string 以外は TypeError、未知の形式は ValueError です。

```text
spoon;
value = "e\u0301";
print [value.normalize @ "NFC"];
```

#### string.encode

**引数：** encoding="unicode_escape"

**返値：** string

**機能：** unicode_escape・html_escape・percent_encode でテキストを符号化します。HTML は構文文字と非 ASCII 文字を数値参照にします。

```text
spoon;
value = "<Spoon>";
print [value.encode @ "html_escape"];
```

#### string.decode

**引数：** encoding="unicode_escape"

**返値：** string

**機能：** unicode_escape・html_escape・percent_encode を復元します。HTML は９種類の名前付き参照と数値参照。未知の名前は保持し、不正な数値参照は U+FFFD にします。

```text
spoon;
value = "&lt;Spoon&gt;";
print [value.decode @ "html_escape"];
```

#### string.get

**引数：** index（必須）, default=null

**返値：** 要素の値、または default

**機能：** 要素を取得します。配列・文字列・binary の負の添字は末尾相対です。範囲外・欠如キーでは default を返し、既存の null はそのまま返します。binary の要素は１バイトの binary です。

```text
spoon;
value = "Spoon";
print [value.get @ 1];
```

#### string.index

**引数：** sub（必須）, position=0

**返値：** number（位置、なければ -1）

**機能：** position から前方検索します。array は深い等値、string/binary は部分一致です。null の position は末尾を表します。

```text
spoon;
value = "Spoon";
print [value.index @ "o"];
```

#### string.index_last

**引数：** sub（必須）, position=null

**返値：** number（位置、なければ -1）

**機能：** 一致開始位置が position 以下の最後の一致を探します。null は末尾。string は文字位置、binary はバイト位置です。

```text
spoon;
value = "Spoon";
print [value.index_last @ "o"];
```

#### string.find

**引数：** sub（必須）, position=0

**返値：** boolean

**機能：** position 以降に一致があるかを返します。array は深い等値、string/binary は部分一致です。

```text
spoon;
value = "Spoon";
print [value.find @ "o"];
```

#### string.count

**引数：** sub（必須）

**返値：** number（整数）

**機能：** 一致数を返します。string/binary は重ならない部分一致数で、空の検索値の数は length+1 です。

```text
spoon;
value = "Spoon";
print [value.count @ "o"];
```

#### string.slice

**引数：** start=null, end=null, step=1

**返値：** 同じ種類の新しい値

**機能：** start 以上 end 未満を step 刻みで抽出します。負の境界と負の step に対応し、範囲外は切り詰めます。step=0 は ValueError です。

```text
spoon;
value = "Spoon";
print [value.slice @ 1, 4];
```

#### string.reverse

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 要素・文字・バイトを逆順にします。元の値は変更しません。

```text
spoon;
value = "Spoon";
print [value.reverse @];
```

#### string.repeat

**引数：** count（必須）

**返値：** 同じ種類の新しい値

**機能：** 整数 count 回繰り返します。０以下は空。array の要素はコピーせず共有します。

```text
spoon;
value = "Spoon";
print [value.repeat @ 2];
```

#### string.chunk

**引数：** size（必須）, padding（省略可）

**返値：** array

**機能：** 正の整数 size ごとに分割します。末尾の端数も残し、padding を指定した場合は補います。string の padding は１文字、binary は１バイト、array は任意値です。

```text
spoon;
value = "Spoon";
print [value.chunk @ 2];
```

#### string.chunk_exact

**引数：** size（必須）

**返値：** array

**機能：** 正の整数 size ごとに分割し、末尾の端数は捨てます。

```text
spoon;
value = "Spoon";
print [value.chunk_exact @ 2];
```

#### string.starts_with

**引数：** prefix（必須）, position=0

**返値：** boolean

**機能：** position から prefix と一致するかを返します。position は有限整数で、明示した null は TypeError です。

```text
spoon;
value = "Spoon";
print [value.starts_with @ "Sp"];
```

#### string.ends_with

**引数：** suffix（必須）, end_position=null

**返値：** boolean

**機能：** end_position の直前が suffix と一致するかを返します。null は全長です。

```text
spoon;
value = "Spoon";
print [value.ends_with @ "on"];
```

#### string.trim

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 両端から chars の文字集合に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = "Spoon";
print [value.trim @];
```

#### string.trim_start

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 先頭から chars に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = "Spoon";
print [value.trim_start @];
```

#### string.trim_end

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 末尾から chars に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = "Spoon";
print [value.trim_end @];
```

#### string.remove_prefix

**引数：** prefix（必須）

**返値：** 同じ種類の新しい値

**機能：** 完全一致する接頭辞 prefix を一度だけ除きます。一致しない場合は内容を保ちます。

```text
spoon;
value = "Spoon";
print [value.remove_prefix @ "Sp"];
```

#### string.remove_suffix

**引数：** suffix（必須）

**返値：** 同じ種類の新しい値

**機能：** 完全一致する接尾辞 suffix を一度だけ除きます。一致しない場合は内容を保ちます。

```text
spoon;
value = "Spoon";
print [value.remove_suffix @ "on"];
```

#### string.replace

**引数：** old（必須）, new（必須）, count=null

**返値：** 同じ種類の新しい値

**機能：** リテラル old を new に置換します。count=null は全件、０は変更なし。count は非負整数です。正規表現は使いません。

```text
spoon;
value = "Spoon";
print [value.replace @ "o", "0"];
```

#### string.split

**引数：** separator（必須）, maxsplit=null

**返値：** array

**機能：** 空でない separator で左から分割します。maxsplit=null は無制限、０は元の値１個の配列です。

```text
spoon;
value = "Spoon";
print [value.split @ "o", 1];
```

#### string.split_last

**引数：** separator（必須）, maxsplit=null

**返値：** array

**機能：** 空でない separator で右から分割します。返す配列の要素は元の並び順です。maxsplit は分割回数の上限です。

```text
spoon;
value = "Spoon";
print [value.split_last @ "o", 1];
```

#### string.partition

**引数：** separator（必須）

**返値：** array（３要素）

**機能：** 最初の separator の前・区切り・後に分けます。区切りがなければ [元の値, 空, 空] です。

```text
spoon;
value = "Spoon";
print [value.partition @ "o"];
```

#### string.partition_last

**引数：** separator（必須）

**返値：** array（３要素）

**機能：** 最後の separator の前・区切り・後に分けます。区切りがなければ [空, 空, 元の値] です。

```text
spoon;
value = "Spoon";
print [value.partition_last @ "o"];
```

#### string.pad_start

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width に達するまで先頭を fillchar で埋めます。null はスペース。fillchar は１文字/１バイトです。

```text
spoon;
value = "Spoon";
print [value.pad_start @ 8, "."];
```

#### string.pad_end

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width に達するまで末尾を fillchar で埋めます。元の長さより小さい width では切り詰めません。

```text
spoon;
value = "Spoon";
print [value.pad_end @ 8, "."];
```

#### string.center

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width の中央に配置します。余りが奇数で幅も奇数なら左に１つ多く、それ以外は右に１つ多く置きます。

```text
spoon;
value = "Spoon";
print [value.center @ 8, "."];
```

#### string.lower

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 小文字へ変換します。string は Unicode、binary は ASCII の A–Z のみを変換します。

```text
spoon;
value = "Spoon";
print [value.lower @];
```

#### string.upper

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 大文字へ変換します。string は Unicode、binary は ASCII の a–z のみを変換します。

```text
spoon;
value = "Spoon";
print [value.upper @];
```

### binary メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### binary.to_string

**引数：** encoding="byte_escape"

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.to_string @];
```

#### binary.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.copy @];
```

#### binary.length

**引数：** 引数なし

**返値：** number（整数）

**機能：** 要素数を返します。string は Unicode コードポイント数、binary はバイト数、object/namespace は公開された項目数です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.length @];
```

#### binary.is_empty

**引数：** 引数なし

**返値：** boolean

**機能：** 要素数が０なら true を返します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.is_empty @];
```

#### binary.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = [binary @ "Spoon"];
type "Example", "binary", {;};
item = [Example @ "abc"];
print [[type [item]] type_name];
```

#### binary.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "binary", {;};
print [[Example] type_name];
```

#### binary.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [binary @ "Spoon"];
print [value.to_json_code @];
```

#### binary.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [binary @ "Spoon"];
print [[value.to_iterator @].to_array @];
```

#### binary.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.is_reiterable @];
```

#### binary.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.to_array @];
```

#### binary.to_number

**引数：** …options（位置引数のみ）

**返値：** number

**機能：** boolean は 0/1、string は指定形式または既定の数値文字列、binary は最大８バイトを数値へ変換します。形式・変換不能な入力は ValueError、型違反は TypeError です。

```text
spoon;
value = [binary @ "\x2a"];
print [value.to_number @];
```

#### binary.get

**引数：** index（必須）, default=null

**返値：** 要素の値、または default

**機能：** 要素を取得します。配列・文字列・binary の負の添字は末尾相対です。範囲外・欠如キーでは default を返し、既存の null はそのまま返します。binary の要素は１バイトの binary です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.get @ 1];
```

#### binary.index

**引数：** sub（必須）, position=0

**返値：** number（位置、なければ -1）

**機能：** position から前方検索します。array は深い等値、string/binary は部分一致です。null の position は末尾を表します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.index @ "o"];
```

#### binary.index_last

**引数：** sub（必須）, position=null

**返値：** number（位置、なければ -1）

**機能：** 一致開始位置が position 以下の最後の一致を探します。null は末尾。string は文字位置、binary はバイト位置です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.index_last @ "o"];
```

#### binary.find

**引数：** sub（必須）, position=0

**返値：** boolean

**機能：** position 以降に一致があるかを返します。array は深い等値、string/binary は部分一致です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.find @ "o"];
```

#### binary.count

**引数：** sub（必須）

**返値：** number（整数）

**機能：** 一致数を返します。string/binary は重ならない部分一致数で、空の検索値の数は length+1 です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.count @ "o"];
```

#### binary.slice

**引数：** start=null, end=null, step=1

**返値：** 同じ種類の新しい値

**機能：** start 以上 end 未満を step 刻みで抽出します。負の境界と負の step に対応し、範囲外は切り詰めます。step=0 は ValueError です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.slice @ 1, 4];
```

#### binary.reverse

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 要素・文字・バイトを逆順にします。元の値は変更しません。

```text
spoon;
value = [binary @ "Spoon"];
print [value.reverse @];
```

#### binary.repeat

**引数：** count（必須）

**返値：** 同じ種類の新しい値

**機能：** 整数 count 回繰り返します。０以下は空。array の要素はコピーせず共有します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.repeat @ 2];
```

#### binary.chunk

**引数：** size（必須）, padding（省略可）

**返値：** array

**機能：** 正の整数 size ごとに分割します。末尾の端数も残し、padding を指定した場合は補います。string の padding は１文字、binary は１バイト、array は任意値です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.chunk @ 2];
```

#### binary.chunk_exact

**引数：** size（必須）

**返値：** array

**機能：** 正の整数 size ごとに分割し、末尾の端数は捨てます。

```text
spoon;
value = [binary @ "Spoon"];
print [value.chunk_exact @ 2];
```

#### binary.starts_with

**引数：** prefix（必須）, position=0

**返値：** boolean

**機能：** position から prefix と一致するかを返します。position は有限整数で、明示した null は TypeError です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.starts_with @ "Sp"];
```

#### binary.ends_with

**引数：** suffix（必須）, end_position=null

**返値：** boolean

**機能：** end_position の直前が suffix と一致するかを返します。null は全長です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.ends_with @ "on"];
```

#### binary.trim

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 両端から chars の文字集合に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.trim @];
```

#### binary.trim_start

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 先頭から chars に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.trim_start @];
```

#### binary.trim_end

**引数：** chars=null

**返値：** 同じ種類の新しい値

**機能：** 末尾から chars に含まれる文字を除きます。null は既定の空白集合です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.trim_end @];
```

#### binary.remove_prefix

**引数：** prefix（必須）

**返値：** 同じ種類の新しい値

**機能：** 完全一致する接頭辞 prefix を一度だけ除きます。一致しない場合は内容を保ちます。

```text
spoon;
value = [binary @ "Spoon"];
print [value.remove_prefix @ "Sp"];
```

#### binary.remove_suffix

**引数：** suffix（必須）

**返値：** 同じ種類の新しい値

**機能：** 完全一致する接尾辞 suffix を一度だけ除きます。一致しない場合は内容を保ちます。

```text
spoon;
value = [binary @ "Spoon"];
print [value.remove_suffix @ "on"];
```

#### binary.replace

**引数：** old（必須）, new（必須）, count=null

**返値：** 同じ種類の新しい値

**機能：** リテラル old を new に置換します。count=null は全件、０は変更なし。count は非負整数です。正規表現は使いません。

```text
spoon;
value = [binary @ "Spoon"];
print [value.replace @ "o", "0"];
```

#### binary.split

**引数：** separator（必須）, maxsplit=null

**返値：** array

**機能：** 空でない separator で左から分割します。maxsplit=null は無制限、０は元の値１個の配列です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.split @ "o", 1];
```

#### binary.split_last

**引数：** separator（必須）, maxsplit=null

**返値：** array

**機能：** 空でない separator で右から分割します。返す配列の要素は元の並び順です。maxsplit は分割回数の上限です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.split_last @ "o", 1];
```

#### binary.partition

**引数：** separator（必須）

**返値：** array（３要素）

**機能：** 最初の separator の前・区切り・後に分けます。区切りがなければ [元の値, 空, 空] です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.partition @ "o"];
```

#### binary.partition_last

**引数：** separator（必須）

**返値：** array（３要素）

**機能：** 最後の separator の前・区切り・後に分けます。区切りがなければ [空, 空, 元の値] です。

```text
spoon;
value = [binary @ "Spoon"];
print [value.partition_last @ "o"];
```

#### binary.pad_start

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width に達するまで先頭を fillchar で埋めます。null はスペース。fillchar は１文字/１バイトです。

```text
spoon;
value = [binary @ "Spoon"];
print [value.pad_start @ 8, "."];
```

#### binary.pad_end

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width に達するまで末尾を fillchar で埋めます。元の長さより小さい width では切り詰めません。

```text
spoon;
value = [binary @ "Spoon"];
print [value.pad_end @ 8, "."];
```

#### binary.center

**引数：** width（必須）, fillchar=null

**返値：** 同じ種類の新しい値

**機能：** 幅 width の中央に配置します。余りが奇数で幅も奇数なら左に１つ多く、それ以外は右に１つ多く置きます。

```text
spoon;
value = [binary @ "Spoon"];
print [value.center @ 8, "."];
```

#### binary.lower

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 小文字へ変換します。string は Unicode、binary は ASCII の A–Z のみを変換します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.lower @];
```

#### binary.upper

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 大文字へ変換します。string は Unicode、binary は ASCII の a–z のみを変換します。

```text
spoon;
value = [binary @ "Spoon"];
print [value.upper @];
```

### array メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### array.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [3, 1, 2];
print [value.to_string @];
```

#### array.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = [3, 1, 2];
print [value.copy @];
```

#### array.length

**引数：** 引数なし

**返値：** number（整数）

**機能：** 要素数を返します。string は Unicode コードポイント数、binary はバイト数、object/namespace は公開された項目数です。

```text
spoon;
value = [3, 1, 2];
print [value.length @];
```

#### array.is_empty

**引数：** 引数なし

**返値：** boolean

**機能：** 要素数が０なら true を返します。

```text
spoon;
value = [3, 1, 2];
print [value.is_empty @];
```

#### array.set_type

**引数：** …types（位置引数のみ）

**返値：** self

**機能：** array/object の内容型制約や frozen、namespace の変数別制約、ユーザー型の frozen を設定します。既存内容も検査し、失敗時は元の制約と内容を保ちます。

```text
spoon;
value = [3, 1, 2];
value.set_type("number");
print "constraint set";
```

#### array.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = [3, 1, 2];
type "Example", "array", {;};
item = [Example @ [1, 2]];
print [[type [item]] type_name];
```

#### array.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "array", {;};
print [[Example] type_name];
```

#### array.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [3, 1, 2];
print [value.to_json_code @];
```

#### array.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [3, 1, 2];
print [[value.to_iterator @].to_array @];
```

#### array.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = [3, 1, 2];
print [value.is_reiterable @];
```

#### array.to_object

**引数：** 引数なし

**返値：** 新しい object

**機能：** [key,value] ペアの列を object に変換します。namespace はその値をコピーします。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [["", "a", 1], ["", "b", 2]];
print [value.to_object @];
```

#### array.get

**引数：** index（必須）, default=null

**返値：** 要素の値、または default

**機能：** 要素を取得します。配列・文字列・binary の負の添字は末尾相対です。範囲外・欠如キーでは default を返し、既存の null はそのまま返します。binary の要素は１バイトの binary です。

```text
spoon;
value = [3, 1, 2];
print [value.get @ 1];
```

#### array.index

**引数：** value（必須）, position=0

**返値：** number（位置、なければ -1）

**機能：** position から前方検索します。array は深い等値、string/binary は部分一致です。null の position は末尾を表します。

```text
spoon;
value = [3, 1, 2];
print [value.index @ 1];
```

#### array.index_last

**引数：** value（必須）, position=null

**返値：** number（位置、なければ -1）

**機能：** 一致開始位置が position 以下の最後の一致を探します。null は末尾。string は文字位置、binary はバイト位置です。

```text
spoon;
value = [3, 1, 2];
print [value.index_last @ 1];
```

#### array.find

**引数：** value（必須）, position=0

**返値：** boolean

**機能：** position 以降に一致があるかを返します。array は深い等値、string/binary は部分一致です。

```text
spoon;
value = [3, 1, 2];
print [value.find @ 1];
```

#### array.count

**引数：** value（必須）

**返値：** number（整数）

**機能：** 一致数を返します。string/binary は重ならない部分一致数で、空の検索値の数は length+1 です。

```text
spoon;
value = [3, 1, 2];
print [value.count @ 1];
```

#### array.slice

**引数：** start=null, end=null, step=1

**返値：** 同じ種類の新しい値

**機能：** start 以上 end 未満を step 刻みで抽出します。負の境界と負の step に対応し、範囲外は切り詰めます。step=0 は ValueError です。

```text
spoon;
value = [3, 1, 2];
print [value.slice @ 1, 4];
```

#### array.reverse

**引数：** 引数なし

**返値：** 同じ種類の新しい値

**機能：** 要素・文字・バイトを逆順にします。元の値は変更しません。

```text
spoon;
value = [3, 1, 2];
print [value.reverse @];
```

#### array.repeat

**引数：** count（必須）

**返値：** 同じ種類の新しい値

**機能：** 整数 count 回繰り返します。０以下は空。array の要素はコピーせず共有します。

```text
spoon;
value = [3, 1, 2];
print [value.repeat @ 2];
```

#### array.chunk

**引数：** size（必須）, padding（省略可）

**返値：** array

**機能：** 正の整数 size ごとに分割します。末尾の端数も残し、padding を指定した場合は補います。string の padding は１文字、binary は１バイト、array は任意値です。

```text
spoon;
value = [3, 1, 2];
print [value.chunk @ 2];
```

#### array.chunk_exact

**引数：** size（必須）

**返値：** array

**機能：** 正の整数 size ごとに分割し、末尾の端数は捨てます。

```text
spoon;
value = [3, 1, 2];
print [value.chunk_exact @ 2];
```

#### array.sort

**引数：** compare（省略可）

**返値：** 新しい array

**機能：** 安定ソートを行います。compare は２引数で負/零/正の number を返し、一貫した順序を定義する必要があります。省略時は <=>。元の配列を変更しません。

```text
spoon;
value = [3, 1, 2];
print [value.sort @];
```

#### array.map

**引数：** callback（必須）

**返値：** 新しい array

**機能：** callback に要素を１つずつ渡し、返値を集めます。

```text
spoon;
value = [3, 1, 2];
callback = def (item) {
    return [item] * 2;
};
print [value.map @ [callback]];
```

#### array.filter

**引数：** callback（必須）

**返値：** 新しい array

**機能：** callback が boolean の true を返す要素を残します。

```text
spoon;
value = [3, 1, 2];
callback = def (item) {
    return [item] > 1;
};
print [value.filter @ [callback]];
```

#### array.each

**引数：** callback（必須）

**返値：** 最後の callback の値、空なら null

**機能：** callback に要素を１つずつ渡します。配列自体を更新する操作ではありません。

```text
spoon;
value = [3, 1, 2];
callback = def (item) {
    print [item];
};
print [value.each @ [callback]];
```

#### array.join

**引数：** separator=""

**返値：** string

**機能：** 各要素の表示文字列を separator で結合します。separator は string が必須で、省略時だけ空文字列です。

```text
spoon;
value = [3, 1, 2];
print [value.join @ ","];
```

#### array.push

**引数：** value（必須）

**返値：** self

**機能：** 末尾へ value を追加します。型制約・凍結を検査します。

```text
spoon;
value = [3, 1, 2];
print [value.push @ 4];
```

#### array.insert

**引数：** value（必須）, index=0

**返値：** self

**機能：** index の位置に value を挿入します。index=length は末尾挿入、既定は０です。

```text
spoon;
value = [3, 1, 2];
print [value.insert @ 9, 1];
```

#### array.remove

**引数：** index=0

**返値：** 削除した値。object の欠如キーでは default

**機能：** array は index の要素、object は key の値を削除して返します。凍結を先に検査し、失敗時は内容を変更しません。

```text
spoon;
value = [3, 1, 2];
print [value.remove @ 1];
```

#### array.extend

**引数：** other（必須）, index=null

**返値：** self

**機能：** other の要素を index に挿入します。null は末尾。採用する全要素を検査してから反映します。

```text
spoon;
value = [3, 1, 2];
print [value.extend @ [4, 5]];
```

#### array.delete

**引数：** start=null, end=null

**返値：** self

**機能：** array は start 以上 end 未満、object は指定 key を削除します。object のキー欠如は KeyError。凍結 object はキーの有無より先に TypeError です。

```text
spoon;
value = [3, 1, 2];
print [value.delete @ 0, 1];
```

#### array.pop

**引数：** 引数なし

**返値：** 削除した末尾の値

**機能：** 末尾の要素を削除します。凍結は TypeError、空の変更可能な配列は IndexError です。

```text
spoon;
value = [3, 1, 2];
print [value.pop @];
```

#### array.clear

**引数：** 引数なし

**返値：** self

**機能：** 全項目を削除します。凍結値は TypeError です。

```text
spoon;
value = [3, 1, 2];
print [value.clear @];
```

#### array.sum

**引数：** 引数なし

**返値：** number

**機能：** number 要素の合計を返します。空配列は０です。

```text
spoon;
value = [3, 1, 2];
print [value.sum @];
```

#### array.min

**引数：** 引数なし

**返値：** number

**機能：** number 要素の最小値。空配列は ValueError です。

```text
spoon;
value = [3, 1, 2];
print [value.min @];
```

#### array.max

**引数：** 引数なし

**返値：** number

**機能：** number 要素の最大値。空配列は ValueError です。

```text
spoon;
value = [3, 1, 2];
print [value.max @];
```

### object メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### object.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_string @];
```

#### object.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.copy @];
```

#### object.length

**引数：** 引数なし

**返値：** number（整数）

**機能：** 要素数を返します。string は Unicode コードポイント数、binary はバイト数、object/namespace は公開された項目数です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.length @];
```

#### object.is_empty

**引数：** 引数なし

**返値：** boolean

**機能：** 要素数が０なら true を返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_empty @];
```

#### object.set_type

**引数：** …types（位置引数のみ）

**返値：** self

**機能：** array/object の内容型制約や frozen、namespace の変数別制約、ユーザー型の frozen を設定します。既存内容も検査し、失敗時は元の制約と内容を保ちます。

```text
spoon;
value = {name: "Spoon", year: 2026};
value.set_type(["", "string", "number"]);
print "constraint set";
```

#### object.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = {name: "Spoon", year: 2026};
type "Example", "object", {;};
item = [Example @ {a: 1}];
print [[type [item]] type_name];
```

#### object.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "object", {;};
print [[Example] type_name];
```

#### object.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_json_code @];
```

#### object.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [[value.to_iterator @].to_array @];
```

#### object.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_reiterable @];
```

#### object.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.to_array @];
```

#### object.get

**引数：** key（必須）, default=null

**返値：** 要素の値、または default

**機能：** 要素を取得します。配列・文字列・binary の負の添字は末尾相対です。範囲外・欠如キーでは default を返し、既存の null はそのまま返します。binary の要素は１バイトの binary です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.get @ "name"];
```

#### object.has_key

**引数：** key（必須）

**返値：** boolean

**機能：** string の key が存在するかを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.has_key @ "name"];
```

#### object.set_default

**引数：** key（必須）, value（必須）

**返値：** 既存値、または追加した value

**機能：** key がない場合だけ value を格納します。既存の null も定義済みとして扱います。既存キーでは新しい値の型検査や書き込みをしません。value 自体の評価は常に行います。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.set_default @ "language", "JSON"];
```

#### object.remove

**引数：** key（必須）, default=null

**返値：** 削除した値。object の欠如キーでは default

**機能：** array は index の要素、object は key の値を削除して返します。凍結を先に検査し、失敗時は内容を変更しません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.remove @ "name"];
```

#### object.delete

**引数：** key（必須）

**返値：** self

**機能：** array は start 以上 end 未満、object は指定 key を削除します。object のキー欠如は KeyError。凍結 object はキーの有無より先に TypeError です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.delete @ "name"];
```

#### object.update

**引数：** iterable（必須）

**返値：** self

**機能：** ペア列または string キーの iterable で更新します。キーだけなら null、同じキーは右優先。全検証後に反映し、入力の消費や副作用は巻き戻しません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.update @ {year: 2027}];
```

#### object.keys_equal

**引数：** other（必須）

**返値：** boolean

**機能：** 値と順序を無視し、キー集合が等しいかを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.keys_equal @ {name: null, year: null}];
```

#### object.is_subset

**引数：** other（必須）

**返値：** boolean

**機能：** self の全キーが other に含まれるかを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_subset @ {name: null, year: null, other: null}];
```

#### object.is_superset

**引数：** other（必須）

**返値：** boolean

**機能：** other の全キーが self に含まれるかを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_superset @ {name: null}];
```

#### object.is_disjoint

**引数：** other（必須）

**返値：** boolean

**機能：** other と共通キーがないかを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.is_disjoint @ {other: null}];
```

#### object.union

**引数：** …others（位置引数のみ）

**返値：** 新しい object

**機能：** キーの和集合を返します。重複するキーの値は左優先です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.union @ {other: 1}];
```

#### object.union_update

**引数：** …others（位置引数のみ）

**返値：** self

**機能：** 和集合で更新します。既存キーの値を優先します。採用する値を全検証してから反映します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.union_update @ {other: 1}];
```

#### object.intersection

**引数：** …others（位置引数のみ）

**返値：** 新しい object

**機能：** 全入力に共通するキーと self の値を返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.intersection @ {name: null}];
```

#### object.intersection_update

**引数：** …others（位置引数のみ）

**返値：** self

**機能：** 全入力に共通するキーだけを残します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.intersection_update @ {name: null}];
```

#### object.difference

**引数：** …others（位置引数のみ）

**返値：** 新しい object

**機能：** 相手のキーを除いた値を返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.difference @ {name: null}];
```

#### object.difference_update

**引数：** …others（位置引数のみ）

**返値：** self

**機能：** 相手のキーを除きます。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.difference_update @ {name: null}];
```

#### object.symmetric_difference

**引数：** other（必須）

**返値：** 新しい object

**機能：** 一方だけに存在するキーを返します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.symmetric_difference @ {year: null, other: 1}];
```

#### object.symmetric_difference_update

**引数：** other（必須）

**返値：** self

**機能：** 片方だけにあるキーを残して更新します。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.symmetric_difference_update @ {year: null, other: 1}];
```

#### object.keys

**引数：** 引数なし

**返値：** 新しい array

**機能：** キーを配列で返します。ライブビューではありません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.keys @];
```

#### object.values

**引数：** 引数なし

**返値：** 新しい array

**機能：** 値を配列で返します。ライブビューではありません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.values @];
```

#### object.items

**引数：** 引数なし

**返値：** 新しい array

**機能：** [key,value] ペアを配列で返します。ライブビューではありません。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.items @];
```

#### object.clear

**引数：** 引数なし

**返値：** self

**機能：** 全項目を削除します。凍結値は TypeError です。

```text
spoon;
value = {name: "Spoon", year: 2026};
print [value.clear @];
```

### namespace メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### namespace.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_string @];
```

#### namespace.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.copy @];
```

#### namespace.length

**引数：** 引数なし

**返値：** number（整数）

**機能：** 要素数を返します。string は Unicode コードポイント数、binary はバイト数、object/namespace は公開された項目数です。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.length @];
```

#### namespace.set_type

**引数：** …types（位置引数のみ）

**返値：** self

**機能：** array/object の内容型制約や frozen、namespace の変数別制約、ユーザー型の frozen を設定します。既存内容も検査し、失敗時は元の制約と内容を保ちます。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
value.set_type({name: "string"});
print "constraint set";
```

#### namespace.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
type "Example", "namespace", {;};
item = [Example @ {a: 1}];
print [[type [item]] type_name];
```

#### namespace.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "namespace", {;};
print [[Example] type_name];
```

#### namespace.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_json_code @];
```

#### namespace.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [[value.to_iterator @].to_array @];
```

#### namespace.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.is_reiterable @];
```

#### namespace.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_array @];
```

#### namespace.to_object

**引数：** 引数なし

**返値：** 新しい object

**機能：** [key,value] ペアの列を object に変換します。namespace はその値をコピーします。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [namespace @ {name: "Spoon"}];
print [value.to_object @];
```

### function メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### function.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = def (item) {
    return [item];
};
print [value.to_string @];
```

#### function.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = def (item) {
    return [item];
};
type "Example", "function", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### function.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "function", {;};
print [[Example] type_name];
```

#### function.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = def (item) {
    return [item];
};
print [value.to_json_code @];
```

### type メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### type.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
type "Score", [number], {;};
value = [Score];
print [value.to_string @];
```

#### type.copy

**引数：** 引数なし

**返値：** self と同じ型の浅いコピー

**機能：** 浅いコピーを作ります。コンテナ内の要素は共有し、同種コピーでは内容型制約と frozen を保持します。

```text
spoon;
type "Score", [number], {;};
value = [Score];
print [value.copy @];
```

#### type.set_type

**引数：** type_spec（必須）

**返値：** self

**機能：** array/object の内容型制約や frozen、namespace の変数別制約、ユーザー型の frozen を設定します。既存内容も検査し、失敗時は元の制約と内容を保ちます。

```text
spoon;
type "Score", [number], {;};
value = [Score];
value.set_type("frozen");
print "constraint set";
```

#### type.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
type "Score", [number], {;};
value = [Score];
type "Example", "type", {;};
item = [Example @ [number]];
print [[type [item]] type_name];
```

#### type.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "type", {;};
print [[Example] type_name];
```

#### type.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
type "Score", [number], {;};
value = [Score];
print [value.to_json_code @];
```

### native メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### native.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native to_string @ [value]];
```

#### native.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = [native @ [1, 2, 3]];
type "Example", "native", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### native.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "native", {;};
print [[Example] type_name];
```

#### native.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native to_json_code @ [value]];
```

#### native.can_convert

**引数：** …types（位置引数のみ）

**返値：** boolean

**機能：** native が指定した Spoon 型へ変換可能か調べます。判定対象の型は位置引数で指定します。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native can_convert @ [value], "array"];
```

#### native.is_array

**引数：** 引数なし

**返値：** boolean

**機能：** 包んだホスト値が配列かを返します。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native is_array @ [value]];
```

#### native.is_object

**引数：** 引数なし

**返値：** boolean

**機能：** 包んだホスト値が object 相当かを返します。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native is_object @ [value]];
```

#### native.is_callable

**引数：** 引数なし

**返値：** boolean

**機能：** 包んだホスト値が呼び出し可能かを返します。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native is_callable @ [value]];
```

#### native.to_spoon

**引数：** 引数なし

**返値：** 変換された Spoon 値

**機能：** ホスト値を対応する Spoon 値へ変換します。変換不能な値はエラー。ホスト固有のテキスト・配列参照の制約は各版の使い方を参照してください。

```text
spoon;
value = [native @ [1, 2, 3]];
print [native to_spoon @ [value]];
```

#### native.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [native @ [1, 2, 3]];
print [[native to_iterator @ [value]].to_array @];
```

### iterator メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### iterator.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [range 1, 4];
print [value.to_string @];
```

#### iterator.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
spoon;
value = [range 1, 4];
type "Example", "iterator", {;};
item = [Example @ [value]];
print [[type [item]] type_name];
```

#### iterator.init_type

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "iterator", {;};
print [[Example] type_name];
```

#### iterator.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [range 1, 4];
print [value.to_json_code @];
```

#### iterator.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [range 1, 4];
print [[value.to_iterator @].to_array @];
```

#### iterator.is_reiterable

**引数：** 引数なし

**返値：** boolean

**機能：** 走査を初めから繰り返せるかを返します。range は true、１回限りの iterator は false です。

```text
spoon;
value = [range 1, 4];
print [value.is_reiterable @];
```

#### iterator.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [range 1, 4];
print [value.to_array @];
```

#### iterator.to_object

**引数：** 引数なし

**返値：** 新しい object

**機能：** [key,value] ペアの列を object に変換します。namespace はその値をコピーします。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [["", "a", 1], ["", "b", 2]].to_iterator();
print [value.to_object @];
```

#### iterator.next

**引数：** 引数なし

**返値：** 次の値

**機能：** 次の１要素を取得します。終了時は StopIteration。消費した位置は巻き戻しません。

```text
spoon;
value = [range 1, 4];
print [value.next @];
```

### stream メソッド

この節のメソッドは、特記がなければ self を第１引数に持ちます。例では値に束縛して呼びます。

#### stream.to_string

**引数：** …options（位置引数のみ）

**返値：** string

**機能：** 表示または指定形式の文字列に変換します。binary は encoding、number は fmt を使います。その他の型は対応しない変換オプションを受け付けません。native の通常の文字列化に失敗しても汎用表現を返します。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_string @];
file_close [value];
```

#### stream.init

**引数：** …values（位置引数のみ）

**返値：** 初期化された self

**機能：** コンストラクタが初期化フレーム内で自動的に呼ぶフックです。通常の既存値の再初期化には使えず、フレーム外・二重初期化は TypeError。例ではコピー型を構築して継承したフックを実行します。

```text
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

**引数：** 引数なし

**返値：** 初期化された型オブジェクト

**機能：** 型定義時に一度呼ばれる初期化フックです。通常の値への直接呼び出しはできません。例では型を定義して継承したフックを実行します。

```text
spoon;
type "Example", "stream", {;};
print [[Example] type_name];
```

#### stream.to_json_code

**引数：** serialize=true

**返値：** JSON で表現できる値

**機能：** serialize=true では復元用コード、false では JSON 出力用コードを返します。function/type/iterator/stream/native は表示文字列になり、元の値を復元できません。循環コンテナは ValueError。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_json_code @];
file_close [value];
```

#### stream.to_iterator

**引数：** 引数なし

**返値：** iterator

**機能：** 値を走査する iterator を返します。object/namespace は [key,value]、stream は行を走査します。１回限りの入力を繰り返し走査できるようにする操作ではありません。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [[value.to_iterator @].to_array @];
file_close [value];
```

#### stream.to_array

**引数：** 引数なし

**返値：** 新しい array

**機能：** string は文字列の各文字、binary は各バイト、object/namespace は [key,value] ペアへ変換します。iterator は残りを消費し、stream は残りの行を読みます。異種変換は内容型 any・変更可能です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.to_array @];
file_close [value];
```

#### stream.read

**引数：** size=-1

**返値：** string または binary

**機能：** 現在位置から size 分を読み、位置を進めます。-1 は残り全部。テキストは文字、binary はバイト単位です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read @ 5];
file_close [value];
```

#### stream.read_line

**引数：** size=-1

**返値：** string

**機能：** 現在位置から１行を読みます。改行も含み、size=-1 は上限なし。binary ストリームも指定 encoding でテキストへ変換します。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read_line @];
file_close [value];
```

#### stream.write

**引数：** data（必須）

**返値：** number（書いた文字数またはバイト数）

**機能：** 現在位置に data を書いて位置を進めます。読み取り専用ストリームは UnsupportedOperation です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.write @ "Hello"];
file_close [value];
```

#### stream.write_all

**引数：** data（必須）

**返値：** number（書いた文字数またはバイト数）

**機能：** 全体を data で置き換えます。位置は０へ戻ります。追記モードでは使えません。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.write_all @ "Hello"];
file_close [value];
```

#### stream.seek

**引数：** offset（必須）

**返値：** number（新しい位置）

**機能：** 先頭から offset の位置へ移動します。負数は ValueError です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.seek @ 2];
file_close [value];
```

#### stream.truncate

**引数：** size（必須）

**返値：** number（切り詰め後の長さ）

**機能：** 全体を size に切り詰めます。書き込み可能なストリームが必要です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.truncate @ 5];
file_close [value];
```

#### stream.read_all

**引数：** 引数なし

**返値：** string または binary

**機能：** 先頭から全体を読みます。現在位置は元のまま保持します。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.read_all @];
file_close [value];
```

#### stream.flush

**引数：** 引数なし

**返値：** null

**機能：** ホストのバッファーを反映します。閉じたストリームは ValueError です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.flush @];
file_close [value];
```

#### stream.tell

**引数：** 引数なし

**返値：** number（現在位置）

**機能：** 現在の文字位置またはバイト位置を返します。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.tell @];
file_close [value];
```

#### stream.is_closed

**引数：** 引数なし

**返値：** boolean

**機能：** 閉じたストリームかどうかを返します。閉じた後でもこの判定は利用できます。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_closed @];
file_close [value];
```

#### stream.is_readable

**引数：** 引数なし

**返値：** boolean

**機能：** 読み取り可能かを返します。閉じた後は ValueError です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_readable @];
file_close [value];
```

#### stream.is_writable

**引数：** 引数なし

**返値：** boolean

**機能：** 書き込み可能かを返します。閉じた後は ValueError です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_writable @];
file_close [value];
```

#### stream.is_seekable

**引数：** 引数なし

**返値：** boolean

**機能：** 位置の移動が可能かを返します。閉じた後は ValueError です。

```text
spoon;
value = [file_open null, {mode: "w+"}];
value.write("Spoon\nJSON\n");
value.seek(0);
print [value.is_seekable @];
file_close [value];
```

### regexp モジュール

#### regexp.init

**引数：** pattern（string）, flags=""（i/m）

**返値：** self

**機能：** 正規表現を構築します。flags は i（大文字小文字を区別しない）と m（複数行）。文法は各ホストに従います。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.test @ "Spoon 2026"];
```

#### regexp.match

**引数：** text（string）, index=0

**返値：** string または null

**機能：** index から最初の一致文字列を探します。不一致は null。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match @ "Spoon 2026"];
```

#### regexp.test

**引数：** text（string）, index=0

**返値：** boolean

**機能：** 一致の有無を返します。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.test @ "Spoon 2026"];
```

#### regexp.search

**引数：** text（string）, index=0

**返値：** number

**機能：** 一致位置を Unicode コードポイントで返します。不一致は -1。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.search @ "Spoon 2026"];
```

#### regexp.exec

**引数：** text（string）, index=null

**返値：** object または null

**機能：** match・capture・index・groups を持つ object を返します。null の index では同じ text の前回位置から再開し、文字列が変われば先頭へ戻ります。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.exec @ "Spoon 2026"];
```

#### regexp.last_index

**引数：** 引数なし

**返値：** number または null

**機能：** 次に検索する位置を返します。不一致は null。ゼロ幅一致では１コードポイント進めます。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
pattern.test("Spoon 2026");
print [pattern.last_index @];
```

#### regexp.match_all

**引数：** text（string）, count=null

**返値：** array

**機能：** 一致文字列を上限 count 件まで集めます。null は全件、０は空配列。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.match_all @ "12 and 34"];
```

#### regexp.replace

**引数：** replacement（string または function）, text（string）, count=null

**返値：** string

**機能：** 一致箇所を置換します。callback は (match, capture, index, text, groups) の５引数で、capture/groups は Spoon array/object、返値は string。replace 自身は検索位置を変更しません。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.replace @ "#", "Spoon 2026"];
```

#### regexp.split

**引数：** text（string）, maxsplit=null

**返値：** array

**機能：** 一致位置で分割します。null は無制限、０は元の文字列１個。

```text
spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ `[0-9]+`];
print [pattern.split @ "a12b34c"];
```
