const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* The sky a page opens on (flow-0sky.js): what stands in it, what stays on the page, the colours it is made of. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-0sky.js');
const source = readFileSync(sourcePath, 'utf8');

function boot({ dark = false } = {}) {
  const bar = [];
  const JK = {
    ui: {}, art: '/a/', tg: { setHeaderColor: (c) => bar.push(c) },
    C: { Note: (p) => `<div class="c-Note">${p.Title}</div>`, ListItem: () => '<div class="c-ListItem"></div>' },
  };
  const document = { documentElement: { getAttribute: () => (dark ? 'dark' : 'light') } };
  vm.runInNewContext(source, { window: { JK }, document, getComputedStyle: () => ({ getPropertyValue: () => ' #f3f4fb' }) }, { filename: sourcePath });
  return { JK, ui: JK.ui, bar };
}

test('the first element is cut whole, however deep it nests', () => {
  const { ui } = boot();
  const pass = '<div class="c-ServicePass jk-pass"><div><div>۳۸</div></div><b>x</b></div>';
  assert.deepEqual([...ui.first(pass + '<div>rest</div>')], [pass, '<div>rest</div>']);
  assert.deepEqual([...ui.first('<span>text</span>')], ['', '<span>text</span>']);
  assert.deepEqual([...ui.first('<div>never closed')], ['', '<div>never closed']);
});

test('a pass, a balance or a hero rises into the sky; a notice and a list stay on the page', () => {
  const { ui } = boot();
  for (const name of ['ServicePass', 'BalanceCard', 'ValueCard', 'Hero', 'OnboardingHero']) assert.ok(ui.lead(`<div class="c-${name} j1">a</div>b`)[0], name);
  assert.ok(ui.lead('<div data-tone="x" class="c-Hero j1">a</div>')[0], 'attributes before the class do not hide it');
  for (const html of ['<div class="c-Note">a</div>', '<div class="jk-list">a</div>', '<div class="c-HeroOther">a</div>', '']) assert.equal(ui.lead(html)[0], '', html);
});

test('two skies on one page do not share the ids of their gradients, and an unknown tone is still a sky', () => {
  const { ui } = boot();
  const ids = (html) => [...html.matchAll(/ id="([^"]+)"/g)].map((m) => m[1]);
  const one = ids(ui.sky({ tone: 'day' }, '', '', '')), two = ids(ui.sky({ tone: 'none such' }, '', '', ''));
  assert.equal(new Set([...one, ...two]).size, one.length + two.length);
  assert.ok(two.length);
});

test('white text keeps 4.5:1 on every tone, top to the line of the hills', () => {
  const { JK } = boot();
  const lin = (v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
  const lum = (hex) => [1, 3, 5].map((i) => lin(parseInt(hex.slice(i, i + 2), 16) / 255)).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
  for (const [name, t] of Object.entries(JK.tones)) for (const at of ['a', 'b']) assert.ok(1.05 / (lum(t[at]) + 0.05) >= 4.5, `${name}.${at}`);
});

test('a component says its variant, and a note does not carry a second sign', () => {
  const { JK } = boot();
  assert.match(JK.C.ListItem({ Trailing: 'SwitchOff' }), /^<div data-trailing="SwitchOff" /);
  assert.match(JK.C.ListItem(), /data-trailing="Chevron"/);
  assert.match(JK.C.Note({ Title: '⚠️ مهلت تمام شد' }), /data-tone="Canvas".*>مهلت تمام شد</);
  assert.match(JK.C.Note({ Title: '۲ روز مانده' }), />۲ روز مانده</, 'a number is not a sign');
  assert.match(JK.C.Note({ Title: '🎁' }), />🎁</, 'a title that is only a sign is kept');
});

test('Telegram\'s bar always gets a colour, a sky that names none included', () => {
  for (const dark of [false, true]) {
    const { JK, bar } = boot({ dark });
    JK.bar({ getAttribute: () => '#3F31B4' }); JK.bar({ getAttribute: () => null }); JK.bar(null);
    assert.equal(bar.length, 3);
    bar.forEach((c) => assert.match(c, /^#[0-9a-f]{6}$/i));
  }
});

test('a sum of eight digits and more gets a taller sky, a smaller one does not', () => {
  const { ui } = boot();
  const sky = (value) => ui.sky({ tone: 'wallet' }, '', `<div class="c-BalanceCard"><span>موجودی</span><div><span>تومان</span><span>${value}</span></div></div>`, '');
  assert.match(sky('۱۲٬۴۸۰٬۰۰۰'), / is-long/);
  assert.match(sky('۹٫۸۸ میلیارد'), / is-long/);
  assert.doesNotMatch(sky('۵٬۶۲۰٬۰۰۰'), / is-long/);
  assert.doesNotMatch(ui.sky({ tone: 'day' }, '', '<div class="c-Hero">۰۹۱۲۳۴۵۶۷۸۹</div>', ''), / is-long/, 'only money is measured');
});
