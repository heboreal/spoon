// Display JSON with four-space nesting, keeping terminal arrays on one line.
export function formatJSONPreview(value) {
  const data = JSON.parse(JSON.stringify(value));
  const containsArray = (value) =>
    Array.isArray(value) ||
    (value !== null &&
      typeof value === "object" &&
      Object.values(value).some(containsArray));
  const inline = (value) => {
    if (Array.isArray(value)) return "[" + value.map(inline).join(", ") + "]";
    if (value !== null && typeof value === "object")
      return (
        "{" +
        Object.entries(value)
          .map(([key, item]) => JSON.stringify(key) + ": " + inline(item))
          .join(", ") +
        "}"
      );
    return JSON.stringify(value);
  };
  const render = (value, depth) => {
    const padding = "    ".repeat(depth + 1);
    const closing = "    ".repeat(depth);
    if (Array.isArray(value)) {
      if (!value.some(containsArray)) return inline(value);
      const prefixLength =
        typeof value[0] === "string" ? value.findIndex(containsArray) : 0;
      return (
        "[" +
        (prefixLength
          ? value.slice(0, prefixLength).map(inline).join(", ") + ",\n"
          : "\n") +
        value
          .slice(prefixLength)
          .map((item) => padding + render(item, depth + 1))
          .join(",\n") +
        "\n" +
        closing +
        "]"
      );
    }
    if (value !== null && typeof value === "object") {
      const entries = Object.entries(value);
      if (!entries.length) return "{}";
      return (
        "{\n" +
        entries
          .map(
            ([key, item]) =>
              padding + JSON.stringify(key) + ": " + render(item, depth + 1),
          )
          .join(",\n") +
        "\n" +
        closing +
        "}"
      );
    }
    return JSON.stringify(value);
  };
  return render(data, 0);
}
