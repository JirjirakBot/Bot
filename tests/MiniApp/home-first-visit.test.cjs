const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/*
 * home-03 «اولین بار»: a customer with no service yet. It used to be a page of its own with no tab bar and no
 * shortcuts.
 */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-home.js');
const source = readFileSync(sourcePath, 'utf8');

function bootHome(me) {
  const routes = new Map();
  const mark = (name) => (p = {}) => `[${name}${p.Kind ? ':' + p.Kind : ''}]`;
  const JK = {
    C: new Proxy({}, { get: (_, name) => mark(String(name)) }),
    ui: {
      header: () => '[header]', page: (top, body, foot) => top + body + (foot || ''), tabs: (on) => `[tabs:${on}]`,
      actions: (...b) => '[actions]' + b.join(''), ring: () => '', skel: () => '[skel]',
    },
    fmt: { n: String, gb: String, id: String, text: String, sep: ' · ', d: String, tile: String, users: String, num: Number },
    esc: String,
    btn: (label) => `[btn:${label}]`,
    go_: () => '',
    route: (name, handler) => routes.set(name, handler),
    routes: {},
    after() {},
    loadMe: () => Promise.resolve(me),
  };
  vm.runInNewContext(source, {
    window: { JK }, document: { addEventListener() {} },
    setInterval: () => 0, clearInterval() {},
  }, { filename: sourcePath });

  return routes.get('home')();
}

test('a newcomer to a VPN-only shop keeps the pitch and also gets the tab bar', async () => {
  const html = await bootHome({ name: 'Ali', services: [], storeMode: null });
  assert.ok(html.includes('[tabs:Home]'));
  assert.ok(html.includes('[OnboardingHero]'));
  assert.ok(html.includes('[ActionCircle:Buy]'));
});
