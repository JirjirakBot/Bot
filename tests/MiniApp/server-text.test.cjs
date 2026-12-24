const test = require('node:test');
const { readFileSync } = require('node:fs');
const assert = require('node:assert/strict');
const path = require('node:path');

const dir = path.join(__dirname, '../../resources/js/miniapp-v2');

/** The digit helper, taken out of app.js as it is written there. */
function text() {
  const source = readFileSync(path.join(dir, 'app.js'), 'utf8');
  const fa = source.match(/const FA = .*;/)[0];
  const body = source.match(/text: (s => [\s\S]*?'\\u2069'\)),/)[1];
  return Function(`${fa} return ${body};`)();
}

test('numbers in server text become Persian, Latin names and links do not', () => {
  const t = text();
  assert.equal(t('25,000 تومان'), '۲۵٬۰۰۰ تومان');
  assert.equal(t('20 گیگ'), '۲۰ گیگ');
  assert.equal(t('1405/10/03 - 18:46'), '۱۴۰۵/۱۰/۰۳ - ۱۸:۴۶');
  assert.equal(t('30روز'), '۳۰روز');
  assert.equal(t('V2rayNG'), 'V2rayNG');
  assert.equal(t('سطح پیشرفته (N2)'), 'سطح پیشرفته (N2)');
  assert.equal(t('سفارش 17C9DB8A'), 'سفارش 17C9DB8A');
  assert.equal(t('https://example.test/a1?b=2'), 'https://example.test/a1?b=2');
});

test('the bot heading and its rule are not repeated on the help page', () => {
  const source = readFileSync(path.join(dir, 'flow-rewards.js'), 'utf8');
  const botText = Function(`return ${source.match(/const botText = (.*);/)[1]};`)();
  assert.equal(botText('📚 راهنما\n━━━━━━━━\nسؤالات متداول'), 'سؤالات متداول');
  assert.equal(botText('سؤالات متداول'), 'سؤالات متداول');
  assert.equal(botText('خط اول\nخط دوم'), 'خط اول\nخط دوم');
  assert.equal(botText(null), '');
});
