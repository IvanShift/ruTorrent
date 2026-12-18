import { readFileSync } from "fs";
import { CategoryList } from "../../js/category-list";
import * as bbcode from "../../plugins/rss/bbcode";

window.$ = require("jquery");

// The WebUI settings can answer after the plugins have finished loading, for
// instance when the first request fails and is retried. theWebUI.config then
// shows the selected tab, and the rss plugin's handler for the log tab syncs
// its category panel, before the category list has been configured with those
// settings. This spec loads the real js/webui.js, js/category-list.js and
// plugins/rss/init.js, lets the rss plugin finish loading, then lets the
// settings answer.

function loadScript(code) {
  const script = document.createElement("script");
  script.textContent = code;
  document.head.appendChild(script);
  script.remove();
}

const indexDocument = new DOMParser().parseFromString(
  readFileSync("../index.html", "utf-8"),
  "text/html",
);
document.head.append(
  indexDocument.getElementById("panel-label-template"),
  indexDocument.getElementById("category-panel-template"),
);
for (const file of ["../lang/en.js", "../js/common.js", "../js/rtorrent.js",
  "../js/custom-elements.js", "../js/category-list-elements.js"]) {
  loadScript(readFileSync(file, "utf-8"));
}
const ajax = window.Ajax;
const tabsOnShow = theTabs.onShow;

