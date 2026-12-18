import { readFileSync } from "fs";
import { runInlineClassicScripts } from "./startup-document";

window.$ = window.jQuery = require("jquery");
window.theWebUI = { settings: {}, deltaTime: 1, serverDeltaTime: 1 };
for (const path of ["../lang/en.js", "../js/common.js", "../js/rtorrent.js"]) {
  const script = document.createElement("script");
  script.textContent = readFileSync(path, "utf8");
  document.head.appendChild(script);
}

const key = "rutorrent_list_body";
const url = "plugins/httprpc/action.php";
const other = "plugins/other/action.php";
const post = "POST:" + url;
const body = "mode=list";
const changed = body + "&nomsg=1";
const list = { t: {}, cid: 7, full: 1 };
const origFetch = window.fetch;
const stored = () => [sessionStorage.getItem(key), localStorage.getItem(key)];
let sent, finish;

// Only requests the early transport did not serve reach this transport.
$.ajaxTransport("json xml", (options) => ({
  send: (_headers, complete) => sent.push({ options, complete }),
  abort() {},
}));

function startup() {
  runInlineClassicScripts();
  return window.__earlyFetch[post];
}

function request(stub = "?list=1") {
  const success = jest.fn(), error = jest.fn();
  Ajax(stub, true, success, null, error);
  return { success, error };
}

