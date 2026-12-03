import { readFileSync } from "fs";

window.$ = require("jquery");

// The suppression controls of the retrackers settings page: init.php emits
// theWebUI.retrackers, the page shows it, and action.php receives the form.

function loadScript(source) {
  const script = document.createElement("script");
  script.textContent = source;
  document.body.appendChild(script);
}

function initRetrackers() {
  const plugin = new rPlugin("retrackers", 5.1, "test", "test", 0, "");
  plugin.loadMainCSS = jest.fn();
  plugin.loadLang = jest.fn();
  plugin.attachPageToOptions = (page) => document.body.appendChild(page);
  window.retrackersUnderTest = plugin;
  loadScript("(function () { var plugin = window.retrackersUnderTest;\n" +
    readFileSync("../plugins/retrackers/init.js", "utf-8") + "\n})();");
  loadScript(readFileSync("../plugins/retrackers/lang/en.js", "utf-8"));
  plugin.enabled = true;
  return plugin;
}

function sentForm() {
  const stub = new rTorrentStub();
  stub.setretrackers();
  return stub.content;
}

describe("retrackers suppression settings", () => {
  beforeEach(() => {
    document.body.innerHTML = "";
    window.theUILang = {};
    window.noty = jest.fn();
    window.$type = (obj) => (obj == undefined) ? false : (obj.constructor == Array) ? "array" : typeof obj;
    window.$$ = (id) => document.getElementById(id);
    window.theWebUI = { addAndShowSettings() {}, setSettings() {} };
    window.rTorrentStub = function () {};
    loadScript(readFileSync("../js/plugins.js", "utf-8"));
    initRetrackers();
    theWebUI.retrackers = { list: [], todelete: ["drop.invalid"], suppress: 1,
      tosuppress: ["Fixture.invalid", "a+b"], dontAddPrivate: 1, addToBegin: 0 };
    theWebUI.addAndShowSettings();
  });

  it("states under the toggle when new torrents are not suppressed", () => {
    const hint = $("#suppress_trackers").parent().next().children("small").text();
    expect(hint).toBe(theUILang.retrackersSuppressRestart);
    expect(hint).toMatch(/^After an rTorrent restart, /);
  });

  it("shows the stored toggle and patterns as an unchanged form", () => {
    expect($("#suppress_trackers").prop("checked")).toBe(true);
    expect($("#sretrackers").val()).toBe("Fixture.invalid\na+b");
    expect($("#dretrackers").val()).toBe("drop.invalid");
    expect(theWebUI.retrackersWasChanged()).toBe(false);
    expect(sentForm()).toBe("dont_private=1&add_begin=0&suppress=1&tracker=&todelete=drop.invalid" +
      "&tosuppress=Fixture.invalid&tosuppress=a%2Bb");
  });

  it("sends trimmed literal patterns and notices each edited control", () => {
    $("#sretrackers").val(" Fixture.invalid \n\n$tag\n");
    expect(theWebUI.retrackersWasChanged()).toBe(true);
    expect(sentForm()).toContain("&tosuppress=Fixture.invalid&tosuppress=%24tag");

    $("#sretrackers").val("Fixture.invalid\na+b");
    $("#suppress_trackers").prop("checked", false);
    expect(theWebUI.retrackersWasChanged()).toBe(true);
    expect(sentForm()).toContain("&suppress=0&");

    $("#suppress_trackers").prop("checked", true);
    $("#dretrackers").val("");
    expect(theWebUI.retrackersWasChanged()).toBe(true);
    expect(sentForm()).not.toContain("todelete=");
  });

  it("labels the controls in the loaded language", () => {
    expect($("label[for=suppress_trackers]").text()).toBe("Do not announce to matching trackers");
    expect($("label[for=sretrackers]").text()).toBe("Tracker URL patterns to suppress");
  });
});
