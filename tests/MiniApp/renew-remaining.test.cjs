const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* The renew sheet (flow-services.js) says what is left on the service before the renewal is paid. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-services.js');
const source = readFileSync(sourcePath, 'utf8');

function boot() {
  const stub = (name) => (p) => '[' + name + ':' + Object.entries(p || {}).filter(([k]) => !k.startsWith('_')).map(([k, v]) => k + '=' + v).join(',') + ']';
  const C = new Proxy({}, { get: (_, name) => stub(String(name)) });
  const noop = () => '';
  const JK = {
    C, ui: new Proxy({}, { get: () => noop }),
    fmt: { n: String, toman: (v) => v + ' تومان', id: String, gb: (v) => v + ' گیگ', text: String, users: String, d: String },
    esc: String, btn: (label) => '<btn>' + label + '</btn>', go_: () => '', act_: () => '', on() {}, route() {}, after() {},
    svc: { leftGb: (s) => (s.limitGb ? Math.max(0, s.limitGb - (s.usedGb || 0)) : null), state: () => 'Active', when: () => '' },
    api: async () => ({}), sheet: {}, me: {},
  };
  const context = { window: { JK }, document: { addEventListener() {}, getElementById: () => null, querySelector: () => null } };
  vm.runInNewContext(source, context, { filename: sourcePath });
  return JK.svcx;
}

test('the renew sheet shows the volume and time left before the renewal', () => {
  const K = boot();
  const order = { payInBot: true, amount: 100000, plan: { gb: 50, days: 30 }, server: { name: 'x' } };
  const html = K.renewSheet({ id: 1, label: 'a', limitGb: 50, usedGb: 12, left: '18 روز' }, order);
  assert.match(html, /پیش از تمدید/);
  assert.match(html, /38 گیگ و 18 روز مانده/);
});

test('a service waiting for its first connection says it has not started', () => {
  const K = boot();
  const html = K.renewSheet({ id: 1, label: 'a', held: true }, { payInBot: true, amount: 1, plan: {}, server: {} });
  assert.match(html, /هنوز شروع نشده/);
});

test('an expired, used-up service says it is finished', () => {
  const K = boot();
  const html = K.renewSheet({ id: 1, label: 'a', limitGb: 10, usedGb: 10 }, { payInBot: true, amount: 1, plan: {}, server: {} });
  assert.match(html, /تمام شده/);
});
