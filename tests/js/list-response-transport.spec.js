import { readFileSync } from "fs";
window.$ = window.jQuery = require("jquery");

// The list request goes through jQuery's own XMLHttpRequest transport, so what
// a browser does with it is what these drive: an XMLHttpRequest stand-in that
// keeps the browser's rules (responseText is unreadable once responseType is
// set to anything but "" or "text"), answering each request from a queue.
const HASH = "0123456789abcdef0123456789abcdef01234567";
const HELD = "fedcba9876543210fedcba9876543210fedcba98";
const MISSING = 'Command "t.error_message" does not exist.';
let replies, sent;

class FakeXHR {
  constructor() { this.readyState = 0; this.responseType = ""; this.headers = {}; this.status = 0; }
  open(method, url) { this.method = method; this.url = url; this.readyState = 1; }
  setRequestHeader(name, value) { this.headers[name] = value; }
  overrideMimeType() {}
  getAllResponseHeaders() {
    return Object.entries(this.replyHeaders || {}).map(([k, v]) => k + ": " + v).join("\r\n");
  }
  getResponseHeader(name) {
    const key = Object.keys(this.replyHeaders || {}).find((k) => k.toLowerCase() === name.toLowerCase());
    return key ? this.replyHeaders[key] : null;
  }
  get responseText() {
    if (this.responseType !== "" && this.responseType !== "text")
      throw new DOMException("responseText is only available if responseType is '' or 'text'.", "InvalidStateError");
    return this.body;
  }
  get response() {
    if (this.responseType === "json") {
      try { return JSON.parse(this.body); } catch (e) { return null; }
    }
    return this.body;
  }
  send(data) {
    sent.push({ url: this.url, headers: this.headers, data: String(data) });
    const reply = replies.shift();
    setTimeout(() => {
      this.status = reply.status;
      this.statusText = reply.status === 200 ? "OK" : "Error";
      this.replyHeaders = Object.assign({ "Content-Type": reply.type }, reply.headers || {});
      this.body = reply.body;
      this.readyState = 4;
      (this.onload || this.onreadystatechange).call(this);
    }, 0);
  }
  abort() {}
}

function load(path, prefix = "", suffix = "") {
  const script = document.createElement("script");
  script.textContent = prefix + readFileSync(path, "utf8") + suffix;
  document.body.appendChild(script);
}
function row(name = "kept") {
  const values = Array(35).fill("0");
  values[4] = name; values[5] = "1"; values[7] = "1"; values[14] = "";
  values[25] = "/kept"; values[29] = ""; values[30] = "";
  return values;
}
// common.js wraps $.event.fix each time it loads; start every test from jQuery's own.
const jqueryEventFix = $.event.fix;
function setup(httprpc) {
  document.body.innerHTML = "";
  $.event.fix = jqueryEventFix;
  window.theWebUI = { settings: { "webui.needmessage": true }, showFlags: 0xffff, deltaTime: 1, serverDeltaTime: 1,
    systemInfo: { rTorrent: { apiVersion: 10, iVersion: 0x908, started: true, trackerStatusCommands: ["t.error_message"] } } };
  for (const path of ["../lang/en.js", "../js/common.js", "../js/rtorrent.js"]) load(path);
  if (httprpc) {
    window.__httprpc = { enabled: true };
    load("../plugins/httprpc/init.js", "(function(){var plugin=window.__httprpc;", "})();");
  } else if (httprpc === false) {
    window.theURLs.GatewayMountPoint = null;
  }
  window.noty = jest.fn();
  theRequestManager.cid = 7;
  theRequestManager.torrents = { [HELD]: row("held") };
}
function request(uri, ...queue) {
  replies = queue;
  sent = [];
  return new Promise((resolve) => {
    const settle = (kind) => (...args) => resolve({ kind, args });
    Ajax(uri, true, settle("complete"), settle("timeout"), settle("error"));
  });
}
const xmlList = (rows) => '<?xml version="1.0" encoding="UTF-8"?>\n<methodResponse>\n<params>\n<param><value><array><data>\n' +
  rows.map(([hash, values]) => "<value><array><data>\n" + [hash, ...values].map((v) =>
    `<value><string>${v}</string></value>\n`).join("") + "</data></array></value>\n").join("") +
  "</data></array></value></param>\n</params>\n</methodResponse>\n";

