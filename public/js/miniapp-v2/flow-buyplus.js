/* Flow «buyplus» (design row buyplus; the checkout parts — the discount code — live in flow-buy.js's
 * shared checkout): the free trial (buyplus-00…04) and the custom service (buyplus-09).
 *
 * Routes: trial · custom
 * Endpoints: trial · trialClaim · order · catalog · customLimits · customQuote · customOrder */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt, esc = JK.esc;
  const api = (path, body, opts) => JK.api(path, body, opts);
  const U = () => JK.buyui;
  const brand = () => (JK.me && JK.me.brand) || JK.cfg.brand || '';
  const kv = (label, value) => C.KeyValueRow({ Label: label, Value: value, _cls: '' });
  const here = () => JK.current().params;
  const support = () => JK.btn('پرسیدن از پشتیبانی', { go: 'support' }, { type: 'Secondary' });
  const plans = () => JK.btn('دیدن پلن‌ها', { go: 'buy' });
  const stateFrame = (header, card, buttons) => ui.page(header, card, ui.actions.apply(null, buttons));

  /* ═══════════════════════════ trial ═══════════════════════════ */
  /** «۲۴ ساعت» / «۳۰ روز»: a trial under a day is counted in hours. */
  const span = (t) => [t.days > 0 || !(t.hours > 0) ? fmt.n(t.days) + ' روز' : '', t.hours > 0 ? fmt.n(t.hours) + ' ساعت' : ''].filter(Boolean).join(' و ');
  const tail = (t) => (t.gb ? fmt.gb(t.gb) : 'نامحدود') + fmt.sep + span(t);

  JK.route('trial', (p) => {
    p = p || {};
    if (p.ready) return trialReady(p.ready);
    return api('trial').then((r) => trialPage(r), (e) => stateFrame(ui.header('تست رایگان', brand(), 'Back'),
      C.StateCard({ Tone: 'Lavender', Art: 'sleep', Title: 'الان سروری برای تست باز نیست', Body: fmt.text((e && e.error) || 'کمی بعد دوباره سر بزن یا از پشتیبانی بپرس.'), _cls: '' }), [plans(), support()]));
  }, { loading: () => ui.page(ui.header('تست رایگان', '', 'Back'), ui.skel(126, 'xl') + ui.skel(200)) });

  function trialPage(r) {
    if (!r.offered) {   // buyplus-04: no server is open for a test (or the shop keeps it for invited customers)
      return stateFrame(ui.header('تست رایگان', brand(), 'Back'),
        C.StateCard({ Tone: 'Lavender', Art: 'sleep', Title: 'الان سروری برای تست باز نیست', Body: fmt.text(r.reason || 'کمی بعد دوباره سر بزن یا از پشتیبانی بپرس.'), _cls: '' }), [plans(), support()]);
    }
    const servers = r.servers || [];
    const open = servers.filter((s) => !s.done);
    if (!open.length || r.refusal) {   // buyplus-03: every test is used
      return JK.api('catalog', {}, { raw: true }).then((c) => c, () => null).then((c) => {
        const prices = ((c && c.panels) || []).flatMap((x) => (x.categories || []).flatMap((y) => y.plans.map((z) => z.price))).filter((v) => v > 0);
        const from = prices.length ? ' پلن‌ها از ' + fmt.toman(Math.min.apply(null, prices)) + ' شروع می‌شوند.' : '';
        return stateFrame(ui.header('تست رایگان', r.perServer ? 'از هر سرور یک تست' : brand(), 'Back'),
          C.StateCard({ Tone: 'Surface', Art: 'trial', Title: 'تست‌هایت را استفاده کرده‌ای', Body: r.refusal ? fmt.text(r.refusal) : 'از هر سرور یک بار می‌شود تست گرفت.' + from, _cls: '' }), [plans()]);
      });
    }
    const rows = servers.map((s) => C.ListItem({ Tone: s.done ? 'Mint' : 'Lavender', Icon: s.done ? 'check' : 'server', Title: s.name, Subtitle: s.done ? 'تست‌شده' : tail(s), _cls: '',
      _attrs: s.done ? '' : JK.act_('trial-pick', { id: s.id }) })).join(C.Divider({ _cls: '' }));
    const sub = r.perServer ? 'از هر سرور یک تست' : r.exempt ? 'بدون محدودیت' : brand();
    const body = C.Hero({ Tone: 'Mint', Art: 'trial', Title: 'اول امتحان کن', Body: 'یک سرور را انتخاب کن؛ کانفیگ تست همین‌جا ساخته می‌شود.', _cls: '' }) +
      '<div class="jk-list">' + rows + '</div>' + (r.remaining != null ? U().micro('تست باقی‌مانده: ' + fmt.n(r.remaining) + (r.max ? ' از ' + fmt.n(r.max) : '')) : '');
    trialState = r;
    return ui.page(ui.header('تست رایگان', sub, 'Back'), body, '', { sky: { tone: 'dawn', art: 'trial' } });
  }
  let trialState = null;

  /** buyplus-01: what the test is, then «ساخت سرویس تست». */
  JK.on('trial-pick', (el) => {
    const s = (trialState.servers || []).find((x) => x.id === +el.getAttribute('data-id')); if (!s) return;
    trialSheet(s);
  });
  let pick = { server: null, location: null, error: '' };
  function trialSheet(s) {
    pick = { server: s, location: pick.server && pick.server.id === s.id ? pick.location : null, error: '' };
    const locs = (s.locations || []).length ? U().section('کدام موقعیت؟') + '<div class="jk-chips">' + s.locations.map((l) => C.Chip({ State: pick.location === l.id ? 'On' : 'Off', Label: l.name, _tag: 'button', _attrs: 'data-act="trial-loc" data-id="' + l.id + '" type="button"' })).join('') + '</div>' : '';
    JK.sheet.open(C.SheetHeader({ Title: 'تست رایگان ' + s.name, Subtitle: (s.gb ? fmt.gb(s.gb) : 'نامحدود') + ' برای ' + span(s), _cls: '' }) + U().art('trial', 120) +
      '<div class="jk-card jk-canvas jk-g8">' + kv('حجم تست', s.gb ? fmt.gb(s.gb) : 'نامحدود') + kv('مدت تست', span(s)) + kv('بعد از تست', 'بدون تمدید خودکار') + '</div>' +
      locs + (pick.error ? U().hint(pick.error) : '') +
      JK.btn('ساخت سرویس تست', { act: 'trial-claim' }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }));
  }
  JK.on('trial-loc', (el) => { pick.location = +el.getAttribute('data-id'); trialSheet(pick.server); });
  JK.on('trial-claim', (el) => {
    const s = pick.server;
    const done = JK.busy(el);
    return api('trialClaim', { server: s.id, location: pick.location || undefined }, { raw: true }).then((r) => {
      JK.sheet.close();
      JK.go('trial', { ready: r });
    }, (e) => {
      done(); JK.shared(e);
      if (e && (e.code === 'pick_location' || e.code === 'location_gone') && e.locations) { s.locations = e.locations; pick.location = null; pick.error = fmt.text(e.error || ''); return trialSheet(s); }
      if (e && e.code === 'gate' && e.gate) { JK.sheet.close(); JK.go('gate', { gate: e.gate }); return; }
      JK.fail(Object.assign({}, e, { error: fmt.text(e && e.error) }));
    });
  });

  /** buyplus-02: the test service is ready (or still being made — then the order is polled until it has an account). */
  let readyTimer = null;
  function trialReady(r) {
    clearInterval(readyTimer);
    const server = r.server && r.server.name || (typeof r.server === 'string' ? r.server : '');
    const sub = server + (server ? fmt.sep : '') + span(r);
    const prepared = r.accountId != null;
    const body = C.StateCard({ Tone: 'Mint', Art: 'success', Title: prepared ? 'سرویس تستت آماده است' : 'سرویس تستت در حال ساخته شدن است',
      Body: (r.gb ? fmt.gb(r.gb) : 'نامحدود') + ((r.days === 1 && !r.hours) || (r.hours === 24 && !r.days) ? ' تا فردا همین ساعت' : ' برای ' + span(r)) + '. اگر خوشت آمد، همان را با یک لمس به پلن کامل تبدیل کن.', _cls: '' });
    if (!prepared && r.orderId) {
      let n = 0;
      JK.after(() => { readyTimer = setInterval(() => {
        const cur = JK.current();
        if (!cur || cur.name !== 'trial' || !cur.params.ready || ++n > 20) { clearInterval(readyTimer); return; }
        api('order', { id: r.orderId }, { raw: true }).then((o) => { if (o.order && o.order.account) { clearInterval(readyTimer); cur.params.ready = Object.assign({}, r, { accountId: o.order.account, state: 'ready' }); JK.refresh(); } }, () => {});
      }, 3000); });
    }
    return stateFrame(ui.header('تست رایگان', sub, 'Plain'), body,
      [prepared ? JK.btn('اتصال به سرویس تست', { go: 'connect', params: { id: r.accountId } }) : JK.btn('سرویس‌های من', { go: 'services' }), JK.btn('دیدن پلن‌ها', { go: 'buy' }, { type: 'Secondary' })]);
  }

  /* ═══════════════════════════ custom service ═══════════════════════════ */
  const DAY_PRESETS = [30, 60, 90, 180], GB_PRESETS = [20, 40, 100];
  const legal = (r, v) => v >= r.min && v <= r.max && (() => { const k = (v - r.min) / (r.step || 1); return Math.abs(k - Math.round(k)) < 1e-6; })();
  JK.route('custom', (p) => {
    p = p || {};
    if (p.q && customLimits) { JK.after(quote); return customPage(customLimits, p.q); }   // a change of choice redraws at once; the limits are known
    return api('customLimits').then((L) => {
      if (!L.offered) return stateFrame(ui.header(L.name || 'سرویس دلخواه', brand(), 'Back'), C.StateCard({ Tone: 'Surface', Art: 'empty', Title: 'سرویس دلخواه فعلاً در دسترس نیست', Body: 'از پلن‌های آماده انتخاب کن.', _cls: '' }), [plans()]);
      customLimits = L;
      const q = p.q = p.q || { loc: (L.locations[0] || {}).id, volume: Math.min(Math.max(40, L.volume.min), L.volume.max), unlimited: false,
        days: DAY_PRESETS.find((d) => legal(L.days, d)) || L.days.min, users: L.users.min, name: '', price: null, error: '' };
      JK.after(quote);
      return customPage(L, q);
    }, (e) => stateFrame(ui.header('سرویس دلخواه', brand(), 'Back'), C.StateCard({ Tone: 'Lavender', Art: 'disconnected', Title: 'فروشگاه در دسترس نیست', Body: fmt.text((e && e.error) || 'کمی بعد دوباره تلاش کن یا از پشتیبانی بپرس.'), _cls: '' }), [JK.btn('بررسی دوباره', { act: 'custom-retry' }), support()]));
  }, { loading: () => ui.page(ui.header('سرویس دلخواه', '', 'Back'), ui.skel(123, 'md') + ui.skel(120) + ui.skel(52)) });
  let customLimits = null;
  JK.on('custom-retry', () => { customLimits = null; return JK.refresh(); });

  const countLabel = (n) => fmt.users(n);
  function customPage(L, q) {
    const locs = L.locations || [];
    const cards = locs.map((l) => C.LocationCard({ Country: ['Germany', 'Netherlands'].includes(U().flag(l.name)) ? U().flag(l.name) : 'Global', State: l.id === q.loc ? 'Selected' : 'Default', Server: U().flag(l.name),
      n: l.name, p: l.label || '', _cls: locs.length > 3 ? undefined : '', _tag: 'button', _attrs: 'data-act="custom-loc" data-id="' + l.id + '" type="button"' }));
    const chips = GB_PRESETS.filter((g) => legal(L.volume, g)).map((g) => ({ v: String(g), label: fmt.n(g), on: !q.unlimited && q.volume === g }))
      .concat(L.volume.unlimited ? [{ v: '0', label: 'نامحدود', on: q.unlimited }] : []);
    const days = [30, 60, 90, 180].filter((d) => legal(L.days, d));
    const dayList = days.length ? days : [L.days.min, L.days.max].filter((v, i, a) => a.indexOf(v) === i);
    let body = U().section('کجا وصل می‌شی؟') + (locs.length > 3 ? '<div class="jk-hscroll">' : '<div class="jk-split">') + cards.join('') + '</div>' +
      C.AmountInput({ Label: 'چقدر حجم؟', Unit: 'گیگ', _cls: '', _html: { Value: '<input class="jk-input" id="cu-gb" type="text" inputmode="decimal" aria-label="حجم به گیگ" value="' + (q.unlimited ? '' : esc(fmt.d(q.volume))) + '" placeholder="' + (q.unlimited ? 'نامحدود' : '') + '">' } }) +
      '<div class="jk-chips">' + chips.map((c) => C.Chip({ State: c.on ? 'On' : 'Off', Label: c.label, _tag: 'button', _attrs: 'data-act="custom-gb" data-v="' + c.v + '" type="button"' })).join('') + '</div>' +
      U().section('چند روز؟') + U().segmented(dayList.map((d) => ({ value: String(d), label: fmt.n(d) })), String(q.days), 'custom-days');
    if (L.users.max > L.users.min) body += U().section('چند کاربر هم‌زمان؟') + '<div class="jk-art">' + U().stepper('cu-users', q.users) + '</div>';
    if (L.nameAsked) body += C.Field({ Label: 'نام سرویس (اختیاری)', Hint: '', 'Show hint': false, _cls: '', _html: { Value: '<input class="jk-input" id="cu-name" type="text" maxlength="' + (L.nameMax || 40) + '" aria-label="نام سرویس" value="' + esc(q.name) + '">' } });
    body += '<span class="jk-micro jk-center" id="cu-note">' + esc('حجم ' + fmt.n(L.volume.min) + ' تا ' + fmt.n(L.volume.max) + ' گیگ' + fmt.sep + 'مدت ' + fmt.n(L.days.min) + ' تا ' + fmt.n(L.days.max) + ' روز' + (L.users.max > 1 ? fmt.sep + 'تا ' + countLabel(L.users.max) : '')) + '</span>';
    return '<div class="jk-page"><div class="jk-top">' + ui.header(L.name || 'سرویس دلخواه', 'خودت بساز: حجم، مدت، کاربر', 'Back') + '<div class="jk-body">' + body + '</div></div><div id="cu-bar">' + bar(q) + '</div></div>';
  }
  const bar = (q) => C.StickyBar({ Action: q.price != null ? 'ادامه · ' + fmt.n(q.price) : 'ادامه', Label: (q.unlimited ? 'نامحدود' : fmt.gb(q.volume)) + fmt.sep + fmt.n(q.days) + ' روز' + (customLimits && customLimits.users.max > 1 ? fmt.sep + countLabel(q.users) : ''),
    Sub: q.error || 'قیمت با هر تغییر به‌روز می‌شود', _attrs: 'data-sticky="custom-go"' });
  const q_ = () => here().q;
  let timer = null, seq = 0;
  /** The price is the server's (customQuote): re-asked, debounced, on every change. */
  function quote() {
    clearTimeout(timer);
    timer = setTimeout(() => {
      const q = q_(); if (!q || !JK.current() || JK.current().name !== 'custom') return;
      const mine = ++seq;
      api('customQuote', { volume: q.unlimited ? 0 : q.volume, days: q.days, location: q.loc, users: q.users }, { raw: true }).then((r) => { if (mine !== seq) return; q.price = r.price; q.error = ''; redrawBar(); },
        (e) => { if (mine !== seq) return; q.price = null; q.error = fmt.text((e && e.error) || 'قیمت گرفته نشد.'); redrawBar(); });
    }, 250);
  }
  function redrawBar() { const el = document.getElementById('cu-bar'); if (el) { el.innerHTML = bar(q_()); U().decorateControls(el); } }
  const redraw = () => { quote(); return JK.refresh(); };
  JK.on('custom-loc', (el) => { q_().loc = +el.getAttribute('data-id'); return redraw(); });
  JK.on('custom-gb', (el) => { const v = +el.getAttribute('data-v'); const q = q_(); if (v === 0) q.unlimited = true; else { q.unlimited = false; q.volume = v; } return redraw(); });
  JK.on('custom-days', (el) => { q_().days = +el.getAttribute('data-v'); return redraw(); });
  JK.on('step-cu-users', (dir) => { const q = q_(); const n = Math.min(customLimits.users.max, Math.max(customLimits.users.min, q.users + dir)); if (n === q.users) return; q.users = n; return redraw(); });
  document.addEventListener('input', (ev) => {
    const el = ev.target;
    if (el && el.id === 'cu-gb' && JK.current() && JK.current().name === 'custom') {
      const raw = JK.wc.dec(el.value);
      const q = q_(); const v = parseFloat(raw);
      if (!isNaN(v)) { q.volume = v; q.unlimited = v === 0 && customLimits.volume.unlimited; quote(); } else { q.price = null; redrawBar(); }
    }
    if (el && el.id === 'cu-name') q_().name = el.value;
  });
  let ordering = false;   // the sticky bar is not a .c-Button, so a repeated tap or key is guarded here
  JK.on('custom-go', () => {
    if (ordering) return;
    const q = q_(); if (q.price == null) return JK.toast(q.error || 'قیمت هنوز آماده نیست.', 'Warning');
    ordering = true;
    return api('customOrder', { volume: q.unlimited ? 0 : q.volume, days: q.days, location: q.loc, users: q.users, name: q.name }).then((r) => JK.checkout.open(r.order, { gate: r.gate }), JK.fail).finally(() => { ordering = false; });
  });
})();
