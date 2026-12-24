const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

/* The help page (flow-rewards.js): a question and a category are named by the entry's own id, which is a string
 * («k3f9a2»), or its position as a string for an entry without one (HelpEntries::ref). */
const sourcePath = join(__dirname, '../../resources/js/miniapp-v2/flow-rewards.js');

function boot(help) {
  const actions = new Map(), routes = new Map(), faq = { innerHTML: '' }, drawn = [];
  const C = new Proxy({}, { get: (_, name) => (p) => '[' + String(name) + ':' + Object.entries(p || {}).filter(([k]) => !k.startsWith('_')).map(([k, v]) => k + '=' + v).join(',') + ']' });
  const JK = {
    C, wc: { mount: (html) => drawn.push(html) }, me: {},
    ui: { header: (t) => t, page: (h, b, a) => h + b + (a || ''), skel: () => '', actions: (...b) => b.join('') },
    fmt: { n: String, toman: String, text: String, sep: ' · ', num: Number, d: String }, esc: String,
    btn: (label) => label, go_: () => '', act_: () => '', art: () => '',
    route: (name, fn) => routes.set(name, fn), on: (name, fn) => actions.set(name, fn),
    after() {}, refresh() {}, api: async () => help, sheet: { open() {}, close() {}, isOpen: () => false },
  };
  vm.runInNewContext(readFileSync(sourcePath, 'utf8'), { window: { JK }, document: { addEventListener() {}, getElementById: (id) => (id === 'jk-faq' ? faq : null) }, console, setTimeout, clearTimeout }, { filename: sourcePath });
  const tap = (name, id) => actions.get(name)({ getAttribute: () => id });
  return { routes, faq, drawn, tap };
}

const help = {
  usesCategories: true, categories: [{ id: 'c1x', name: 'اتصال' }, { id: 'c2y', name: 'پرداخت' }], appGroups: [],
  questions: [{ id: 'k3f9a2', category: 'c1x', question: 'چطور وصل شوم؟', answer: 'برنامه را نصب کن' }, { id: '1', category: 'c2y', question: 'چطور پرداخت کنم؟', answer: 'از کیف پول' }],
};

for (const q of help.questions) {
  test('a tap opens the question and a second tap closes it: ' + q.id, async () => {
    const b = boot(help);
    await b.routes.get('help')();
    b.tap('help-open', q.id);
    assert.ok(b.faq.innerHTML.includes('State=Open,Question=' + q.question), b.faq.innerHTML);
    assert.equal(b.faq.innerHTML.match(/State=Open/g).length, 1);
    b.tap('help-open', q.id);
    assert.ok(!b.faq.innerHTML.includes('State=Open'));
  });
}

test('a category shows its own questions only', async () => {
  const b = boot(help);
  await b.routes.get('help')();
  b.tap('help-cat', 'c2y');
  const page = b.drawn.at(-1);
  assert.ok(page.includes('چطور پرداخت کنم؟') && !page.includes('چطور وصل شوم؟'));
  b.tap('help-cat', '');
  assert.ok(b.drawn.at(-1).includes('چطور وصل شوم؟'));
});