let realXHR;
beforeEach(() => { realXHR = window.XMLHttpRequest; window.XMLHttpRequest = FakeXHR; });
afterEach(() => { window.XMLHttpRequest = realXHR; });

describe("through httprpc", () => {
  beforeEach(() => setup(true));

  test("a legacy JSON label without byte metadata still follows the gateway contract", () => {
    const values = row();
    values[14] = "raw%FF";
    const list = new rTorrentStub("?list=1").getResponse({ t: { [HASH]: values }, cid: 8, full: 1 });
    expect(list.torrents[HASH].label).toBe("");
  });

  test("the list request says it comes from a script on the page", async () => {
    const x = await request("?list=1", { status: 200, type: "application/json", body: JSON.stringify({ t: { [HASH]: row() }, cid: 8, full: 1 }) });
    expect(x.kind).toBe("complete");
    expect(sent[0].headers["X-Requested-With"]).toBe("XMLHttpRequest");
  });

  test("a failed list hands the error callback the sentence the server sent", async () => {
    const x = await request("?list=1", { status: 500, type: "text/html",
      body: "Could not reach rTorrent over XMLRPC. Is rTorrent running?", headers: { "X-rTorrent-State": "unreachable" } });
    expect(x.kind).toBe("error");
    expect(x.args[1]).toBe("Could not reach rTorrent over XMLRPC. Is rTorrent running?");
    expect(x.args[2]).toBe("unreachable");
    expect(Object.keys(theRequestManager.torrents)).toEqual([HELD]);
  });

  test("a daemon that lost a status getter is asked again without it", async () => {
    const x = await request("?action=gettrackers&hash=" + HASH,
      { status: 500, type: "text/html", body: MISSING },
      { status: 200, type: "application/json", body: JSON.stringify([["http://t/a", 1, 1, 0, 3, 0, 0, 600, 0]]) });
    expect(sent).toHaveLength(2);
    expect(sent[1].data).not.toContain("t.error_message");
    expect(x.kind).toBe("complete");
  });

  test("a JSON answer that does not parse is an error, not an empty success", async () => {
    const x = await request("?action=getuisettings", { status: 200, type: "application/json", body: '{"webui.fls.view":1,"webui.' });
    expect(x.kind).toBe("error");
    expect(x.args[0]).toContain("parsererror");
  });
});

describe("the only enabled gateway is a third-party plugin", () => {
  const gateway = "plugins/other/action.php";
  beforeEach(() => {
    setup();
    theURLs.GatewayMountPoint = gateway;
  });

  test("the first list ignores an old httprpc prefetch and keeps plugin fields", async () => {
    const oldKey = "POST:plugins/httprpc/action.php";
    const body = "mode=list&cmd=d.get_custom3%3D&nomsg=1";
    window.__earlyFetch = { [oldKey]: { body, rawText: Promise.resolve({ ok: false, status: 403 }) } };
    theRequestManager.cid = 0;
    theRequestManager.torrents = {};
    theWebUI.settings["webui.needmessage"] = false;
    const handler = jest.fn();
    theRequestManager.addRequest("trt", "d.get_custom3=", handler);
    const values = [...row(), "plugin-marker"];
    try {
      const x = await request("?list=1", { status: 200, type: "application/json",
        body: JSON.stringify({ t: { [HASH]: values }, cid: 8, full: 1 }) });
      expect(x.kind).toBe("complete");
      expect(handler).toHaveBeenCalledTimes(1);
      expect(handler).toHaveBeenCalledWith(HASH, x.args[0].torrents[HASH], "plugin-marker");
      expect(theRequestManager.torrents[HASH]).toEqual(values);
      expect(sent).toHaveLength(1);
      expect(sent[0]).toMatchObject({ url: gateway, data: body });
      expect(sessionStorage.getItem("rutorrent_list_body")).toBeNull();
      expect(localStorage.getItem("rutorrent_list_body")).toBeNull();
    } finally {
      delete window.__earlyFetch;
    }
  });

  test("form modes follow the gateway and leave raw XML at its own mount point", () => {
    expect(new rTorrentStub("?action=getfiles&hash=" + HASH)).toMatchObject({
      mountPoint: gateway, dataType: "json", content: "mode=fls&hash=" + HASH + "&names=1",
    });
    expect(new rTorrentStub("?action=setsettings&s=sdirectory&v=%2F%FF")).toMatchObject({
      mountPoint: gateway, content: "mode=setsettings&v=%2F%FF&s=sdirectory",
    });
    expect(new rTorrentStub("?action=getpeers&hash=" + HASH)).toMatchObject({
      mountPoint: theURLs.XMLRPCMountPoint, dataType: "xml",
    });
  });
});

