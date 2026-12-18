import { readFileSync } from "fs";
window.$ = window.jQuery = require("jquery");

// A list response is keyed by torrent id. Core accepts rTorrent's own ids
// (info-hashes) and nothing else, unless a gateway that keys torrents
// differently declares its ids through rTorrentStub.prototype.isTorrentId.
const HASH = "0123456789abcdef0123456789abcdef01234567";
const UPPER = HASH.toUpperCase();
const SUFFIXED = HASH + "alice";
const gatewayIds = id => /^[a-f0-9]{40}([a-z0-9_]{1,32})?$/i.test(id);

function load(path, prefix = "", suffix = "") {
  const script = document.createElement("script");
  script.textContent = prefix + readFileSync(path, "utf8") + suffix;
  document.body.appendChild(script);
}
function setup() {
  document.body.innerHTML = "";
  window.theWebUI = { settings: {"webui.needmessage": true}, showFlags: 0xffff,
    systemInfo: {rTorrent: {apiVersion: 10, iVersion: 0x908, started: true}} };
  for (const path of ["../lang/en.js", "../js/common.js", "../js/content.js", "../js/rtorrent.js"]) load(path);
  correctContent();
  window.__httprpc = { enabled: true };
  load("../plugins/httprpc/init.js", "(function(){var plugin=window.__httprpc;", "})();");
  window.noty = jest.fn();
  theRequestManager.cid = 7;
  theRequestManager.torrents = {};
}
function row(name = "kept") {
  const values = Array(35).fill("0");
  values[4] = name; values[5] = "1"; values[7] = "1"; values[14] = "";
  values[25] = "/kept"; values[29] = ""; values[30] = "";
  return values;
}
$.ajaxTransport("+json +xml", options => {
  if (!window.__idwire) return;
  return {
    send(_headers, complete) {
      complete(200, "OK", {text: window.__idwire}, "Content-Type: application/json\r\n");
    },
    abort() {},
  };
});
function list(body) {
  const ok = jest.fn(); const error = jest.fn();
  window.__idwire = JSON.stringify(body);
  try { Ajax("?list=1", true, ok, jest.fn(), error); }
  finally { delete window.__idwire; }
  return {ok, error};
}
function expectRefused(x, kept) {
  expect(x.ok).not.toHaveBeenCalled();
  expect(x.error).toHaveBeenCalledTimes(1);
  expect(theRequestManager.cid).toBe(7);
  expect(theRequestManager.torrents).toEqual(kept);
}

beforeEach(setup);

describe("default ids", () => {
  test("the hook exists and accepts exactly 40 hex characters", () => {
    expect(typeof rTorrentStub.prototype.isTorrentId).toBe("function");
    expect(rTorrentStub.prototype.isTorrentId(HASH)).toBe(true);
    expect(rTorrentStub.prototype.isTorrentId(UPPER)).toBe(true);
    for (const id of [SUFFIXED, HASH.slice(1), "", "g".repeat(40), HASH + "\n"])
      expect(rTorrentStub.prototype.isTorrentId(id)).toBe(false);
  });
  test.each([HASH, UPPER])("an info-hash key %s is accepted as before", id => {
    const x = list({t: {[id]: row()}, cid: 8, full: 1});
    expect(x.error).not.toHaveBeenCalled();
    expect(Object.keys(x.ok.mock.calls[0][0].torrents)).toEqual([id]);
    expect(theRequestManager.cid).toBe(8);
  });
  test("an info-hash in d is accepted as before", () => {
    theRequestManager.torrents[HASH] = row();
    const x = list({t: {}, cid: 8, d: [HASH]});
    expect(x.error).not.toHaveBeenCalled();
    expect(theRequestManager.torrents).toEqual({});
  });
  test("a suffixed key is refused whole", () => {
    const kept = {[HASH]: row()};
    theRequestManager.torrents[HASH] = kept[HASH].slice();
    expectRefused(list({t: {[HASH]: {12: "1"}, [SUFFIXED]: row()}, cid: 8}), kept);
  });
  test("a suffixed id in d is refused", () => {
    const kept = {[HASH]: row()};
    theRequestManager.torrents[HASH] = kept[HASH].slice();
    expectRefused(list({t: {}, cid: 8, d: [SUFFIXED]}), kept);
  });
});

