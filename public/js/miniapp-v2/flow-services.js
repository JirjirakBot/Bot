/* Flow «services» (design row services: services-00 … services-18) — the services tab, one service's page
 * and the sheets that act on it: connect, QR and configs, renew, rename, rotate the link, delete.
 *
 * Routes (other flows link to these names):
 *   services  tab root: the customer's list (me.services, further pages through `services`), filter chips,
 *             the search field of a long list (`serviceSearch`, addons-17), the empty page.
 *   service   {id, view?} the page of one service. view:'extras' draws the add-ons page of addons-00 alone
 *             (flow-addons.js); the default page carries both.
 *   connect   {id} sheet: one-tap install through the service's `apps` (services-03), then «opening» (services-12).
 *   qr        {id} sheet: the QR from `qr`, the subscription link and the configs (services-04, 13, 14).
 *   renew     {id} sheet: `renewOpen`, then JK.checkout.open(order, {onPaid}) (services-05, 15, 16).
 * Rename, rotate and delete are sheets opened by an action on the page (services-06/07/08/17/18).
 *
 * Data: `me.services` (MiniAppController::servicePage shape), `services`, `service` (op rename|autorenew|revoke|
 * delete), `qr`, `sublinks`, `renewOpen`, `serviceSearch`. Everything the add-on rows need comes from
 * flow-addons.js through JK.svcx.
 *
 * This file loads AFTER flow-addons.js and flow-home.js is loaded between them alphabetically, so JK.svc is read
 * lazily, inside functions only. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;
  const K = JK.svcx = JK.svcx || {};
  const svc = () => JK.svc;
  const esc = (s) => JK.esc(s);

  /* ── small helpers shared with flow-addons.js ──────────────────── */
  const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
  const latin = (s) => String(s == null ? '' : s).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
  /** Gregorian → Jalali (the standard algorithm; the shop's own labels come from the server, this is for dates the page derives). */
  function g2j(gy, gm, gd) {
    const m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    let jy; if (gy > 1600) { jy = 979; gy -= 1600; } else { jy = 0; gy -= 621; }
    const g2 = gm > 2 ? gy + 1 : gy;
    let d = 365 * gy + Math.floor((g2 + 3) / 4) - Math.floor((g2 + 99) / 100) + Math.floor((g2 + 399) / 400) - 80 + gd + m[gm - 1];
    jy += 33 * Math.floor(d / 12053); d %= 12053;
    jy += 4 * Math.floor(d / 1461); d %= 1461;
    if (d > 365) { jy += Math.floor((d - 1) / 365); d = (d - 1) % 365; }
    return [jy, d < 186 ? 1 + Math.floor(d / 31) : 7 + Math.floor((d - 186) / 30), 1 + (d < 186 ? d % 31 : (d - 186) % 30)];
  }
  /** «۱۴۰۵/۰۹/۱۶» (the server's Jalali label) or a Date → «۱۶ آذر ۱۴۰۵». */
  K.jdate = (v) => {
    let y, mo, d;
    if (v instanceof Date) [y, mo, d] = g2j(v.getFullYear(), v.getMonth() + 1, v.getDate());
    else { const m = latin(v).match(/(\d{4})\/(\d{1,2})\/(\d{1,2})/); if (!m) return ''; [y, mo, d] = [+m[1], +m[2], +m[3]]; }
    return fmt.n(d).replace(/٬/g, '') + ' ' + MONTHS[mo - 1] + ' ' + String(fmt.id(y));
  };
  /** The service's end date as a label, or '' (a service waiting for its first connection has none). */
  K.endLabel = (s) => (s.expiresJ ? K.jdate(s.expiresJ) : s.expires ? K.jdate(new Date(s.expires + 'T12:00:00')) : '');
  /** «امروز · ۱۰:۲۴», «دیروز · ۲۲:۱۰», «۲۸ آبان · ۱۰:۲۴» from the ISO instant and the server's Jalali label. */
  K.when = (iso, label) => {
    const time = (latin(label).match(/(\d{1,2}):(\d{2})/) || [])[0];
    const t = fmt.id(time || '');
    const word = svc().when(iso, '');
    if (word) return word + (t ? ' \u200F·\u200F ' + t : '');
    const m = latin(label).match(/\d{4}\/(\d{1,2})\/(\d{1,2})/);
    const day = m ? fmt.id(+m[2]) + ' ' + MONTHS[+m[1] - 1] : '';
    return [day, t].filter(Boolean).join(' \u200F·\u200F ');
  };
  /** A server's name → the picture of the country the design draws for it. */
  K.country = (name) => /آلمان|german/i.test(name || '') ? 'Germany' : /هلند|nether/i.test(name || '') ? 'Netherlands' : 'Global';
  /** The label the shop writes may start with an emoji; a button here is drawn without one. */
  K.plain = (s) => String(s == null ? '' : s).replace(/^[^\p{L}\p{N}]+/u, '').trim();
  K.cache = K.cache || {};
  K.remember = (list) => { (list || []).forEach(s => { K.cache[s.id] = Object.assign(K.cache[s.id] || {}, s); }); return list; };
  K.sheetHead = (title, sub) => C.SheetHeader({ Title: title, Subtitle: sub || '', _cls: '' });
  K.art = (name, size) => '<div class="jk-art">' + JK.ui.art(name, size || 120) + '</div>'; // 120 (110 on «opening») = the art frame of the sheets in design
  K.icon = (name, size, tone) => '<svg class="jk-ic" viewBox="0 0 24 24" fill="none" width="' + size + '" height="' + size + '" aria-hidden="true"' + (tone ? ' style="color:' + tone + '"' : '') + '>' + ((window.JK_ICONS || {})[name] || '') + '</svg>';
  /** Time and volume that remain, «۳۸ گیگ و ۱۸ روز». */
  K.remaining = (s) => {
    const vol = s.fairUse ? '' : svc().leftGb(s) !== null && svc().leftGb(s) > 0 ? fmt.gb(svc().leftGb(s)) : '';
    const time = s.left ? fmt.id(s.left) : '';
    return [vol, time].filter(Boolean).join(' و ');
  };
  /** «۳۸ گیگ و ۱۸ روز مانده · دو کاربر» — the line of an order summary about the service. */
  K.summaryLine = (s) => [K.remaining(s) ? K.remaining(s) + ' مانده' : '', s.devices ? fmt.users(s.devices) : ''].filter(Boolean).join(' \u200F·\u200F ');
  K.field = (attrs) => '<input class="jk-input" ' + attrs + '>';

  /** A service by id: from `me`, else paging through `services` until it turns up. */
  K.find = (id) => {
    id = +id;
    const look = (list) => (list || []).find(s => s.id === id);
    const hit = look(JK.me && JK.me.services);
    if (hit) return Promise.resolve(hit);
    const next = (page) => JK.api('services', { page }).then(r => {
      const f = look(r.services); if (f) return f;
      return r.hasMore ? next(page + 1) : Promise.reject({ error: 'سرویس یافت نشد.' });
    });
    return next(1);
  };
  /** me fresh, then the service. */
  K.load = (id, keep) => (keep && JK.me ? Promise.resolve(JK.me) : JK.loadMe().catch(() => JK.me || Promise.reject({ error: 'اتصال برقرار نشد.' })))
    .then(() => K.find(id)).then(s => { K.remember([s]); return s; });
  K.reload = (id) => K.load(id).then(s => { K.fresh = true; JK.refresh(); return s; });

  /** The shared checkout (flow-buy.js). Without it a renewal still pays: the same endpoint, the same guards. */
  K.checkout = (order, onPaid, back) => {
    if (JK.checkout && JK.checkout.open) return JK.checkout.open(order, { onPaid });
    return JK.api('checkoutPay', { order: order.id, expect: order.amount }).then(r => {
      if (r.handoff) { JK.sheet.close(); if (r.sent) JK.toast('فاکتور را در ربات برایت فرستادیم؛ از همان‌جا پرداخت کن.'); return JK.openBot(r.payload); }
      JK.toast('پرداخت انجام شد'); (onPaid || (() => {}))(r.order || order);
    }, (e) => {
      if (e && e.code === 'price_changed' && e.order && back) return back(e.order, e.error);
      JK.fail(e); throw e;
    });
  };

  /* ── a service on a card (list) ────────────────────────────────── */
  const CARD_BADGE = { Active: 'فعال', Expiring: 'رو به پایان', Limited: 'اتمام حجم', Expired: 'منقضی', Held: 'آماده', Paused: 'متوقف' };
  /** The card state: the pass states plus «Limited» — the volume is gone while time remains. */
  K.cardState = (s) => { const st = svc().state(s); if (st === 'Expired' && s.status === 'limited' && s.left) return 'Limited'; return st; };
  K.card = (s) => {
    const st = K.cardState(s);
    const limit = s.limitGb, used = s.usedGb || 0;
    const p = { State: st === 'Paused' ? 'Expiring' : st, Name: s.label, Label: CARD_BADGE[st], _attrs: JK.go_('service', { id: s.id }), _cls: '' };
    if (st !== 'Held') {
      p.use = s.fairUse ? fmt.gb(used) + ' مصرف \u200F·\u200F نامحدود' : limit ? fmt.d(used) + ' از ' + fmt.gb(limit) : fmt.gb(used) + ' مصرف';
      if (st === 'Expired') p.rem = 'برای تمدید بزن';
      else if (st === 'Limited') p.exp = fmt.id(s.left) + ' باقی‌مانده';
      else {
        p.rem = s.fairUse ? 'نامحدود' : svc().leftGb(s) !== null ? fmt.gb(svc().leftGb(s)) + ' باقی‌مانده' : '';
        p.exp = s.left ? fmt.id(s.left) + ' باقی‌مانده' : '';
      }
    }
    let html = C.ServiceCard(p);
    // The bar's fill is a fixed-width layer in the component; its width is the share of the volume used.
    const pct = s.fairUse || !limit ? 100 : Math.max(0, Math.min(100, used / limit * 100));
    if (st === 'Active' || st === 'Expiring' || st === 'Paused') html = html.replace('data-l="fill">', 'data-l="fill" style="width:' + pct.toFixed(1) + '%">');
    return html;
  };

  /* ── services (tab root) ───────────────────────────────────────── */
  const SEARCH_FROM = 6;          // a list longer than this offers the search field (design: services-00 has none, addons-17 has it)
  const FILTERS = [['all', 'همه'], ['active', 'فعال'], ['expiring', 'رو به پایان'], ['expired', 'منقضی']];
  const L = { rows: [], more: false, total: 0, page: 0, filter: 'all', q: '', res: null, seq: 0, keep: false, busy: false };
  const visible = () => (L.q ? (L.res ? L.res.rows : []) : L.rows).filter(s => {
    if (L.filter === 'all') return true;
    const st = svc().state(s);
    return L.filter === 'active' ? st === 'Active' || st === 'Held' || st === 'Paused' : L.filter === 'expiring' ? st === 'Expiring' : st === 'Expired';
  });
  const moreOf = () => (L.q ? !!(L.res && L.res.more) : L.more);
  const subtitle = () => {
    if (!L.total) return 'هنوز سرویسی نداری';
    const base = fmt.n(L.total) + ' سرویس';
    if (L.rows.length < L.total) return base;
    const active = L.rows.filter(s => svc().state(s) === 'Active').length;
    return active ? base + ' \u200F·\u200F ' + fmt.n(active) + ' فعال' : base;
  };
  const chips = () => FILTERS.map(([k, label]) => C.FilterChip({ State: L.filter === k ? 'On' : 'Off', Label: label, _attrs: JK.act_('svc-filter', { f: k }) + ' aria-pressed="' + (L.filter === k) + '"' })).join('');
  const MORE = '<div id="jk-svc-more" class="jk-center jk-muted" aria-hidden="true"></div>';
  const cards = () => {
    const rows = visible();
    if (!rows.length) {
      if (moreOf()) return ui.skel(112) + MORE;   // none on the pages read so far: the rest is on its way
      return L.q ? C.StateCard({ Art: 'search', Title: 'نتیجه‌ای پیدا نشد', Body: 'نام یا یادداشت دیگری را امتحان کن.', _cls: '' })
        : C.StateCard({ Art: 'empty', Title: 'سرویسی در این دسته نیست', Body: 'فیلتر دیگری را امتحان کن.', _cls: '' });
    }
    return rows.map(K.card).join('') + (moreOf() ? MORE : '');
  };
  const searchField = () => C.Field({ State: 'Focused', Label: '', 'Show hint': false, _cls: '',
    _html: { Value: K.field('id="jk-svc-q" type="search" enterkeyhint="search" autocomplete="off" aria-label="جست‌وجوی سرویس" placeholder="جست‌وجوی نام یا یادداشت" value="' + esc(L.q) + '"') } });
  const paint = () => {
    const a = document.getElementById('jk-svc-chips'), b = document.getElementById('jk-svc-cards');
    if (a) a.innerHTML = chips();
    if (b) { b.innerHTML = cards(); watch(); }
  };
  const foot = (inner) => '<div class="jk-stack-foot" style="position:sticky;bottom:0;z-index:10;background:linear-gradient(to top,var(--jk-canvas) 55%,transparent);padding-bottom:env(safe-area-inset-bottom)">' + inner + ui.tabs('Services') + '</div>'; // the page's own sticky pair (button over the tab bar), as drawn in services-01

  const importOn = () => !!(JK.me && JK.me.importOn);
  function listPage() {
    const top = ui.header('سرویس‌ها', subtitle(), 'Home');
    if (!L.total) {
      return ui.page(top, C.StateCard({ Art: 'empty', Title: 'اینجا هنوز خالی است', Body: 'اولین سرویس را که بخری، مصرف و اعتبارش همین‌جا دیده می‌شود.', _cls: '' }),
        foot('<div class="jk-body" style="padding:0 20px 4px">' + JK.btn('انتخاب پلن', { go: 'buy' }) + (importOn() ? JK.btn('افزودن سرویس قبلی', { go: 'import' }, { type: 'Secondary' }) : '') + '</div>'), { gap: 14 });
    }
    const searchOn = L.total > SEARCH_FROM;
    const body = (searchOn ? searchField() : '') + '<div class="jk-filters" id="jk-svc-chips">' + chips() + '</div>' +
      '<div id="jk-svc-cards" class="jk-contents">' + cards() + '</div>' +
      JK.btn('خرید سرویس تازه', { go: 'buy' }, { type: 'Secondary' }) + (importOn() ? JK.btn('افزودن سرویس قبلی', { go: 'import' }, { type: 'Secondary' }) : '');
    JK.after(wire);
    return ui.page(top, body, ui.tabs('Services'));
  }
  const skeleton = () => ui.page(ui.header('سرویس‌ها', 'در حال دریافت…', 'Home'),
    '<div class="jk-filters">' + [54, 58, 87, 71].map(w => ui.skel(40, 'full', ';width:' + w + 'px')).join('') + '</div>' + [129, 129, 112].map(h => ui.skel(h)).join(''), ui.tabs('Services'));

  JK.route('services', () => {
    if (L.keep) { L.keep = false; return listPage(); }
    return JK.loadMe().then(me => {
      Object.assign(L, { rows: K.remember(me.services || []), more: !!me.servicesMore, total: me.servicesTotal != null ? me.servicesTotal : (me.services || []).length, page: 0, filter: 'all', q: '', res: null });
      return listPage();
    }, e => JK.me ? (Object.assign(L, { rows: JK.me.services || [], more: !!JK.me.servicesMore, total: JK.me.servicesTotal || 0 }), listPage()) : Promise.reject(e));
  }, { root: true, loading: skeleton });

  /** The services list as the page under a sheet route (import). */
  K.servicesUnder = () => JK.loadMe().then(me => {
    Object.assign(L, { rows: K.remember(me.services || []), more: !!me.servicesMore, total: me.servicesTotal != null ? me.servicesTotal : (me.services || []).length, page: 0, filter: 'all', q: '', res: null });
    return listPage();
  });

  let io = null, qTimer = null;
  function watch() {
    if (io) io.disconnect();
    const el = document.getElementById('jk-svc-more');
    if (!el || !('IntersectionObserver' in window)) return;
    io = new IntersectionObserver(es => { if (es.some(e => e.isIntersecting)) loadMore(); }, { rootMargin: '320px' });
    io.observe(el);
  }
  function failMore(e) {
    const el = document.getElementById('jk-svc-more');
    if (el) el.innerHTML = '<div class="jk-center" style="padding:8px 0">' + JK.btn('تلاش دوباره', { act: 'svc-more' }, { type: 'Secondary' }) + '</div>';
    JK.fail(e);
  }
  /** The next page, from `services` — or from `serviceSearch` while a search is on. */
  function loadMore() {
    if (L.busy) return Promise.resolve();
    L.busy = true; const seq = L.seq;
    const search = !!L.q;
    const req = search ? JK.api('serviceSearch', { query: L.q, page: L.res.page + 1 }) : JK.api('services', { page: L.page + 1 });
    return req.then(r => {
      L.busy = false; if (seq !== L.seq) return;
      const merge = (rows, add) => rows.concat(add.filter(n => !rows.some(o => o.id === n.id)));
      if (search) { L.res.rows = merge(L.res.rows, K.remember(r.services || [])); L.res.page += 1; L.res.more = !!r.more; }
      else { L.rows = merge(L.rows, K.remember(r.services || [])); L.page += 1; L.more = !!r.hasMore; L.total = r.total != null ? r.total : L.total; }
      paint();
    }, e => { L.busy = false; failMore(e); });
  }
  JK.on('svc-more', () => loadMore());
  function runSearch(q) {
    const seq = ++L.seq;
    if (q.length < 2) { L.q = ''; L.res = null; paint(); return; }
    L.q = q;
    JK.api('serviceSearch', { query: q, page: 0 }).then(r => {
      if (seq !== L.seq) return;
      L.res = { rows: K.remember(r.services || []), more: !!r.more, page: 0 }; paint();
    }, e => { if (seq === L.seq) { L.res = { rows: [], more: false, page: 0 }; paint(); if (e && e.code !== 'short') JK.fail(e); } });
  }
  function wire() {
    const q = document.getElementById('jk-svc-q');
    if (q) q.addEventListener('input', () => { clearTimeout(qTimer); const v = q.value.trim(); qTimer = setTimeout(() => runSearch(v), 300); });
    watch();
  }
  JK.on('svc-filter', (el) => { L.filter = el.getAttribute('data-f'); paint(); });

  /* ── one service ───────────────────────────────────────────────── */
  const kv = (label, value, tone) => C.KeyValueRow({ Tone: tone || 'Default', Label: label, Value: value, _cls: '' });
  const item = (o) => C.ListItem(Object.assign({ _cls: '' }, o));
  const usageValue = (s) => s.fairUse ? fmt.gb(s.usedGb || 0) + ' \u200F·\u200F نامحدود' : s.limitGb ? fmt.d(s.usedGb || 0) + ' از ' + fmt.gb(s.limitGb) : fmt.gb(s.usedGb || 0);
  /** services-09's pass line: how long ago it ended. */
  const endedAgo = (s) => {
    if (!s.expires) return '';
    const day = (x) => { const d = new Date(x); d.setHours(0, 0, 0, 0); return d.getTime(); };
    const n = Math.round((day(Date.now()) - day(s.expires + 'T12:00:00')) / 86400000);
    return n <= 0 ? 'امروز تمام شد' : fmt.n(n) + ' روز پیش تمام شد';
  };
  const passFor = (s) => {
    let html = svc().pass(s, { more: false });   // the page itself is where «مدیریت» leads
    if (svc().state(s) === 'Expired' && !s.vanished && s.status !== 'limited') {
      const was = esc(svc().meta(s)), ago = endedAgo(s);
      if (ago) html = html.replace(was, esc([s.devices ? fmt.users(s.devices) : '', ago].filter(Boolean).join(' \u200F·\u200F ')));
    }
    return html;
  };
  const tiles = (s) => '<div class="jk-split">' +
    C.ActionTile({ Tone: 'Lavender', Icon: 'copy', Label: 'کپی لینک', _attrs: JK.act_('svc-copy', { id: s.id }), _cls: '' }) +
    C.ActionTile({ Tone: 'Mint', Icon: 'qr', Label: '‏QR و کانفیگ', _attrs: JK.go_('qr', { id: s.id }), _cls: '' }) +
    C.ActionTile({ Tone: 'Peach', Icon: 'download', Label: 'برنامه‌ها', _attrs: JK.go_('connect', { id: s.id }), _cls: '' }) +
    C.ActionTile({ Tone: 'Cream', Icon: 'support', Label: 'پشتیبانی', _attrs: JK.go_('support'), _cls: '' }) + '</div>';
  const details = (s, rows) => '<div class="jk-card jk-g10">' + rows.join('') + '</div>';
  const usageRows = (s) => {
    const rows = [kv('مصرف', usageValue(s))];
    if (s.devices) rows.push(kv('اتصال هم‌زمان', fmt.n(s.devices) + ' کاربر'));
    rows.push(kv('آخرین اتصال', s.lastConnect ? K.when(s.lastConnect, s.lastConnectJ) : 'هنوز وصل نشده'));
    rows.push(kv('پایان اعتبار', s.held ? 'با اولین اتصال شروع می‌شود' : K.endLabel(s) || '—'));
    return rows;
  };
  const autoRenewRow = (s) => '<div class="jk-list">' + item({ Trailing: s.autoRenew ? 'SwitchOn' : 'SwitchOff', Icon: 'refresh', Title: 'تمدید خودکار',
    Subtitle: s.nextPlan ? 'رزرو بعدی ثبت شده است' : 'بعد از پایان، از کیف پول تمدید می‌شود',
    _attrs: JK.act_('svc-autorenew', { id: s.id }, 'aria-pressed="' + !!s.autoRenew + '"') }) +
    (s.starSub ? C.Divider({ _cls: '' }) + item({ Tone: s.starSub === 'active' ? 'Mint' : 'Cream', Icon: 'star', Title: 'اشتراک ماهانه',
      Subtitle: s.starSub === 'active' ? 'فعال؛ هر ماه خودکار تمدید می‌شود' : s.starSub === 'resume' ? 'لغو شده؛ تا پایان این ماه می‌شود ادامه داد' : 'هر ماه خودکار با استارز تمدید شود',
      _attrs: JK.go_('starsub', { id: s.id }) }) : '') + '</div>';
  /** What the shop's customer rarely needs, at the very end of the page: rename, a fresh link, delete. */
  const manageRows = (s, withRotate) => {
    const rows = [item({ Icon: 'edit', Subtitle: '', 'Show subtitle': false, Title: 'تغییر نام سرویس', _attrs: JK.act_('svc-rename', { id: s.id }) })];
    if (withRotate && s.hasPanel !== false) rows.push(item({ Tone: 'Cream', Icon: 'refresh', Title: 'تعویض لینک اتصال', Subtitle: 'لینک قبلی از کار می‌افتد', _attrs: JK.act_('svc-rotate', { id: s.id }) }));
    rows.push(item({ Tone: 'Rose', Icon: 'trash', Title: 'حذف سرویس', Subtitle: 'قابل برگشت نیست', _attrs: JK.act_('svc-delete', { id: s.id }) }));
    return '<span class="jk-label">تنظیمات سرویس</span><div class="jk-list">' + rows.join(C.Divider({ _cls: '' })) + '</div>';
  };

  /** The page of a service. `ex` is what flow-addons.js read for the add-on rows (or null). */
  K.detailPage = (s, ex, view) => {
    const st = svc().state(s);
    const head = ui.header(s.vanished ? s.label : 'سرویس من', 'جزئیات و مدیریت', 'Plain'), sky = { sky: svc().sky(s) };   // the name leads the pass
    if (view === 'extras' && K.extrasBody) return ui.page(head, passFor(s) + K.extrasBody(s, ex), '', sky);
    if (s.vanished) {
      return ui.page(head,
        C.Note({ Tone: 'Cream', Title: 'سرویس روی سرور پیدا نشد', Body: 'مصرف و تاریخ قابل به‌روزرسانی نیست؛ پشتیبانی می‌تواند بررسی کند.', _cls: '' }) +
        details(s, [kv('آخرین مصرف ثبت‌شده', usageValue(s))].concat(s.syncedAt || s.lastConnect ? [kv('آخرین به‌روزرسانی', s.syncedAt ? K.when(s.syncedAt, s.syncedAtJ) : K.when(s.lastConnect, s.lastConnectJ))] : [])),
        ui.actions(JK.btn('پرسیدن از پشتیبانی', { go: 'support' }), JK.btn('بازگشت', { act: 'back' }, { type: 'Secondary' })), { gap: 14 });
    }
    let body = passFor(s);
    if (st === 'Expired') {
      const limited = s.status === 'limited' && s.left;
      body += C.Note({ Tone: 'Rose', Title: limited ? 'حجم این سرویس تمام شده' : 'اعتبار این سرویس تمام شده',
        Body: limited ? 'با خرید حجم اضافه یا تمدید، دوباره وصل می‌شود.' : 'با تمدید، همین لینک دوباره کار می‌کند و لازم نیست چیزی را عوض کنی.', _cls: '' });
      body += details(s, [kv('مصرف', usageValue(s)), kv('پایان اعتبار', K.endLabel(s) || '—')]);
      if (limited && K.extrasBody) body += K.extrasBody(s, ex);
      body += manageRows(s, false);
      return ui.page(head, body, '', sky);
    }
    if (st === 'Paused') body += C.Note({ Tone: 'Cream', Title: 'این سرویس متوقف است', Body: 'اتصال بسته است و اعتبارش می‌ماند. از داخل ربات می‌توانی دوباره وصلش کنی.', _cls: '' });
    if (s.nextPlan) body += C.Note({ Tone: 'Mint', Title: 'تمدید رزرو شده', Body: s.nextPlan.name + ' — ' + fmt.text(s.nextPlan.text) + ' بعد از پایان زمان یا حجم فعلی، خودکار شروع می‌شود.', _cls: '' });
    body += tiles(s) + details(s, usageRows(s)) + autoRenewRow(s);
    if (K.extrasBody) body += K.extrasBody(s, ex);
    body += manageRows(s, true);
    return ui.page(head, body, '', sky);
  };
  K.detailSkeleton = () => ui.page(ui.header('در حال دریافت…', 'جزئیات و مدیریت سرویس', 'Plain'),
    ui.skel(236, 'xl') + '<div class="jk-split">' + [0, 1, 2, 3].map(() => ui.skel(96)).join('') + '</div>' + ui.skel(152) + ui.skel(75) + ui.skel(202), '', { sky: { tone: 'day' } });

  /** Load a service and what its page shows besides it (`light`: the service alone; `keep`: the `me` just loaded). */
  K.loadDetail = (id, opts) => {
    opts = opts || {};
    const keep = opts.keep || K.fresh; K.fresh = false;
    return K.load(id, keep).then(s => (!opts.light && K.extras ? K.extras(s) : Promise.resolve(null)).then(ex => ({ s, ex })));
  };

  JK.route('service', (p) => K.loadDetail(p.id).then(d => K.detailPage(d.s, d.ex, p.view)), { loading: K.detailSkeleton });

  /** The back out of a sheet route: popping the route, unless the caller keeps it (it is about to replace it). */
  K.leave = (name) => () => { if (K.keepRoute) { K.keepRoute = false; return; } const c = JK.current(); if (c && c.name === name) JK.back(); };
  /**
   * A route that is a sheet over the page of a service (connect, qr, renew, refund …).
   * `build(s, ctx, params)` returns the sheet's markup, or a Promise of it. `opts.pre(s, params)` may answer first
   * with {page} — a page of its own instead of the sheet — or a context for build; `opts.view` picks the page under it.
   */
  K.sheetRoute = (name, build, opts) => {
    opts = opts || {};
    JK.route(name, (p) => K.loadDetail(p.id, { light: true }).then(d => Promise.resolve(opts.pre ? opts.pre(d.s, p) : null).then(ctx => {
      if (ctx && ctx.page) return ctx.page;
      JK.after(() => {
        const sheet = build(d.s, ctx, p);
        const later = sheet && typeof sheet.then === 'function';
        JK.sheet.open(later ? sheetBusy() : sheet, K.leave(name));
        if (later) sheet.then(html => JK.sheet.update(html), e => JK.sheet.update(sheetError(e, d.s)));
      });
      return K.detailPage(d.s, null, opts.view);
    })), { loading: K.detailSkeleton });
  };
  const sheetBusy = () => '<div class="jk-col" style="gap:12px">' + ui.skel(78) + ui.skel(120) + ui.skel(48) + '</div>';
  const sheetError = (e, s) => K.sheetHead('این بار نشد', (e && e.error) || 'دوباره امتحان کن.') + JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' });
  K.sheetError = sheetError;
  JK.on('back', () => JK.back());

  /* copy link, auto-renew */
  JK.on('svc-copy', (el) => {
    const s = K.cache[el.getAttribute('data-id')]; const link = s && (s.sub || (s.configs || [])[0]);
    if (!link) return JK.toast('برای این سرویس لینکی برای نمایش وجود ندارد.', 'Warning');
    return JK.copy(link, 'لینک کپی شد');
  });
  JK.on('svc-autorenew', (el) => {
    const id = +el.getAttribute('data-id'); const done = JK.busy(el);
    return JK.api('service', { id, op: 'autorenew' }).then(r => { JK.toast(r.autoRenew ? 'تمدید خودکار روشن شد' : 'تمدید خودکار خاموش شد'); return K.reload(id); }, e => { done(); JK.fail(e); });
  });

  /* ── Stars monthly subscription (the bot's «⭐ اشتراک ماهانه») ───── */
  const starSheet = (s, q) => {
    const head = K.sheetHead('اشتراک ماهانه با استارز', s.label);
    const close = JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' });
    if (q.active) {
      return head + '<div class="jk-card jk-canvas jk-g10">' + kv('وضعیت', 'فعال', 'Success') + (q.starsLabel ? kv('هر ماه', q.starsLabel) : '') +
        (q.untilJ ? kv('تمدید بعدی', q.untilJ) : '') + '</div>' +
        '<span class="jk-muted jk-center">تلگرام هر ماه همین مبلغ را از استارزت کم می‌کند و سرویس تمدید می‌شود.</span>' +
        JK.btn('لغو اشتراک', { act: 'ss-cancel', data: { id: s.id } }, { type: 'DangerText' }) + close;
    }
    if (q.canResume) {
      return head + C.Note({ Tone: 'Cream', Title: 'اشتراک لغو شده', Body: 'ماهی که پرداخت شده' + (q.untilJ ? ' تا ' + q.untilJ : '') + ' ادامه دارد؛ تا آن موقع می‌شود اشتراک را برگرداند.', _cls: '' }) +
        JK.btn('ادامهٔ اشتراک', { act: 'ss-resume', data: { id: s.id } }) + close;
    }
    if (!q.offered) return head + C.Note({ Tone: 'Cream', Title: 'الان ممکن نیست', Body: fmt.text(q.reason || ''), _cls: '' }) + JK.btn('متوجه شدم', { act: 'sheet-close' });
    return head + '<div class="jk-card jk-canvas jk-g10">' + (q.starsLabel ? kv('هر ماه', q.starsLabel) : '') + (q.toman ? kv('معادل', fmt.toman(q.toman)) : '') + '</div>' +
      '<span class="jk-muted jk-center">بعد از پرداخت، سرویس هر ماه خودکار تمدید می‌شود و هر وقت بخواهی لغوش می‌کنی.</span>' +
      JK.btn('پرداخت با استارز', { act: 'ss-link', data: { id: s.id } }) + close;
  };
  K.sheetRoute('starsub', (s, q) => starSheet(s, q), { pre: (s) => JK.api('starSub', { service: s.id }) });
  const starAgain = (id) => { K.keepRoute = true; JK.sheet.close(); return K.reload(id); };
  JK.on('ss-link', (el) => {
    const id = +el.getAttribute('data-id'), done = JK.busy(el);
    return JK.api('starSubLink', { service: id }).then(r => {
      done();
      // Telegram's own invoice sheet when the app runs inside Telegram; the link otherwise.
      if (JK.tg && JK.tg.openInvoice) {
        JK.tg.openInvoice(r.link, (status) => { if (status === 'paid') { JK.toast('اشتراک فعال شد'); starAgain(id); } });
      } else JK.openLink(r.link);
    }, e => { done(); JK.fail(e); });
  });
  const starChange = (el, resume) => {
    const id = +el.getAttribute('data-id'), done = JK.busy(el);
    return JK.api('starSubCancel', { service: id, resume }).then(r => {
      JK.toast(fmt.text(r.message || (resume ? 'اشتراک ادامه پیدا کرد' : 'اشتراک لغو شد؛ تا پایان این ماه سرویس فعال می‌ماند')));
      return starAgain(id);
    }, e => { done(); JK.fail(e); });
  };
  JK.on('ss-cancel', (el) => JK.confirm('اشتراک ماهانه لغو شود؟ ماهی که پرداخت شده تا آخرش می‌ماند.').then(ok => ok ? starChange(el, false) : null));
  JK.on('ss-resume', (el) => starChange(el, true));

  /* ── connect (services-03, 12) ─────────────────────────────────── */
  const appRows = (s, apps) => '<div class="jk-list">' + apps.map(a => item({ Icon: 'download', Title: a.label, Subtitle: a.platforms, _attrs: JK.act_('svc-open-app', { id: s.id, key: a.key }) })).join(C.Divider({ _cls: '' })) + '</div>';
  K.connectSheet = (s) => {
    const apps = s.apps || [];
    let html = K.sheetHead('اتصال به سرویس', s.label) + K.art('connect');
    if (apps.length) {
      html += JK.btn('افزودن به ' + apps[0].label, { act: 'svc-open-app', data: { id: s.id, key: apps[0].key } });
      if (apps.length > 1) html += '<span class="jk-label">برنامه‌ی دیگری داری؟</span>' + appRows(s, apps.slice(1));
    } else html += JK.btn('کپی لینک اشتراک', { act: 'svc-copy-link', data: { id: s.id } });
    html += '<div class="jk-split">' + (apps.length ? JK.btn('کپی لینک', { act: 'svc-copy-link', data: { id: s.id } }, { type: 'Secondary' }) : '') +
      JK.btn('‏QR و کانفیگ', { act: 'svc-to-qr', data: { id: s.id } }, { type: 'Secondary' }) + '</div>';
    return html;
  };
  K.sheetRoute('connect', (s) => K.connectSheet(s));
  JK.on('svc-copy-link', (el) => { const s = K.cache[el.getAttribute('data-id')]; const l = s && (s.sub || (s.configs || [])[0]); return l ? JK.copy(l, 'لینک کپی شد') : JK.toast('برای این سرویس لینکی برای نمایش وجود ندارد.', 'Warning'); });
  JK.on('svc-open-app', (el) => {
    const s = K.cache[el.getAttribute('data-id')]; const app = ((s && s.apps) || []).find(a => a.key === el.getAttribute('data-key'));
    if (!app) return;
    JK.sheet.update(K.sheetHead('در حال بازکردن برنامه', 'لینک اشتراک به ' + app.label + ' فرستاده می‌شود.') + K.art('connect', 110) +
      '<span class="jk-muted jk-center">اگر برنامه باز نشد، لینک را کپی کن و دستی اضافه‌اش کن.</span>' +
      JK.btn('برنامه باز شد', { act: 'sheet-close' }) +
      JK.btn('باز نشد؛ کپی لینک', { act: 'svc-copy-link', data: { id: s.id } }, { type: 'Secondary' }) +
      JK.btn('راهنمای نصب برنامه', { act: 'svc-app-help', data: { id: s.id, key: app.key } }, { type: 'Secondary' }));
    JK.openLink(app.url);
  });
  JK.on('svc-app-help', (el) => {
    const s = K.cache[el.getAttribute('data-id')]; const app = ((s && s.apps) || []).find(a => a.key === el.getAttribute('data-key'));
    JK.sheet.close(); if (JK.routes.help) JK.go('help'); else if (app) JK.openLink(app.url);
  });

  /* ── QR and configs (services-04, 13, 14) ──────────────────────── */
  const cfgLabel = (link, i) => {
    const frag = String(link).split('#')[1];
    if (frag) { try { return decodeURIComponent(frag); } catch (e) { return frag; } }
    return (String(link).split(':')[0] || 'config').toUpperCase() + ' ' + fmt.n(i + 1);
  };
  const cfgRows = (list) => list.map((c, i) => C.ConfigRow({ Label: c.label, _attrs: JK.act_('svc-cfg-copy', { i }) + ' dir="ltr"', _cls: '' })).join('');
  const Q = { id: 0, cfgs: [] };
  const qrHead = (s) => K.sheetHead('‏QR و لینک اشتراک', s.label);
  const cfgCard = (s) => {
    if (!Q.cfgs.length) {
      return s.subLinks ? JK.btn('دریافت کانفیگ‌ها از لینک اشتراک', { act: 'svc-sublinks', data: { id: s.id } }, { type: 'Secondary' }) : '';
    }
    return '<div class="jk-card jk-g10"><div class="jk-row jk-g10"><span class="jk-label jk-grow">کانفیگ‌ها</span>' +
      '<span class="jk-label jk-tap" role="button" tabindex="0" style="color:var(--jk-primary)" ' + JK.act_('svc-cfg-all') + '>کپی همه</span></div>' + cfgRows(Q.cfgs) + '</div>';
  };
  K.qrSheet = (s) => {
    Q.id = s.id;
    Q.cfgs = (s.configs || []).map((l, i) => ({ link: l, label: cfgLabel(l, i) }));
    if (!s.sub) return Promise.resolve(noLink(s));
    return JK.api('qr', { id: s.id }).then(r => qrOk(s, r.qr), e => (e && e.status === 404 ? Promise.resolve(noLink(s)) : qrFail(s, e)));
  };
  const qrOk = (s, uri) => qrHead(s) + '<div class="jk-art"><img src="' + esc(uri) + '" width="145" height="145" alt="QR" style="border-radius:var(--jk-radius-md)"></div>' + // 145 = the QR frame in design
    C.LinkBox({ URL: s.sub, _attrs: 'dir="ltr"', _cls: '' }) + JK.btn('کپی لینک اشتراک', { act: 'svc-copy-link', data: { id: s.id } }) + cfgCard(s);
  const noLink = (s) => qrHead(s) + C.Note({ Title: 'لینک اشتراکی برای این سرویس نیست', Body: 'کانفیگ‌ها را تکی کپی کن یا از پشتیبانی لینک بگیر.', _cls: '' }) +
    (Q.cfgs.length ? '<div class="jk-card jk-g10">' + cfgRows(Q.cfgs) + '</div>' + JK.btn('کپی همه‌ی کانفیگ‌ها', { act: 'svc-cfg-all' }) : JK.btn('پرسیدن از پشتیبانی', { go: 'support' }));
  const qrFail = (s, e) => K.sheetHead('‏QR فعلاً ساخته نشد', 'برای اتصال لازم نیست منتظرش بمانی.') +
    '<div class="jk-card jk-canvas jk-g8 jk-art">' + K.icon('info', 28, 'var(--jk-muted)') + '<span class="jk-muted jk-center">' + esc(fmt.text((e && e.error) || 'اتصال به سرور برقرار نشد')) + '</span>' +
    '<div style="width:170px">' + JK.btn('تلاش دوباره', { act: 'svc-qr-retry', data: { id: s.id } }, { type: 'Secondary' }) + '</div></div>' + // 170 = the retry button's width in design
    C.LinkBox({ URL: s.sub, _attrs: 'dir="ltr"', _cls: '' }) + JK.btn('کپی لینک و اتصال', { act: 'svc-copy-link', data: { id: s.id } }) +
    JK.btn('افزودن به برنامه‌ی اتصال', { act: 'svc-to-connect', data: { id: s.id } }, { type: 'Secondary' });
  K.sheetRoute('qr', (s) => K.qrSheet(s));
  JK.on('svc-to-qr', (el) => { const s = K.cache[el.getAttribute('data-id')]; JK.sheet.update(sheetBusy()); return K.qrSheet(s).then(h => JK.sheet.update(h)); });
  JK.on('svc-qr-retry', (el) => { const s = K.cache[el.getAttribute('data-id')]; JK.sheet.update(sheetBusy()); return K.qrSheet(s).then(h => JK.sheet.update(h)); });
  JK.on('svc-to-connect', (el) => JK.sheet.update(K.connectSheet(K.cache[el.getAttribute('data-id')])));
  JK.on('svc-cfg-copy', (el) => { const c = Q.cfgs[+el.getAttribute('data-i')]; if (c) JK.copy(c.link, 'کانفیگ کپی شد'); });
  JK.on('svc-cfg-all', () => JK.copy(Q.cfgs.map(c => c.link).join('\n'), 'همه‌ی کانفیگ‌ها کپی شد'));
  JK.on('svc-sublinks', (el) => {
    const s = K.cache[el.getAttribute('data-id')]; const done = JK.busy(el);
    return JK.api('sublinks', { id: s.id }).then(r => {
      if (!(r.links || []).length) { done(); return JK.toast(fmt.text(r.message || 'کانفیگی پیدا نشد.'), 'Warning'); }
      Q.cfgs = r.links.map(l => ({ link: l.link, label: l.label })); JK.sheet.update(s.sub ? qrBodyKeep(s) : noLink(s));
    }, e => { done(); JK.fail(e); });
  });
  /** The QR sheet again with the configs the subscription just gave; the picture is taken from the one on screen. */
  const qrBodyKeep = (s) => { const img = document.querySelector('#jk-ov .jk-art img[alt="QR"]'); return img ? qrOk(s, img.getAttribute('src')) : noLink(s); };

  /* ── renew (services-05, 15, 16) ───────────────────────────────── */
  const TOPUPS = [200000, 500000];
  const R = { id: 0, order: null, amount: 0, noHybrid: false, alts: [] };
  const hundreds = (n) => n % 1000 === 0 ? fmt.n(n / 1000) + ' هزار' : fmt.n(n);
  const planMeta = (o) => { const p = o.plan || {}; return [p.fairUse ? 'نامحدود' : p.gb ? fmt.gb(p.gb) : '', p.users ? fmt.users(p.users) : '', p.duration || (p.days ? fmt.n(p.days) + ' روز' : '')].filter(Boolean).join(' \u200F·\u200F '); };
  const newEnd = (s, o) => {
    const days = o.plan && o.plan.days; if (!days || s.held) return '';
    const base = s.expires && svc().state(s) !== 'Expired' ? new Date(s.expires + 'T12:00:00') : new Date();
    base.setDate(base.getDate() + days); return K.jdate(base);
  };
  /** What is left on the service BEFORE the renewal, so the customer sees what they would carry over or lose. */
  K.renewRemaining = (s) => {
    const left = K.remaining(s);
    return '<div class="jk-card jk-g8 jk-canvas">' + C.KeyValueRow({ Tone: 'Default', Label: 'پیش از تمدید', Value: left ? left + ' مانده' : s.held ? 'هنوز شروع نشده' : 'تمام شده', _cls: '' }) + '</div>';
  };
  K.renewSheet = (s, o, note) => {
    R.id = s.id; R.order = o;
    const short = !o.payInBot && o.short > 0;
    // «🔁 تمدید با پلن دیگر»: the same-category plans the server allows, the chosen one switched on.
    const alts = R.id === s.id ? R.alts : [], other = alts.some(p => p.selected && !p.current);
    let html = K.sheetHead('تمدید سرویس', short ? 'فقط ' + fmt.toman(o.short) + ' تا تمدید فاصله داری.' : other ? 'پلن تازه، از این تمدید به بعد' : 'همان پلن، یک دوره‌ی دیگر') +
      (note ? C.Note({ Tone: 'Cream', Title: note.title || 'قیمت عوض شد', Body: note.body || note, _cls: '' }) : '') +
      (alts.length > 1 ? '<div class="jk-chips">' + alts.map(p => C.Chip({ State: p.selected ? 'On' : 'Off', Label: p.name + (p.current ? ' \u200F·\u200F فعلی' : ''), _attrs: JK.act_('svc-renew-plan', { id: s.id, plan: p.id }) })).join('') + '</div>' : '') +
      C.OrderSummary({ Action: 'None', Server: K.country(o.server && o.server.name), Title: s.label, Meta: planMeta(o), _cls: '' }) +
      K.renewRemaining(s);
    if (o.payInBot) {
      html += '<div class="jk-card jk-g8 jk-canvas">' + kv('قیمت تمدید', fmt.toman(o.amount)) + '</div>' +
        JK.btn('انتخاب روش پرداخت در ربات', { act: 'svc-renew-pay' });
    } else if (short) {
      R.amount = R.amount > o.short ? R.amount : o.short;
      const opts = [o.short].concat(TOPUPS.filter(n => n > o.short));
      html += C.PaymentMethod({ State: 'Short', s: 'موجودی ' + fmt.n(o.wallet) + ' \u200F·\u200F کسری ' + fmt.toman(o.short), _cls: '' }) +
        '<div class="jk-chips">' + opts.map((n, i) => C.Chip({ State: n === R.amount ? 'On' : 'Off', Label: hundreds(n) + (i === 0 ? ' \u200F·\u200F فقط کسری' : ''), _attrs: JK.act_('svc-renew-amount', { n }) })).join('') + '</div>' +
        JK.btn('شارژ ' + fmt.toman(R.amount) + ' و ادامه', { act: 'svc-renew-topup' });
    } else {
      const end = newEnd(s, o);
      html += C.PaymentMethod({ State: 'Selected', s: 'موجودی ' + fmt.toman(o.wallet), _cls: '' }) +
        '<div class="jk-card jk-g8 jk-canvas">' + kv('قیمت تمدید', fmt.toman(o.amount)) + kv('مانده‌ی کیف پول', fmt.toman(Math.max(0, o.wallet - o.amount)), 'Success') + (end ? kv('اعتبار تازه تا', end) : '') + '</div>' +
        JK.btn('تمدید \u200F·\u200F ' + fmt.toman(o.amount), { act: 'svc-renew-pay' });
    }
    return html + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  };
  const reserved = (s) => K.sheetHead('تمدید سرویس', s.label) +
    K.art('calendar') + C.Note({ Tone: 'Mint', Title: 'تمدید رزرو شده', Body: s.nextPlan.name + ' — ' + fmt.text(s.nextPlan.text) + '.', _cls: '' }) +
    '<span class="jk-muted jk-center">بعد از پایان زمان یا حجم فعلی، خودکار شروع می‌شود.</span>' + JK.btn('متوجه شدم', { act: 'sheet-close' });
  const refused = (s, e) => K.sheetHead('تمدید سرویس', s.label) + C.Note({ Tone: 'Cream', Title: 'تمدید الان ممکن نیست', Body: fmt.text((e && e.error) || 'دوباره امتحان کن.'), _cls: '' }) + JK.btn('متوجه شدم', { act: 'sheet-close' });
  const choosePlan = (s, e) => K.sheetHead('تمدید سرویس', s.label) + C.Note({ Tone: 'Cream', Title: 'کدام پلن؟', Body: fmt.text(e.error), _cls: '' }) +
    '<div class="jk-list">' + e.plans.map(p => item({ Icon: 'buy', Title: p.name, Subtitle: fmt.toman(p.price), _attrs: JK.act_('svc-renew-plan', { id: s.id, plan: p.id }) })).join(C.Divider({ _cls: '' })) + '</div>' +
    JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  K.renewOpen = (s, plan) => {
    if (s.nextPlan) return Promise.resolve(reserved(s));
    return JK.api('renewOpen', plan ? { id: s.id, plan } : { id: s.id }, { raw: true }).then(r => { R.noHybrid = false; R.amount = 0; R.id = s.id; R.alts = r.alternatives || []; return K.renewSheet(s, r.order); }, (e) => {
      if (e && e.code === 'choose_plan' && e.plans) return choosePlan(s, e);
      JK.shared(e); return refused(s, e);
    });
  };
  K.sheetRoute('renew', (s) => K.renewOpen(s));
  JK.on('svc-renew-plan', (el) => { const s = K.cache[el.getAttribute('data-id')]; JK.sheet.update(sheetBusy()); return K.renewOpen(s, +el.getAttribute('data-plan')).then(h => JK.sheet.update(h)); });
  JK.on('svc-renew-amount', (el) => { R.amount = +el.getAttribute('data-n'); JK.sheet.update(K.renewSheet(K.cache[R.id], R.order)); });
  /**
   * The shortfall chip pays the split payment (`topup {order}`: the server works the shortfall out from the invoice);
   * any other chip, or a split the server refuses, is a plain `topup {amount}`. Either way it is started here, once, by the tap.
   */
  JK.on('svc-renew-topup', (el) => {
    const o = R.order, id = R.id, split = R.amount === o.short && !R.noHybrid;
    return JK.topupFrom({ el, order: split ? o.id : 0, amount: R.amount, renewId: id,
      release: () => { K.keepRoute = true; JK.sheet.close(); },
      refused: () => { R.noHybrid = true; JK.sheet.update(K.renewSheet(K.cache[id], o, { title: 'پرداخت ترکیبی ممکن نیست', body: 'همین مبلغ را یک‌جا شارژ کن؛ بعد از شارژ، تمدید با یک تأیید انجام می‌شود.' })); } });
  });
  JK.on('svc-renew-pay', (el) => {
    const s = K.cache[R.id], o = R.order, onPaid = (paid) => JK.go('order', { id: (paid || o).id });   // «تمدید انجام شد», or its progress; the service page behind it reads itself again
    if (JK.checkout && JK.checkout.open) { JK.sheet.close(); return JK.checkout.open(o, { onPaid }); }
    const done = JK.busy(el);
    return K.checkout(o, (paid) => { JK.sheet.close(); onPaid(paid); }, (n, why) => { done(); JK.sheet.update(K.renewSheet(s, n, why)); }).catch(() => done());
  });

  /* ── rename (services-06, 17) ──────────────────────────────────── */
  const NAME_MAX = 40;
  const renameHtml = (s, v, touched) => {
    const err = touched && !v.trim();
    return K.sheetHead('تغییر نام سرویس', 'با یک نام آشنا راحت‌تر پیدایش می‌کنی.') +
      C.Field({ State: err ? 'Error' : 'Focused', Label: 'نام سرویس', Hint: err ? 'نام سرویس نمی‌تواند خالی باشد.' : fmt.n([...v].length) + ' از ' + fmt.n(NAME_MAX) + ' نویسه', _cls: '',
        _html: { Value: K.field('id="jk-rn" type="text" maxlength="' + NAME_MAX + '" enterkeyhint="done" autocomplete="off" aria-label="نام سرویس" placeholder="نام سرویس" value="' + esc(v) + '"') } }) +
      JK.btn('ذخیره نام', { act: 'svc-rename-save', data: { id: s.id } }, { disabled: !v.trim() }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  };
  JK.on('svc-rename', (el) => {
    const s = K.cache[el.getAttribute('data-id')]; let empty = false;
    JK.sheet.open(renameHtml(s, s.label, false));
    const bind = () => {
      const inp = document.getElementById('jk-rn'); if (!inp) return;
      inp.focus();
      inp.addEventListener('input', () => {
        const now = !inp.value.trim();
        if (now !== empty) { empty = now; const v = inp.value; JK.sheet.update(renameHtml(s, v, true)); const n = document.getElementById('jk-rn'); n.value = v; bind(); }
        else { const hint = inp.closest('.c-Field').lastElementChild; if (hint && !now) hint.textContent = fmt.n([...inp.value].length) + ' از ' + fmt.n(NAME_MAX) + ' نویسه'; }
      });
      inp.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); const b = document.querySelector('#jk-ov [data-act="svc-rename-save"]'); if (b) b.click(); } });
    };
    bind();
  });
  JK.on('svc-rename-save', (el) => {
    const inp = document.getElementById('jk-rn'), id = +el.getAttribute('data-id'), v = inp ? inp.value.trim() : '';
    if (!v) return;
    const done = JK.busy(el);
    return JK.api('service', { id, op: 'rename', value: v }).then(() => { JK.sheet.close(); JK.toast('نام سرویس تغییر کرد'); return K.reload(id); }, e => { done(); JK.fail(e); });
  });

  /* ── rotate the link (services-07) ─────────────────────────────── */
  JK.on('svc-rotate', (el) => {
    const id = +el.getAttribute('data-id');
    JK.sheet.open(K.sheetHead('تعویض لینک اتصال', 'لینک قبلی دیگر کار نمی‌کند.') + '<div class="jk-art">' + C.IconBox({ Tone: 'Peach', Size: 'lg', Icon: 'refresh' }) + '</div>' +
      C.Note({ Tone: 'Cream', Title: 'بعدش چه می‌شود؟', Body: 'یک لینک تازه می‌گیری و باید آن را دوباره به برنامه‌ی اتصال اضافه کنی. دستگاه‌هایی که لینک قبلی را دارند قطع می‌شوند.', _cls: '' }) +
      JK.btn('تعویض و گرفتن لینک تازه', { act: 'svc-rotate-do', data: { id } }) + JK.btn('همین لینک بماند', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  JK.on('svc-rotate-do', (el) => {
    const id = +el.getAttribute('data-id'), done = JK.busy(el);
    return JK.api('service', { id, op: 'revoke' }).then(r => {
      JK.toast('لینک تازه ساخته شد');
      return K.load(id).then(s => { JK.refresh(); JK.sheet.update(K.connectSheet(s)); });
    }, e => { done(); JK.fail(e); });
  });

  /* ── delete (services-08, 18) ──────────────────────────────────── */
  const deleteHtml = (s, state, why) => {
    const gone = K.remaining(s);
    const body = (gone ? gone + ' مانده از بین می‌رود و ' : '') + 'لینک اتصال از کار می‌افتد. برای قطع موقت، حذف نکن.';
    const head = K.sheetHead('حذف سرویس', 'این کار برگشت ندارد.') + '<div class="jk-art">' + C.IconBox({ Tone: 'Rose', Size: 'lg', Icon: 'trash' }) + '</div>';
    if (state === 'busy') return head + JK.btn('در حال حذف…', null, { type: 'Danger', busy: true });
    return head + (why ? C.Note({ Tone: 'Cream', Title: 'حذف انجام نشد', Body: fmt.text(why), _cls: '' }) : C.Note({ Tone: 'Rose', Title: '«' + s.label + '» حذف می‌شود', Body: body, _cls: '' })) +
      JK.btn('بله، حذف شود', { act: 'svc-delete-do', data: { id: s.id } }, { type: 'Danger' }) + JK.btn('نه، نگهش دار', { act: 'sheet-close' }, { type: 'Secondary' });
  };
  JK.on('svc-delete', (el) => { JK.sheet.open(deleteHtml(K.cache[el.getAttribute('data-id')], 'ask')); });
  JK.on('svc-delete-do', (el) => {
    const s = K.cache[el.getAttribute('data-id')];
    JK.sheet.update(deleteHtml(s, 'busy'));
    return JK.api('service', { id: s.id, op: 'delete' }, { raw: true }).then(() => {
      JK.sheet.close(); JK.toast('سرویس حذف شد'); delete K.cache[s.id];
      return JK.loadMe().then(() => JK.root('services'), () => JK.root('services'));
    }, e => { JK.shared(e); JK.sheet.update(deleteHtml(s, 'ask', (e && e.error) || 'دوباره امتحان کن.')); });
  });
  (K.later || []).forEach(f => f()); K.later = [];
})();
