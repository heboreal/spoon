import { getSamples } from "./samples.mjs";
import { formatJSONPreview } from "./json-preview.mjs";
import { loads } from "./release/javascript/spoon.js";

const english = document.documentElement.lang === "en";
let samples = getSamples(document.documentElement.lang);
const $ = (selector) => document.querySelector(selector);
const localizedDrafts = new Map(
  ["ja", "en"].map((language) => [
    language,
    getSamples(language).map((sample) => sample.source),
  ]),
);
let drafts = localizedDrafts.get(document.documentElement.lang);
let selected = 0;
let editing = false;
let frame;
let executionTimer;
let parseTimer;
let runningSource;
let valid = false;
const escape = (text) =>
  text.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;");
function highlight(source) {
  return source
    .split(/("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\/\/[^\n]*|\b\d+\b)/g)
    .map((token) => {
      const kind = /^['"]/.test(token)
        ? "string"
        : token.startsWith("//")
          ? "comment"
          : /^\d+$/.test(token)
            ? "number"
            : "";
      return kind
        ? `<span class="tok-${kind}">${escape(token)}</span>`
        : escape(token);
    })
    .join("");
}
function stop() {
  clearTimeout(executionTimer);
  frame?.remove();
  frame = null;
  runningSource = null;
  $("#run").disabled = !valid;
}
function updateLines() {
  $("#lines").textContent = drafts[selected]
    .split("\n")
    .map((_, n) => n + 1)
    .join("\n");
  $("#lines").style.transform = editing
    ? `translateY(-${$("#source-input").scrollTop}px)`
    : "";
}
function updateModified() {
  const modified = drafts[selected] !== samples[selected].source;
  $("#reset-code").disabled = !modified;
  $("#mode").textContent = modified
    ? english
      ? "Edited code"
      : "編集コード"
    : samples[selected].mode;
}
function parseDraft() {
  clearTimeout(parseTimer);
  try {
    const value = loads(drafts[selected]);
    $("#output").textContent = formatJSONPreview(value);
    $("#status").textContent = "PARSED JSON";
    $("#source-input").setAttribute("aria-invalid", "false");
    valid = true;
  } catch (error) {
    const position = /line (\d+), column (\d+)/.exec(String(error));
    const heading = position
      ? english
        ? `Syntax error: line ${position[1]}, column ${position[2]}`
        : `構文エラー：${position[1]} 行、${position[2]} 列`
      : english
        ? "Syntax error"
        : "構文エラー";
    $("#output").textContent = heading + "\n" + String(error);
    $("#status").textContent = "SYNTAX ERROR";
    $("#source-input").setAttribute("aria-invalid", "true");
    valid = false;
  }
  $("#run").disabled = !valid;
  $("#output").classList.toggle("json-preview", valid);
  $("#output").scrollTop = 0;
  $("#output").scrollLeft = 0;
  return valid;
}
function setEditing(value) {
  editing = value;
  $("#edit-code").textContent = value
    ? english
      ? "Finish editing"
      : "編集を終える"
    : english
      ? "Edit"
      : "編集";
  $("#edit-code").setAttribute("aria-pressed", String(value));
  $("#source-input").hidden = !value;
  $("#source").hidden = value;
  $("#editor-shortcuts").hidden = !value;
  $(".code-wrap").classList.toggle("editing", value);
  $("#source").innerHTML = highlight(drafts[selected]);
  updateLines();
}
function renderDraft() {
  $("#source-input").value = drafts[selected];
  $("#source-input").scrollTop = 0;
  $("#source").innerHTML = highlight(drafts[selected]);
  updateLines();
  updateModified();
  parseDraft();
}
function choose(index) {
  stop();
  clearTimeout(parseTimer);
  selected = index;
  const sample = samples[index];
  setEditing(false);
  renderDraft();
  $("#filename").textContent =
    `${String(index + 1).padStart(2, "0")}-example.${sample.mode === "JSON" ? "json" : sample.mode === "JSON5" ? "json5" : "spoon"}`;
  $("#note").textContent = sample.note;
  $("#sample-number").textContent =
    `${String(index + 1).padStart(2, "0")} / 10`;
  document.querySelectorAll("#samples button").forEach((button, n) => {
    button.classList.toggle("active", n === index);
    button.setAttribute("aria-pressed", String(n === index));
  });
}
function renderSampleMenu() {
  $("#samples").replaceChildren();
  samples.forEach((sample, index) => {
    const button = document.createElement("button");
    button.innerHTML = `<span>${String(index + 1).padStart(2, "0")}</span>${sample.title}`;
    button.onclick = () => choose(index);
    $("#samples").append(button);
  });
}
$("#sample-language").value = document.documentElement.lang;
$("#sample-language").addEventListener("change", () => {
  const language = $("#sample-language").value;
  samples = getSamples(language);
  drafts = localizedDrafts.get(language);
  renderSampleMenu();
  choose(selected);
});
$("#edit-code").onclick = () => {
  stop();
  parseDraft();
  setEditing(!editing);
  if (editing) $("#source-input").focus();
};
$("#source-input").addEventListener("input", () => {
  stop();
  clearTimeout(parseTimer);
  drafts[selected] = $("#source-input").value;
  updateLines();
  updateModified();
  valid = false;
  $("#run").disabled = true;
  $("#status").textContent = "PARSING";
  parseTimer = setTimeout(parseDraft, 250);
});
$("#source-input").addEventListener("scroll", updateLines);
function indentSelection(outdent) {
  const input = $("#source-input");
  const {
    value,
    selectionStart: start,
    selectionEnd: end,
    selectionDirection: direction,
    scrollTop,
    scrollLeft,
  } = input;
  if (!outdent && start === end) {
    input.setRangeText("    ", start, end, "end");
  } else {
    const first = start === 0 ? 0 : value.lastIndexOf("\n", start - 1) + 1;
    // A selection ending at the start of a line does not include that line.
    const last = end > start && value[end - 1] === "\n" ? end - 1 : end;
    const newline = value.indexOf("\n", last);
    const limit = newline < 0 ? value.length : newline;
    const changes = [];
    let position = first;
    const replacement = value
      .slice(first, limit)
      .split("\n")
      .map((line) => {
        const removed = outdent
          ? line.startsWith("\t")
            ? 1
            : /^ {0,4}/.exec(line)[0].length
          : 0;
        const inserted = outdent ? "" : "    ";
        changes.push({ at: position, removed, inserted: inserted.length });
        position += line.length + 1;
        return inserted + line.slice(removed);
      })
      .join("\n");
    if (replacement === value.slice(first, limit)) return;
    const remap = (offset) => {
      let shift = 0;
      for (const change of changes) {
        if (offset < change.at) break;
        if (offset <= change.at + change.removed)
          return change.at + shift + change.inserted;
        shift += change.inserted - change.removed;
      }
      return offset + shift;
    };
    input.setRangeText(replacement, first, limit, "preserve");
    input.setSelectionRange(remap(start), remap(end), direction);
  }
  input.scrollTop = scrollTop;
  input.scrollLeft = scrollLeft;
  input.dispatchEvent(new Event("input", { bubbles: true }));
}
function insertIndentedNewline() {
  const input = $("#source-input");
  const { value, selectionStart: start, selectionEnd: end } = input;
  const first = start === 0 ? 0 : value.lastIndexOf("\n", start - 1) + 1;
  // Copy only the leading whitespace before the break, including existing tabs.
  const indentation = /^[ \t]*/.exec(value.slice(first, start))[0];
  input.setRangeText("\n" + indentation, start, end, "end");
  input.dispatchEvent(new Event("input", { bubbles: true }));
}
$("#source-input").addEventListener("beforeinput", (event) => {
  if (
    !event.isComposing &&
    event.cancelable &&
    ["insertLineBreak", "insertParagraph"].includes(event.inputType)
  ) {
    event.preventDefault();
    insertIndentedNewline();
  }
});
$("#source-input").addEventListener("keydown", (event) => {
  if (event.isComposing) return;
  if (
    event.key === "Enter" &&
    event.ctrlKey &&
    !event.altKey &&
    !event.metaKey &&
    !event.shiftKey
  ) {
    event.preventDefault();
    if ($("#status").textContent !== "RUNNING") execute();
  } else if (
    event.key === "Enter" &&
    !event.ctrlKey &&
    !event.altKey &&
    !event.metaKey
  ) {
    event.preventDefault();
    insertIndentedNewline();
  } else if (
    event.key === "Tab" &&
    !event.ctrlKey &&
    !event.altKey &&
    !event.metaKey
  ) {
    event.preventDefault();
    indentSelection(event.shiftKey);
  } else if (
    event.key === "Escape" &&
    !event.ctrlKey &&
    !event.altKey &&
    !event.metaKey
  ) {
    event.preventDefault();
    $("#edit-code").focus();
  }
});
$("#reset-code").onclick = () => {
  stop();
  clearTimeout(parseTimer);
  drafts[selected] = samples[selected].source;
  renderDraft();
  if (editing) $("#source-input").focus();
};
function execute() {
  stop();
  if (!parseDraft()) return;
  $("#run").disabled = true;
  $("#status").textContent = "RUNNING";
  $("#output").classList.remove("json-preview");
  $("#output").textContent = "";
  runningSource = drafts[selected];
  frame = document.createElement("iframe");
  frame.title = english ? "Spoon execution preview" : "Spoon 実行プレビュー";
  frame.src = `runner.html?sample=${selected}`;
  frame.hidden = !samples[selected].jquery;
  $("#frame-slot").append(frame);
  executionTimer = setTimeout(() => {
    stop();
    $("#status").textContent = "ERROR";
    $("#output").textContent += english
      ? "\nExecution timed out."
      : "\n実行が時間内に完了しませんでした。";
  }, 15000);
}
$("#run").onclick = execute;
window.addEventListener("message", (event) => {
  if (event.origin !== location.origin || event.source !== frame?.contentWindow)
    return;
  if (event.data?.type === "spoon-ready") {
    frame.contentWindow.postMessage(
      { type: "spoon-run", source: runningSource },
      location.origin,
    );
    return;
  }
  if (event.data?.type !== "spoon-result") return;
  clearTimeout(executionTimer);
  $("#run").disabled = !valid;
  $("#output").textContent =
    event.data.output || (english ? "(No output)" : "（出力なし）");
  $("#status").textContent = event.data.error ? "ERROR" : "DONE";
});
$("#next").onclick = () => choose((selected + 1) % samples.length);
renderSampleMenu();
choose(0);
