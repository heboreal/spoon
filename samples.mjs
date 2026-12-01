export const samples = [
  {
    title: "JSON で条件分岐",
    mode: "JSON",
    note: "文字列と配列だけで書いた if。これは、そのまま JSON として読み取れるプログラムです。",
    source: `["spoon",
    ["if", [3, ">", 2], [
        ["print", "Hello, Spoon!"]
    ]]
]`,
    expected: "Hello, Spoon!\n→ null",
  },
  {
    title: "JSON の繰り返し",
    mode: "JSON",
    note: "配列の中に for と range。実行すると、1 から 3 が順番に出力されます。",
    source: `["spoon",
    ["for", ["range", 1, 4 ], "=>", ["i"], [
        ["print",["i"]]
    ]]
]`,
    expected: "1\n2\n3\n→ 2",
  },
  {
    title: "変数と合計の計算",
    mode: "JSON",
    note: "変数への代入と参照も、JSON の値構造で表せます。1 から 5 までの合計を計算します。",
    source: `["spoon",
    ["total", "=", 0],
    ["for", ["range", 1, 6], "=>", ["i"], [
        ["total", "=", ["total"], "+", ["i"]]
    ]],
    ["print", ["total"]]
]`,
    expected: "15\n→ 15",
  },
  {
    title: "関数定義と呼び出し",
    mode: "JSON",
    note: "関数を定義して、繰り返しの中から呼び出す。少し長くなっても、構造は JSON のままです。",
    source: `["spoon",
    ["square", "=", "def", ["value"], [
        ["return", ["value"], "**", 2]
    ]],
    ["for", ["range", 1, 4], "=>", ["i"], [
        ["print", ["square", "@", ["i"]]]
    ]]
]`,
    expected: "1\n4\n9\n→ 2",
  },
  {
    title: "ユークリッドの互除法",
    mode: "JSON5",
    note: "繰り返しと同時代入で、60 と 24 の最大公約数を求めます。末尾カンマを含む JSON5 の表記です。",
    source: `["spoon",
    ["gdc", "=", "def", ["a", "b"], [
        ["while", [0, "!=", ["b"]], [
            [":", [["b"], [":", ["a"], "%", ["b"]]], "=>>", ["a", "b"]],
        ]],
        ["return", ["a"]]
    ]],
    ["num1", "=", 60],
    ["num2", "=", 24],
    ["print", "Greatest common divisor:", ["gdc", [["num1"], ["num2"]]]]
]`,
    expected: "Greatest common divisor: 12\n→ 24",
  },
  {
    title: "Spoon 記法",
    mode: "Spoon 記法",
    note: "05 と同じユークリッドの互除法。Spoon 記法では引用符や区切りを省略できます。見た目が変わっても、読み取り結果は同じ JSON の値構造です。",
    source: `spoon;
gdc = def (a, b) {
    while (0 != [b]) {
        : ([b], (: [a] % [b])) =>> [a, b];
    };
    return [a];
};
num1 = 60;
num2 = 24;
print "Greatest common divisor:", [gdc([num1], [num2])];`,
    expected: "Greatest common divisor: 12\n→ 24",
  },
  {
    title: "JSON データの読み取り",
    mode: "Spoon 記法",
    note: "JSON のデータを読み、値を取り出す。コードもデータも、同じ値構造を扱います。",
    source: `spoon;
item = [json_parse '{"name":"Spoon","year":2026}'];
print [item name];
print [item year];`,
    expected: "Spoon\n2026\n→ {\"name\":\"Spoon\",\"year\":2026}",
  },
  {
    title: "ファイルの読み書き",
    mode: "Spoon 記法",
    note: "この例ではファイル API にメモリ内ストレージを接続します。端末のファイルは変更せず、実行ごとに初期化します。",
    source: `spoon;
file_write "hello.txt", {}, "Hello from a file!";
text = [file_read "hello.txt", {}];
print [text];`,
    expected: "Hello from a file!\n→ Hello from a file!",
  },
  {
    title: "正規表現モジュール",
    mode: "Spoon 記法",
    note: "正規表現モジュールを読み込み、文字列から数値の部分を取り出します。",
    source: `spoon;
import "regexp" * => [rx];
pattern = [rx regexp @ \`[0-9]+\`];
print [pattern.match @ "Spoon 2026"];`,
    expected: "2026\n→ {\"pattern\":\"[0-9]+\",\"flags\":\"\",\"last\":10,\"subject\":\"Spoon 2026\",\"done\":false}",
  },
  {
    title: "jQuery との連携",
    mode: "Spoon 記法",
    note: "Spoon から同梱の jQuery を呼び、下のプレビューの文字と色を変えます。",
    source: `spoon;
$ = [native_eval "jQuery"];
$("#message").text("Hello from Spoon + jQuery!").css("color", "#d7ff70");
print "画面を更新しました。";`,
    expected: "画面を更新しました。\n→ `[object Object]`",
    jquery: true,
  },
];

const englishSamples = [
  [
    "Conditions in JSON",
    "An if statement written entirely with strings and arrays. This program can be read directly as JSON.",
  ],
  [
    "Loops in JSON",
    "The array contains for and range. Run it to print 1 through 3 in order.",
  ],
  [
    "Variables and a running total",
    "Assignments and variable references use JSON value structures too. This example adds the numbers from 1 through 5.",
  ],
  [
    "Defining and calling functions",
    "Define a function and call it inside a loop. The program still has a JSON structure.",
  ],
  [
    "Euclid’s algorithm",
    "A loop and simultaneous assignment find the greatest common divisor of 60 and 24. This JSON5 example includes a trailing comma.",
  ],
  [
    "Spoon notation",
    "The same algorithm as example 05. Spoon notation allows omitted quotes and separators. The notation looks different, but it parses into the same JSON value structure.",
  ],
  [
    "Reading JSON data",
    "Parse JSON and read its values. Code and data use the same value structures.",
  ],
  [
    "Reading and writing files",
    "This example connects the file API to in-memory storage. It resets on each run and does not change files on your device.",
  ],
  [
    "The regexp module",
    "Import the regular-expression module and extract the numeric part of a string.",
  ],
  [
    "Working with jQuery",
    "Call the bundled jQuery library from Spoon to change the text and color in the preview below.",
  ],
];

export function getSamples(language) {
  if (language !== "en") return samples;
  return samples.map((sample, index) => ({
    ...sample,
    title: englishSamples[index][0],
    note: englishSamples[index][1],
    mode: sample.mode === "Spoon 記法" ? "Spoon notation" : sample.mode,
    source: sample.source.replace(
      "画面を更新しました。",
      "The preview has been updated.",
    ),
    expected: sample.expected.replace(
      "画面を更新しました。",
      "The preview has been updated.",
    ),
  }));
}
