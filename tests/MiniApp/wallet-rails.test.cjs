const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* «شارژ کیف پول» (flow-wallet.js): with several rails the customer picks one — the bot-only ones marked «پرداخت در
 * ربات» — and `topup` is asked for exactly that rail; with one rail (or «پرداخت در ربات») it goes straight on. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-wallet.js');
const source = readFileSync(sourcePath, 'utf8');

function boot(answers) {
  const actions = new Map();
  const calls = [];
  const sheets = [];
  const errors = [];
  const stub = (name) => (p) => '[' + name + ':' + Object.entries(p || {}).filter(([k]) => !k.startsWith('_')).map(([k, v]) => k + '=' + v).join(',') + ']';
  const C = new Proxy({}, { get: (_, name) => stub(String(name)) });
  const wc = new Proxy({
    onSeg: {}, isBusy: () => false, setErrLine: (id, text) => errors.push(text), errText: (e) => (e && e.error) || '',
    text: String, esc: String, sep: ' · ', chips: () => '', amount: () => '', errLine: () => '', art: () => '',
    chipAct() {}, aset() {}, mount() {},
  }, { get: (t, k) => (k in t ? t[k] : () => '') });
  const JK = {
    C, wc,
    ui: { header: (t) => t, page: (h, b, a) => h + b + (a || ''), tabs: () => '', skel: () => '', actions: (...b) => b.join('') },
    fmt: { n: String, toman: (v) => v + ' تومان', big: String, num: Number, id: String, text: String, d: String },
    esc: String,
    btn: (label, act) => '<btn ' + (act && (act.act || act.go)) + '>' + label + '</btn>',
    go_: (n) => 'go=' + n,
    act_: (n, d) => 'act=' + n + (d ? JSON.stringify(d) : ''),
    route() {}, on: (name, handler) => actions.set(name, handler),
    after() {}, current: () => 'entry', replace() {}, go() {}, root() {}, back() {}, refresh() {}, shared() {}, toast() {}, fail() {},
    openLink: (u) => calls.push(['openLink', u]), openBot: (p) => calls.push(['openBot', p]),
    busy: () => () => {},
    sheet: { open: (html) => sheets.push(html), update: (html) => sheets.push(html), close() {}, isOpen: () => true },
    me: { wallet: 0 },
    api: async (name, body) => {
      calls.push([name, body]);
      const a = answers[name];
      if (a instanceof Error) throw a;
      return typeof a === 'function' ? a(body) : a;
    },
  };
  vm.runInNewContext(source, { window: { JK }, document: { addEventListener() {}, getElementById: () => null } }, { filename: sourcePath });
  const el = (attrs) => ({ getAttribute: (k) => (attrs || {})[k] });
  return { actions, calls, sheets, errors, el };
}

const both = { ok: true, payInBot: false, amount: 200000, rails: [
  { rail: 'card', label: '💳 کارت‌به‌کارت', inApp: true },
  { rail: 'stars', label: '⭐ استارز تلگرام', inApp: false },
] };

test('several rails: the customer is shown them all, the bot-only one marked for the bot', async () => {
  const b = boot({ topupRails: both });
  await b.actions.get('topup-pay')(b.el());
  const sheet = b.sheets.at(-1);
  for (const needle of ['روش پرداخت', 'Title=💳 کارت‌به‌کارت', 'Title=⭐ استارز تلگرام', 'پرداخت در ربات']) assert.ok(sheet.includes(needle), needle);
  assert.ok(!b.calls.some(([n]) => n === 'topup'), 'nothing is created before a rail is picked');
});

test('the picked rail is the one asked for, and a bot-only rail hands over to the bot', async () => {
  const b = boot({ topupRails: both, topup: { handoff: true, payload: 'topup_200000', amount: 200000, message: 'پرداخت با استارز تلگرام داخل ربات انجام می‌شود.' } });
  await b.actions.get('topup-pay')(b.el());
  await b.actions.get('topup-rail')(b.el({ 'data-rail': 'stars' }));
  assert.equal(JSON.stringify(b.calls.find(([n]) => n === 'topup')), JSON.stringify(['topup', { amount: 200000, rail: 'stars' }]));
  assert.ok(b.sheets.at(-1).includes('پرداخت از داخل ربات'));
});

test('one rail, or «پرداخت در ربات», goes straight on as before', async () => {
  for (const answer of [{ ok: true, payInBot: false, rails: [both.rails[0]] }, { ok: true, payInBot: true, rails: [] }]) {
    const b = boot({ topupRails: answer, topup: { redirect: true, payload: 'topup_200000' } });
    await b.actions.get('topup-pay')(b.el());
    assert.equal(JSON.stringify(b.calls.find(([n]) => n === 'topup')), JSON.stringify(['topup', { amount: 200000 }]));
  }
});

test('no rail takes the amount: the reason is said under the field, nothing is created', async () => {
  const b = boot({ topupRails: { ok: true, payInBot: false, rails: [], error: 'این مبلغ با هیچ‌کدام از روش‌های پرداخت فروشگاه مجاز نیست.' } });
  await b.actions.get('topup-pay')(b.el());
  assert.ok(b.errors.at(-1).includes('مجاز نیست'));
  assert.ok(!b.calls.some(([n]) => n === 'topup'));
});