describe("index.html speculative list request", () => {
  beforeEach(() => {
    sent = [];
    theRequestManager.cid = 0;
    theWebUI.settings["webui.needmessage"] = true;
    delete theURLs.GatewayMountPoint;
    for (const storage of [sessionStorage, localStorage]) storage.setItem(key, body);
    window.fetch = jest.fn((_url, options) => {
      const response = (status) => ({
        ok: status === 200, status, headers: new Map(), text: () => Promise.resolve(JSON.stringify(list)),
      });
      if (options.method !== "POST") return Promise.resolve(response(200));
      return new Promise((resolve) => { finish = (status) => resolve(response(status)); });
    });
  });

  afterEach(() => {
    jest.restoreAllMocks();
    window.fetch = origFetch;
    delete window.__earlyFetch;
    sessionStorage.clear();
    localStorage.clear();
  });

  it("forgets a stored list body the server refuses", async () => {
    const entry = startup();
    finish(403);
    await entry.rawText;
    expect(stored()).toEqual([null, null]);
  });

  it.each(["before", "after"])("keeps a 403 %s consumption forgotten until a successful retry", async (when) => {
    const entry = startup();
    if (when === "before") {
      finish(403);
      await entry.rawText;
    }
    const failed = request();
    if (when === "after") {
      finish(403);
      await entry.rawText;
    }
    await Promise.resolve();
    expect(failed.error).toHaveBeenCalledWith(expect.stringContaining("403"), expect.anything(), null);
    expect(sent).toHaveLength(0);
    expect(stored()).toEqual([null, null]);

    const retry = request();
    expect(sent).toHaveLength(1);
    expect(sent[0].options).toMatchObject({ url, data: body });
    expect(stored()).toEqual([null, null]);
    sent[0].complete(200, "OK", { json: list });
    expect(retry.success).toHaveBeenCalledTimes(1);
    expect(stored()).toEqual([body, body]);
  });

  it.each([
    ["another form gateway", other, "json"],
    ["plain XML-RPC", null, "xml"],
  ])("retires a successful old POST when the list uses %s", async (_name, gateway, dataType) => {
    const entry = startup();
    finish(200);
    await entry.rawText;
    theURLs.GatewayMountPoint = gateway;
    const current = request();
    expect(sent).toHaveLength(1);
    expect(sent[0].options).toMatchObject({ url: gateway || theURLs.XMLRPCMountPoint, dataType });
    sent[0].complete(503, "error");
    expect(current.error).toHaveBeenCalledTimes(1);
    expect(window.__earlyFetch[post]).toBeUndefined();
    expect(entry.abort.signal.aborted).toBe(true);
    expect(stored()).toEqual([null, null]);
    expect(startup()).toBeUndefined();
    expect(window.fetch.mock.calls.filter(([, init]) => init.method === "POST")).toHaveLength(1);
  });

  it("a late refusal removes only the body still held in each store", async () => {
    const entry = startup();
    localStorage.setItem(key, changed);
    finish(403);
    await entry.rawText;
    expect(stored()).toEqual([null, changed]);
  });

  it("a late success does not overwrite another tab's newer list", async () => {
    const entry = startup();
    localStorage.setItem(key, changed);
    const writes = jest.spyOn(Storage.prototype, "setItem");
    const current = request();
    finish(200);
    await entry.rawText;
    expect(current.success).toHaveBeenCalledTimes(1);
    expect(stored()).toEqual([body, changed]);
    expect(writes).not.toHaveBeenCalled();
  });

  it("stores only the latest successful full list and ignores deltas", () => {
    sessionStorage.clear();
    localStorage.clear();
    startup();
    request();
    theWebUI.settings["webui.needmessage"] = false;
    request();
    expect(sent.map(({ options }) => options.data)).toEqual([body, changed]);
    expect(stored()).toEqual([null, null]);
    sent[1].complete(200, "OK", { json: list });
    sent[0].complete(200, "OK", { json: list });
    expect(stored()).toEqual([changed, changed]);
    request();
    expect(sent[2].options.data).toContain("&cid=7");
    sent[2].complete(200, "OK", { json: list });
    expect(stored()).toEqual([changed, changed]);

    theURLs.GatewayMountPoint = other;
    request();
    expect(sent[3].options.url).toBe(other);
    sent[3].complete(200, "OK", { json: list });
    expect(stored()).toEqual([null, null]);
  });

  it("leaves a rejected replacement out of the next startup", async () => {
    const entry = startup();
    theWebUI.settings["webui.needmessage"] = false;
    const replacement = request();
    expect(entry.abort.signal.aborted).toBe(true);
    sent[0].complete(200, "OK", { json: { cid: "invalid" } });
    expect(replacement.error).toHaveBeenCalledTimes(1);
    finish(200);
    await entry.rawText;
    expect(stored()).toEqual([null, null]);
  });

  it("does not remember a request answered without a list", () => {
    sessionStorage.clear();
    localStorage.clear();
    startup();
    request();
    sent[0].complete(204, "No Content");
    expect(stored()).toEqual([null, null]);
  });

  it("a late refusal cannot invalidate a newer success with the same body", async () => {
    const entry = startup();
    const pending = request();
    const retry = request();
    expect(sent).toHaveLength(1);
    sent[0].complete(200, "OK", { json: list });
    expect(retry.success).toHaveBeenCalledTimes(1);
    finish(403);
    await entry.rawText;
    expect(pending.error).toHaveBeenCalledTimes(1);
    expect(stored()).toEqual([body, body]);
  });

  it("keeps a different stored body already present when the page opens", async () => {
    localStorage.setItem(key, changed);
    const entry = startup();
    expect(entry.body).toBe(body);
    finish(404);
    await entry.rawText;
    expect(stored()).toEqual([null, changed]);
  });

  it("uses the other store when access to session storage is denied", async () => {
    jest.spyOn(window, "sessionStorage", "get").mockImplementation(() => {
      throw new DOMException("Blocked", "SecurityError");
    });
    const entry = startup();
    expect(entry?.body).toBe(body);
    finish(403);
    await entry.rawText;
    expect(localStorage.getItem(key)).toBeNull();
  });

  it("an unavailable store cannot interrupt the list or the other store's update", () => {
    sessionStorage.clear();
    localStorage.clear();
    startup();
    const full = request();
    jest.spyOn(Storage.prototype, "setItem").mockImplementationOnce(() => {
      throw new DOMException("Full", "QuotaExceededError");
    });
    sent[0].complete(200, "OK", { json: list });
    expect(full.success).toHaveBeenCalledTimes(1);
    expect(stored()).toEqual([null, body]);
  });

  it.each([200, 500])("keeps a matching POST after HTTP %i and an unrelated request", async (status) => {
    const entry = startup();
    finish(status);
    await entry.rawText;
    request("?action=getpeers&hash=abc");
    sent[0].complete(503, "error");
    expect(window.__earlyFetch[post]).toBe(entry);
    expect(stored()).toEqual([body, body]);
  });

  it.each([
    ["method", "GET"],
    ["dataType", "xml"],
    ["content", "mode=listing"],
    ["content", [body]],
  ])("a plugin changing %s to %j retires the form POST", async (field, value) => {
    const entry = startup();
    const stub = new rTorrentStub("?list=1");
    stub[field] = value;
    request(stub);
    expect(sent).toHaveLength(1);
    if (field === "content") sent[0].complete(200, "OK", { json: list });
    else sent[0].complete(503, "error");
    expect(entry.abort.signal.aborted).toBe(true);
    expect(stored()).toEqual([null, null]);
    finish(200);
    await entry.rawText;
  });

  it("keeps a plugin's matching promise and unrelated CSS while dropping the old route", async () => {
    const entry = startup();
    theURLs.GatewayMountPoint = other;
    const css = Promise.resolve("body{}");
    const promise = Promise.resolve({ ok: true, status: 200, json: list });
    window.__earlyFetch["css:plugin.css"] = css;
    window.__earlyFetch["POST:" + other] = { body, promise };
    const current = request();
    await promise;
    expect(current.success).toHaveBeenCalledTimes(1);
    expect(sent).toHaveLength(0);
    expect(window.__earlyFetch["css:plugin.css"]).toBe(css);
    expect(window.__earlyFetch["POST:" + other]).toBeUndefined();
    expect(entry.abort.signal.aborted).toBe(true);
    finish(403);
    await entry.rawText;
  });
});
