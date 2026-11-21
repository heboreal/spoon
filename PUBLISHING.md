# Spoon サイトの配置・更新手順

このディレクトリの内容をそのまま静的ホスティングへ配置できます。開発リポジトリ、ビルドツール、npm、Python パッケージへの実行時依存はありません。jQuery デモも同梱ライブラリを使います。

## ローカルで確認する

このディレクトリで HTTP サーバーを起動します。

```sh
python -m http.server 8000 --bind 127.0.0.1
```

`http://127.0.0.1:8000/` を開いてください。実行デモは ES Modules を使うため、file:// では動作しません。HTTP 配信では .js / .mjs の JavaScript MIME タイプ、.svg の image/svg+xml と HEAD リクエストに対応してください。

## 内容

- index.html：ホームページ。編集可能な実行デモ全10例。「編集」で入力後の JSON 表示、構文エラー位置表示、実行、「元に戻す」を利用できる。変更はページ内だけに保持する。右側の JSON は文字列から始まる配列では最初に配列を含む要素が現れる直前までを開き括弧と同じ行にまとめ、末端配列を一行で表示し、長い行は横スクロールできる。JSON が長くてもデモ全体の高さは変わらず、欄内で縦スクロールする。編集欄では Enter で前の行のインデントを引き継ぎ、Tab/Shift+Tab で４スペースのインデント・解除、Ctrl+Enter で実行、Esc で編集ボタンへ移動できる。
- reference.html、reference.md：309項目の詳細 API を含むリファレンス（HTML / Markdown）。HTML の名前検索は同梱の reference-search.mjs を使用し、サーバー側の検索機能は不要。
- reference-examples.json：各 API の引数・返値・説明・サンプル。reference-helper.spoon / reference-data.txt は require / HTTP の補助ファイル。
- usage-*.html：公開５版の使い方。
- release/：公開配布ファイルと regexp モジュール、README、サンプル。
- downloads/：公開５版の配布 ZIP。
- assets/：Spoon ロゴ、jQuery とそのライセンス。
- SITE-SHA256SUMS：このサイトの配信ファイルの SHA256（一覧自身を除く）。

サブディレクトリ配下へ配置する場合も、ディレクトリ内の相対位置を保ってください。.nojekyll は GitHub Pages の静的配信向けです。

## 更新

開発リポジトリで原稿・配布物を更新し、HTML を再生成してから tools/build_website.py で作り直します。生成済みのファイルを直接編集しません。ビルド手順は開発用の website-mock/README.md を参照してください。

Spoon は MIT License。作者・著作権者は Gensou Heboreal です。jQuery は assets/vendor/jquery-LICENSE.txt に従います。


## 日本語・英語

ルートは日本語、en/ は英語です。ヘッダーの「日本語 / English」で同じページへ切り替えられ、JavaScript が有効なら現在の見出し位置も保持します。自動転送・言語設定の保存は行いません。両言語の本文は静的 HTML なので、JavaScript を無効にしてもリファレンスと使い方を読めます。

英語版はホームページ、309項目のリファレンス、公開５版の使い方、実行サンプルの説明と操作表示、検索に対応します。コードの構文・API 名・Unicode の検証用文字列は変えません。配布 ZIP は README.md・REFERENCE.md を日本語版として保持し、README.en.md・REFERENCE.en.md を英語版として同梱します。Node.js・Ruby・PHP 個別の README.en.md も同梱し、言語間のリンクを付けます。英語の使い方の README 保存リンクは英語版を指します。英語のリファレンスは en/reference.md、説明付きサンプルは en/reference-examples.json から保存できます。

実行サンプルの言語は「サンプルの言語 / Example language」でページ本文とは別に切り替えられます。名前・説明・コード内の表示文言が切り替わり、選択したサンプル番号を保持します。日本語・英語の編集内容はそれぞれページ内に保持し、切り替え時は実行を止めて JSON 表示に戻ります。再読み込みやページ全体の言語切り替えでは編集内容を破棄します。


英語の共通説明は tools/release/ の日英原稿から段落単位で読み込みます。インラインのコード表記とリンク先の対応を検査し、サイトでは既存の HTML リンクと見出し ID を保持します。UI、API カタログの説明・引数・返値は tools/website/english.json で管理します。「は」のように文脈なしで意味が変わる断片を単独で翻訳しません。

英語の生成にも既存の開発用 markdown-it-py を使うため、tools/release/.venv の Python で実行します。公開用ディレクトリに翻訳・Markdown ライブラリの実行時依存はありません。


制作については about.html（日本語）と en/about.html（英語）の独立ページです。ホームページから「制作の経緯を読む / Read the story」で移動します。原稿は tools/website/about.ja.md / about.en.md、生成は tools/build_website_about.py（--check 対応）で管理します。作者名は Gensou Heboreal。本文の「Spoon 2.0」は２作目を表し、配布版のバージョンは 0.0.0 のままです。白ロゴの展示枠は白背景にしています。


## 公開前の最終確認

スマートフォン向けに先頭のヘッダーリンクを非表示にする CSS はヘッダー内だけに適用します。リファレンス・使い方・制作ページの目次と、版・言語の切り替えは画面幅にかかわらず表示します。

開発側の tools/website/verify.mjs は公開用ディレクトリを別の場所へコピーし、ルートとサブディレクトリへの配置を検証します。日英の全ページを５幅で確認し、目次・版・言語の切り替えの表示と移動、JavaScript 無効時の目次、すべての download 属性付きリンクの実保存・ファイル名・SHA256 を点検します。配布 ZIP と展開済み release/ は同じ配布物を使い、A08 でハッシュと掲載手順を確認します。
