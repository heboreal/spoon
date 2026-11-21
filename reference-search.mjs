const english = document.documentElement.lang === "en";
// Search the generated name index without evaluating examples or fetching data.
const section = document.querySelector(".reference-search");
const input = document.querySelector("#reference-query");
const results = document.querySelector("#reference-search-results");
const status = document.querySelector("#reference-search-status");
const index = JSON.parse(
  document.querySelector("#reference-search-index").textContent,
);
const normalize = (value) =>
  value.normalize("NFKC").toLocaleLowerCase("en-US").trim();
const names = index.map((entry) => ({
  ...entry,
  normalized: normalize(
    ["空文字列", "Empty string"].includes(entry.name)
      ? entry.name + ' ""'
      : entry.name,
  ),
}));

function search() {
  const terms = normalize(input.value).split(/\s+/u).filter(Boolean);
  results.replaceChildren();
  results.hidden = terms.length === 0;
  if (!terms.length) {
    status.textContent = english
      ? `Search ${index.length} entries by name.`
      : `${index.length} 項目から名前で検索できます。`;
    return;
  }
  const matches = names.filter((entry) =>
    terms.every((term) => entry.normalized.includes(term)),
  );
  const fragment = document.createDocumentFragment();
  for (const entry of matches) {
    const item = document.createElement("li");
    const link = document.createElement("a");
    link.href = "#" + entry.id;
    const name = document.createElement("span");
    name.textContent = entry.name;
    const group = document.createElement("span");
    group.className = "reference-search-group";
    group.textContent = entry.group;
    link.append(name, group);
    item.append(link);
    fragment.append(item);
  }
  results.append(fragment);
  status.textContent = matches.length
    ? english
      ? `${matches.length} ${matches.length === 1 ? "result" : "results"}. Select a name to read its documentation.`
      : `${matches.length} 件見つかりました。名前を選ぶと説明へ移動します。`
    : english
      ? "No matching names. Try another search."
      : "一致する名前はありません。別の名前で検索してください。";
}
function clear() {
  input.value = "";
  search();
  input.focus();
}
input.addEventListener("input", search);
input.addEventListener("keydown", (event) => {
  if (event.key === "Escape") {
    event.preventDefault();
    clear();
  }
});
document
  .querySelector("#reference-search-clear")
  .addEventListener("click", clear);
section.querySelector("form").addEventListener("submit", (event) => {
  event.preventDefault();
  results.querySelector("a")?.focus();
});
search();
section.hidden = false;
