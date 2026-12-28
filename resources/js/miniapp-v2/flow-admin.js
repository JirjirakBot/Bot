/* Flow «admin» (design row admin: admin-00 … admin-11) — the seller's pages inside the mini app.
 *
 * Routes: admin (00 امروز · 11 بدون دسترسی) · admin-receipts (01) · admin-receipt (02 review, 03 reject sheet)
 * · admin-tickets (04) · admin-ticket (05) · admin-stats (06) · admin-refunds (07) · admin-customers (08)
 * · admin-customer (file) · admin-ledger · wallet adjust sheet (09) · admin-panels
 * admin-ledger, admin-panels, the refund-reject sheet, the canned-replies sheet and the deliver sheet have no
 * design screen: they are built from the same components as the screens next to them.
 *
 * Data: MiniAppStaffController / StaffTicketsController / StaffOpsController (`staff*` endpoints). The server
 * is the only authority — `me.isAdmin` only decides whether the entry exists, every endpoint re-asks. A 403
 * `forbidden` / `scope` / `owner` becomes admin-11 with the server's own sentence.
 *
 * Every money action (approve, reject, refund, wallet adjust, deliver) asks JK.confirm first, shows the
 * server's sentence on refusal and refreshes what it changed. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt, esc = JK.esc;

  /* ── small helpers ──────────────────────────────────────────────── */
  const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
  const latin = (s) => String(s == null ? '' : s).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
  /** The server's «۱۴۰۵/۰۸/۲۷ - ۱۰:۲۴» as «۲۷ آبان ۱۴۰۵» and «۱۰:۲۴». */
  const when = (w) => {
    const m = latin(w && w.label).match(/^(\d+)\/(\d+)\/(\d+)(?: - (\d+:\d+))?/);
    if (!m) return { day: (w && w.label) || '', time: '', month: '' };
    return { day: fmt.id(+m[3]) + ' ' + MONTHS[+m[2] - 1] + ' ' + fmt.id(m[1]), time: m[4] ? fmt.id(m[4]) : '', month: MONTHS[+m[2] - 1] + ' ' + fmt.id(m[1]) };
  };
  /** «۳ دقیقه پیش»: how long ago, from the ISO time the server sends. */
  const ago = (w) => {
    if (!w) return '';
    const t = Date.parse(w.iso); if (isNaN(t)) return w.label || '';
    const m = Math.max(0, Math.round((Date.now() - t) / 60000));
    if (m < 1) return 'همین الان';
    if (m < 60) return fmt.n(m) + ' دقیقه پیش';
    if (m < 1440) return fmt.n(Math.floor(m / 60)) + ' ساعت پیش';
    if (m < 43200) return fmt.n(Math.floor(m / 1440)) + ' روز پیش';
    return when(w).day;
  };
  const days = (w) => { const t = w && Date.parse(w.iso); return isNaN(t) || !t ? null : Math.max(0, Math.floor((Date.now() - t) / 86400000)); };
  /** A server label with its leading emoji («📋 همه») without the emoji. */
  const plain = (s) => fmt.text(String(s == null ? '' : s).replace(/^[^\p{L}\p{N}]+/u, '').trim());
  const name = (c) => fmt.text((c && c.name) || 'کاربر');
  const pct = (r) => r == null ? '—' : (r >= 1 ? '+' : '−') + fmt.n(Math.round(Math.abs(r - 1) * 100)) + '٪';
  /** A key for one attempt of a write: 8–64 of [A-Za-z0-9_-], the server's idempotency format. */
  const newKey = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
  const sizeLabel = (b) => b >= 1048576 ? fmt.d(b / 1048576) + ' مگابایت' : fmt.n(Math.max(1, Math.round(b / 1024))) + ' کیلوبایت';
  const abs = (u) => /^https?:/.test(u) ? u : location.origin + u;
  /* A real <input>/<textarea> sits inside a component's text span: the design draws text there, the browser
   * needs its own border, background and padding taken away (one shared reset; the .jk-input class carries the font). */
  /* a host that repaints one list without adding a frame of its own: its children sit in the page's own column */
  const HOST = 'class="jk-contents"';
  const input = (id, attrs, value) => '<input id="' + id + '" class="jk-input" ' + attrs + ' value="' + esc(value || '') + '">';
  const textarea = (id, attrs, value) => '<textarea id="' + id + '" class="jk-input" rows="1" ' + attrs + '>' + esc(value || '') + '</textarea>';

  const isDenied = (e) => !!e && e.status === 403 && ['forbidden', 'scope', 'owner'].includes(e.code);
  /** admin-11 «بدون دسترسی»: the server's sentence, or the design's own when nothing was asked. */
  const denied = (e) => ui.page(
    ui.header('امروز', 'فقط مدیر', 'Plain'),
    C.StateCard({ Title: 'این بخش برای مدیر فروشگاه است', Body: (e && e.error) || 'اگر مدیر هستی، با همان حساب تلگرامِ مدیر وارد شو.', Art: 'lock', _cls: '' }),
    ui.actions(JK.btn('بازگشت به خانه', { root: 'home' })), { gap: 14 });

  /** Register an admin route: a visitor without `isAdmin` and a 403 from any endpoint both land on admin-11. */
  function route(nameOf, render, loading, opts) {
    JK.route(nameOf, (p) => {
      if (JK.me && JK.me.isAdmin === false) return denied();
      let out;
      try { out = render(p || {}); } catch (e) { return Promise.reject(e); }
      return out && typeof out.then === 'function' ? out.catch(e => isDenied(e) ? denied(e) : Promise.reject(e)) : out;
    }, Object.assign({ loading }, opts || {}));
  }
  const skelRows = (n, h) => '<div class="jk-card jk-g12">' + Array.from({ length: n }, () => ui.skel(h || 56, 'md')).join('') + '</div>';
  const skelPage = (title, sub, type, sky) => () => ui.page(ui.header(title, sub, type || 'Plain'), ui.skel(sky ? 104 : 60, 'xl') + skelRows(4), '', sky ? { sky: { tone: 'staff' } } : null);
  const empty = (art, title, body) => C.StateCard({ Tone: 'Surface', Art: art, Title: title, Body: body, _cls: '' });
  const moreBtn = (list, st) => st.more ? JK.btn('نمایش بیشتر', { act: 'adm-more', data: { list } }, { type: 'Secondary' }) : '';
  const row = (iconTone, icon, title, sub, attrs, trailing, micro) =>
    '<div class="jk-row jk-g12"' + (attrs ? ' ' + attrs : '') + '>' + C.IconBox({ Tone: iconTone, Size: 'sm', Icon: icon }) +
    '<div class="jk-col jk-grow"><span class="jk-label">' + esc(title) + '</span><span class="jk-muted">' + esc(sub) + '</span></div>' + (trailing || '') + '</div>';
  const chevron = () => '<svg class="jk-ic jk-muted" width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">' + ((window.JK_ICONS || {}).chevron || '') + '</svg>';
  const group = (rows) => '<div class="jk-list">' + rows.join(C.Divider({ _cls: '' })) + '</div>';
  const kv = (label, value, tone) => C.KeyValueRow({ Tone: tone || 'Default', Label: label, Value: value, _cls: '' });
  const stat = (value, label) => C.Stat({ Value: value, Label: label, _cls: '' });

  /** Paged lists: each keeps its rows in `st`; «نمایش بیشتر» appends the next page and repaints only its own host. */
  const LISTS = {};
  JK.on('adm-more', (el) => {
    const L = LISTS[el.getAttribute('data-list')];
    if (!L) return;
    const done = JK.busy(el);
    return L.load(L.st.page + 1).then(r => { L.st.page = r.page; L.st.more = r.more; L.st.total = r.total; L.st.items = L.st.items.concat(L.pick(r)); L.paint(); }).finally(done);
  });
  function listOf(key, st, load, pick, html) {
    LISTS[key] = { st, load, pick, paint: () => { const h = document.getElementById('adm-' + key); if (h) { h.innerHTML = html(); JK.decorate(h); } } };
  }
  /** A refusal: the server's sentence as a toast; a 409 («already decided») also redraws what it was about. */
  const refused = (e, after) => { JK.fail(e); if (e && e.status === 409 && after) after(); };
  /** Segmented control with any segment on (the component draws the first one on): classes swapped from its own markup. */
  function segmented(labels, active, act) {
    const html = C.Segmented({ Count: String(labels.length), Label: labels[0], Label2: labels[1], Label3: labels[2], Label4: labels[3], _cls: '' });
    const re = /<div class="(\S+) (\S+)" data-l="Segment"><span class="(\S+) jr">/g;
    const m = [...html.matchAll(re)];
    if (m.length < 2) return html;
    let i = -1;
    return html.replace(re, (all, a, b, c) => { i++; const on = i === active; return '<div class="' + (on ? m[0][1] : m[1][1]) + ' ' + b + '" data-l="Segment" data-state="' + (on ? 'On' : 'Off') + '" data-act="' + act + '" data-i="' + i + '" role="button" tabindex="0"><span class="' + (on ? m[0][3] : m[1][3]) + ' jr">'; });
  }

  /* ── admin-00 «امروز» ───────────────────────────────────────────── */
  route('admin', () => JK.api('staffToday').then(t => {
    const scopes = t.scopes || [];
    const stats = scopes.includes('stats') ? JK.api('staffStats', { days: 30 }).catch(() => null) : Promise.resolve(null);
    return stats.then((s) => today(t, s));
  }), () => ui.page(ui.header('امروز', ((JK.me && JK.me.brand) || '') + fmt.sep + 'فقط مدیر', 'Plain'), ui.skel(104, 'xl') + '<div class="jk-split">' + [0, 1, 2].map(() => ui.skel(66, 'xl')).join('') + '</div>' + skelRows(5), '', { gap: 14, sky: { tone: 'staff', art: 'stats' } }));

  function today(t, s) {
    const c = t.counts || {}, scopes = t.scopes || [];
    let body = '';
    if (s) {
      body += C.ValueCard({ Label: 'فروش امروز', Value: fmt.n(s.today.revenue), _cls: '' });
      // A limited admin (only some panels) has no shop-wide figures: no new customers, no average.
      body += '<div class="jk-split">' + stat(fmt.n(s.today.count), 'سفارش') + (s.limited ? '' : stat(fmt.n(s.customers.today), 'مشتری تازه') + stat(pct(s.vsAverage.today), 'از میانگین')) + '</div>';
    }
    const waiting = [];
    const line = (tone, icon, title, n, go) => waiting.push(C.ListItem({ Tone: tone, Trailing: 'Value', Value: fmt.n(n), Title: title, Subtitle: '', 'Show subtitle': false, Icon: icon, _attrs: JK.go_(go), _cls: '' }));
    if ('receipts' in c) line('Cream', 'upload', 'رسید در انتظار بررسی', c.receipts, 'admin-receipts');
    if ('tickets' in c) line('Mint', 'message', 'تیکت منتظر پاسخ', c.tickets, 'admin-tickets');
    if ('refunds' in c) line('Peach', 'refresh', 'درخواست بازگشت وجه', c.refunds, 'admin-refunds');
    if ('panels' in c) line('Rose', 'info', 'سرور در دسترس نیست', c.panels, 'admin-panels');
    if (waiting.length) body += '<span class="jk-label">منتظر تو</span>' + group(waiting);
    const more = [];
    if (scopes.includes('stats')) more.push(C.ListItem({ Tone: 'Lavender', Icon: 'bolt', Title: 'آمار فروش', Subtitle: 'امروز در برابر میانگین ۳۰ روز', _attrs: JK.go_('admin-stats'), _cls: '' }));
    if (scopes.includes('users')) more.push(C.ListItem({ Tone: 'Mint', Icon: 'account', Title: 'مشتری‌ها', Subtitle: 'جست‌وجو با نام، شناسه یا کد پیگیری', _attrs: JK.go_('admin-customers'), _cls: '' }));
    if (more.length) body += '<span class="jk-label">گزارش و مشتری</span>' + group(more);
    if (!body) body = empty('empty', 'فعلاً چیزی منتظر تو نیست', 'هر چیزی که به بخش‌های تو برسد همین‌جا نمایش داده می‌شود.');
    return ui.page(ui.header('امروز', ((JK.me && JK.me.brand) || '') + fmt.sep + 'فقط مدیر', 'Plain'), body, '', { gap: 14, sky: { tone: 'staff', art: 'stats' } });
  }

  // «👤 پرونده‌ی مشتری در ربات» on a ticket: the server hands the start payload only to staff who may open the card.
  JK.on('adm-card-bot', el => { const p = el.dataset.p; if (/^admin_user_\d+$/.test(p || '')) JK.openBot(p); });


  /* ── receipts: admin-01 list · admin-02 review · admin-03 reject ─ */
  const RC = { items: [], page: 0, more: false, total: 0, canDecide: false, reasons: [], loaded: false };
  const loadReceipts = () => JK.api('staffReceipts', { page: 0 }).then(r => {
    Object.assign(RC, { items: r.receipts, page: r.page, more: r.more, total: r.total, canDecide: r.canDecide, reasons: r.reasons || [], loaded: true });
    return r;
  });
  /** The one line under a receipt: how the payment arrived, and when. */
  const receiptNote = (r) => r.railLabel + fmt.sep + ago(r.submitted);
  const receiptRows = () => {
    const list = RC.items;
    if (!list.length) return empty('success', 'رسید بی‌بررسی نمانده', 'هر رسیدی که برسد همین‌جا می‌آید.') + moreBtn('receipts', RC);
    return '<div class="jk-card jk-g12">' + list.map(r => row('Lavender', 'upload', fmt.toman(r.amount) + fmt.sep + name(r.customer), receiptNote(r), JK.go_('admin-receipt', { id: r.id }), chevron())).join(C.Divider({ _cls: '' })) + '</div>' + moreBtn('receipts', RC);
  };
  const receiptsView = () => {
    return ui.page(ui.header('رسیدهای در انتظار', fmt.n(RC.total) + ' رسید', 'Plain'), '<div id="adm-receipts" ' + HOST + '>' + receiptRows() + '</div>');
  };
  route('admin-receipts', () => loadReceipts().then(() => {
    listOf('receipts', RC, (page) => JK.api('staffReceipts', { page }), r => r.receipts, receiptRows);
    return receiptsView();
  }), skelPage('رسیدهای در انتظار', '', 'Plain'));
  JK.on('adm-open-image', (el) => JK.openLink(abs(el.getAttribute('data-url'))));

  /** The receipt from the list in memory, or fetched (a deep link, a refresh): the endpoint is a list, 20 a page. */
  function findReceipt(id) {
    const hit = () => RC.items.find(r => String(r.id) === String(id));
    if (RC.loaded && hit()) return Promise.resolve(hit());
    const walk = (first) => (first ? loadReceipts() : JK.api('staffReceipts', { page: RC.page + 1 }).then(r => { RC.items = RC.items.concat(r.receipts); RC.page = r.page; RC.more = r.more; }))
      .then(() => hit() || (RC.more ? walk(false) : null));
    return walk(true);
  }
  route('admin-receipt', (p) => findReceipt(p.id).then(r => {
    if (!r) return ui.page(ui.header('بررسی رسید', '', 'Plain'), empty('success', 'این رسید دیگر در صف نیست', 'قبلاً بررسی شده است.'), ui.actions(JK.btn('بازگشت به رسیدها', { act: 'adm-rc-back' })));
    const cu = r.customer;
    const photo = r.hasImage && r.image
      /* the receipt frame is 350×260 in design: a one-off size, with the design's own tokens */
      ? '<div class="jk-photo" ' + JK.act_('adm-open-image', { url: r.image }) + ' aria-label="باز کردن عکس رسید"><img src="' + esc(r.image) + '" alt="عکس رسید"></div>'
      : '<div class="jk-photo" style="flex-direction:column;gap:8px">' + C.IconBox({ Tone: 'Lavender', Size: 'lg', Icon: 'upload' }) + '<span class="jk-muted">عکسی برای این رسید ثبت نشده</span></div>';
    const rows = [kv('مبلغ درخواست', fmt.toman(r.amount))];
    rows.push(kv('روش پرداخت', r.railLabel));
    if (r.tracking) rows.push(kv('کد پیگیری سفارش', fmt.id(r.tracking)));
    if (r.txid) rows.push(kv('شناسه تراکنش', r.txid));
    rows.push(kv('زمان ثبت', when(r.submitted).day + (when(r.submitted).time ? fmt.sep + when(r.submitted).time : '')));
    const sub = [cu.username ? '@' + cu.username : null, cu.phone, cu.banned ? 'مسدود است' : null].filter(Boolean).join(fmt.sep) || 'شناسه ' + fmt.id(cu.telegramId || '');
    const body = photo + '<div class="jk-card jk-g8">' + rows.join('') + '</div>' +
      '<div class="jk-list">' + C.ListItem({ Tone: 'Lavender', Icon: 'account', Title: 'پرونده‌ی مشتری', Subtitle: sub, _attrs: JK.act_('adm-open-customer', { tg: cu.telegramId || '' }), _cls: '' }) + '</div>' +
      (RC.canDecide ? '' : C.Note({ Tone: 'Cream', Title: 'فقط مشاهده', Body: 'تصمیم این رسید با مسئول بررسی رسیدهاست.', _cls: '' }));
    const bar = RC.canDecide ? ui.actions(JK.btn(r.topup ? 'تأیید و شارژ کیف پول' : 'تأیید و فعال‌سازی', { act: 'adm-approve', data: { id: r.id } }), JK.btn('رد رسید…', { act: 'adm-reject-open', data: { id: r.id } }, { type: 'DangerText' })) : '';
    return ui.page(ui.header('بررسی رسید', name(cu) + fmt.sep + (r.topup ? 'شارژ ' : (r.title ? r.title + fmt.sep : '')) + fmt.toman(r.amount), 'Plain'), body, bar);
  }), skelPage('بررسی رسید', '', 'Plain'));
  JK.on('adm-rc-back', () => JK.back());

  const settledReceipt = (id) => { RC.items = RC.items.filter(r => String(r.id) !== String(id)); RC.total = Math.max(0, RC.total - 1); };
  JK.on('adm-approve', (el) => {
    const id = el.getAttribute('data-id'), r = RC.items.find(x => String(x.id) === String(id));
    if (!r) return;
    return JK.confirm('تأیید رسید ' + fmt.toman(r.amount) + ' از ' + name(r.customer) + '؟ ' + (r.topup ? 'کیف پول مشتری شارژ می‌شود.' : 'سفارش فعال می‌شود.')).then(ok => {
      if (!ok) return;
      const done = JK.busy(el), here = JK.here();
      return JK.api('staffReceiptApprove', { id: r.id }).then(res => {
        settledReceipt(r.id);
        JK.toast(res.topup ? 'رسید تأیید شد و کیف پول شارژ شد' + (res.cashback ? fmt.sep + fmt.toman(res.cashback) + ' هدیه' : '') : 'رسید تأیید شد و سفارش فعال شد');
        if (here()) JK.back();
      }, e => { done(); refused(e, () => { settledReceipt(r.id); if (here()) JK.back(); }); });
    });
  });

  /** admin-03: the reasons the shop's bot has; the block button appears only beside a fraud reason. */
  const RJ = { id: null, code: null };
  const rejectSheet = () => {
    const sel = RC.reasons.find(x => x.code === RJ.code);
    const items = RC.reasons.map(x => C.ListItem(Object.assign({ Tone: x.fraud ? 'Rose' : 'Cream', Icon: 'info', Title: fmt.text(x.label), Subtitle: '', 'Show subtitle': false, _attrs: JK.act_('adm-reject-pick', { code: x.code }) + ' data-code="' + esc(x.code) + '"', _cls: '' },
      RJ.code === x.code ? { Trailing: 'Value', Value: '✓' } : {})));
    return C.SheetHeader({ Title: 'رد رسید', Subtitle: 'دلیل برای مشتری فرستاده می‌شود.', _cls: '' }) +
      group(items) +
      JK.btn('رد رسید', { act: 'adm-reject', data: { block: '0' } }, { type: 'Danger', disabled: !sel }) +
      (sel && sel.fraud ? JK.btn('رد و مسدود کردن مشتری', { act: 'adm-reject', data: { block: '1' } }, { type: 'DangerText' }) : '') +
      JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  };
  JK.on('adm-reject-open', (el) => { RJ.id = el.getAttribute('data-id'); RJ.code = null; JK.sheet.open(rejectSheet()); });
  JK.on('adm-reject-pick', (el) => { RJ.code = el.getAttribute('data-code'); JK.sheet.update(rejectSheet()); });
  JK.on('adm-reject', (el) => {
    const sel = RC.reasons.find(x => x.code === RJ.code), block = el.getAttribute('data-block') === '1';
    if (!sel) return;
    const r = RC.items.find(x => String(x.id) === String(RJ.id));
    return JK.confirm((block ? 'رد رسید و مسدود کردن ' + (r ? name(r.customer) : 'مشتری') : 'رد رسید') + ' با دلیل «' + sel.label + '»؟ این دلیل برای مشتری فرستاده می‌شود.').then(ok => {
      if (!ok) return;
      const done = JK.busy(el), here = JK.here();
      return JK.api('staffReceiptReject', { id: RJ.id, reason: sel.code, block }).then(res => {
        settledReceipt(RJ.id);
        JK.sheet.close();
        JK.toast(res.adminProtected ? 'رسید رد شد؛ این مشتری ادمین است و مسدود نشد' : res.blocked ? 'رسید رد شد و مشتری مسدود شد' : 'رسید رد شد', res.adminProtected ? 'Warning' : 'Success');
        if (here()) JK.back();
      }, e => { done(); refused(e, () => { JK.sheet.close(); settledReceipt(RJ.id); if (here()) JK.back(); }); });
    });
  });

  /** «پرونده‌ی مشتری» from a receipt: the receipt carries the Telegram id, the file is keyed by the customer's own id. */
  JK.on('adm-open-customer', (el) => {
    const tg = el.getAttribute('data-tg');
    if (!tg) return;
    return JK.api('staffCustomerSearch', { q: tg, page: 0 }).then(r => {
      const hit = (r.customers || []).find(c => String(c.telegramId) === String(tg)) || (r.customers || [])[0];
      if (!hit) return JK.toast('این مشتری پیدا نشد.', 'Warning');
      JK.go('admin-customer', { id: hit.id });
    }, e => JK.fail(e));
  });

  /* ── tickets: admin-04 queue · admin-05 thread ──────────────────── */
  const TQ = { items: [], page: 0, more: false, total: 0, filter: 'all', slaHours: 0 };
  const TICKET = { open: ['Open', 'باز'], pending: ['Answered', 'پاسخ داده شد'], closed: ['Closed', 'بسته'] };
  const ticketCards = () => {
    if (!TQ.items.length && TQ.filter === 'arch') return empty('success', 'آرشیو خالی است', 'تیکتی که آرشیو کنید این‌جا می‌ماند.');
    if (!TQ.items.length) return empty('success', 'تیکتی در این صف نیست', 'تیکت تازه که برسد همین‌جا می‌آید.');
    return TQ.items.map(t => {
      const [state, label] = TICKET[t.status] || TICKET.open;
      const meta = [name(t.customer), 'تیکت ' + fmt.id(t.id), ago(t.last), t.assigned === 'me' ? 'مال من' : t.assigned === 'other' ? 'دست همکار' : null].filter(Boolean).join(fmt.sep);
      const hint = t.waiting && TQ.filter !== 'arch' ? (t.waitingHours > 0 ? 'پاسخ بده' + fmt.sep + fmt.n(t.waitingHours) + ' ساعت منتظر' : 'پاسخ بده') : 'مشاهده گفتگو';
      return C.TicketCard({ Status: state, Subject: fmt.text(t.subject || 'بدون عنوان'), Meta: meta, l: hint, Label: t.late ? 'دیرکرد' : label, _attrs: JK.go_('admin-ticket', { id: t.id }), _cls: '' });
    }).join('') + moreBtn('tickets', TQ);
  };
  route('admin-tickets', (p) => JK.api('staffTickets', { filter: p.filter || 'all', page: 0 }).then(r => {
    Object.assign(TQ, { items: r.tickets, page: r.page, more: r.more, total: r.total, filter: r.filter || p.filter || 'all', slaHours: r.slaHours });
    listOf('tickets', TQ, (page) => JK.api('staffTickets', { filter: TQ.filter, page }), x => x.tickets, ticketCards);
    const chips = (r.filters || []).map(f => C.FilterChip({ State: f.key === TQ.filter ? 'On' : 'Off', Label: plain(f.label), _attrs: JK.act_('adm-tfilter', { f: f.key }) })).join('');
    return ui.page(ui.header(TQ.filter === 'arch' ? 'آرشیو تیکت‌ها' : 'تیکت‌ها', fmt.n(r.total) + ' تیکت', 'Plain'), '<div class="jk-filters">' + chips + '</div><div id="adm-tickets" ' + HOST + '>' + ticketCards() + '</div>');
  }), skelPage('تیکت‌ها', '', 'Plain'));
  JK.on('adm-tfilter', (el) => JK.replace('admin-tickets', { filter: el.getAttribute('data-f') }));

  const TH = { id: null, note: false, key: null, noteKey: null, file: null, canned: [], emoji: false, messages: [], reactions: [], draft: '' };
  const staffMessageOf = (id) => TH.messages.find(m => String(m.id) === String(id));
  const message = (m) => {
    const w = when(m.when);
    const act = JK.act_('adm-ticket-message', { id: m.id });
    if (m.internal) return C.Note({ Tone: 'Cream', Title: 'یادداشت داخلی' + (m.author ? fmt.sep + m.author : ''), Body: fmt.text(m.body || ''), _attrs: act, _cls: '' });
    const mine = m.sender === 'admin';
    const who = mine ? (m.author || 'پشتیبانی') : 'مشتری';
    const att = m.att ? C.ChatAttachment({ File: m.att.name, Action: (m.att.image ? 'عکس پیوست · مشاهده' : 'فایل · دانلود') + (m.att.size ? fmt.sep + sizeLabel(m.att.size) : ''), _attrs: JK.act_('adm-open-image', { url: m.att.url }), _cls: '' }) : '';
    const meta = [w.time, who, m.edited && 'ویرایش‌شده', mine && m.read && 'خوانده شد', m.reaction, m.staffReaction].filter(Boolean).join(fmt.sep);
    const side = mine ? 'Me' : 'Support';
    const bubble = m.body || !att ? C.ChatBubble({ Side: side, b: fmt.text(m.body || '—'), m: meta, _attrs: act, _cls: mine ? '' : 'jk-end' }) : '';
    return bubble + (att ? '<div class="jk-row">' + att + '</div>' : '') +
      (!bubble && att ? '<button type="button" class="jk-link" ' + act + '>گزینه‌های پیام</button>' : '');
  };
  const composer = () => {
    const f = TH.file;
    return (TH.emoji ? C.EmojiPanel({ _cls: '' }) : '') +
      (f ? C.AttachmentChosen({ Trailing: 'Remove', Icon: 'paperclip', Title: f.name, Sub: sizeLabel(f.size), _attrs: JK.act_('adm-unfile'), _cls: '' }) : '') +
      C.Composer({ Label: TH.note ? 'ثبت یادداشت' : 'ارسال', _html: { Value: textarea('adm-ta', 'inputmode="text" aria-label="' + (TH.note ? 'یادداشت داخلی' : 'پاسخ به مشتری') + '" placeholder="' + (TH.note ? 'یادداشت برای همکاران…' : 'پاسخ خود را بنویسید…') + '"') }, _cls: '' });
  };
  route('admin-ticket', (p) => { const here = JK.here(); return JK.api('staffTicket', { id: p.id }).then(r => {
    if (!here()) return '';   // a slow answer for a ticket already left must not become the one the composer writes to
    const t = r.ticket;
    if (TH.id !== t.id) Object.assign(TH, { id: t.id, note: false, key: null, noteKey: null, file: null, emoji: false, draft: '' });
    TH.messages = t.messages;
    TH.reactions = r.reactions || [];
    let day = '', thread = '';
    t.messages.forEach(m => { const w = when(m.when); if (w.day !== day) { day = w.day; thread += '<span class="jk-micro jk-center">' + esc(day) + '</span>'; } thread += message(m); });
    const chips = [
      C.FilterChip({ State: 'On', Label: 'پاسخ آماده', _attrs: JK.act_('adm-canned') }),
      C.FilterChip({ State: TH.note ? 'On' : 'Off', Label: 'یادداشت داخلی', _attrs: JK.act_('adm-note-mode') }),
      t.status === 'closed' ? '' : C.FilterChip({ State: 'Off', Label: 'بستن تیکت', _attrs: JK.act_('adm-close', { id: t.id }) }),
      t.status === 'closed' ? '' : C.FilterChip({ State: 'Off', Label: t.archived ? 'برگرداندن به صف' : 'آرشیو', _attrs: JK.act_('adm-archive', { id: t.id, a: t.archived ? '0' : '1' }) }),
      r.customerCard ? C.FilterChip({ State: 'Off', Label: '👤 پرونده‌ی مشتری در ربات', _attrs: JK.act_('adm-card-bot', { p: r.customerCard }) }) : '',
    ].join('');
    const svc = t.service ? C.Note({ Tone: 'Lavender', Title: 'سرویس مرتبط' + fmt.sep + t.service.label, Body: [t.service.panel, t.service.expires && t.service.expires.label ? 'تا ' + when(t.service.expires).day : null].filter(Boolean).join(fmt.sep) || '—', _cls: '' }) : '';
    JK.after(() => {
      if (TH.draft) {
        const ta = document.getElementById('adm-ta');
        if (ta) { ta.value = TH.draft; fit(ta); }
        TH.draft = '';
      }
      window.scrollTo(0, document.body.scrollHeight);
    });
    return ui.page(ui.header('تیکت ' + fmt.id(t.id), name(t.customer) + fmt.sep + fmt.text(t.subject || 'بدون عنوان'), 'Plain'),
      svc + thread + '<div class="jk-filters">' + chips + '</div>',
      '<div id="adm-composer">' + composer() + '</div><input type="file" id="adm-file" class="jk-sr" tabindex="-1" aria-label="پیوست">');
  }); }, skelPage('تیکت', '', 'Plain'));

  JK.on('adm-ticket-message', (el) => {
    const m = staffMessageOf(el.getAttribute('data-id'));
    if (!m) return;
    const reactions = m.internal ? '' : '<div class="jk-filters">' + TH.reactions.map(emoji =>
      '<button type="button" class="jk-staff-reaction" aria-pressed="' + (emoji === m.staffReaction) + '" ' +
      JK.act_('adm-ticket-react', { id: m.id, emoji }) + '>' + esc(emoji) + '</button>').join('') + '</div>';
    const copy = m.body ? C.ListItem({ Title: 'کپی متن', 'Show subtitle': false, Icon: 'copy', _attrs: JK.act_('adm-ticket-copy', { id: m.id }), _cls: '' }) : '';
    JK.sheet.open(C.SheetHeader({ Title: m.internal ? 'یادداشت داخلی' : 'پیام تیکت', _cls: '' }) +
      reactions + (copy ? group([copy]) : '') + JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  JK.on('adm-ticket-copy', (el) => {
    const m = staffMessageOf(el.getAttribute('data-id'));
    JK.sheet.close();
    if (m && m.body) JK.copy(m.body, 'متن کپی شد');
  });
  JK.on('adm-ticket-react', (el) => {
    const m = staffMessageOf(el.getAttribute('data-id')), emoji = el.getAttribute('data-emoji');
    if (!m || m.internal || !TH.reactions.includes(emoji) || TH.reacting) return;
    const thread = JK.current();
    TH.reacting = true;
    return JK.api('staffTicketReact', { id: TH.id, message: m.id, emoji: emoji === m.staffReaction ? '' : emoji }).then(() => {
      if (JK.current() !== thread) return;
      TH.draft = document.getElementById('adm-ta')?.value || '';
      JK.sheet.close();
      return JK.refresh();
    }, JK.fail).finally(() => { TH.reacting = false; });
  });

  const repaintComposer = () => {
    const host = document.getElementById('adm-composer'); if (!host) return;
    const ta = document.getElementById('adm-ta'), v = ta ? ta.value : '';
    host.innerHTML = composer(); JK.decorate(host);
    const nt = document.getElementById('adm-ta'); if (nt) { nt.value = v; fit(nt); }
  };
  const fit = (ta) => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 160) + 'px'; };
  document.addEventListener('input', (ev) => { if (ev.target && ev.target.id === 'adm-ta') fit(ev.target); });
  document.addEventListener('change', (ev) => {
    if (ev.target && ev.target.id === 'adm-file') { TH.file = ev.target.files && ev.target.files[0] || null; TH.key = null; repaintComposer(); }
  });
  /* The composer's own icons, found by layer name: first the emoji panel, second the file picker; its button sends. */
  document.addEventListener('click', (ev) => {
    if (!ev.target.closest) return;
    const comp = ev.target.closest('#adm-composer .c-Composer');   // the customer's own thread draws the same component
    if (comp) {
      const box = ev.target.closest('[data-l="IconBox"]'), btn = ev.target.closest('[data-l="Button"]');
      if (box) { ev.preventDefault(); const i = [...comp.querySelectorAll('[data-l="IconBox"]')].indexOf(box); if (i === 0) { TH.emoji = !TH.emoji; repaintComposer(); } else { const f = document.getElementById('adm-file'); if (f) f.click(); } }
      else if (btn) { ev.preventDefault(); JK.haptic('tap'); Promise.resolve(send()).catch(JK.fail); }
      return;
    }
    const em = ev.target.closest('#adm-composer .c-EmojiPanel .je, #adm-composer .c-EmojiPanel span');
    if (em) { const ta = document.getElementById('adm-ta'), g = (em.textContent || '').trim(); if (ta && g && g.length <= 8) { ev.preventDefault(); ta.setRangeText(g, ta.selectionStart, ta.selectionEnd, 'end'); ta.focus(); } }
  });
  JK.on('adm-unfile', () => { TH.file = null; TH.key = null; repaintComposer(); });
  JK.on('adm-note-mode', () => { TH.note = !TH.note; repaintComposer(); });
  JK.on('adm-canned', () => JK.api('staffCanned').then(r => {
    TH.canned = r.replies || [];
    const items = TH.canned.map(x => C.ListItem({ Tone: 'Lavender', Icon: 'message', Title: fmt.text(x.title), Subtitle: fmt.text(x.body), _attrs: JK.act_('adm-canned-pick', { i: x.index }), _cls: '' }));
    JK.sheet.open(C.SheetHeader({ Title: 'پاسخ آماده', Subtitle: 'متن را انتخاب کن تا در جعبه‌ی پاسخ بنشیند.', _cls: '' }) +
      (items.length ? group(items) : empty('empty', 'پاسخ آماده‌ای نیست', 'پاسخ‌های آماده را از ربات اضافه کن.')) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }));
  }));
  JK.on('adm-canned-pick', (el) => {
    const x = TH.canned.find(c => String(c.index) === el.getAttribute('data-i')), ta = document.getElementById('adm-ta');
    JK.sheet.close();
    if (x && ta) { ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + x.body; fit(ta); ta.focus(); }
  });

  /** Send a reply (text, a file, or both) or an internal note. One idempotency key per attempt, kept only while the outcome is unknown (the network dropped). */
  function send() {
    const ta = document.getElementById('adm-ta'), text = ta ? ta.value.trim() : '';
    if (!text && !(TH.file && !TH.note)) return JK.toast(TH.note ? 'یادداشت خالی است.' : 'متن پیام خالی است.', 'Warning');
    if (TH.sending) return;
    TH.sending = true;
    const wasNote = TH.note;
    const keyName = TH.note ? 'noteKey' : 'key';
    TH[keyName] = TH[keyName] || newKey();
    let call;
    if (TH.note) call = JK.api('staffTicketNote', { id: TH.id, body: text, key: TH.noteKey });
    else { const fd = new FormData(); fd.append('id', TH.id); fd.append('body', text); fd.append('key', TH.key); if (TH.file) fd.append('file', TH.file); call = JK.api('staffTicketReply', fd); }
    return call.then(r => {
      TH.sending = false; TH.key = TH.noteKey = null; TH.file = null; TH.note = false;
      if (r.warning) JK.toast(r.warning, 'Warning'); else JK.toast(wasNote ? 'یادداشت ثبت شد' : 'پیام برای مشتری فرستاده شد');
      return JK.refresh();
    }, e => {
      TH.sending = false;
      if (e && e.status === 409 && e.code === 'duplicate') { TH.key = TH.noteKey = null; JK.toast(e.error, 'Warning'); return JK.refresh(); }
      // Only a dropped connection leaves the outcome unknown; any answer from the server means the next attempt is a new one.
      if (!(e && e.status === 0)) TH[keyName] = null;
      JK.fail(e);
    });
  }
  // Off the queue, not closed: nothing is sent to the customer, and their next message brings it back.
  JK.on('adm-archive', (el) => {
    const on = el.getAttribute('data-a') === '1';
    const done = JK.busy(el), here = JK.here();
    return JK.api('staffTicketArchive', { id: el.getAttribute('data-id'), archived: on }).then(() => { JK.toast(on ? 'آرشیو شد؛ با پیام تازه‌ی مشتری برمی‌گردد' : 'به صف برگشت'); if (here()) JK.back(); }, e => { done(); JK.fail(e); });
  });
  JK.on('adm-close', (el) => JK.confirm('این تیکت بسته شود؟ مشتری هم باخبر می‌شود.').then(ok => {
    if (!ok) return;
    const done = JK.busy(el), here = JK.here();
    return JK.api('staffTicketClose', { id: el.getAttribute('data-id') }).then(r => { JK.toast(r.already ? 'این تیکت از قبل بسته بود' : 'تیکت بسته شد'); if (here()) JK.back(); }, e => { done(); JK.fail(e); });
  }));

  /* ── admin-06 «آمار» ────────────────────────────────────────────── */
  const ST = { data: null, by: {}, period: 'today' };
  const PERIODS = [['today', 'امروز', 'امروز', 'فروش امروز'], ['yesterday', 'دیروز', 'دیروز', 'فروش دیروز'], ['last7', '۷ روز', '۷ روز اخیر', 'فروش ۷ روز'], ['last30', '۳۰ روز', '۳۰ روز اخیر', 'فروش ۳۰ روز']];
  function statsView() {
    const s = ST.data, i = Math.max(0, PERIODS.findIndex(p => p[0] === ST.period)), w = s[PERIODS[i][0]];
    const third = s.limited ? '' : ST.period === 'today' || ST.period === 'yesterday' ? stat(pct(s.vsAverage[ST.period]), 'از میانگین') : stat(fmt.n(w.free), 'سفارش رایگان');
    const basket = w.count > 0 ? fmt.tile(Math.round(w.revenue / w.count)) : '—';
    const maxOrders = Math.max(1, ...s.byPlan.map(x => x.orders));
    const plans = s.byPlan.length ? '<div class="jk-card jk-g10">' + s.byPlan.map(x =>
      '<div class="jk-row"><span class="jk-label jk-grow">' + esc(fmt.text(x.label)) + '</span><span class="jk-muted">' + fmt.n(x.orders) + ' سفارش</span></div>' +
      C.ProgressBar({ Tone: 'Primary', _attrs: 'data-pct="' + Math.max(2, Math.round(x.orders / maxOrders * 100)) + '"', _cls: '' })).join('') + '</div>' : '';
    const rails = s.byRail.length ? '<div class="jk-card jk-g8">' + s.byRail.map(x => kv(fmt.text(x.label), fmt.toman(x.amount))).join('') + '</div>' : '';
    const sources = s.bySource.length ? '<div class="jk-card jk-g8">' + s.bySource.map(x => kv(fmt.text(x.label), fmt.n(x.orders) + ' سفارش' + fmt.sep + fmt.toman(x.revenue))).join('') + '</div>' : '';
    JK.after((app) => app.querySelectorAll('.c-ProgressBar[data-pct]').forEach(b => { const f = b.querySelector('[data-l="fill"]'); if (f) f.style.width = b.getAttribute('data-pct') + '%'; }));
    return ui.page(ui.header('آمار فروش', s.limited ? PERIODS[i][2] + fmt.sep + 'پنل‌های شما' : ST.period === 'today' ? 'امروز در برابر میانگین ۳۰ روز' : PERIODS[i][2], 'Plain'),
      C.ValueCard({ Label: PERIODS[i][3], Value: fmt.n(w.revenue), _cls: '' }) + segmented(PERIODS.map(p => p[1]), i, 'adm-period') +
      '<div class="jk-split">' + stat(fmt.n(w.count), 'سفارش') + stat(basket, 'میانگین سبد') + third + '</div>' +
      (plans ? '<span class="jk-label">به تفکیک پلن</span>' + plans : '') +
      (rails ? '<span class="jk-label">به تفکیک روش پرداخت</span>' + rails : '') +
      (sources ? '<span class="jk-label">به تفکیک کانال فروش</span>' + sources : ''), '', { sky: { tone: 'staff', art: 'stats' } });
  }
  route('admin-stats', (p) => {
    if (p.period) ST.period = p.period;
    const period = ST.period, had = ST.by[period];
    if (had && Date.now() - had.at < 60000 && !p.fresh) { ST.data = had.data; return statsView(); }
    return JK.api('staffStats', { days: 30, period }).then(r => { ST.by[period] = { data: r, at: Date.now() }; ST.data = (ST.by[ST.period] || ST.by[period]).data; return statsView(); });
  }, skelPage('آمار فروش', 'امروز در برابر میانگین ۳۰ روز', 'Plain', true));
  JK.on('adm-period', (el) => JK.replace('admin-stats', { period: PERIODS[+el.getAttribute('data-i')][0] }));

  /* ── admin-07 «بازگشت وجه» ──────────────────────────────────────── */
  const RF = { items: [], page: 0, more: false, total: 0, reasons: [] };
  const refundCards = () => {
    if (!RF.items.length) return empty('success', 'درخواست بازگشتی در انتظار نیست', 'درخواست تازه که برسد همین‌جا می‌آید.');
    return RF.items.map(q => {
      const used = q.unusedPercent != null ? fmt.n(q.unusedPercent) + '٪ مصرف‌نشده' : null, d = days(q.purchased);
      const sub = [used, d === null ? null : d === 0 ? 'امروز خریده شده' : fmt.n(d) + ' روز از خرید', q.renewal ? 'تمدید' : null].filter(Boolean).join(fmt.sep);
      const badge = q.suggested ? C.Badge({ Tone: 'Warning', Label: fmt.n(q.suggested), _cls: '' }) : C.Badge({ Tone: 'Neutral', Label: fmt.n(q.paid), _cls: '' });
      const split = [
        q.suggested ? JK.btn('تأیید ' + fmt.n(q.suggested), { act: 'adm-refund', data: { id: q.id, d: 'approve' } }, { cls: '' }) : '',
        q.canFull ? JK.btn('بازگشت کامل', { act: 'adm-refund', data: { id: q.id, d: 'full' } }, { type: q.suggested ? 'Secondary' : 'Primary' }) : '',
      ].filter(Boolean);
      return '<div class="jk-card jk-g10">' +
        '<div class="jk-row jk-g12"><div class="jk-col jk-grow"><span class="jk-label">' + esc(fmt.text(q.service || 'سرویس') + fmt.sep + name(q.customer)) + '</span><span class="jk-muted">' + esc(sub || ('پرداخت ' + fmt.toman(q.paid))) + '</span></div>' + badge + '</div>' +
        (q.reason ? '<span class="jk-muted">«' + esc(fmt.text(q.reason)) + '»</span>' : '') +
        (q.hold ? C.Note({ Tone: 'Peach', Title: 'فقط رد کردن ممکن است', Body: fmt.text(q.hold), _cls: '' }) : '') +
        (split.length ? '<div class="jk-split">' + split.join('') + '</div>' : '') +
        JK.btn('رد با توضیح…', { act: 'adm-refund-reject', data: { id: q.id } }, { type: 'DangerText' }) + '</div>';
    }).join('') + moreBtn('refunds', RF);
  };
  route('admin-refunds', () => JK.api('staffRefunds', { page: 0 }).then(r => {
    Object.assign(RF, { items: r.requests, page: r.page, more: r.more, total: r.total, reasons: r.reasons || [] });
    listOf('refunds', RF, (page) => JK.api('staffRefunds', { page }), x => x.requests, refundCards);
    return ui.page(ui.header('درخواست‌های بازگشت وجه', fmt.n(r.total) + ' درخواست', 'Plain'), '<div id="adm-refunds" ' + HOST + '>' + refundCards() + '</div>');
  }), skelPage('درخواست‌های بازگشت وجه', '', 'Plain'));
  const refundDone = (res) => {
    const notes = res.notes && res.notes.length ? fmt.sep + [].concat(res.notes).join(' ') : '';
    JK.toast((res.partial ? 'بازگشت جزئی ' : 'بازگشت ') + fmt.toman(res.refunded) + ' ثبت شد' + notes, notes ? 'Warning' : 'Success');
    return JK.refresh();
  };
  JK.on('adm-refund', (el) => {
    const q = RF.items.find(x => String(x.id) === el.getAttribute('data-id')), kind = el.getAttribute('data-d');
    if (!q) return;
    const amount = kind === 'full' ? q.paid : q.suggested;
    return JK.confirm((kind === 'full' ? 'بازگشت کامل ' : 'بازگشت ') + fmt.toman(amount) + ' به ' + name(q.customer) + '؟ مبلغ به کیف پول مشتری برمی‌گردد و سرویس بسته می‌شود.').then(ok => {
      if (!ok) return;
      const done = JK.busy(el);
      // `expect` is the sum the admin read and confirmed: if the request moved meanwhile the server answers 409 `amount_changed` with the fresh one.
      return JK.api('staffRefundDecide', { id: q.id, decision: kind, expect: amount }).then(refundDone, e => {
        done();
        if (e && e.status === 409 && e.code === 'amount_changed') {
          const at = RF.items.findIndex(x => x.id === q.id);
          if (at >= 0 && e.request) { RF.items[at] = e.request; const h = document.getElementById('adm-refunds'); if (h) { h.innerHTML = refundCards(); JK.decorate(h); } else JK.refresh(); } else JK.refresh();
          return JK.toast('مبلغ بازگشت تغییر کرد؛ دوباره بررسی کن', 'Warning');
        }
        refused(e, () => JK.refresh());
      });
    });
  });
  JK.on('adm-refund-reject', (el) => {
    const q = RF.items.find(x => String(x.id) === el.getAttribute('data-id'));
    if (!q) return;
    RF.rejecting = q.id;
    JK.sheet.open(C.SheetHeader({ Title: 'رد درخواست', Subtitle: name(q.customer) + fmt.sep + 'توضیح برای مشتری فرستاده می‌شود (اختیاری).', _cls: '' }) +
      (RF.reasons || []).map(x => JK.btn(x.label, { act: 'adm-refund-reason', data: { text: x.text } }, { type: 'Secondary' })).join('') +
      C.TextArea({ State: 'Focused', _html: { Value: textarea('adm-rnote', 'maxlength="500" aria-label="توضیح برای مشتری" placeholder="دلیل رد را بنویس…"') }, _cls: '' }) +
      JK.btn('رد درخواست', { act: 'adm-refund-reject-go' }, { type: 'Danger' }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  JK.on('adm-refund-reason', (el) => {
    const box = document.getElementById('adm-rnote');
    if (box) { box.value = el.getAttribute('data-text') || ''; box.focus(); }
  });
  JK.on('adm-refund-reject-go', (el) => {
    const note = (document.getElementById('adm-rnote') || {}).value || '';
    return JK.confirm('این درخواست بازگشت وجه رد شود؟').then(ok => {
      if (!ok) return;
      const done = JK.busy(el);
      return JK.api('staffRefundDecide', { id: RF.rejecting, decision: 'reject', note: note.trim() }).then(() => { JK.sheet.close(); JK.toast('درخواست رد شد'); return JK.refresh(); }, e => { done(); refused(e, () => { JK.sheet.close(); JK.refresh(); }); });
    });
  });

  /* ── customers: admin-08 search · admin-customer file · ledger · admin-09 wallet adjust ─ */
  const CU = { cur: null, items: [], page: 0, more: false, total: 0, q: '', timer: null };
  const joined = (c) => c.joined && c.joined.label ? 'عضو از ' + when(c.joined).month : '';
  const fileCard = (c) => '<div class="jk-card jk-raised jk-g10"><div class="jk-row jk-g12">' + C.Avatar({ Initial: (name(c).trim()[0] || '؟') }) +
    '<div class="jk-col jk-grow"><span class="jk-title">' + esc(name(c)) + '</span><span class="jk-muted">' + esc([fmt.id(c.telegramId || ''), joined(c)].filter(Boolean).join(fmt.sep)) + '</span></div>' +
    (c.banned ? C.Badge({ Tone: 'Danger', Label: 'مسدود', _cls: '' }) : '') + '</div></div>';
  function fileView(c, extras) {
    CU.cur = c;
    const svc = c.services || { active: 0, total: 0, recent: [] };
    const actions = group([
      C.ListItem({ Tone: 'Mint', Icon: 'wallet', Title: 'تنظیم اعتبار', Subtitle: 'افزودن یا کم‌کردن از کیف پول', _attrs: JK.act_('adm-adjust-open', { id: c.id }), _cls: '' }),
      C.ListItem({ Icon: 'transfer', Title: 'گردش کیف پول', Subtitle: '', 'Show subtitle': false, _attrs: JK.go_('admin-ledger', { id: c.id }), _cls: '' }),
      C.ListItem({ Icon: 'server', Title: 'سرویس‌ها', Subtitle: fmt.n(svc.active) + ' فعال' + fmt.sep + fmt.n(Math.max(0, svc.total - svc.active)) + ' غیرفعال', _attrs: JK.act_('adm-services', { id: c.id }), _cls: '' }),
    ]);
    const wallet = (c.wallet && c.wallet.total) || 0;
    let out = fileCard(c) + '<div class="jk-split">' + stat(fmt.n(svc.active), 'سرویس فعال') + stat(fmt.tile(wallet), 'کیف پول') + stat(fmt.n((c.orders && c.orders.count) || 0), 'سفارش') + '</div>' + actions;
    if (extras) {
      const rows = [];
      if (c.phone) rows.push(kv('شماره تماس', fmt.id(c.phone)));
      if (c.username) rows.push(kv('نام کاربری', '@' + c.username));
      if (c.group) rows.push(kv('گروه', c.group));
      rows.push(kv('کیف پول', fmt.toman(wallet) + (c.wallet && c.wallet.gift ? fmt.sep + 'هدیه ' + fmt.n(c.wallet.gift) : '')));
      rows.push(kv('پرداخت‌ها', fmt.n(c.payments.count) + fmt.sep + fmt.toman(c.payments.total)));
      rows.push(kv('سفارش‌ها', fmt.n(c.orders.count) + fmt.sep + fmt.toman(c.orders.total)));
      if (c.receipts && (c.receipts.rejected || c.receipts.suspicious)) rows.push(kv('رسید ردشده', fmt.n(c.receipts.rejected) + (c.receipts.suspicious ? fmt.sep + 'مشکوک ' + fmt.n(c.receipts.suspicious) : ''), 'Warning'));
      if (c.banned) rows.push(kv('مسدود', fmt.text(c.banReason || 'بدون دلیل ثبت‌شده'), 'Warning'));
      out += '<div class="jk-card jk-g8">' + rows.join('') + '</div>' + (c.note ? C.Note({ Tone: 'Cream', Title: 'یادداشت مدیر', Body: fmt.text(c.note), _cls: '' }) : '');
    }
    return out;
  }
  route('admin-customer', (p) => { const here = JK.here(); return JK.api('staffCustomer', { id: p.id }).then(r => here() ? ui.page(ui.header(name(r.customer), 'پرونده‌ی مشتری', 'Plain'), fileView(r.customer, true)) : ''); }, skelPage('پرونده‌ی مشتری', '', 'Plain'));

  const customerRows = () => {
    if (!CU.items.length) return empty('search', 'مشتری‌ای پیدا نشد', 'نام، شناسه‌ی تلگرام، شماره یا کد پیگیری را امتحان کن.');
    return group(CU.items.map(c => '<div class="jk-row jk-g12" ' + JK.go_('admin-customer', { id: c.id }) + '>' + C.Avatar({ Initial: (name(c).trim()[0] || '؟') }) +
      '<div class="jk-col jk-grow"><span class="jk-label">' + esc(name(c)) + (c.banned ? fmt.sep + 'مسدود' : '') + '</span><span class="jk-muted">' + esc([fmt.id(c.telegramId || ''), c.username ? '@' + c.username : null, fmt.toman(c.wallet), c.viaOrder ? 'سفارش ' + fmt.id(c.viaOrder) : null].filter(Boolean).join(fmt.sep)) + '</span></div>' + chevron() + '</div>')) + moreBtn('customers', CU);
  };
  /** Search; a single hit opens its file in place (the design's admin-08), several hits are a list. */
  function search(q) {
    const host = document.getElementById('adm-customers'); if (!host) return Promise.resolve();
    q = q.trim(); CU.q = q;
    const at = JK.current(), here = JK.here(); if (at && at.name === 'admin-customers') at.params.q = q;   // back from a file finds the same results
    if (!q) { host.innerHTML = ''; return Promise.resolve(); }
    host.innerHTML = skelRows(2, 56);
    return JK.api('staffCustomerSearch', { q, page: 0 }).then(r => {
      if (CU.q !== q || !here()) return null;
      Object.assign(CU, { items: r.customers, page: r.page, more: r.more, total: r.total });
      listOf('customers', CU, (page) => JK.api('staffCustomerSearch', { q, page }), x => x.customers, customerRows);
      if (r.customers.length === 1 && !r.more) return JK.api('staffCustomer', { id: r.customers[0].id }).then(f => { if (CU.q === q && here()) { host.innerHTML = fileView(f.customer, false); JK.decorate(host); } });
      host.innerHTML = customerRows(); JK.decorate(host); return null;
    }, e => { if (isDenied(e)) { host.innerHTML = C.Note({ Tone: 'Peach', Title: 'دسترسی نداری', Body: e.error, _cls: '' }); return null; } host.innerHTML = C.Note({ Tone: e.code === 'query' ? 'Cream' : 'Rose', Title: 'جست‌وجو انجام نشد', Body: e.error || 'دوباره امتحان کن.', _cls: '' }); return null; });
  }
  route('admin-customers', (p) => {
    JK.after(() => { const el = document.getElementById('adm-q'); if (el && !p.q) el.focus(); if (p.q) search(p.q); });
    return ui.page(ui.header('مشتری‌ها', 'جست‌وجو با نام، شناسه یا کد پیگیری', 'Plain'),
      C.Field({ State: 'Focused', Label: '', 'Show hint': false, _html: { Value: input('adm-q', 'type="search" inputmode="search" enterkeyhint="search" autocomplete="off" aria-label="جست‌وجوی مشتری" placeholder="نام، شناسه یا کد پیگیری"', p.q) }, _cls: '' }) +
      '<div id="adm-customers" ' + HOST + '></div>');
  }, skelPage('مشتری‌ها', 'جست‌وجو با نام، شناسه یا کد پیگیری', 'Plain'));
  document.addEventListener('input', (ev) => { if (ev.target && ev.target.id === 'adm-q') { clearTimeout(CU.timer); const v = ev.target.value; CU.timer = setTimeout(() => search(v), 400); } });
  document.addEventListener('keydown', (ev) => { if (ev.key === 'Enter' && ev.target && ev.target.id === 'adm-q') { clearTimeout(CU.timer); search(ev.target.value); } });

  JK.on('adm-services', () => {
    const c = CU.cur; if (!c) return;
    const ST_LABEL = { active: 'فعال', expired: 'منقضی', limited: 'حجم تمام', disabled: 'غیرفعال' };
    const items = ((c.services && c.services.recent) || []).map(a => C.ListItem({ Tone: a.status === 'active' ? 'Mint' : 'Cream', Icon: 'server', Title: fmt.text(a.label),
      Subtitle: [ST_LABEL[a.status] || a.status, a.expires && a.expires.label ? 'تا ' + when(a.expires).day : null, a.limitGb ? fmt.d(a.usedGb) + ' از ' + fmt.gb(a.limitGb) : fmt.gb(a.usedGb)].filter(Boolean).join(fmt.sep), _cls: '' }));
    JK.sheet.open(C.SheetHeader({ Title: 'سرویس‌ها', Subtitle: name(c), _cls: '' }) + (items.length ? group(items) : empty('empty', 'سرویسی ندارد', 'این مشتری هنوز سرویسی نخریده است.')) + JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' }));
  });

  const LG = { items: [], page: 0, more: false, total: 0, id: null };
  const ledgerRows = () => !LG.items.length ? empty('empty', 'هنوز گردشی نیست', 'اولین تراکنش کیف پول همین‌جا می‌آید.') :
    '<div class="jk-card jk-g12">' + LG.items.map(t => C.TransactionRow({ Kind: t.amount >= 0 ? 'Credit' : 'Debit', Icon: t.amount >= 0 ? 'plus' : 'down', t: fmt.text(t.description || t.typeLabel), Date: when(t.when).day + (when(t.when).time ? fmt.sep + when(t.when).time : ''),
      a: (t.amount >= 0 ? '+' : '−') + fmt.n(Math.abs(t.amount)), t1: 'مانده ' + fmt.n(t.balanceAfter), _cls: '' })).join(C.Divider({ _cls: '' })) + '</div>' + moreBtn('ledger', LG);
  route('admin-ledger', (p) => JK.api('staffCustomerLedger', { id: p.id, page: 0 }).then(r => {
    Object.assign(LG, { items: r.entries, page: r.page, more: r.more, total: r.total, id: p.id });
    listOf('ledger', LG, (page) => JK.api('staffCustomerLedger', { id: p.id, page }), x => x.entries, ledgerRows);
    return ui.page(ui.header('گردش کیف پول', 'موجودی ' + fmt.toman(r.balance), 'Plain'), '<div id="adm-ledger" ' + HOST + '>' + ledgerRows() + '</div>');
  }), skelPage('گردش کیف پول', '', 'Plain'));

  /** admin-09: one adjustment attempt = one key, kept while the same figures are retried, new once they change. */
  const AD = { sign: 1, amount: 0, reason: '', attempt: null };
  const adjustAfter = () => ((CU.cur.wallet && CU.cur.wallet.total) || 0) + AD.sign * AD.amount;
  const adjustPreview = () => { const after = adjustAfter(), short = after < 0; return kv(short ? 'موجودی کافی نیست' : 'موجودی بعد از تغییر', fmt.toman(after), short ? 'Warning' : 'Success'); };
  const adjustGo = () => JK.btn('ثبت تغییر', { act: 'adm-adjust', data: { id: CU.cur.id } }, { disabled: !AD.amount || !AD.reason.trim() || adjustAfter() < 0 });
  const adjustSheet = () => {
    const c = CU.cur;
    return C.SheetHeader({ Title: 'تنظیم اعتبار', Subtitle: name(c) + fmt.sep + 'موجودی ' + fmt.toman((c.wallet && c.wallet.total) || 0), _cls: '' }) +
      segmented(['افزودن', 'کم‌کردن'], AD.sign === 1 ? 0 : 1, 'adm-sign') +
      C.AmountInput({ Label: '', 'Show label': false, _html: { Value: input('adm-amount', 'type="text" inputmode="numeric" autocomplete="off" aria-label="مبلغ به تومان" placeholder="۰"', AD.amount ? fmt.n(AD.amount) : '') } }) +
      C.Field({ State: 'Filled', Label: 'دلیل (در گزارش ثبت می‌شود)', 'Show hint': false, _html: { Value: input('adm-reason', 'type="text" maxlength="200" aria-label="دلیل تغییر اعتبار"', AD.reason) }, _cls: '' }) +
      '<div id="adm-after" class="jk-card jk-canvas jk-g10">' + adjustPreview() + '</div>' +
      '<div id="adm-go" ' + HOST + '>' + adjustGo() + '</div>' + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  };
  /** The amount field is as wide as what it holds (set from script, as the design's text hugs its content). */
  const sizeAmount = (el) => JK.wc.fit(el);
  /** Typing repaints only the preview and the button — never the inputs, so the keyboard stays up. */
  const paintAdjust = () => { const a = document.getElementById('adm-after'), g = document.getElementById('adm-go'); if (a) a.innerHTML = adjustPreview(); if (g) { g.innerHTML = adjustGo(); JK.decorate(g); } };
  JK.on('adm-adjust-open', () => { AD.sign = 1; AD.amount = 0; AD.reason = ''; AD.attempt = null; JK.sheet.open(adjustSheet()); const a = document.getElementById('adm-amount'); if (a) { sizeAmount(a); a.focus(); } });
  JK.on('adm-sign', (el) => { AD.sign = +el.getAttribute('data-i') === 0 ? 1 : -1; JK.sheet.update(adjustSheet()); const a = document.getElementById('adm-amount'); if (a) sizeAmount(a); });
  document.addEventListener('input', (ev) => {
    const t = ev.target; if (!t || !JK.sheet.isOpen()) return;
    if (t.id === 'adm-amount') { AD.amount = fmt.num(t.value); t.value = AD.amount ? fmt.n(AD.amount) : ''; sizeAmount(t); paintAdjust(); }
    else if (t.id === 'adm-reason') { AD.reason = t.value; paintAdjust(); }
  });
  JK.on('adm-adjust', (el) => {
    const c = CU.cur, amount = AD.sign * AD.amount, reason = AD.reason.trim();
    if (!AD.amount || !reason) return;
    return JK.confirm((AD.sign === 1 ? 'افزودن ' : 'کم‌کردن ') + fmt.toman(AD.amount) + (AD.sign === 1 ? ' به ' : ' از ') + 'کیف پول ' + name(c) + '؟ مشتری باخبر می‌شود و در گزارش ثبت می‌شود.').then(ok => {
      if (!ok) return;
      // A new attempt unless this is the same figures again: a retry must reach the server's first answer, not a second write.
      if (!AD.attempt || AD.attempt.amount !== amount || AD.attempt.reason !== reason || AD.attempt.id !== c.id) AD.attempt = { key: newKey(), amount, reason, id: c.id };
      const done = JK.busy(el);
      return JK.api('staffWalletAdjust', { id: c.id, amount: String(amount), reason, key: AD.attempt.key }).then(r => {
        AD.attempt = null; JK.sheet.close();
        JK.toast((r.duplicate ? 'این تغییر قبلاً ثبت شده بود' + fmt.sep : 'اعتبار تنظیم شد' + fmt.sep) + 'موجودی ' + fmt.toman(r.balance));
        return JK.refresh();
      }, e => { done(); if (e && e.status === 409) AD.attempt = null; JK.fail(e); });
    });
  });

  /* ── panels (no design screen: the same components as admin-06) ──── */
  const PN = { items: [], page: 0, more: false, total: 0, down: 0 };
  const HEALTH = { up: ['Mint', 'Success', 'در دسترس'], degraded: ['Cream', 'Warning', 'ناپایدار'], down: ['Rose', 'Danger', 'قطع'], unknown: ['Lavender', 'Neutral', 'بررسی نشده'], disabled: ['Lavender', 'Neutral', 'غیرفعال'] };
  const panelRows = () => !PN.items.length ? empty('empty', 'سروری ثبت نشده', 'سرورها را از ربات اضافه کن.') :
    group(PN.items.map(p => { const h = HEALTH[p.health] || HEALTH.unknown; return row(h[0], 'server', fmt.text(p.name), [fmt.n(p.activeServices) + ' سرویس فعال', p.latencyMs != null && p.health === 'up' ? fmt.n(p.latencyMs) + ' میلی‌ثانیه' : null, p.checked && p.checked.iso ? 'بررسی ' + ago(p.checked) : null].filter(Boolean).join(fmt.sep), '', C.Badge({ Tone: h[1], Label: h[2], _cls: '' }), true); })) + moreBtn('panels', PN);
  route('admin-panels', () => JK.api('staffPanels', { page: 0 }).then(r => {
    Object.assign(PN, { items: r.panels, page: r.page, more: r.more, total: r.total, down: r.down });
    listOf('panels', PN, (page) => JK.api('staffPanels', { page }), x => x.panels, panelRows);
    const active = r.panels.reduce((n, p) => n + p.activeServices, 0);
    return ui.page(ui.header('وضعیت سرورها', r.down ? fmt.n(r.down) + ' سرور در دسترس نیست' : 'همه‌ی سرورها در دسترس‌اند', 'Plain'),
      '<div class="jk-split">' + stat(fmt.tile(r.total), 'سرور') + stat(fmt.n(r.down), 'در دسترس نیست') + stat(fmt.n(active), 'سرویس فعال') + '</div><div id="adm-panels" ' + HOST + '>' + panelRows() + '</div>');
  }), skelPage('وضعیت سرورها', '', 'Plain'));
})();
