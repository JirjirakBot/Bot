/* Flow «addons» (design row addons: addons-00 … addons-17) — what a customer buys for, or does to, a service
 * they already own: extra volume, days and users, the move to another server, the
 * refund and replacement requests, adopting an old service, the personal note, and the search of a long list
 * (that last one lives in flow-services.js, the services tab).
 *
 * Routes (other flows link to these names):
 *   addon        {id, kind: gb|days|users}  addons-01/02/03, addons-04 when the server says it is not offered.
 *   move         {id, moving?}              addons-05 (choose), addons-06 (moving), addons-07 (cap / refusal).
 *   refund       {id}                       addons-12 (sheet) / addons-13 (request pending page).
 *   replacement  {id}                       addons-14 (sheet).
 *   import                                  addons-15 (sheet over the services list).
 *   note         {id}                       addons-16 (sheet).
 *
 * Data: `addons`, `addonOrder`, `moveTargets`, `movePreview`, `moveConfirm`,
 * `refundQuote`, `refundRequest`,
 * `replacement`, `replacementRequest`, `serviceImport`, `serviceNote`, `order`.
 * Everything paid is an invoice: `addonOrder` / `moveConfirm` → JK.checkout.open(order, {onPaid}).
 *
 * Loaded BEFORE flow-services.js and flow-home.js (alphabetical): JK.svc and JK.svcx.* are read inside functions only. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;
  const K = JK.svcx = JK.svcx || {};
  const svc = () => JK.svc;
  const esc = (s) => JK.esc(s);
  const item = (o) => C.ListItem(Object.assign({ _cls: '' }, o));
  const kv = (label, value, tone) => C.KeyValueRow({ Tone: tone || 'Default', Label: label, Value: value, _cls: '' });
  const label = (t) => '<span class="jk-label">' + esc(t) + '</span>';
  const list = (rows) => '<div class="jk-list">' + rows.join(C.Divider({ _cls: '' })) + '</div>';
  const get = (path, body) => JK.api(path, body, { raw: true }).catch(() => null);
  const kinds = {
    gb: { key: 'volume', title: 'حجم اضافه', ask: 'چند گیگ اضافه می‌خواهی؟', unit: 'گیگ', per: 'هر گیگ ' },
    days: { key: 'days', title: 'زمان اضافه', ask: 'چند روز اضافه می‌خواهی؟', unit: 'روز', per: 'هر روز ' },
    users: { key: 'users', title: 'کاربر اضافه', ask: 'چند اتصال هم‌زمان دیگر؟', unit: 'کاربر', per: 'هر کاربر ' },
  };
  /** flow-services.js defines K.sheetRoute and loads after this file: registrations that need it wait for it. */
  const defer = (fn) => { if (K.sheetRoute) fn(); else (K.later = K.later || []).push(fn); };
  const toman = (n) => fmt.n(n) + ' تومان';

  /* ── what the service page shows of this flow (addons-00) ──────── */
  /** What the page of a service reads besides the service: the four answers its rows draw. Null for a service nothing can be added to. */
  K.extras = (s) => {
    const st = svc().state(s);
    if (s.vanished || (st === 'Expired' && s.status !== 'limited')) return Promise.resolve(null);
    const id = { service: s.id };
    return Promise.all([get('addons', id), get('moveTargets', id), get('refundQuote', id), get('replacement', id)])
      .then(([addons, move, refund, replacement]) => ({ addons, move, refund, replacement }));
  };
  K.notes = K.notes || {};
  const noteOf = (s) => (K.notes[s.id] !== undefined ? K.notes[s.id] : s.note) || '';

  /** One thing that can be added: a tile of its own, with its price — or, greyed, why it cannot be bought. */
  const addTile = (tone, icon, title, sub, on, attrs) => '<div class="jk-add' + (on ? '' : ' off') + '" role="button" tabindex="0" ' + attrs + '>' +
    C.IconBox({ Tone: tone, Size: 'sm', Icon: icon }) + '<div class="jk-col"><span class="t">' + esc(title) + '</span><span class="s">' + esc(sub) + '</span></div></div>';

  /** The sections of addons-00: «افزودن به همین سرویس» and «سلامت و پشتیبانی». */
  K.extrasBody = (s, ex) => {
    ex = ex || {};
    const add = [], care = [];
    const a = ex.addons;
    const go = (route, params) => JK.go_(route, Object.assign({ id: s.id }, params || {}));
    if (a) {
      const sub = (o, unit) => o.offered ? unit + toman(o.unitPrice) : fmt.text(o.reason || '');
      add.push(addTile('Mint', 'plus', 'حجم اضافه', sub(a.volume, kinds.gb.per), a.volume.offered, go('addon', { kind: 'gb' })));
      add.push(addTile('Lavender', 'calendar', 'زمان اضافه', sub(a.days, kinds.days.per), a.days.offered, go('addon', { kind: 'days' })));
      add.push(addTile('Peach', 'account', a.users.noun === 'دستگاه' ? 'دستگاه اضافه' : 'کاربر اضافه', sub(a.users, 'هر ' + a.users.noun + ' '), a.users.offered, go('addon', { kind: 'users' })));
    }
    const m = ex.move;
    if (m && (m.offered || m.reason)) {
      add.push(addTile('Cream', 'globe', 'تغییر لوکیشن',
        m.offered ? (m.cap > 0 ? fmt.n(Math.max(0, m.cap - m.used)) + ' بار دیگر می‌توانی' : 'رفتن به سرور دیگر') : fmt.text(m.reason), m.offered, go('move')));
    }
    const note = noteOf(s);
    care.push(item({ Trailing: 'Value', Icon: 'edit', Value: note ? 'ویرایش' : 'افزودن', Title: 'یادداشت من', Subtitle: note || 'فقط خودت می‌بینی', _attrs: go('note') }));
    const r = ex.refund;
    if (r && r.enabled) {
      care.push(item({ Tone: 'Cream', Icon: 'refresh', Title: 'درخواست بازگشت وجه',
        Subtitle: r.request && r.request.pending ? 'در انتظار بررسی است' : r.windowDays > 0 ? 'تا ' + fmt.n(r.windowDays) + ' روز پس از خرید' : '', 'Show subtitle': !!(r.request && r.request.pending) || r.windowDays > 0, _attrs: go('refund') }));
    }
    const rp = ex.replacement;
    if (rp && rp.offered) {
      care.push(item({ Tone: 'Peach', Icon: 'refresh', Title: 'درخواست تعویض', Subtitle: rp.pending ? 'در انتظار بررسی است' : rp.daysLeft != null ? fmt.n(rp.daysLeft) + ' روز گارانتی مانده' : '', 'Show subtitle': rp.pending || rp.daysLeft != null, _attrs: go('replacement') }));
    }
    return (add.length ? label('افزودن به همین سرویس') + '<div class="jk-adds">' + add.join('') + '</div>' : '') + label('سلامت و پشتیبانی') + list(care);
  };

  /* ── an add-on: volume, days, users (addons-01 … 04) ───────────── */
  const A = { s: null, kind: 'gb', info: null, amount: 0, order: null };
  const unavailable = (s, kind, info, extra) => {
    const code = info.code, k = kinds[kind];
    const renewable = ['fair_use', 'unlimited', 'lapsed'].includes(code);
    return ui.page(ui.header(k.title, s.label, 'Back'),
      C.StateCard({ Art: ['fair_use', 'unlimited'].includes(code) ? 'empty' : 'lock', Title: ['fair_use', 'unlimited'].includes(code) ? 'این سرویس ' + k.title + ' نمی‌خواهد' : k.title + ' در دسترس نیست', Body: fmt.text(info.reason || ''), _cls: '' }),
      ui.actions(...[renewable ? JK.btn('تمدید سرویس', { go: 'renew', params: { id: s.id } }) : '', JK.btn('بازگشت', { act: 'back' }, { type: renewable ? 'Secondary' : 'Primary' })]), { gap: 14 });
  };
  const validAmount = () => A.amount >= (A.info.min || 1) && A.amount <= (A.info.max || 10000);
  /** The unit price for `n` units: the shop's brackets (ascending, `tiers`) override the base once reached. */
  const unitFor = (n) => (A.info.tiers || []).reduce((u, t) => n >= t.min ? t.unitPrice : u, A.info.unitPrice || 0);
  const estimate = () => validAmount() ? A.amount * unitFor(A.amount) : 0;
  const notes = () => {
    const s = A.s;
    if (A.kind === 'gb') return 'حجم تازه تا پایان همین دوره اعتبار دارد';
    if (A.kind === 'days') {
      if (!s.expires || s.held || !validAmount()) return '';
      const d = new Date(s.expires + 'T12:00:00'); if (d < new Date()) d.setTime(Date.now()); d.setDate(d.getDate() + A.amount);
      return 'اعتبار تازه تا ' + K.jdate(d);
    }
    return validAmount() ? 'اتصال هم‌زمان جدید: ' + fmt.n((A.info.current || 0) + A.amount) + ' ' + A.info.noun : '';
  };
  const payLine = () => {
    const wallet = (JK.me && JK.me.wallet) || 0, est = estimate();
    return est > wallet ? C.PaymentMethod({ State: 'Short', s: 'موجودی ' + fmt.n(wallet) + ' \u200F·\u200F کسری ' + toman(est - wallet), _cls: '' })
      : C.PaymentMethod({ State: 'Selected', s: 'موجودی ' + toman(wallet), _cls: '' });
  };
  const dynamic = () => {
    const k = kinds[A.kind], i = A.info;
    let html = '';
    if (A.kind !== 'users') {
      html += '<div class="jk-chips">' + (i.presets || []).map(n => C.Chip({ State: n === A.amount ? 'On' : 'Off', Label: fmt.n(n), _attrs: JK.act_('ad-preset', { n }) })).join('') + '</div>';
    }
    return html + C.Estimate({ Label: k.per + toman(validAmount() ? unitFor(A.amount) : (i.unitPrice || 0)), Value: validAmount() ? toman(estimate()) : '—', Note: notes(), _cls: '' }) + payLine();
  };
  const payBar = () => ui.actions(JK.btn(validAmount() ? 'پرداخت ' + toman(estimate()) : 'پرداخت', { act: 'ad-pay' }, { disabled: !validAmount() }));
  function addonPage() {
    const s = A.s, k = kinds[A.kind], i = A.info;
    const head = ui.header(k.title, s.label, 'Back');
    const summary = C.OrderSummary({ Action: 'None', Server: K.country(s.server), Title: s.label, Meta: K.summaryLine(s), _cls: '' });
    let input;
    if (A.kind === 'users') {
      input = label(i.hwid ? 'چند دستگاه هم‌زمان دیگر؟' : k.ask) + '<div class="jk-art">' + C.Stepper({ Value: fmt.n(A.amount), _attrs: 'data-stepper="1"', _cls: '' }) + '</div>';
    } else {
      input = C.AmountInput({ Label: k.ask, Unit: k.unit, _cls: '', _html: { Value: K.field('id="jk-ad-n" type="text" inputmode="numeric" pattern="[0-9۰-۹]*" enterkeyhint="done" autocomplete="off" aria-label="' + esc(k.ask) + '" value="' + (A.amount ? fmt.id(A.amount) : '') + '"') } });
    }
    JK.after(() => {
      const n = document.getElementById('jk-ad-n');
      if (n) n.addEventListener('input', () => { A.amount = fmt.num(n.value); repaint(); });
      document.querySelectorAll('.c-Stepper[data-stepper] [data-l="btn"]').forEach((b, idx) => { b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0'); b.setAttribute('aria-label', idx === 0 ? 'یکی بیشتر' : 'یکی کمتر'); });
    });
    return ui.page(head, summary + input + '<div id="jk-ad" class="jk-contents">' + dynamic() + '</div>', payBar());
  }
  function repaint() {
    const d = document.getElementById('jk-ad'); if (d) d.innerHTML = dynamic();
    const bar = document.querySelector('.jk-page > .jk-actions'); if (bar) bar.outerHTML = payBar();
    const st = document.querySelector('.c-Stepper[data-stepper] > span'); if (st) st.textContent = fmt.n(A.amount);
  }
  JK.route('addon', (p) => K.load(p.id).then(s => JK.api('addons', { service: s.id }).then(r => {
    const kind = kinds[p.kind] ? p.kind : 'gb', info = r[kinds[kind].key];
    if (!info.offered) return unavailable(s, kind, info);
    Object.assign(A, { s, kind, info, amount: kind === 'users' ? 1 : (info.presets && info.presets.length > 1 ? info.presets[1] : (info.presets || [info.min || 1])[0]), order: null });
    return addonPage();
  })), { loading: () => ui.page(ui.header('در حال دریافت…', '', 'Back'), ui.skel(76) + ui.skel(120) + ui.skel(44) + ui.skel(110) + ui.skel(70)) });
  JK.on('ad-preset', (el) => { A.amount = +el.getAttribute('data-n'); const n = document.getElementById('jk-ad-n'); if (n) { n.value = fmt.id(A.amount); JK.wc.fit(n); } repaint(); });
  document.addEventListener('click', (ev) => {
    const b = ev.target.closest && ev.target.closest('.c-Stepper[data-stepper] [data-l="btn"]');
    if (!b || !A.info) return;
    ev.preventDefault(); JK.haptic('tap');
    const plus = b === b.parentNode.querySelector('[data-l="btn"]');
    A.amount = Math.max(A.info.min || 1, Math.min(A.info.max || 100, A.amount + (plus ? 1 : -1))); repaint();
  });
  JK.on('ad-pay', (el) => {
    if (!validAmount()) return;
    const done = JK.busy(el);
    return JK.api('addonOrder', { service: A.s.id, kind: A.kind, amount: A.amount }).then(r => {
      done();
      const back = (o, why) => { if (why) JK.toast(why, 'Warning'); K.checkout(o, paid, back); };
      // The form is done with: its place is taken by the order, so neither «back» nor a second tap buys it again.
      const paid = (o) => JK.replace('order', { id: (o || r.order).id });
      if (JK.checkout && JK.checkout.open) JK.checkout.open(r.order, { onPaid: paid }); else K.checkout(r.order, paid, back);
    }, e => { done(); JK.fail(e); });
  });

  /* ── change location (addons-05, 06, 07) ───────────────────────── */
  const M = { s: null, st: null, sel: 0, pv: null };
  const flagCard = (t, on) => C.LocationCard({ Country: K.country(t.name), State: on ? 'Selected' : 'Default', n: t.name, p: t.extra > 0 ? '+' + fmt.n(Math.round(t.extra / 1000)) + ' هزار' : t.dearer ? 'گران‌تر' : 'بدون هزینه',
    _attrs: JK.act_('mv-pick', { loc: t.location }) + ' aria-pressed="' + on + '"', _cls: '' });
  const afterCard = () => {
    const pv = M.pv; if (!pv && M.err) return C.Note({ Tone: 'Rose', Title: 'هزینه و مانده گرفته نشد', Body: M.err, _cls: '' }) + JK.btn('تلاش دوباره', { act: 'mv-retry' }, { type: 'Secondary' });
    if (!pv) return ui.skel(146);
    const rows = [];
    if (pv.capGb != null) rows.push(kv('حجم', 'نامحدود ← ' + fmt.gb(pv.after.gb)));
    else if (pv.before.gb != null) rows.push(kv('حجم مانده', fmt.gb(pv.before.gb) + ' ← ' + fmt.gb(pv.after.gb)));
    if (pv.before.left) rows.push(kv('روز مانده', fmt.id(pv.before.left) + ' ← ' + fmt.id(pv.after.left || pv.before.left)));
    else if (pv.before.holdDays != null) rows.push(kv('روز مانده', fmt.n(pv.before.holdDays) + ' روز ← ' + fmt.n(pv.after.holdDays) + ' روز'));
    rows.push(pv.free ? kv('هزینه', 'رایگان', 'Success') : kv('هزینه', toman(pv.total)));
    if (pv.movesLeft != null) rows.push(kv('تغییرهای مانده', fmt.n(pv.movesLeft) + ' بار'));
    return '<div class="jk-card jk-g8">' + rows.join('') + '</div>' + (pv.lines && pv.lines.length ? C.Note({ Tone: 'Canvas', Title: 'جزئیات انتقال', Body: pv.lines.join('\n'), _cls: '' }) : '');
  };
  const movePageBody = () => label('به کجا منتقل شود؟') + '<div class="jk-split" style="gap:10px;align-items:flex-start">' + M.st.targets.map((t, i) => flagCard(t, i === M.sel)).join('') + '</div>' +
    label('بعد از انتقال') + '<div id="jk-mv" class="jk-contents">' + afterCard() + '</div>' + C.Note({ Tone: 'Cream', Title: 'لینک اتصال عوض می‌شود', Body: 'بعد از انتقال باید لینک تازه را دوباره به برنامه‌ی اتصال اضافه کنی.', _cls: '' });
  const moveBar = () => { const t = M.st.targets[M.sel]; return ui.actions(JK.btn(t ? 'تأیید انتقال به ' + t.name : 'تأیید انتقال', { act: 'mv-go' }, { disabled: !M.pv })); };
  const movePage = () => ui.page(ui.header('تغییر لوکیشن', M.s.label, 'Back'), movePageBody(), moveBar());
  function preview(i) {
    M.sel = i; M.pv = null; M.err = '';
    const d = document.getElementById('jk-mv'); if (d) d.innerHTML = afterCard();
    const t = M.st.targets[i];
    return JK.api('movePreview', { service: M.s.id, location: t.location }, { raw: true }).then(r => { if (M.sel === i) M.pv = r; }, e => { if (M.sel === i) { M.pv = null; M.err = fmt.text((e && e.error) || 'دوباره امتحان کن.'); } })
      .then(() => { if (M.sel !== i) return; const x = document.getElementById('jk-mv'); if (x) x.innerHTML = afterCard(); const bar = document.querySelector('.jk-page > .jk-actions'); if (bar) bar.outerHTML = moveBar(); });
  }
  JK.on('mv-retry', () => preview(M.sel));
  const refusalPage = (s, st) => {
    const cap = st.cap > 0 && st.used >= st.cap;
    return ui.page(ui.header('تغییر لوکیشن', s.label, 'Back'),
      C.StateCard({ Art: 'lock', Title: cap ? 'به سقف تغییر لوکیشن رسیده‌ای' : 'تغییر لوکیشن الان ممکن نیست', Body: fmt.text(st.reason || ''), _cls: '' }),
      ui.actions(JK.btn('تمدید سرویس', { go: 'renew', params: { id: s.id } }), JK.btn('بازگشت', { act: 'back' }, { type: 'Secondary' })), { gap: 14 });
  };
  const STAGES = { open: 0, review: 0, preparing: 1, ready: 2 };
  const movingPage = (s, mv) => {
    const dest = mv.name, stage = mv.stage || 'preparing';
    const failed = stage === 'closed' || stage === 'refunded', done = stage === 'ready';
    JK.after(() => poll(s, mv));
    return ui.page(ui.header('تغییر لوکیشن', (mv.from ? mv.from + ' ← ' : 'به ') + dest, 'Plain'),
      '<div class="jk-art">' + ui.art('move', 150) + '</div>' + // 150 = the art frame of addons-06
      '<span class="jk-title jk-center">' + (done ? 'سرویس منتقل شد' : failed ? 'انتقال انجام نشد' : 'در حال انتقال سرویس') + '</span>' +
      '<div class="jk-card" id="jk-mv-steps">' +
        C.Step({ State: 'Done', Title: 'تأیید تو', Subtitle: dest + ' \u200F·\u200F ' + (mv.free ? 'بدون هزینه' : toman(mv.total)), _cls: '' }) +
        C.Step({ State: done ? 'Done' : failed ? 'Failed' : 'Current', Title: 'ساخت سرویس روی ' + dest, Subtitle: failed ? 'انجام نشد' : done ? 'انجام شد' : 'چند ثانیه', _cls: '' }) +
        C.Step({ State: done ? 'Done' : 'Todo', Title: 'لینک تازه', Subtitle: 'همین‌جا و در ربات', _cls: '' }) +
      '</div>',
      ui.actions(JK.btn('بازگشت به سرویس', { act: 'back' }, { type: 'Secondary' })), { gap: 14 });
  };
  let pollTimer = null;
  function poll(s, mv) {
    clearTimeout(pollTimer);
    if (!mv.order || ['ready', 'closed', 'refunded'].includes(mv.stage)) return;
    pollTimer = setTimeout(() => {
      const c = JK.current(); if (!c || c.name !== 'move') return;
      JK.api('order', { id: mv.order }, { raw: true }).then(r => {
        const now = JK.current(); if (!now || now.name !== 'move') return;
        mv.stage = r.order.stage; if (mv.stage === 'ready') JK.loadMe().catch(() => {});
        JK.repaint({ id: s.id, moving: mv });
      }, () => poll(s, mv));
    }, 3000);
  }
  JK.route('move', (p) => K.load(p.id).then(s => {
    if (p.moving) return movingPage(s, p.moving);
    return JK.api('moveTargets', { service: s.id }).then(st => {
      if (!st.offered || !st.targets.length) return refusalPage(s, st);
      Object.assign(M, { s, st, sel: 0, pv: null, err: '' });
      return JK.api('movePreview', { service: s.id, location: st.targets[0].location }, { raw: true }).then(r => { M.pv = r; }, (e) => { M.pv = null; M.err = fmt.text((e && e.error) || 'دوباره امتحان کن.'); }).then(movePage);
    });
  }), { loading: () => ui.page(ui.header('تغییر لوکیشن', '', 'Back'), ui.skel(20, 'sm') + '<div class="jk-split">' + ui.skel(122) + ui.skel(122) + '</div>' + ui.skel(20, 'sm') + ui.skel(146)) });
  JK.on('mv-pick', (el) => { const i = M.st.targets.findIndex(t => t.location === +el.getAttribute('data-loc')); if (i < 0) return; document.querySelectorAll('.jk-page .c-LocationCard').forEach((c, n) => { c.outerHTML = flagCard(M.st.targets[n], n === i); }); return preview(i); });
  JK.on('mv-go', (el) => {
    const t = M.st.targets[M.sel], pv = M.pv; if (!pv) return;
    const done = JK.busy(el);
    return JK.api('moveConfirm', { service: M.s.id, location: t.location, token: pv.token }, { raw: true }).then(r => {
      done();
      const mv = { name: t.name, from: M.s.server || '', free: pv.free, total: pv.total, order: r.order && r.order.id, stage: r.order && r.order.stage };
      const go = () => JK.replace('move', { id: M.s.id, moving: mv });
      if (r.moved) return go();
      if (JK.checkout && JK.checkout.open) return JK.checkout.open(r.order, { onPaid: () => { mv.stage = 'preparing'; go(); } });
      return K.checkout(r.order, () => { mv.stage = 'preparing'; go(); });
    }, e => {
      done(); JK.shared(e);
      if (e && e.code === 'terms_changed' && e.preview) { M.pv = e.preview; const d = document.getElementById('jk-mv'); if (d) d.innerHTML = afterCard(); const bar = document.querySelector('.jk-page > .jk-actions'); if (bar) bar.outerHTML = moveBar(); }
      JK.fail(e);
    });
  });

  /* ── refund (addons-12 sheet, addons-13 page) ──────────────────── */
  const daysTo = (iso) => { const n = Math.ceil((Date.parse(iso) - Date.now()) / 86400000); return n <= 0 ? 'امروز' : fmt.n(n) + ' روز دیگر'; };
  const textarea = (id, value, ph, max, state) => C.TextArea({ State: state || 'Focused', _html: { Value: '<textarea class="jk-input" id="' + id + '" rows="3" maxlength="' + max + '" placeholder="' + esc(ph) + '" aria-label="' + esc(ph) + '" style="resize:none;height:128px">' + esc(value) + '</textarea>' } });
  const refundPending = (s, q) => ui.page(ui.header(s.label, 'جزئیات و مدیریت سرویس', 'Plain'),
    svc().pass(s, { more: false }) + (q.request.pending
      ? C.Note({ Tone: 'Cream', Title: 'درخواست بازگشت وجه در انتظار بررسی است', Body: 'تا پاسخ فروشنده، سرویس مثل قبل کار می‌کند.', _cls: '' }) +
        '<div class="jk-card">' + C.Step({ State: 'Done', Title: 'ثبت درخواست', Subtitle: K.when(q.request.at, q.request.atJ) || q.request.atJ || '', _cls: '' }) + C.Step({ State: 'Current', Title: 'بررسی فروشنده', Subtitle: 'معمولاً کمتر از یک روز', _cls: '' }) +
        C.Step({ State: 'Todo', Title: 'واریز به کیف پول', Subtitle: q.estimate ? 'حدود ' + toman(q.estimate) : 'پس از تأیید', _cls: '' }) + '</div>'
      : C.Note({ Tone: 'Cream', Title: 'درخواست بازگشت وجه', Body: fmt.text(q.reason || q.request.note || ''), _cls: '' })), '', { sky: svc().sky(s) });
  defer(() => K.sheetRoute('refund', (s, q) => {
    if (!q.offered) return K.sheetHead('درخواست بازگشت وجه', s.label) + C.Note({ Tone: 'Cream', Title: 'درخواست بازگشت وجه', Body: fmt.text(q.reason || ''), _cls: '' }) + JK.btn('متوجه شدم', { act: 'sheet-close' });
    return K.sheetHead('درخواست بازگشت وجه', s.label) +
      '<div class="jk-card jk-canvas jk-g10">' + kv('مبلغ تخمینی بازگشت', toman(q.estimate || 0)) + (q.deadline ? kv('مهلت درخواست', daysTo(q.deadline)) : '') + '</div>' +
      textarea('jk-rf', '', 'دلیل درخواست…', 500, 'Default') +
      C.Note({ Tone: 'Cream', Title: 'بعد از تأیید فروشنده', Body: 'سرویس حذف و مبلغ به کیف پولت اضافه می‌شود. مبلغ بالا تخمینی است و تصمیم نهایی با فروشنده است.', _cls: '' }) +
      JK.btn('ثبت درخواست', { act: 'rf-send', data: { id: s.id } }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  }, { pre: (s) => JK.api('refundQuote', { service: s.id }).then(q => (q.request ? { page: refundPending(s, q) } : q)) }));
  JK.on('rf-send', (el) => {
    const id = +el.getAttribute('data-id'), why = (document.getElementById('jk-rf') || {}).value || '';
    if (!why.trim()) return JK.toast('دلیل خالی بود. یک توضیح کوتاه بنویس.', 'Warning');
    const done = JK.busy(el);
    return JK.api('refundRequest', { service: id, reason: why.trim() }).then(r => { JK.toast(fmt.text(r.message)); K.keepRoute = true; JK.sheet.close(); JK.replace('refund', { id }); }, e => { done(); JK.fail(e); });
  });

  /* ── replacement (addons-14) ───────────────────────────────────── */
  defer(() => K.sheetRoute('replacement', (s, q) => {
    if (!q.eligible) return K.sheetHead('درخواست تعویض', s.label) + C.Note({ Tone: 'Cream', Title: q.pending ? 'درخواست تعویض در انتظار بررسی است' : 'تعویض الان ممکن نیست', Body: fmt.text(q.reason || (q.request && q.request.note) || ''), _cls: '' }) + JK.btn('متوجه شدم', { act: 'sheet-close' });
    return K.sheetHead('درخواست تعویض', s.label + (q.daysLeft != null ? ' \u200F·\u200F ' + fmt.n(q.daysLeft) + ' روز گارانتی مانده' : '')) +
      textarea('jk-rp', '', 'مشکل را کوتاه بنویس…', 500) + '<span class="jk-muted jk-center">بعد از بررسی، محصول تازه همین‌جا و در ربات می‌آید.</span>' +
      JK.btn('ثبت درخواست تعویض', { act: 'rp-send', data: { id: s.id } }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  }, { pre: (s) => JK.api('replacement', { service: s.id }) }));
  JK.on('rp-send', (el) => {
    const id = +el.getAttribute('data-id'), why = (document.getElementById('jk-rp') || {}).value || '';
    if (!why.trim()) return JK.toast('توضیح خالی بود. کوتاه بنویس چه مشکلی داری.', 'Warning');
    const done = JK.busy(el);
    return JK.api('replacementRequest', { service: id, reason: why.trim() }).then(r => { JK.toast(fmt.text(r.message)); JK.sheet.close(); }, e => { done(); JK.fail(e); });
  });

  /* ── note (addons-16) ──────────────────────────────────────────── */
  defer(() => K.sheetRoute('note', (s) => {
    const cur = noteOf(s);
    JK.after(() => { const t = document.getElementById('jk-nt'); if (t) t.focus(); });
    return K.sheetHead('یادداشت من', 'فقط خودت می‌بینی.') + textarea('jk-nt', cur, 'یادداشت…', 300) +
      JK.btn('ذخیره', { act: 'nt-save', data: { id: s.id } }) + (cur ? JK.btn('حذف یادداشت', { act: 'nt-clear', data: { id: s.id } }, { type: 'DangerText' }) : '');
  }));
  const noteDone = (id, note, msg) => { K.notes[id] = note || ''; JK.toast(msg); JK.sheet.close(); };
  JK.on('nt-save', (el) => {
    const id = +el.getAttribute('data-id'), v = ((document.getElementById('jk-nt') || {}).value || '').trim();
    if (!v) return JK.toast('یادداشت خالی است. متن یادداشت را بنویس.', 'Warning');
    const done = JK.busy(el);
    return JK.api('serviceNote', { service: id, note: v }).then(r => noteDone(id, r.note, r.clipped ? 'یادداشت به ' + fmt.n(r.max) + ' نویسه کوتاه شد' : 'یادداشت ذخیره شد'), e => { done(); JK.fail(e); });
  });
  JK.on('nt-clear', (el) => {
    const id = +el.getAttribute('data-id'), done = JK.busy(el);
    return JK.api('serviceNote', { service: id, clear: true }).then(() => noteDone(id, '', 'یادداشت حذف شد'), e => { done(); JK.fail(e); });
  });

  /* ── import an old service (addons-15) ─────────────────────────── */
  JK.route('import', () => (K.servicesUnder ? K.servicesUnder() : Promise.resolve('')).then(html => {
    JK.after(() => {
      JK.sheet.open(K.sheetHead('سرویس قبلی‌ات را اضافه کن', 'لینک اشتراک، لینک کامل یکی از کانفیگ‌ها یا UUID کانفیگ را از برنامه‌ات کپی کن و بچسبان؛ نام کاربری تنها کافی نیست.') +
        C.Field({ State: 'Focused', Label: 'لینک اشتراک، کانفیگ یا UUID', Hint: 'اگر روی سرورهای همین فروشگاه باشد، به حسابت اضافه می‌شود.', _cls: '',
          _html: { Value: K.field('id="jk-im" type="text" dir="ltr" enterkeyhint="done" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="لینک اشتراک، کانفیگ یا UUID" placeholder="https://… یا vless://…"') } }) +
        JK.btn('جست‌وجو و افزودن', { act: 'im-send' }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }), K.leave('import'));
      const i = document.getElementById('jk-im'); if (i) i.focus();
    });
    return html;
  }));
  JK.on('im-send', (el) => {
    const v = ((document.getElementById('jk-im') || {}).value || '').trim();
    if (!v) return JK.toast('لینک اشتراک، کانفیگ یا UUID را بچسبان.', 'Warning');
    const done = JK.busy(el);
    return JK.api('serviceImport', { input: v }, { raw: true }).then(r => {
      JK.toast(fmt.text(r.message)); K.keepRoute = true; JK.sheet.close();
      return JK.loadMe().then(() => JK.replace('service', { id: r.service.id }));
    }, e => {
      done(); JK.shared(e);
      if (e && e.code === 'yours' && e.service) { JK.toast(fmt.text(e.error), 'Warning'); K.keepRoute = true; JK.sheet.close(); return JK.replace('service', { id: e.service.id }); }
      JK.fail(e);
    });
  });
})();
