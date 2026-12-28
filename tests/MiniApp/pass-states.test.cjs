const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* The pass of a service (JK.svc.pass) and the sky over it, in every state the server can send. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-home.js');
const source = readFileSync(sourcePath, 'utf8');
const num = (s) => { const d = String(s == null ? '' : s).replace(/[۰-۹]/g, (c) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(c)).replace(/[^\d]/g, ''); return d === '' ? null : +d; };
const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);

const JK = {
  C: new Proxy({}, { get: () => () => '' }),
  ui: { icon: (n) => `<svg data-i="${n}"></svg>`, header: () => '', page: () => '', tabs: () => '', skel: () => '' },
  fmt: { n: String, gb: (g) => (g < 1 ? Math.round(g * 1000) + ' مگ' : g + ' گیگ'), id: String, text: String, sep: ' · ', d: String, tile: String, users: (n) => n + ' کاربر', num },
  esc: (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;'), btn: () => '', go_: () => '', route() {}, routes: {}, after() {},
};
vm.runInNewContext(source, { window: { JK }, document: { addEventListener() {} }, setInterval: () => 0, clearInterval() {} }, { filename: sourcePath });
const svc = JK.svc;
const s = (o) => ({ id: 1, label: 'آلمان', status: 'active', expires: day(18), left: '۱۸ روز', usedGb: 12, limitGb: 50, devices: 2, held: false, ...o });
const words = (o, opts) => svc.pass(s(o), opts).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ');

test('every state has a sky of its own; none is left without one', () => {
  const tones = [s({}), s({ expires: day(2), left: '۲ روز' }), s({ status: 'expired', expires: day(-3), left: null }), s({ held: true }), s({ status: 'disabled' })].map((x) => svc.sky(x).tone);
  assert.deepEqual(tones, ['day', 'dusk', 'night', 'dawn', 'mist']);
  for (const x of [s({ status: 'limited' }), s({ vanished: true }), s({ status: 'whatever', expires: null, left: null, limitGb: null })]) assert.ok(svc.sky(x) && svc.sky(x).tone);
});

test('the clock never says «۰ ساعت» while minutes are left', () => {
  assert.match(words({ expires: day(0), left: 'کمتر از یک ساعت' }), /کمتر از یک ساعت مانده/);
  assert.match(words({ expires: day(0), left: '۵ ساعت' }), /۵ ساعت مانده/);
  assert.match(words({ expires: null, left: null }), /بدون تاریخ پایان/);
});

test('a service that is over says why', () => {
  assert.match(words({ status: 'limited' }), /تمام شد حجم این سرویس تمام شده/);
  assert.match(words({ status: 'expired', left: null }), /تمام شد اعتبار این سرویس تمام شده/);
  const gone = words({ vanished: true });
  assert.match(gone, /پیدا نشد/); assert.doesNotMatch(gone, /تمام شد/);
});

test('the figure and its unit are cut apart, a word stands alone, and the bar stays inside its track', () => {
  const html = svc.pass(s({}));
  assert.match(html, /<b>38<\/b><span>گیگ<\/span>/);
  assert.match(svc.pass(s({ fairUse: true, limitGb: null })), /<b class="w">نامحدود<\/b>/);
  const width = (o) => +svc.pass(s(o)).match(/<i style="width:([\d.]+)%/)[1];
  assert.equal(width({ usedGb: 60 }), 3, 'used past the limit still shows a sliver, never a negative width');
  assert.equal(width({ usedGb: 0 }), 100);
});

test('a name from the panel is text, and the page of the service has no gear to itself', () => {
  const html = svc.pass(s({ label: '<img src=x onerror=1>' }), { more: false });
  assert.doesNotMatch(html, /<img/); assert.doesNotMatch(html, /data-l="More"/);
  assert.match(svc.pass(s({})), /data-l="More"[^>]*aria-label/);
});