describe("ids a gateway declares", () => {
  beforeEach(() => { rTorrentStub.prototype.isTorrentId = gatewayIds; });

  test("a declared key is accepted next to an info-hash", () => {
    const x = list({t: {[HASH]: row("own"), [SUFFIXED]: row("foreign")}, cid: 8, full: 1});
    expect(x.error).not.toHaveBeenCalled();
    const torrents = x.ok.mock.calls[0][0].torrents;
    expect(Object.keys(torrents).sort()).toEqual([HASH, SUFFIXED]);
    expect(torrents[SUFFIXED].name).toBe("foreign");
    expect(theRequestManager.torrents[SUFFIXED]).toBeDefined();
  });
  test("a gateway id carries display metadata without shifting plugin fields", () => {
    const values = row("raw");
    values.push("plugin-value");
    const save = { name: "/legacy", pathKey: "%2F%FF" };
    const label = { name: "Films/legacy", labelKey: "Films%2F%FF" };
    const handler = jest.fn();
    theRequestManager.addRequest("trt", "d.get_custom3=", handler);
    const x = list({ t: { [SUFFIXED]: values }, cid: 8, full: 1,
      n: { [SUFFIXED]: "Display" }, p: { [SUFFIXED]: { base: "/legacy/item", save } },
      l: { [SUFFIXED]: label } });
    expect(x.error).not.toHaveBeenCalled();
    const model = x.ok.mock.calls[0][0].torrents[SUFFIXED];
    expect(model).toMatchObject({
      name: "Display", path_name: "raw", base_path: "/legacy/item", save_path: "/legacy",
      save_path_value: save, label: label.name, label_value: label, label_id: "blabel__Films%2F%FF",
    });
    expect(model.label_path.map(node => node.panelId)).toEqual(["clabel__Films", model.label_id]);
    expect(handler).toHaveBeenCalledWith(SUFFIXED, model, "plugin-value");
    expect(theRequestManager.torrents[SUFFIXED]).toEqual(values);

    const update = list({ t: { [SUFFIXED]: { 4: "new" } }, cid: 9 });
    const changed = update.ok.mock.calls[0][0].torrents[SUFFIXED];
    expect(changed.name).toBe("new");
    expect(changed.save_path_value).toBeUndefined();
    expect(changed.label_path).toBe(model.label_path);
    expect(handler).toHaveBeenLastCalledWith(SUFFIXED, changed, "plugin-value");
  });

  test.each([
    ["a numeric map", { p: 0 }],
    ["a malformed base", { p: { [SUFFIXED]: { base: {}, save: "/save" } } }],
    ["a literal label", { l: { [SUFFIXED]: "raw" } }],
    ["a bad path alongside a valid label", {
      p: { [SUFFIXED]: null }, l: { [SUFFIXED]: { name: "legacy", labelKey: "%FF" } },
    }],
  ])("a gateway id still refuses %s", (_reason, metadata) => {
    expectRefused(list({ t: { [SUFFIXED]: row() }, ...metadata, cid: 8 }), {});
  });

  test("valid paths cannot revive a row with an invalid cell", () => {
    const values = row();
    values[2] = null;
    expectRefused(list({ t: { [SUFFIXED]: values }, cid: 8,
      p: { [SUFFIXED]: { base: "/data/raw", save: "/data" } } }), {});
  });

  test("missing rows are refused before reading the gateway metadata", () => {
    const stub = new rTorrentStub("?list=1");
    const l = { [SUFFIXED]: { name: "old", labelKey: "%FF" } };
    expect(() => stub.getResponse({ t: null, l, cid: 8 })).not.toThrow();
    expect(stub.invalidListResponse).toBe(true);
    expect(theRequestManager.cid).toBe(7);
  });

  test("an empty title keeps its separate path name", () => {
    const x = list({ t: { [SUFFIXED]: row() }, n: { [SUFFIXED]: "" }, cid: 8 });
    expect(x.ok.mock.calls[0][0].torrents[SUFFIXED]).toMatchObject({ name: "", path_name: "kept" });
  });

  test("a gateway cannot attach inherited metadata to a list", () => {
    const inherited = {
      p: { [SUFFIXED]: { base: "/old", save: "/stale" } },
      l: { [SUFFIXED]: { name: "old", labelKey: "%FF" } },
      n: { [SUFFIXED]: "stale" },
    };
    const data = Object.assign(Object.create(inherited), { t: { [SUFFIXED]: row() }, cid: 8 });
    const model = new rTorrentStub("?list=1").getResponse(data).torrents[SUFFIXED];
    expect(model).toMatchObject({ name: "kept", base_path: "/kept", label: "" });
  });

  test.each([
    ["an array", Object.assign([], { base: "/data/file", save: "/data" })],
    ["an inherited base", Object.assign(Object.create({ base: "/data/file" }), { save: "/data" })],
    ["an inherited save", Object.assign(Object.create({ save: "/data" }), { base: "/data/file" })],
  ])("the path pair a gateway supplies cannot use %s", (_name, pair) => {
    const stub = new rTorrentStub("?list=1");
    expect(stub.getResponse({ t: { [SUFFIXED]: row() }, p: { [SUFFIXED]: pair }, cid: 8 })).toBeUndefined();
    expect(stub.invalidListResponse).toBe(true);
    expect(theRequestManager.cid).toBe(7);
  });

  test.each([[" Films ", "Films"], ["%20Films%20", "Films"], ["%FF", ""]])(
    "without metadata the gateway label %s follows the plain list rules", (value, expected) => {
      const values = row();
      values[14] = value;
      const x = list({ t: { [SUFFIXED]: values }, cid: 8 });
      expect(x.ok.mock.calls[0][0].torrents[SUFFIXED].label).toBe(expected);
    });

  test("a declared id in d removes that torrent", () => {
    theRequestManager.torrents[SUFFIXED] = row();
    theRequestManager.torrents[HASH] = row();
    const x = list({t: {}, cid: 8, d: [SUFFIXED]});
    expect(x.error).not.toHaveBeenCalled();
    expect(Object.keys(theRequestManager.torrents)).toEqual([HASH]);
  });
  test.each([
    ["markup", HASH + "<b>"],
    ["short hash", HASH.slice(1) + "_bob"],
    ["empty", ""],
    ["suffix too long", HASH + "a".repeat(33)],
    ["newline", HASH + "alice\n"],
  ])("a malformed key (%s) is still refused", (_name, id) => {
    const kept = {[HASH]: row()};
    theRequestManager.torrents[HASH] = kept[HASH].slice();
    expectRefused(list({t: {[id]: row()}, cid: 8}), kept);
  });
  test("a non-string id in d is refused before the hook sees it", () => {
    const seen = [];
    rTorrentStub.prototype.isTorrentId = id => { seen.push(id); return true; };
    const kept = {[HASH]: row()};
    theRequestManager.torrents[HASH] = kept[HASH].slice();
    expectRefused(list({t: {}, cid: 8, d: [42]}), kept);
    expect(seen).toEqual([]);
  });
  test("row checks still apply to a declared key", () => {
    const kept = {[HASH]: row()};
    theRequestManager.torrents[HASH] = kept[HASH].slice();
    expectRefused(list({t: {[SUFFIXED]: ["0"]}, cid: 8}), kept);
  });
});
