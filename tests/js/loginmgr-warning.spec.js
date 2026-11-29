import { readFileSync } from "fs";
import { runInNewContext } from "vm";

window.$ = require("jquery");

function renderAccount(enabled, locale = "en") {
  document.body.innerHTML = "";
  window.theWebUI = {
    theAccounts: {
      YggTorrent: { enabled, configurationRequired: true, login: "", password: "", auto: 0 },
    },
  };
  window.theUILang = { Enabled: "Enabled" };
  runInNewContext(readFileSync(`../plugins/loginmgr/lang/${locale}.js`, "utf8"), {
    theUILang, thePlugins: { get: () => ({ langLoaded() {} }) },
  });
  window.linked = jest.fn();
  const attachPageToOptions = jest.fn();
  window.plugin = { loadLang() {}, canChangeOptions() { return false; }, attachPageToOptions };
  const script = document.createElement("script");
  script.textContent = readFileSync("../plugins/loginmgr/init.js", "utf8");
  document.body.appendChild(script);
  window.plugin.onLangLoaded();
  return attachPageToOptions.mock.calls[0][0];
}

test("Ygg origin warning follows the Enabled checkbox", () => {
  const disabledPage = renderAccount(0);
  const warning = disabledPage.querySelector(".alert-warning");
  expect(warning.style.display).toBe("none");
  $(disabledPage).find("#YggTorrent_lmenabled").prop("checked", true).trigger("change");
  expect(warning.style.display).not.toBe("none");
  $(disabledPage).find("#YggTorrent_lmenabled").prop("checked", false).trigger("change");
  expect(warning.style.display).toBe("none");
  const enabledPage = renderAccount(1);
  expect(enabledPage.querySelector(".alert-warning").textContent).toBe(theUILang.accOriginRequired);
  expect(enabledPage.querySelector(".alert-warning").style.display).not.toBe("none");
});

test("German account settings show the translated warning and clear-password label", () => {
  const page = renderAccount(1, "de");
  const warning = page.querySelector(".alert-warning").textContent;
  expect(warning).toContain("Setzen Sie $yggTorrentOrigin");
  expect(warning).toContain("conf/users/<user>/plugins/loginmgr/conf.php");
  expect(page.querySelector('label[for="YggTorrent_lmclear_password"]').textContent)
    .toBe("Gespeichertes Passwort löschen");
});
