import { runInlineClassicScripts } from "./startup-document";

describe("index.html early startup requests", () => {
  it("carry the browser_timezone cookie", () => {
    // getplugins.php caches the settings object with the timezone it reads
    // from this cookie, and the history plugin formats notification times
    // with it, so the cookie has to exist before the first request leaves.
    const seen = [];
    const origFetch = window.fetch;
    window.fetch = jest.fn(() => {
      seen.push(document.cookie);
      return new Promise(() => {});
    });
    try {
      runInlineClassicScripts();
      expect(window.fetch).toHaveBeenCalled();
    } finally {
      window.fetch = origFetch;
    }
    for (const c of seen) expect(c).toMatch(/(^|; )browser_timezone=[^;]+/);
  });
});
