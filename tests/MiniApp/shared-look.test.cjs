const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* The parts every flow shares (JK.wc): the width of the big amount. */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-0wc.js');
const source = readFileSync(sourcePath, 'utf8');

function boot() {
  const listeners = [];
  const JK = { C: {}, fmt: {}, esc: (s) => String(s).replace(/</g, '&lt;'), on() {}, after() {} };
  const document = {
    addEventListener: (name, fn) => listeners.push([name, fn]),
    createElement: () => ({ getContext: () => ({ measureText: (t) => ({ width: t.length * 10 }) }) }),
  };
  vm.runInNewContext(source, { window: { JK }, document, getComputedStyle: () => ({ font: '40px x' }) }, { filename: sourcePath });
  return { wc: JK.wc, listeners };
}

test('the big amount is as wide as its text, so the unit stays beside it', () => {
  const { wc, listeners } = boot();
  const input = { value: '10', placeholder: '', style: {} };
  wc.fitAll({ querySelectorAll: () => [input] });
  assert.equal(input.style.width, '24px');
  input.value = '1000'; input.matches = (sel) => sel === '.c-AmountInput .jk-input'; input.getAttribute = () => null;
  listeners.filter(([n]) => n === 'input').forEach(([, fn]) => fn({ target: input }));
  assert.equal(input.style.width, '44px', 'typing widens it');
});

test('an amount measured before its typeface came is measured again when it comes', () => {
  let arrived = null, width = 80;
  const JK = { C: {}, fmt: {}, esc: String, on() {}, after() {} };
  const input = { value: '۲۰۰٬۰۰۰', style: {} };
  const document = {
    addEventListener() {}, querySelectorAll: () => [input], fonts: { addEventListener: (name, fn) => { if (name === 'loadingdone') arrived = fn; } },
    createElement: () => ({ getContext: () => ({ measureText: () => ({ width }) }) }),
  };
  vm.runInNewContext(source, { window: { JK }, document, getComputedStyle: () => ({ font: '40px x' }) }, { filename: sourcePath });
  JK.wc.fitAll(); assert.equal(input.style.width, '84px');
  width = 122; arrived(); assert.equal(input.style.width, '126px');
});

test('an amount is as wide as its hidden twin, and follows it when the typeface comes', () => {
  let resized = null, wide = 106; const kids = [];
  const box = { appendChild: (n) => { n.parentNode = box; kids.push(n); } };
  const input = { value: '۲۰۰٬۰۰۰', style: {}, parentNode: box };
  const JK = { C: {}, fmt: {}, esc: String, on() {}, after() {} };
  const document = { body: {}, addEventListener() {}, createElement: () => ({ style: {}, setAttribute() {}, get offsetWidth() { return wide; } }) };
  const window = { JK, ResizeObserver: class { constructor(fn) { resized = fn; } observe() {} } };
  vm.runInNewContext(source, { window, document, getComputedStyle: () => ({ font: '40px x' }) }, { filename: sourcePath });
  JK.wc.fit(input); assert.equal(input.style.width, '110px');
  wide = 122; resized(); assert.equal(input.style.width, '126px');
  input.value = '۵'; wide = 20; JK.wc.fit(input);
  assert.equal(input.style.width, '24px'); assert.equal(kids.length, 1, 'one twin, however often it is measured');
});
