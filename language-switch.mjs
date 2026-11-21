// Keep the current section when changing language; plain links also work without JS.
function updateLinks() {
  for (const link of document.querySelectorAll("[data-language]")) {
    const url = new URL(link.getAttribute("href"), location.href);
    url.hash = location.hash;
    link.href = url.href;
  }
}
updateLinks();
window.addEventListener("hashchange", updateLinks);