describe("plain XML-RPC", () => {
  beforeEach(() => setup(false));

  const native = part => readFileSync("php/fixtures/names-contract-rtorrent-0.16.26-native-12420fec-" + part + ".xml", "utf8");
  const first = "117C4C3C9EC4FA840B8C6B9E4DD35E4BC0FE45F3";
  const title = "\\xCF\\xF0\\xE8\\xEC\\xE5\\xF0";
  const binary = bytes => "<base64>" + btoa(bytes) + "</base64>";

  test.each(["fast", "DOM"])("the %s list reader displays base64 cells alongside ordinary strings", async reader => {
    const values = row("title");
    values[14] = "label";
    values[25] = "base";
    values[29] = "  Lw==  ";
    let body = xmlList([[HASH, values]])
      .replace("<string>title</string>", "<base64>Y2Fm6Q==</base64>")
      .replace("<string>label</string>", "<base64>/w==</base64>")
      .replace("<string>base</string>", "<base64>L2RsL2NhZuk=</base64>");
    if (reader === "DOM") body = body.replace("<value><string></string></value>", "<value/>");
    const converted = listXMLConverters["text xml"](body);
    if (reader === "fast") expect(converted.parsedListXML).toBeDefined();
    else expect(converted.nodeType).toBe(9);
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("complete");
    expect(x.args[0].torrents[HASH]).toMatchObject({
      name: "caf\\xE9", label: "\\xFF", base_path: "/dl/caf\\xE9", save_path: "/dl", msg: "Lw==", comment: "",
    });
  });

  test("a captured native list displays a base64 name beside its i8 size", async () => {
    const list = await request("?list=1", { status: 200, type: "text/xml", body: native("list") });
    expect(list.args[0].torrents[first]).toMatchObject({ name: title, size: 6 });
  });

  test.each(["fast", "DOM"])("the %s list keeps byte identities for labels and datadir without shifting plugin fields", reader => {
    load("../plugins/datadir/init.js", "(function(){var plugin={loadMainCSS(){},loadLang(){},canChangeMenu(){return false;}};", "})();");
    const handler = jest.fn();
    theRequestManager.addRequest("trt", "d.get_custom3=", handler);
    const raw = row("title"), literal = row("raw\\xFF");
    raw[14] = "label";
    raw[25] = "base";
    literal[14] = "raw%5CxFF";
    const body = xmlList([[HASH, [...raw, "extra"]], [HELD, [...literal, "plain"]]])
      .replace("<string>title</string>", binary("raw\xff"))
      .replace("<string>label</string>", binary("raw\xff"))
      .replace("<string>base</string>", binary("/data/raw\xff/raw\xff"))
      .replace("<string>extra</string>", binary("extra\xff"));
    const stub = new rTorrentStub("?list=1");
    const result = stub.getResponse(reader === "DOM" ? $.parseXML(body) : listXMLConverters["text xml"](body));
    expect(stub.faultString).toEqual([]);
    const torrent = result.torrents[HASH];
    expect(torrent).toMatchObject({ name: "raw\\xFF", label: "raw\\xFF", label_id: "blabel__raw%FF" });
    expect(result.torrents[HELD]).toMatchObject({ label: torrent.label, label_id: "clabel__raw\\xFF" });
    expect(labelQuery(getTorrentLabel(torrent))).toBe("raw%FF");
    expect(handler).toHaveBeenCalledWith(HASH, torrent, "extra\\xFF");
    expect(handler).toHaveBeenCalledWith(HELD, result.torrents[HELD], "plain");

    document.body.insertAdjacentHTML("beforeend", '<input id="edit_datadir"><input id="move_not_add_path"><input id="move_datafiles">');
    theWebUI.torrents = result.torrents;
    theWebUI.getTable = () => ({ selCount: 1, getFirstSelected: () => HASH });
    theWebUI.DataDirID = HASH;
    const previous = window.theDialogManager;
    window.theDialogManager = { show() {} };
    try { theWebUI.EditDataDir(); }
    finally { window.theDialogManager = previous; }
    expect($("#edit_datadir").val()).toBe("/data/raw\\xFF");
    expect(new rTorrentStub("?action=setdatadir").content).toContain("&datadir=%2Fdata%2Fraw%FF&");

    const key = labelQuery(getTorrentLabel(torrent));
    const write = new rTorrentStub("?action=setlabel&hash=" + HASH + "&s=label&v=" + key);
    const saved = row();
    saved[14] = write.commands[0].params[1].value;
    const reply = xmlList([[HASH, saved]]);
    const next = stub.getResponse(reader === "DOM" ? $.parseXML(reply) : listXMLConverters["text xml"](reply));
    expect(next.torrents[HASH].label_value).toEqual(torrent.label_value);
    expect(next.torrents[HASH].save_path_value).toBeUndefined();
  });

  test("ordinary malformed XML labels do not become byte keys", () => {
    const values = row();
    values[14] = "raw%zz";
    const list = new rTorrentStub("?list=1").getResponse($.parseXML(xmlList([[HASH, values]])));
    expect(list.torrents[HASH].label).toBe("");
  });

  test.each(["fast", "DOM", "untyped"])("the %s list compares the exact title when finding a byte parent", reader => {
    const values = row(" a!'()*&amp; "), other = row(" child ");
    values[25] = "base";
    other[25] = "folder";
    let body = xmlList([[HASH, values], [HELD, other]])
      .replace("<string>base</string>", binary("/raw\xff/ a!'()*& "))
      .replace("<string>folder</string>", binary("/raw\xff/child"));
    if (reader === "untyped") {
      for (const title of [values[4], other[4]]) body = body.replace(`<string>${title}</string>`, title);
    }
    const stub = new rTorrentStub("?list=1");
    const { torrents } = stub.getResponse(reader === "DOM" ? $.parseXML(body) : listXMLConverters["text xml"](body));
    expect(pathQuery(torrents[HASH].save_path_value)).toBe("%2Fraw%FF");
    expect(pathQuery(torrents[HELD].save_path_value)).toBe("%2Fraw%FF%2Fchild");
    expect(torrents[HELD].name).toBe("child");
  });

  test.each([
    ["100%\xff", "100%\\xFF", "100%25%FF"],
    ["%20A%2fb%2541+\xff%09", "A/b%41+\\xFF", "A%2Fb%2541%2B%FF"],
    ["%20\xff\xa0", "\\xFF\\xA0", "%FF%A0"],
    ["100%", "100%", "100%25"],
  ])("a base64 custom1 decodes percent escapes once and retains %p", (bytes, display, key) => {
    const values = row();
    values[14] = "label";
    const body = xmlList([[HASH, values]]).replace("<string>label</string>", binary(bytes));
    const model = new rTorrentStub("?list=1").getResponse(listXMLConverters["text xml"](body)).torrents[HASH];
    expect(model.label).toBe(display);
    expect(labelQuery(getTorrentLabel(model))).toBe(key);
  });

  test("a literal base path ending in the display of a binary title is not its byte path", () => {
    const values = row("title");
    values[25] = "/data/raw\\xFF";
    const body = xmlList([[HASH, values]]).replace("<string>title</string>", binary("raw\xff"));
    const torrent = new rTorrentStub("?list=1").getResponse($.parseXML(body)).torrents[HASH];
    expect(torrent.name).toBe("raw\\xFF");
    expect(torrent.save_path).toBe("/data/raw\\xFF");
  });

  test("getfiles displays captured native base64 paths alongside ordinary UTF-8", async () => {
    const files = await request("?action=getfiles&hash=" + first, { status: 200, type: "text/xml", body: native("fls") });
    expect(files.args[0][first]).toMatchObject([
      { name: title + "/a.mkv", size: 1 },
      { name: "\\xCF\\xF0\\xE8\\xE2\\xE5\\xF2/a.mkv", size: 2 },
      { name: "plain/b.mkv", size: 3 },
    ]);
  });

  test("getfiles keeps byte and literal directories with the same display separately selectable", () => {
    const handler = jest.fn();
    theRequestManager.addRequest("fls", "f.prioritize_first=", handler);
    theRequestManager.addRequest("fls", "f.prioritize_last=", () => {});
    const body = native("fls").replace("z/Do7OXwL2EubWt2", btoa("raw\xff/a.mkv"))
      .replace("plain/b.mkv", "raw\\xFF/b.mkv")
      .replace("<i8>0</i8></value><value><i8>0</i8>", binary("extra\xff") + "</value><value><i8>0</i8>");
    const stub = new rTorrentStub("?action=getfiles&hash=" + first);
    const result = stub.getResponse($.parseXML(body));
    expect(result[first][0].pathKey).toBe("raw%FF/a.mkv");
    expect(handler).toHaveBeenCalledWith(first, result, "extra\\xFF");
    const directory = new rDirectory();
    result[first].forEach((file, index) => directory.addFile(file, index));
    for (const [key, index] of [["_d_raw%FF", "0"], ["_d_raw%5CxFF", "2"]]) {
      expect(directory.getDirectory()[key].data.name).toBe("raw\\xFF");
      const ids = [];
      directory.getFilesIds(ids, "", key);
      expect(ids).toEqual([index]);
    }
  });

  test("uneven XML file rows cannot shift a byte key into a plugin field", () => {
    const xml = $.parseXML(native("fls"));
    xml.getElementsByTagName("data")[2].lastElementChild.remove();
    const stub = new rTorrentStub("?action=getfiles&hash=" + first);
    stub.getResponse(xml);
    expect(stub.faultString).toEqual(["Invalid file list response [getfiles]"]);
  });

  test.each([["title", true], ["base", true], ["base", false]])("a damaged %s leaves cached data untouched (byte sibling %s)", (damaged, sibling) => {
    const values = row("title");
    values[14] = "label";
    values[25] = "base";
    const body = xmlList([[HASH, values]])
      .replace("<string>label</string>", binary("raw\xff"))
      .replace("<string>" + damaged + "</string>", "<base64>!</base64>")
      .replace(damaged === "title" ? "<string>base</string>" : "<string>title</string>", sibling ? binary("raw\xff") : "<string>plain</string>");
    const stub = new rTorrentStub("?list=1");
    stub.getResponse(listXMLConverters["text xml"](body));
    expect(stub.invalidListResponse).toBe(true);
    expect(theRequestManager.torrents).toEqual({ [HELD]: row("held") });
    expect(theRequestManager.torrentLabels).toEqual({});
    expect(theRequestManager.torrentPaths).toEqual({});
  });

  test("settings decode wrapped base64 as UTF-8, escaping only invalid bytes and display metacharacters", async () => {
    const directory = "/%20/\\\x01\t\xc3\xa9/\xe2\x82\xac/\xf0\x9f\x8e\xb5/\xff\xed\xa0\x80";
    const body = readFileSync("xml-responses/getsettings.xml", "utf8")
      .replace("<string>auto</string>", "<base64>YXV0bw==</base64>")
      .replace("<string>/downloads</string>", "<base64>" + btoa(directory) + "</base64>")
      .replace("<string>/rtorrent-path/.session/</string>", "<base64> IGNh\n ZsOpJVwg</base64>");
    const x = await request("?action=getsettings", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("complete");
    expect(x.args[0]).toMatchObject({ dht: 1, session: " café%\\ " });
    document.body.insertAdjacentHTML("beforeend", '<input id="directory">');
    setPathInput("#directory", x.args[0].directory);
    expect($("#directory").val()).toBe("/%20/\\\\\\x01\té/€/🎵/\\xFF\\xED\\xA0\\x80");
    expect(pathQuery(getPathInput("#directory"))).toBe("%2F%2520%2F%5C%01%09%C3%A9%2F%E2%82%AC%2F%F0%9F%8E%B5%2F%FF%ED%A0%80");
  });

  test("whitespace around the encoded inactive DHT flag preserves the settings offset", () => {
    const body = readFileSync("xml-responses/getsettings-nodht.xml", "utf8")
      .replace("<i8>0</i8>", "\n <base64>MA==</base64>\n");
    const stub = new rTorrentStub("?action=getsettings");
    expect(stub.getResponse($.parseXML(body))).toMatchObject({ dht: 0, directory: "/downloads" });
  });

  test("other XML consumers can still read an opaque binary field", () => {
    const stub = new rTorrentStub("?action=getpeers&hash=" + HASH);
    const xml = $.parseXML("<data><value><base64>Y2Fm6Q==</base64></value></data>");
    expect(stub.getXMLValues(xml)).toEqual([["Y2Fm6Q=="]]);
  });

  test("a missing base64 decoder refuses the file list before plugin handlers run", () => {
    const handler = jest.fn();
    theRequestManager.addRequest("fls", null, handler);
    const stub = new rTorrentStub("?action=getfiles&hash=" + first);
    const decode = window.atob;
    try {
      window.atob = undefined;
      stub.getResponse($.parseXML(native("fls")));
    } finally {
      window.atob = decode;
    }
    expect(stub.faultString).toEqual(["Invalid file list response [getfiles]"]);
    expect(handler).not.toHaveBeenCalled();
  });

  test.each(["<base64>invalid!</base64>", "<base64><![CDATA[invalid!]]></base64>", "<base64><string>YQ==</string></base64>"])(
    "a list with %s is rejected without replacing cached torrents", async cell => {
      const body = xmlList([[HASH, row()]]).replace("<string>kept</string>", cell);
      const x = await request("?list=1", { status: 200, type: "text/xml", body });
      expect(x).toMatchObject({ kind: "error", args: ["200 [parsererror,list]", "Invalid list response", null] });
      expect(theRequestManager.torrents).toEqual({ [HELD]: row("held") });
      expect(theRequestManager.cid).toBe(7);
    });

  test.each([
    ["getfiles", "<string>File 3</string>", "Invalid file list response [getfiles]"],
    ["getsettings", "<i8>1</i8>", "Invalid settings response"],
    ["getsettings", "<string>auto</string>", "Invalid settings response"],
    ["getsettings", "<string>/rtorrent-path/.session/</string>", "Invalid settings response"],
  ])("a malformed base64 cell replacing %s field %s refuses the full response", (action, cell, reason) => {
    const body = readFileSync("xml-responses/" + action + ".xml", "utf8")
      .replace(cell, "<base64>invalid!</base64>");
    const stub = new rTorrentStub("?action=" + action + "&hash=" + HASH);
    stub.getResponse($.parseXML(body));
    expect(stub.faultString).toEqual([reason]);
  });

  test("the list request says it comes from a script on the page", async () => {
    const x = await request("?list=1", { status: 200, type: "text/xml", body: xmlList([[HASH, row()]]) });
    expect(x.kind).toBe("complete");
    expect(Object.keys(x.args[0].torrents)).toEqual([HASH]);
    expect(sent[0].headers["Content-Type"]).toBe("text/xml");
    expect(sent[0].data).toContain("<methodName>d.multicall</methodName>");
    expect(sent[0].data).toContain("<string>main</string>");
    expect(sent[0].data).toContain("<string>d.get_hash=</string>");
    expect(sent[0].data).toContain("<string>d.get_message=</string>");
    expect(sent[0].headers["X-Requested-With"]).toBe("XMLHttpRequest");
  });

  test("a failed list hands the error callback the sentence the server sent", async () => {
    const x = await request("?list=1", { status: 502, type: "text/html", body: "Could not reach rTorrent over XMLRPC. Is rTorrent running?" });
    expect(x.kind).toBe("error");
    expect(x.args[1]).toBe("Could not reach rTorrent over XMLRPC. Is rTorrent running?");
  });

  test("a message-free list keeps the plugin column after the standard fields", async () => {
    theWebUI.settings["webui.needmessage"] = false;
    const handler = jest.fn();
    theRequestManager.addRequest("trt", "d.get_custom3=", handler);
    const values = [...row(), "xml-marker"];
    const x = await request("?list=1", { status: 200, type: "text/xml", body: xmlList([[HASH, values]]) });
    expect(x.kind).toBe("complete");
    expect(sent[0].url).toBe(theURLs.XMLRPCMountPoint);
    const fields = Array.from($.parseXML(sent[0].data).getElementsByTagName("string"), el => el.textContent);
    expect(fields[31]).toBe("d.get_custom5=");
    expect(fields).not.toContain("d.get_message=");
    expect(fields[37]).toBe("d.get_custom3=");
    expect(handler).toHaveBeenCalledWith(HASH, x.args[0].torrents[HASH], "xml-marker");
  });

  test("a directory write still reports the disabled form endpoint", async () => {
    const x = await request("?action=setsettings&s=sdirectory&v=%2F%FF",
      { status: 403, type: "text/plain", body: "Plugin is disabled" });
    expect(x.kind).toBe("error");
    expect(x.args[0]).toContain("403");
    expect(x.args[1]).toBe("Plugin is disabled");
    expect(sent).toHaveLength(1);
    expect(sent[0]).toMatchObject({
      url: "plugins/httprpc/action.php", data: "mode=setsettings&v=%2F%FF&s=sdirectory",
    });
  });

  const emptyList = "<methodResponse><params><param><value><array><data/></array></value></param></params></methodResponse>";

  test.each(["<?xml?>", '<?xml version="1x0"?>'])("a malformed declaration %s cannot turn an empty list into deletions", async prefix => {
    const body = prefix + emptyList;
    const parse = jest.spyOn($, "parseXML");
    try {
      const x = await request("?list=1", { status: 200, type: "text/xml", body });
      expect(theRequestManager.torrents).toEqual({ [HELD]: row("held") });
      expect(theRequestManager.cid).toBe(7);
      expect(parse).toHaveBeenCalledWith(body);
      expect(x.kind).toBe("error");
      expect(x.args[0]).toContain("parsererror");
    } finally {
      parse.mockRestore();
    }
  });

  test.each(["", '<?xml version="1.0"?>', '<?xml version="1.0" encoding="UTF-8"?>'])(
    "the fast reader accepts the daemon's list with prefix %p", prefix => {
      const converted = listXMLConverters["text xml"](prefix + emptyList);
      expect(converted.parsedListXML).toEqual({ t: {}, cid: 7, d: [HELD] });
    });

  test.each(["<?xml version='1.0'?>", '<?xml version="1.0" encoding="ISO-8859-1"?>'])(
    "the document parser reads the valid declaration %s", prefix => {
      const converted = listXMLConverters["text xml"](prefix + emptyList);
      expect(converted.nodeType).toBe(9);
      expect(converted.documentElement.nodeName).toBe("methodResponse");
    });

  test.each([
    ["cut off mid-answer", xmlList([[HASH, row()], [HELD, row()]]).slice(0, 300)],
    ["cut off after the first torrent", xmlList([[HASH, row()], [HELD, row()]]).split("<value><array><data>\n<value><string>" + HELD)[0]],
    ["not XML at all", "Warning: something went wrong"],
    ["an HTML page", "<!DOCTYPE html><html><body><form>Log in<br></form></body></html>"],
    ["followed by something else", xmlList([[HASH, row()]]) + "<b>notice</b>"],
    ["with an entity XML does not define", xmlList([[HASH, row("a &nbsp; b")]])],
    ["with a character XML does not allow", xmlList([[HASH, row("a &#0; b")]])],
    ["with a character XML does not allow written out", xmlList([[HASH, row("a\u0001b")]])],
    ["with ]]> in its text", xmlList([[HASH, row("a]]>b")]])],
    ["with something before its XML declaration", "\n" + xmlList([[HASH, row()]])],
  ])("an answer %s is an error and the torrents held stay", async (_name, body) => {
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("error");
    expect(x.args[0]).toContain("parsererror");
    expect(Object.keys(theRequestManager.torrents)).toEqual([HELD]);
    expect(theRequestManager.cid).toBe(7);
  });

  test("names keep the characters XML escapes, quotes and backslashes", async () => {
    const values = row("a &amp; b &lt;c&gt; &quot;d&quot; &apos;e&apos; \\f &#x41;&#127925;");
    values[25] = "/dl/a &amp; b &lt;c&gt; &quot;d&quot; &apos;e&apos; \\f &#x41;&#127925;";
    values[30] = "line1\r\nline2\rline3&#13;x";
    const body = xmlList([[HASH, values]]);
    expect(listXMLConverters["text xml"](body).parsedListXML).toBeDefined();
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("complete");
    const t = x.args[0].torrents[HASH];
    expect(t.name).toBe("a & b <c> \"d\" 'e' \\f A\u{1F3B5}");
    expect(t.comment).toBe("line1\nline2\nline3\rx");
    expect(t.save_path).toBe("/dl");
  });
  test("a closing tag of the same length but another type is an error and the torrents held stay", async () => {
    const body = xmlList([[HASH, row()]]).replace("<value><string>kept</string>", "<value><string>kept</strong>");
    expect(body).toContain("kept</strong>");
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("error");
    expect(Object.keys(theRequestManager.torrents)).toEqual([HELD]);
    expect(theRequestManager.cid).toBe(7);
  });

  test("a value with spaces around it reads trimmed, as the document path reads it", async () => {
    const values = row("  padded  ");
    values[25] = "/kept/padded";
    const body = xmlList([[HASH, values]]);
    expect(listXMLConverters["text xml"](body).parsedListXML).toBeDefined();
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("complete");
    expect(x.args[0].torrents[HASH].name).toBe("padded");
    expect(x.args[0].torrents[HASH].save_path).toBe("/kept");
  });

  test("an answer to another request is not read as a list, even one shaped like it", async () => {
    const seen = [];
    rTorrentStub.prototype.xlisttest = function() { this.content = "<?xml version=\"1.0\"?><methodCall><methodName>f.multicall</methodName></methodCall>"; };
    rTorrentStub.prototype.xlisttestResponse = function(data) {
      seen.push((data && data.nodeType === 9) ? data.documentElement.nodeName : "not a document");
      return {};
    };
    try {
      const x = await request("?action=xlisttest", { status: 200, type: "text/xml", body: xmlList([[HASH, row()]]) });
      expect(x.kind).toBe("complete");
      expect(seen).toEqual(["methodResponse"]);
    } finally {
      delete rTorrentStub.prototype.xlisttest;
      delete rTorrentStub.prototype.xlisttestResponse;
    }
  });

  test("a row with no values is refused as master refuses it", async () => {
    const body = xmlList([[HASH, row()]]).replace("<param><value><array><data>\n", "<param><value><array><data>\n<value><array><data/></array></value>\n");
    const x = await request("?list=1", { status: 200, type: "text/xml", body });
    expect(x.kind).toBe("error");
    expect(Object.keys(theRequestManager.torrents)).toEqual([HELD]);
  });

  test("a plugin that reads the list document itself still gets the document", async () => {
    const seen = [];
    const core = rTorrentStub.prototype.listParseXML;
    rTorrentStub.prototype.listParseXML = function(xml) {
      seen.push(xml.documentElement.nodeName);
      return core.call(this, xml);
    };
    try {
      const x = await request("?list=1", { status: 200, type: "text/xml", body: xmlList([[HASH, row()]]) });
      expect(x.kind).toBe("complete");
      expect(seen).toEqual(["methodResponse"]);
    } finally {
      rTorrentStub.prototype.listParseXML = core;
    }
  });
});
