const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* «ترتیب و رنگ سرورها» (flow-account.js): a reseller bot's admin moves servers and picks a colour for each, and
 * `menuPanelsSave` is sent exactly that arrangement — the order as ids, and a style per server. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-account.js');
const source = readFileSync(sourcePath, 'utf8');

function boot(answers) {
  const actions = new Map();
  const routes = new Map();
  const calls = [];
  const sheets = [];
  const stub = (name) => (p) => '[' + name + ':' + Object.entries(p || {}).filter(([k]) => !k.startsWith('_')).map(([k, v]) => k + '=' + v).join(',') + ']';
  const C = new Proxy({}, { get: (_, name) => stub(String(name)) });
  const els = { 'mp-list': { innerHTML: '' }, 'mp-bottom': { innerHTML: '' } };
  const JK = {
    C,
    ui: { header: (t) => t, page: (h, b, a) => h + b + (a || ''), tabs: () => '', skel: () => '', actions: (...b) => b.join('') },
    fmt: { n: String, toman: (v) => v + ' تومان', big: String, num: Number, id: String, text: String, d: String, sep: ' · ' },
    esc: String,
    btn: (label, act, opt) => '<btn ' + (act && (act.act || act.go)) + (opt && opt.disabled ? ' disabled' : '') + '>' + label + '</btn>',
    go_: (n) => 'go=' + n,
    act_: (n, d) => 'act=' + n + (d ? JSON.stringify(d) : ''),
    route: (name, fn) => routes.set(name, fn), on: (name, handler) => actions.set(name, handler),
    after() {}, replace() {}, go() {}, root() {}, back() {}, shared() {}, toast() {}, fail: (e) => calls.push(['fail', e]),
    decorate() {}, busy: () => () => {}, haptic() {}, screens: { error: () => 'error-screen' },
    sheet: { open: (html) => sheets.push(html), update: (html) => sheets.push(html), close() {}, isOpen: () => true },
    me: { isAdmin: true },
    api: async (name, body) => {
      calls.push([name, body]);
      const a = answers[name];
      if (a instanceof Error) throw a;
      return typeof a === 'function' ? a(body) : a;
    },
  };
  vm.runInNewContext(source, { window: { JK }, document: { addEventListener() {}, getElementById: (id) => els[id] || null }, console }, { filename: sourcePath });
  const el = (attrs) => ({ getAttribute: (k) => (attrs || {})[k] });
  return { actions, routes, calls, sheets, els, el, JK };
}

const three = { panels: [{ id: 1, name: 'آلمان', style: 'default' }, { id: 2, name: 'هلند', style: 'danger' }, { id: 3, name: 'ترکیه', style: 'none' }], styleLabels: {} };

test('panelOps.move swaps a server with its neighbour and refuses at either end', () => {
  const b = boot({});
  const { move } = b.JK.test.panelOps;
  assert.deepEqual(move([1, 2, 3], 2, 'up'), [2, 1, 3]);
  assert.deepEqual(move([1, 2, 3], 2, 'down'), [1, 3, 2]);
  assert.equal(move([1, 2, 3], 1, 'up'), null);
  assert.equal(move([1, 2, 3], 3, 'down'), null);
  assert.equal(move([1, 2, 3], 9, 'up'), null);
});

test('the page lists every server with its colour name, and a forbidden answer shows the lock page', async () => {
  const b = boot({ menuPanels: three });
  const html = await b.routes.get('menu-panels')();
  for (const needle of ['Title=آلمان', 'Title=هلند', 'Subtitle=مثل فروشگاه', 'Subtitle=قرمز', 'Subtitle=بدون رنگ']) assert.ok(html.includes(needle), needle);

  const denied = Object.assign(new Error('x'), { status: 403 });
  const b2 = boot({ menuPanels: denied });
  const locked = await b2.routes.get('menu-panels')();
  assert.ok(locked.includes('دسترسی مدیر لازم است'));
});

test('moving and colouring a server, then saving, sends the arrangement as ids and styles', async () => {
  const b = boot({ menuPanels: three, menuPanelsSave: (body) => ({ panels: body.order.map((id) => ({ id, name: 'n' + id, style: body.styles[id] })) }) });
  await b.routes.get('menu-panels')();

  b.actions.get('mp-open')(b.el({ 'data-id': '2' }));
  b.actions.get('mp-move')(b.el({ 'data-dir': 'up' }));
  b.actions.get('mp-color')(b.el({ 'data-c': 'success' }));
  assert.ok(b.sheets.at(-1).includes('Title=هلند'), 'the sheet is redrawn for the selected server');

  await b.actions.get('mp-save')(b.el());
  const save = b.calls.find(([n]) => n === 'menuPanelsSave');
  // JSON, because these objects were made inside the script's own realm.
  assert.equal(JSON.stringify(save[1].order), JSON.stringify([2, 1, 3]));
  assert.equal(JSON.stringify(save[1].styles), JSON.stringify({ 1: 'default', 2: 'success', 3: 'none' }));
  assert.ok(b.els['mp-bottom'].innerHTML.includes('ذخیره شده'), 'the button reads saved afterwards');
});

test('«بدون رنگ» is a choice of its own and toggles back to the shop colour', async () => {
  const b = boot({ menuPanels: three, menuPanelsSave: (body) => ({ panels: [] }) });
  await b.routes.get('menu-panels')();
  b.actions.get('mp-open')(b.el({ 'data-id': '1' }));
  b.actions.get('mp-color')(b.el({ 'data-c': 'none' }));
  await b.actions.get('mp-save')(b.el());
  assert.equal(b.calls.find(([n]) => n === 'menuPanelsSave')[1].styles[1], 'none');
});

test('a moving button that cannot move does nothing and marks nothing as changed', async () => {
  const b = boot({ menuPanels: three, menuPanelsSave: () => ({ panels: [] }) });
  await b.routes.get('menu-panels')();
  b.actions.get('mp-open')(b.el({ 'data-id': '1' }));
  b.actions.get('mp-move')(b.el({ 'data-dir': 'up' }));   // already first
  await b.actions.get('mp-save')(b.el());
  assert.equal(JSON.stringify(b.calls.find(([n]) => n === 'menuPanelsSave')[1].order), JSON.stringify([1, 2, 3]));
});
