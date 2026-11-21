import { Interpreter, display } from "./release/javascript/spoon.js";
import { samples } from "./samples.mjs";

const index = Number(new URL(location.href).searchParams.get("sample"));
let started = false;
async function run(source) {
  let output = "";
  try {
    const memory = new Map();
    const storage = {
      getItem: (key) => memory.get(key) ?? null,
      setItem: (key, value) => memory.set(key, String(value)),
    };
    const vm = new Interpreter({
      stdout: (value) => {
        output += value;
      },
      stderr: (value) => {
        output += value;
      },
      storage: { "LocalStorage:": storage },
    });
    const result = await vm.exec(source, "<homepage-demo>");
    output += "→ " + display(result) + "\n";
    await vm.drain();
    parent.postMessage(
      { type: "spoon-result", output, error: false },
      location.origin,
    );
  } catch (error) {
    // Spoon preserves host exceptions as Native values. String(error) alone
    // displays that wrapper as [object Object], hiding network diagnostics.
    const native =
      error.name === "NativeError" ? error.value?.[1]?.value : null;
    const nativeDetails =
      native instanceof Error ? `\n${native.name}: ${native.message}` : "";
    const locations = error.locations?.length
      ? "\n" + error.locations.join("\n")
      : "";
    parent.postMessage(
      {
        type: "spoon-result",
        output: output + String(error) + nativeDetails + locations,
        error: true,
      },
      location.origin,
    );
  }
}
try {
  if (!Number.isInteger(index) || !samples[index])
    throw new Error("Unknown sample");
  if (samples[index].jquery) {
    await new Promise((resolve, reject) => {
      const script = document.createElement("script");
      script.src = new URL(
        "./assets/vendor/jquery-4.0.0.min.js",
        import.meta.url,
      ).href;
      script.onload = resolve;
      script.onerror = () =>
        reject(
          new Error(
            document.documentElement.lang === "en"
              ? "Unable to load the bundled jQuery library. Check the published files."
              : "同梱の jQuery を読み込めませんでした。配信ファイルを確認してください。",
          ),
        );
      document.head.append(script);
    });
  }
  window.addEventListener("message", (event) => {
    if (
      started ||
      event.origin !== location.origin ||
      event.source !== parent ||
      event.data?.type !== "spoon-run" ||
      typeof event.data.source !== "string"
    )
      return;
    started = true;
    void run(event.data.source);
  });
  parent.postMessage({ type: "spoon-ready" }, location.origin);
} catch (error) {
  parent.postMessage(
    { type: "spoon-result", output: String(error), error: true },
    location.origin,
  );
}