const webui = readFileSync("../js/webui.js", "utf-8").replace(
  /\n\$\(document\)\.ready\(function\(\)\n\{[\s\S]*?\n\}\);\s*$/,
  "",
);
const rssLang = readFileSync("../plugins/rss/lang/en.js", "utf-8");
// jsdom does not import modules. Drive the real BBCode module and both
// classic scripts independently of the RSS reply.
const rssInit = readFileSync("../plugins/rss/init.js", "utf-8")
  .replace(/\bimport\(/g, "window.__importBBCode(");
let resolveBBCode, rejectBBCode;

let settingsRequests;
let pluginRequests;
let catListSyncs;
let rssPlugin;

$.ajaxTransport("+*", (options) => {
  if (!options.url.includes("getsettings.php"))
    return undefined;
  return {
    send(headers, complete) {
      settingsRequests.push({
        succeed: () => complete(200, "OK", { text: '{"webui.trt.colwidth":[321]}' }),
        fail: () => complete(502, "Bad Gateway", { text: "Bad Gateway" }),
      });
    },
    abort: () => {},
  };
});

beforeEach(() => {
  jest.useFakeTimers();
  document.body.innerHTML = [
    '<div id="List"></div><input id="query"><button id="query_clear"></button>',
    '<button id="pview_save_view_button"></button>',
    '<ul><li id="tab_gcont"></li><li id="tab_lcont"></li></ul>',
    '<div id="gcont"></div><div id="lcont"></div>',
  ].join("");
  document.body.append(indexDocument.getElementById("CatList").cloneNode(true));
  Object.assign(window, {
    theFormatter: {},
    TYPE_STRING: "string",
    TYPE_NUMBER: "number",
    TYPE_PROGRESS: "progress",
    TYPE_PEERS: "peers",
    TYPE_SEEDS: "seeds",
    ALIGN_RIGHT: "right",
    dxSTable: function () { this.create = jest.fn(); },
    rSpeedGraph: function () {},
    Timer: function () {},
    GetActiveLanguage: () => "en",
    correctContent: jest.fn(),
    theDialogManager: new Proxy({}, { get: () => () => {} }),
    thePlugins: { isInstalled: () => false, list: {}, get: () => rssPlugin },
    theSearchEngines: { current: -1 },
    cacheBust: (url) => url,
    injectCustomElementCSS: () => {},
    injectCustomElementAttribute: () => {},
    injectScript: () => {},
  });
  loadScript(webui);

  // Record each sync of the category list element, and whether the category
  // list was configured at the time.
  catListSyncs = [];
  const catList = document.getElementById("CatList");
  const sync = catList.sync.bind(catList);
  catList.sync = (labelAttribs, panelAttribs) => {
    catListSyncs.push({
      configured: theWebUI.categoryList.configured,
      prss: panelAttribs.prss && labelAttribs.prss && [...labelAttribs.prss.keys()],
    });
    sync(labelAttribs, panelAttribs);
  };
  theWebUI.categoryList = createCategoryList({ CategoryList });
  theWebUI.systemInfo = { rTorrent: { started: true } };

  for (const method of ["setStatusUpdate", "catchErrors", "updateServerTime", "loadSettings",
    "assignEvents", "resize", "update", "error", "timeout", "save", "request", "filterTorrentTable"]) {
    jest.spyOn(theWebUI, method).mockImplementation(() => {});
  }

  settingsRequests = [];
  pluginRequests = [];
  window.Ajax = (url, async, complete, ...args) => {
    if (url.endsWith("?action=getplugins")) {
      const [callback, owner] = complete;
      pluginRequests.push(() => callback.call(owner));
      return;
    }
    return ajax(url, async, complete, ...args);
  };
  theWebUI.init();

  // The getplugins answer runs the plugin scripts; the rss plugin then
  // finishes loading before the settings answer.
  rssPlugin = new Proxy(
    {
      path: "plugins/rss/",
      name: "rss",
      enabled: true,
      allStuffLoaded: false,
      canChangeMenu: () => true,
      canChangeOptions: () => true,
      addPaneToCategory: (...args) => theWebUI.categoryList.addPanel(...args),
    },
    {
      has: () => true,
      get: (target, prop) => (prop in target ? target[prop] : () => {}),
    },
  );
  window.__rssPlugin = rssPlugin;
  window.__importBBCode = jest.fn(() => new Promise((resolve, reject) => {
    resolveBBCode = resolve;
    rejectBBCode = reject;
  }));
  loadScript(rssLang);
  loadScript("(function(){ var plugin = window.__rssPlugin;\n" + rssInit + "\n})();");
  rssPlugin.onLangLoaded();
  rssPlugin.allStuffLoaded = true;

  pluginRequests[0]();
});

afterEach(() => {
  window.Ajax = ajax;
  theTabs.onShow = tabsOnShow;
  delete window.__rssPlugin;
  delete window.__importBBCode;
  jest.clearAllTimers();
  jest.useRealTimers();
  jest.restoreAllMocks();
});

function expectInitialisedWithRSSPanel() {
  expect(theWebUI.categoryList.configured).toBe(true);
  expect(theWebUI.getTable("trt").create).toHaveBeenCalledTimes(1);
  expect(theWebUI.getTable("trt").create).toHaveBeenCalledWith(
    document.getElementById("List"),
    expect.arrayContaining([expect.objectContaining({ id: "name", width: 321 })]),
    "trt",
  );
  expect(theWebUI.update).toHaveBeenCalledTimes(1);
  expect(document.querySelector("#CatList > category-panel#prss > panel-label#prss_all")).not.toBeNull();
  expect(catListSyncs.length).toBeGreaterThan(0);
  expect(catListSyncs.every((s) => s.configured)).toBe(true);
  expect(catListSyncs[catListSyncs.length - 1].prss).toEqual(["prss_all"]);
}

test("settings answering after the plugins configure the category list and show the rss panel", () => {
  expect(settingsRequests).toHaveLength(1);
  settingsRequests[0].succeed();
  expectInitialisedWithRSSPanel();
  expect(theWebUI.error).not.toHaveBeenCalled();
});

test("settings answering on the retry configure the category list and show the rss panel", () => {
  settingsRequests[0].fail();
  jest.advanceTimersByTime(1000);
  expect(settingsRequests).toHaveLength(2);
  settingsRequests[1].succeed();
  expectInitialisedWithRSSPanel();
  expect(theWebUI.error).not.toHaveBeenCalled();
});

test("showing the log tab after startup syncs the rss panel", () => {
  settingsRequests[0].succeed();
  const before = catListSyncs.length;
  theTabs.show("lcont");
  expect(catListSyncs.length).toBe(before + 1);
  expect(catListSyncs[before]).toEqual({ configured: true, prss: ["prss_all"] });
});

describe("RSS details during startup", () => {
  let scripts;
  const settle = () => jest.advanceTimersByTimeAsync(0);
  const logEntries = () => $("#lcont > span").toArray()
    .map(entry => entry.textContent.replace(/^\[[^\]]*\] /, ""));

  beforeEach(() => {
    $("#lcont").empty();
    scripts = [];
    window.Sanitize = undefined;
    jest.spyOn(document.head, "appendChild").mockImplementation(script => {
      scripts.push(script);
      return script;
    });
    theWebUI.rssItems = { a: { rssFirst: "feed" }, b: { rssFirst: "feed" } };
  });

  function select(id) {
    theWebUI.switchLayout(true, id);
    return new rTorrentStub(theWebUI.request.mock.lastCall[0]);
  }

  async function load(index) {
    const script = scripts[index];
    window.eval(readFileSync("../" + script.getAttribute("src"), "utf-8"));
    script.dispatchEvent(new Event("load"));
    await settle();
  }

  it.each([0, 1])("holds the reply until both scripts have run (%i already loaded)", async loaded => {
    resolveBBCode(bbcode);
    expect(scripts).toHaveLength(0);
    theWebUI.show();
    expect(scripts).toHaveLength(0);
    await settle();
    if (loaded) await load(0);
    const stub = select("a");
    expect(stub.getResponse("[b]entry[/b]<img src=x>")).toBe(false);
    await settle();
    expect($("#rsslayout").text()).toBe("");
    if (!loaded) await load(0);
    expect($("#rsslayout").text()).toBe("");
    await load(1);
    expect($("#rsslayout div").html()).toBe("<b>entry</b>");
    expect($("#rsslayout img")).toHaveLength(0);
    expect(scripts).toHaveLength(2);
  });

  it("keeps the latest selection when BBCode and the previous request finish late", async () => {
    theWebUI.loadDeferredScripts();
    await load(0);
    await load(1);
    const previous = select("a");
    select("b").getResponse("[b]latest[/b]");
    expect(window.__importBBCode).toHaveBeenCalledTimes(1);
    expect($("#rsslayout").text()).toBe("");
    resolveBBCode(bbcode);
    await settle();
    previous.getResponse("old");
    await settle();
    expect($("#rsslayout div").html()).toBe("<b>latest</b>");
    select("a");
    expect($("#rsslayout").text()).toBe("");
  });

  it.each([true, false])("drops a pending reply if the selection is cleared or hidden (RSS visible %s)", async visible => {
    resolveBBCode(bbcode);
    await settle();
    select("a").getResponse("old");
    theWebUI.switchLayout(visible);
    await load(0);
    await load(1);
    expect($("#rsslayout").text()).toBe("");
  });

  it("logs render errors without feed data and only marks the current selection", async () => {
    resolveBBCode({ ...bbcode, mapBBCodeToHTML(text) { throw new Error(text); } });
    theWebUI.loadDeferredScripts();
    await load(0);
    await load(1);
    select("a").getResponse("first");
    const current = select("b");
    await settle();
    expect($("#rsslayout").text()).toBe("");
    const message = theUILang.Error + " (renderRSSDetails)";
    expect(logEntries()).toEqual([message]);
    current.getResponse("second");
    await settle();
    expect($("#rsslayout").text()).toBe(theUILang.Error);
    expect(logEntries()).toEqual([message + " ×2"]);
  });

  it.each([
    ["library", "./js/sanitize.js"],
    ["missing constructor", "./js/sanitize.js"],
    ["config", "./js/sanitize.config.js"],
    ["missing config", "./js/sanitize.config.js"],
    ["BBCode", "rss/bbcode.js"],
  ])(
    "logs the failed script and lets the next selection retry when %s fails", async (failed, src) => {
      theWebUI.show();
      if (failed !== "BBCode") resolveBBCode(bbcode);
      await settle();
      select("a").getResponse("<b>entry</b>");
      if (failed === "BBCode") rejectBBCode(new Error("https://private.example/token"));
      if (failed === "library" || failed === "missing constructor") {
        if (failed === "library") scripts[0].dispatchEvent(new Event("error"));
        else scripts[0].dispatchEvent(new Event("load"));
        await settle();
        expect(scripts).toHaveLength(1);
      } else {
        await load(0);
        if (failed === "config") scripts[1].dispatchEvent(new Event("error"));
        else if (failed === "missing config") scripts[1].dispatchEvent(new Event("load"));
        else await load(1);
        await settle();
      }
      expect($("#rsslayout").text()).toBe(theUILang.rssStatusError);
      expect($("#rsslayout").children()).toHaveLength(0);
      const message = theUILang.Error + " (" + src + ")";
      expect(logEntries()).toEqual([message]);

      const next = scripts.length;
      // A graph waiting for Flot can keep calling the loader in the background.
      theWebUI.loadDeferredScripts();
      await settle();
      expect(scripts).toHaveLength(next);
      select("a").getResponse("[b]retry[/b]");
      if (failed === "BBCode") {
        const imports = window.__importBBCode.mock.calls;
        expect(imports).toHaveLength(2);
        expect(imports[1][0]).not.toBe(imports[0][0]);
        resolveBBCode(bbcode);
        await settle();
      } else {
        expect(scripts).toHaveLength(next + 1);
        await load(next);
        await load(next + 1);
      }
      expect($("#rsslayout div").html()).toBe("<b>retry</b>");
      expect(logEntries()).toEqual([message]);
    }
  );

  it("logs each failed preload before any RSS selection", async () => {
    theWebUI.show();
    rejectBBCode(new Error("https://private.example/token"));
    await settle();
    scripts[0].dispatchEvent(new Event("error"));
    await settle();
    expect(logEntries()).toEqual([
      theUILang.Error + " (rss/bbcode.js)",
      theUILang.Error + " (./js/sanitize.js)",
    ]);
    expect($("#rsslayout").text()).toBe("");
  });
});
