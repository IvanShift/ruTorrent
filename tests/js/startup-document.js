import { readFileSync } from "fs";

export function startupDocument() {
  return new DOMParser().parseFromString(readFileSync("../index.html", "utf-8"), "text/html");
}

export function runInlineClassicScripts() {
  for (const script of startupDocument().head.querySelectorAll("script:not([src])")) {
    if (!script.type || script.type === "text/javascript")
      window.eval(script.textContent);
  }
}
