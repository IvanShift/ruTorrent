const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { startupDocument } = require('./startup-document');
const root = path.resolve(__dirname, '../..');

function loadContext(version) {
    const appended = [];
    const context = {
        ruTorrentAssetVersion: version,
        theWebUI: {version: '5.3.15'},
        Date: {now: () => 123456789},
        navigator: {language: 'en'},
        document: {
            cookie: '', documentElement: {setAttribute() {}},
            createElement: () => ({}), head: {appendChild: element => appended.push(element)},
        },
    };
    vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(root, 'lang/langs.js'), 'utf8'), context);
    const plugins = fs.readFileSync(path.join(root, 'js/plugins.js'), 'utf8');
    vm.runInContext(plugins.slice(0, plugins.indexOf('function injectScript')), context);
    return {context, appended};
}

test('language and injected plugin URLs use the same deployment key, independent of display version', () => {
    for (const version of ['abcdef0123456789', '0123456789abcdef']) {
        const {context, appended} = loadContext(version);
        context.loadUILang();
        expect(appended[0].src).toBe(`./lang/en.js?v=${version}`);
        expect(context.cacheBust('plugins/example/init.js')).toBe(`plugins/example/init.js?v=${version}`);
        expect(context.cacheBust('plugins/example/style.css?theme=dark')).toBe(`plugins/example/style.css?theme=dark&v=${version}`);
    }
});

test('unstamped checkouts share one fresh language/plugin fallback key per page', () => {
    const {context, appended} = loadContext('development');
    context.loadUILang();
    expect(appended[0].src).toBe('./lang/en.js?v=123456789');
    expect(context.cacheBust('plugins/example/init.js')).toBe('plugins/example/init.js?v=123456789');
});

function loadWebUI() {
    const {context, appended} = loadContext('abcdef0123456789');
    const imported = [];
    let ready;
    Object.assign(context, {
        window: context, location: {href: 'https://example.invalid/rutorrent/'},
        theUILang: {}, theFormatter: {}, dxSTable: class {}, rSpeedGraph: class {}, Timer: class {},
        TYPE_STRING: 1, TYPE_NUMBER: 2, TYPE_PROGRESS: 3, TYPE_PEERS: 4, TYPE_SEEDS: 5, ALIGN_RIGHT: 6,
        makeContent() {}, theContextMenu: {init() {}}, theTabs: {init() {}},
        $: () => ({ready: fn => { ready = fn; }}),
        importModule: url => {
            imported.push(url);
            return Promise.resolve({BackgroundTask: function () {}});
        },
    });
    const source = fs.readFileSync(path.join(root, 'js/webui.js'), 'utf8');
    vm.runInContext(source.replace(/\bimport\(/g, 'importModule('), context);
    context.theStatusTip.init = () => {};
    context.createCategoryList = () => ({});
    return {context, webUI: context.theWebUI, ready, imported, appended};
}

test('the WebUI imports its modules with the deployment key', async () => {
    const {webUI, ready, imported} = loadWebUI();
    await new Promise(resolve => {
        webUI.init = resolve;
        ready();
    });
    expect(imported).toEqual([
        './backgroundtask.js?v=abcdef0123456789',
        './category-list.js?v=abcdef0123456789',
    ]);
});

test('deferred sanitizer scripts load in order once with the deployment key', async () => {
    const {context, webUI, appended} = loadWebUI();
    const pending = webUI.loadDeferredScripts();
    expect(webUI.loadDeferredScripts()).toBe(pending);
    expect(appended).toHaveLength(1);
    context.Sanitize = function () {};
    appended[0].onload();
    await Promise.resolve();
    expect(appended.map(({src, async}) => ({src, async}))).toEqual([
        {src: './js/sanitize.js?v=abcdef0123456789', async: false},
        {src: './js/sanitize.config.js?v=abcdef0123456789', async: false},
    ]);
    context.Sanitize.Config = {RESTRICTED: {elements: []}};
    appended[1].onload();
    await expect(pending).resolves.toBe(context.Sanitize);
    expect(webUI.loadDeferredScripts()).toBe(pending);
    expect(appended).toHaveLength(2);
});

test('startup scripts and styles share the deployment marker', () => {
    const head = startupDocument().head;
    expect(head.textContent).toContain('var ruTorrentAssetVersion = "development";');
    const assets = [...head.querySelectorAll('script[src], link[rel="stylesheet"]')];
    expect(assets.length).toBeGreaterThan(0);
    for (const asset of assets) {
        expect(asset.getAttribute('src') || asset.getAttribute('href')).toMatch(/\?v=development$/);
    }
});

test('the startup module preloads each keyed import and its panel dependency', () => {
    const head = startupDocument().head;
    const module = head.querySelector('script[type="module"]').textContent;
    const imports = [...module.matchAll(/\bfrom\s+["']([^"']+)["']/g)].map(match => match[1]);
    expect(imports).toEqual(['./js/backgroundtask.js?v=development', './js/category-list.js?v=development']);
    const preloads = [...head.querySelectorAll('link[rel="modulepreload"]')].map(link => link.getAttribute('href'));
    expect(preloads.sort()).toEqual([...imports, './js/panel.js?v=development'].sort());
});

test('the static panel dependency resolves to the keyed panel module below a URL prefix', () => {
    const index = startupDocument();
    const map = index.querySelector('script[type="importmap"]');
    expect(map).not.toBeNull();
    if (!map) return;
    const imports = JSON.parse(map.textContent).imports;
    const base = 'https://example.invalid/rutorrent/';
    const panelSpecifier = new URL('./panel.js', `${base}js/category-list.js?v=development`).href;
    const entry = Object.entries(imports).find(([specifier]) => new URL(specifier, base).href === panelSpecifier);
    expect(entry).toBeDefined();
    expect(new URL(entry[1], base).href).toBe(`${base}js/panel.js?v=development`);
});

test('RSS module and custom-element stylesheet use the same deployment key', async () => {
    const {context} = loadContext('abcdef0123456789');
    const imports = [], styles = [];
    Object.assign(context, {
        plugin: {path: 'plugins/rss/', loadMainCSS() {}, loadLang() {}},
        importModule: url => { imports.push(url); return Promise.resolve({}); },
        injectCustomElementCSS: (tag, url) => styles.push([tag, url]),
        injectCustomElementAttribute() {},
    });
    const source = fs.readFileSync(path.join(root, 'plugins/rss/init.js'), 'utf8');
    vm.runInContext(source.slice(0, source.indexOf('if(plugin.canChangeOptions())')).replace(/\bimport\(/g, 'importModule('), context);
    await Promise.resolve();
    expect(imports).toEqual(['./plugins/rss/bbcode.js?v=abcdef0123456789']);
    expect(styles).toEqual([['panel-label', 'plugins/rss/panel-label.css?v=abcdef0123456789']]);
});
