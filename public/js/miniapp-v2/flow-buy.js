/* Flow «buy» (design row buy: buy-00 … buy-19) — the plan picker, a plan's details, the order status
 * timeline, the success page, and THE SHARED CHECKOUT every other flow pays through.
 *
 * Routes:   buy (location → duration → plan) · plan {id} (details sheet over the picker)
 *           order {id} (status: review/preparing/price changed/closed; polls) · success {id}
 * Checkout: JK.checkout.open(order, opts) — any invoice in MiniAppInvoice::view shape;
 *           JK.checkout.start(plan, panel) = checkoutOpen + open.
 *
 * Endpoints: catalog · checkoutOpen · checkoutCode · checkoutPay · order · rules (gate) ·
 *            topup {order} (the split payment) · receipt.
 *
 * Money is never computed here: every figure on a price line is the server's (plan.price, order.amount,
 * base, discount, wallet, short). */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt, esc = JK.esc;
  const api = (path, body, opts) => JK.api(path, body, opts);

  /* ── shared wording ─────────────────────────────────────────────── */
  const DUR = { 30: 'یک‌ماهه', 60: 'دوماهه', 90: 'سه‌ماهه', 180: 'شش‌ماهه', 365: 'یک‌ساله' };
  /** «یک‌ماهه» for the lengths the design names; any other length is the server's own phrase («۴۵ روز»). */
  const durWord = (days, label) => DUR[days] || label || (fmt.n(days) + ' روز');
  const volume = (pl) => (pl.fairUse || !pl.gb) ? 'نامحدود' : fmt.gb(pl.gb);
  const planTitle = (pl) => volume(pl) + fmt.sep + durWord(pl.days, pl.duration);
  const planMeta = (pl) => [pl.users > 0 ? fmt.users(pl.users) : '', pl.duration || (fmt.n(pl.days) + ' روز'), pl.fairUse ? 'مصرف منصفانه' : ''].filter(Boolean).join(fmt.sep);
  /** The flag the server tile shows: the design draws Germany, the Netherlands and a globe. */
  const flag = (name) => /آلمان|german/i.test(name || '') ? 'Germany' : /هلند|nether/i.test(name || '') ? 'Netherlands' : 'Global';
  const hint = (text) => '<span class="jk-center" style="color:var(--jk-amber)">' + esc(text) + '</span>'; // design: 14/22 amber token, centred
  const micro = (text) => '<span class="jk-micro jk-center">' + esc(text) + '</span>';
  const lines = (text) => fmt.text(text == null ? '' : text).split(/\r?\n/).map(esc).join('<br>');
  /** A real field inside a component's text layer: borderless, 16px (iOS must not zoom), inherits the layer's font. */
  const BARE = '';   // .jk-input carries its own reset now
  const art = (name, size) => '<div class="jk-art"><img src="' + JK.art + name + '.svg" width="' + size + '" height="' + size + '" alt=""></div>';
  const section = (text) => '<span class="jk-label">' + esc(text) + '</span>';
  const when = (ms) => { const d = new Date(ms); return fmt.id(String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')); };
  const store = (() => {
    const read = () => { try { return JSON.parse(sessionStorage.getItem('jk_buy') || '{}') || {}; } catch (e) { return {}; } };
    return {
      get: (k) => read()[k],
      set: (k, v) => { try { const all = read(); if (v == null) delete all[k]; else all[k] = v; sessionStorage.setItem('jk_buy', JSON.stringify(all)); } catch (e) { /* storage blocked: the page works without it */ } },
    };
  })();

  /* ── controls found by layer name ───────────────────────────────── */
  /** A Stepper: the plus is its first button, the minus its second. */
  const stepper = (name, value) => C.Stepper({ Value: fmt.n(value), _attrs: 'data-stepper="' + name + '"' });
  document.addEventListener('click', (ev) => {
    const t = ev.target.closest && ev.target.closest('.c-Stepper [data-l="btn"]');
    if (!t) return;
    const root = t.closest('.c-Stepper'); const fn = JK.actions['step-' + root.getAttribute('data-stepper')];
    if (!fn) return;
    ev.preventDefault(); JK.haptic('tap');
    const btns = [...root.querySelectorAll('[data-l="btn"]')];
    Promise.resolve(fn(btns.indexOf(t) === 0 ? 1 : -1, root)).catch(JK.fail);
  });
  /** The StickyBar's button is a layer of the component, so the bar names its action. */
  document.addEventListener('click', (ev) => {
    const t = ev.target.closest && ev.target.closest('.c-StickyBar [data-sticky] [data-l="Button"], [data-sticky].c-StickyBar [data-l="Button"]');
    if (!t) return;
    const bar = t.closest('[data-sticky]'); const fn = JK.actions[bar.getAttribute('data-sticky')];
    if (!fn || bar.getAttribute('aria-disabled') === 'true') return;
    ev.preventDefault(); JK.haptic('tap'); Promise.resolve(fn(t)).catch(JK.fail);
  });
  /** Role + keyboard for the layers the two handlers above own. */
  const decorateControls = (root) => {
    root.querySelectorAll('.c-Stepper [data-l="btn"]').forEach((b, i) => { b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0'); b.setAttribute('aria-label', i % 2 === 0 ? 'بیشتر' : 'کمتر'); });
    root.querySelectorAll('.c-StickyBar [data-l="Button"]').forEach((b) => { b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0'); });
  };
  document.addEventListener('keydown', (ev) => {
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches && ev.target.matches('.c-Stepper [data-l="btn"], .c-StickyBar [data-l="Button"]')) { ev.preventDefault(); ev.target.click(); }
  });

  /** A Segmented control whose segments are real controls and whose selection is any of them. */
  const segmented = (items, activeValue, act) => {
    const shell = C.Segmented({ Count: '2' });
    const open = shell.slice(0, shell.indexOf('>') + 1);
    const segClass = (/class="[^"]*?(\S+)" data-l="Segment"/.exec(shell) || [])[1] || '';
    return open + items.map((it) => C.Segment({ State: it.value === activeValue ? 'On' : 'Off', Label: it.label, _cls: segClass, _tag: 'button',
      _attrs: 'data-act="' + act + '" data-v="' + esc(it.value) + '" type="button" role="tab" aria-selected="' + (it.value === activeValue) + '"' })).join('') + '</div>';
  };

  /** Pieces flow-buyplus.js (trial, custom) draws with too. */
  JK.buyui = { segmented, stepper, section, micro, hint, art, flag, lines, BARE, decorateControls, planTitle, volume };

  /* ═══════════════════════════ the plan picker ═══════════════════════════ */
  let cat = null, catAt = 0;
  const loadCatalog = (force) => (!force && cat && Date.now() - catAt < 45000) ? Promise.resolve(cat)
    : api('catalog').then((r) => { cat = r; catAt = Date.now(); return r; });

  const flat = (panel) => (panel.categories || []).flatMap((c) => (c.plans || []).map((pl) => ({ pl, cat: c, panel })));
  const durations = (rows) => [...new Set(rows.map((x) => x.pl.days))].sort((a, b) => a - b);
  /** «به‌صرفه»: the lowest price per GB·day among the plans of ONE duration (needs two sized plans to mean anything). */
  const bestValue = (rows) => {
    const sized = rows.filter((x) => x.pl.gb && !x.pl.fairUse && x.pl.days > 0 && x.pl.price > 0 && !x.pl.soldOut);
    if (sized.length < 2) return null;
    return sized.reduce((a, b) => (b.pl.price / (b.pl.gb * b.pl.days) < a.pl.price / (a.pl.gb * a.pl.days) ? b : a)).pl.id;
  };
  const cheapest = (panel) => { const prices = flat(panel).filter((x) => !x.pl.soldOut).map((x) => x.pl.price).filter((v) => v > 0); return prices.length ? Math.min.apply(null, prices) : 0; };
  const fromLabel = (v) => v ? 'از ' + (v % 1000 === 0 ? fmt.n(v / 1000) + ' هزار' : fmt.n(v)) : '';

  /** The three lines a selected plan lists: the shop's own ✅ perks, else what the plan itself says. */
  const planDetails = (pl) => {
    const perks = (pl.blocks || []).filter((b) => b.type === 'perk').map((b) => b.title || b.label).filter(Boolean);
    if (perks.length) return perks.slice(0, 3);
    const out = [];
    if (pl.users > 0) out.push('اتصال هم‌زمان ' + ({ 1: 'یک', 2: 'دو', 3: 'سه', 4: 'چهار', 5: 'پنج' }[pl.users] || fmt.n(pl.users)) + ' دستگاه');
    out.push(volume(pl) + ' حجم برای ' + (pl.duration || fmt.n(pl.days) + ' روز'));
    if (pl.fairUse) out.push('مصرف منصفانه');
    return out;
  };
  /** A PlanOption with exactly as many detail rows as the plan has, and the «به‌صرفه» tag only on the best. */
  const planOption = (pl, selected, best, twin) => {
    const rows = selected ? planDetails(pl) : [];
    let html = C.PlanOption({
      State: selected ? 'Selected' : 'Default', Volume: volume(pl), Meta: planMeta(pl) + (twin ? fmt.sep + pl.name : ''), Price: fmt.n(pl.price),
      Tag: !!(selected && best), d1: rows[0] || '\u0001d1', d2: rows[1] || '\u0001d2', d3: rows[2] || '\u0001d3',
      _cls: '', _tag: 'button', _attrs: 'data-act="buy-plan" data-id="' + pl.id + '" type="button" aria-pressed="' + selected + '"',
    });
    if (selected) {   // a detail row the plan has no line for is dropped, with the divider when none is left
      [1, 2, 3].forEach((i) => { html = html.replace(new RegExp('<div class="[^"]*">(?:(?!<div)[\\s\\S])*?\\u0001d' + i + '(?:(?!<div)[\\s\\S])*?</div>'), ''); });
      if (!rows.length) html = html.replace(/<div class="[^"]*" data-l="Divider"><\/div>/, '');
    }
    return html;
  };
  /** Sold out: the design's PlanOutOfStock — a plain card, no action. */
  const outOfStock = (pl) =>
    '<div class="jk-card jk-g10"><div class="jk-row jk-g12">' +
      '<div class="jk-col jk-grow"><div class="jk-row"><span class="jk-label jk-muted">' + esc(volume(pl)) + '</span>' + C.Badge({ Tone: 'Neutral', Label: 'ناموجود', _cls: '' }) + '</div>' +
      '<span class="jk-muted">' + esc(planMeta(pl) + fmt.sep + fmt.toman(pl.price)) + '</span></div></div></div>';

  const stateFrame = (subtitle, card, actions) => ui.page(ui.header('خرید سرویس', subtitle, 'Back'), card, ui.actions.apply(null, actions));
  const retry = JK.btn('بررسی دوباره', { act: 'buy-retry' });
  const support = JK.btn('پرسیدن از پشتیبانی', { go: 'support' }, { type: 'Secondary' });
  const brand = () => (JK.me && JK.me.brand) || JK.cfg.brand || '';

  /** buy-02 «بارگذاری». */
  const buyLoading = () => ui.page(ui.header('خرید سرویس', 'در حال دریافت پلن‌ها…', 'Back'),
    ui.skel(112, 'xl') + '<div class="jk-split">' + [0, 1, 2].map(() => ui.skel(44, 'md')).join('') + '</div>' + ui.skel(44, 'md') + ui.skel(84) + ui.skel(84) + ui.skel(84), '', {});

  /** The state the picker is in lives on the route's own params, so a refresh keeps the choice. */
  function buyPage(p) {
    const panels = cat.panels || [];
    if (!panels.length) {    // buy-03
      return stateFrame(brand(), C.StateCard({ Tone: 'Lavender', Art: 'empty', Title: 'فعلاً پلنی برای خرید نیست', Body: 'وقتی فروشگاه پلن تازه‌ای اضافه کند، همین‌جا می‌بینی.', _cls: '' }), [retry, support]);
    }
    // «رد شدن خودکار گزینهٔ تکی»: a step with a single choice asks nothing (shop switch buy_auto_skip).
    const auto = cat.autoSkip != null ? !!cat.autoSkip : JK.cfg.autoSkip !== false;
    const panel = panels.find((x) => x.id === p.loc) || panels[0];
    const rows = flat(panel);
    const durs = durations(rows);
    const dur = durs.includes(p.dur) ? p.dur : durs[0];
    p.loc = panel.id; p.dur = dur;
    const list = rows.filter((x) => x.pl.days === dur);
    const picked = list.find((x) => x.pl.id === p.plan);
    if (!picked) p.plan = null;
    const showLoc = !(auto && panels.length === 1), showDur = !(auto && durs.length === 1);
    const best = bestValue(list);

    let body = '';
    if (showLoc) {
      const cards = panels.map((x) => C.LocationCard({ Country: ['Germany', 'Netherlands'].includes(flag(x.name)) ? flag(x.name) : 'Global', State: x.id === panel.id ? 'Selected' : 'Default',
        Server: flag(x.name), n: x.name, p: fromLabel(cheapest(x)), _cls: panels.length > 3 ? undefined : '', _tag: 'button', _attrs: 'data-act="buy-loc" data-id="' + x.id + '" type="button" aria-pressed="' + (x.id === panel.id) + '"' }));
      body += section('کجا وصل می‌شی؟') + (panels.length > 3 ? '<div class="jk-hscroll">' : '<div class="jk-split">') + cards.join('') + '</div>';
    }
    if (showDur) {
      const label = (d) => durWord(d, (rows.find((x) => x.pl.days === d) || { pl: {} }).pl.duration);
      body += section('چه مدت؟') + (durs.length <= 4
        ? segmented(durs.map((d) => ({ value: String(d), label: label(d) })), String(dur), 'buy-dur')
        : '<div class="jk-chips">' + durs.map((d) => C.Chip({ State: d === dur ? 'On' : 'Off', Label: label(d), _tag: 'button', _attrs: 'data-act="buy-dur" data-v="' + d + '" type="button"' })).join('') + '</div>');
    }
    const compact = !showLoc && !showDur;
    body += compact ? section('پلن‌ها')
      : '<div class="jk-row"><span class="jk-label jk-grow">پلن‌ها</span><span class="jk-micro">قیمت‌ها به تومان</span></div>';
    const multi = new Set(list.map((x) => x.cat)).size > 1;
    let lastCat = null;
    list.forEach((x) => {
      if (multi && x.cat !== lastCat) { body += '<span class="jk-micro">' + esc(x.cat.name) + '</span>'; lastCat = x.cat; }
      const twin = list.some((y) => y !== x && y.pl.gb === x.pl.gb && y.pl.fairUse === x.pl.fairUse && y.pl.users === x.pl.users);
      body += x.pl.soldOut ? outOfStock(x.pl) : planOption(x.pl, x.pl.id === p.plan, x.pl.id === best, twin);
    });

    // Entries the picker has no other way to: a plan built to measure.
    const me = JK.me || {};
    body += '<div class="jk-list">' + C.ListItem({ Icon: 'edit', Title: 'سرویس دلخواه', Subtitle: 'حجم، مدت و تعداد کاربر را خودت بساز', _attrs: JK.go_('custom'), _cls: '' }) +
      '</div>';
    const top = ui.header('خرید سرویس', 'موقعیت و پلن را انتخاب کن', 'Back');
    let bottom;
    if (picked) {
      const wallet = (JK.me && JK.me.wallet) || 0;
      bottom = C.StickyBar({ Action: 'ادامه · ' + fmt.n(picked.pl.price), Label: planTitle(picked.pl) + fmt.sep + panel.name,
        Sub: wallet >= picked.pl.price ? 'موجودی کیف پولت کافی است' : 'موجودی کیف پولت ' + fmt.toman(picked.pl.price - wallet) + ' کم است', _attrs: 'data-sticky="buy-continue"' });
    } else bottom = compact ? '' : ui.actions(JK.btn('یک پلن انتخاب کن', null, { disabled: true }));
    JK.after(decorateControls);
    return ui.page(top, body, bottom);
  }
  /** buy-12 «خطا»: the server's sentence when it gave one, the design's otherwise. */
  const buyError = (e) => stateFrame(brand(), C.StateCard({ Tone: 'Lavender', Art: 'disconnected', Title: 'فروشگاه در دسترس نیست',
    Body: (e && e.error && e.status !== 0) ? fmt.text(e.error) : 'کمی بعد دوباره تلاش کن یا از پشتیبانی بپرس.', _cls: '' }), [retry, support]);

  JK.route('buy', (p) => {
    p = p || {};
    if (cat && Date.now() - catAt < 45000) return buyPage(p);
    return loadCatalog().then(() => buyPage(p), (e) => buyError(e));
  }, { loading: buyLoading });

  JK.on('buy-retry', () => { cat = null; return JK.refresh(); });
  const here = () => JK.current().params;
  JK.on('buy-loc', (el) => { const p = here(); p.loc = +el.getAttribute('data-id'); p.dur = null; p.plan = null; return JK.refresh(); });
  JK.on('buy-dur', (el) => { const p = here(); p.dur = +el.getAttribute('data-v'); p.plan = null; return JK.refresh(); });
  JK.on('buy-plan', (el) => {
    const p = here(); const id = +el.getAttribute('data-id');
    if (p.plan === id) return openPlanSheet(id);   // a second tap on the chosen plan reads its details
    p.plan = id; return JK.refresh();
  });
  let starting = false;
  JK.on('buy-continue', () => {
    if (starting) return;
    const p = here(); const found = findPlan(p.plan);
    if (!found) return;
    starting = true;
    return JK.checkout.start(found.pl, found.panel).finally(() => { starting = false; });
  });
  function findPlan(id) {
    for (const panel of ((cat && cat.panels) || [])) for (const x of flat(panel)) if (x.pl.id === id) return x;
    return null;
  }

  /* ── buy-14 «جزئیات پلن» ───────────────────────────────────────── */
  const NOTE = { perk: 'Mint', tip: 'Cream', faq: 'Sky', warning: 'Rose', about: 'Canvas' };
  /** Every info block field is escaped by the Note component (text parameters are escaped, never `_html`). */
  const infoNotes = (blocks) => (blocks || []).map((b) => C.Note({ Tone: NOTE[b.type] || 'Canvas', Title: [b.icon, b.title || b.label].filter(Boolean).join(' '), Body: fmt.text(b.body), _cls: '' })).join('');
  function openPlanSheet(id) {
    const x = findPlan(id); if (!x) return;
    const { pl, panel } = x;
    const blocks = (pl.blocks || []).concat(x.cat.blocks || []);   // the plan's own first, then its category's
    JK.sheet.open(C.SheetHeader({ Title: planTitle(pl), Subtitle: [panel.name, pl.users > 0 ? fmt.users(pl.users) : '', fmt.toman(pl.price)].filter(Boolean).join(fmt.sep), _cls: '' }) +
      (blocks.length ? infoNotes(blocks) : C.Note({ Tone: 'Canvas', Title: 'شرایط پلن', Body: planDetails(pl).join(fmt.sep), _cls: '' })) +
      (pl.soldOut ? '' : JK.btn('انتخاب همین پلن', { act: 'plan-pick', data: { id: pl.id } })) + JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' }));
  }
  JK.on('plan-pick', (el) => { const id = +el.getAttribute('data-id'); JK.sheet.close(); here().plan = id; return JK.refresh(); });

  /** The `plan` route: the picker with that plan chosen and its details open. */
  JK.route('plan', (p) => loadCatalog().then(() => {
    let found = null;
    for (const panel of (cat.panels || [])) for (const x of flat(panel)) if (x.pl.id === +p.id && (!p.panel || panel.id === +p.panel)) found = found || x;
    if (!found) return buyPage(p);
    p.loc = found.panel.id; p.dur = found.pl.days; p.plan = found.pl.id;
    const html = buyPage(p);
    if (!p._shown) { p._shown = true; JK.after(() => openPlanSheet(found.pl.id)); }
    return html;
  }, (e) => buyError(e)), { loading: buyLoading });

  /* ═══════════════════════════ the checkout ═══════════════════════════ */
  const checkout = JK.checkout = {};
  let S = null;   // the open checkout: {order, opts, gate, view, ticked, …}

  const KIND_OFFERS_CODE = ['plan', 'renew', 'custom'];
  const topupAmounts = (short) => [100000, 200000, 500000].filter((a) => a > short).slice(0, 2);
  const amountLabel = (v) => v % 1000 === 0 ? fmt.n(v / 1000) + ' هزار' : fmt.toman(v);

  checkout.open = (order, opts) => {
    opts = opts || {};
    if (!order) return;
    if (order.amount == null || !order.stage) {   // a bare {id}: read the invoice first, the sheet shows its loading state meanwhile
      JK.sheet.open(C.SheetHeader({ Title: 'تأیید و پرداخت', Subtitle: 'در حال دریافت فاکتور…', _cls: '' }) + ui.skel(82) + ui.skel(73) + ui.skel(48));
      return api('order', { id: order.id }).then((r) => { JK.sheet.close(); return checkout.open(r.order, opts); }, (e) => { JK.sheet.close(); JK.fail(e); });
    }
    if (order.status && order.status !== 'pending') { return JK.go('order', { id: order.id }); }
    const seen = store.get('seen') || {}; seen[order.id] = order.amount; store.set('seen', seen);
    S = { order, opts, gate: opts.gate !== undefined ? opts.gate : null, view: 'main', ticked: false, paying: false, notice: null,
      chip: 0, noHybrid: false, code: { value: '', error: '' }, channels: null, card: null };
    setGate(S.gate);
    draw(true);
    return S;
  };
  /** checkoutOpen then open: the invoice for one plan on one server. */
  checkout.start = (plan, panel, opts) => api('checkoutOpen', { plan: plan && plan.id != null ? plan.id : plan, panel: panel && panel.id != null ? panel.id : panel }).then(
    (r) => checkout.open(r.order, Object.assign({ gate: r.gate }, opts || {})),
    (e) => { JK.fail(e); if (e && e.code === 'gone') { cat = null; JK.refresh(); } });

  /** For fixtures and tests: the open session, and a redraw after the test changed it. */
  checkout.state = () => S;
  checkout.redraw = () => draw();

  /** What is still owed before paying. The rules text shown is always the one of the version being accepted;
   *  a renewal owes the rules only — a customer who left the channel may still renew (MiniAppCheckoutController::pay). */
  function setGate(gate) {
    const renew = S.order && S.order.type === 'renew';
    S.gate = gate && renew ? (gate.rules ? { rules: gate.rules, channels: [] } : null) : gate || null;
    if (S.gate && S.gate.rules) S.rules = S.gate.rules;   // kept after acceptance, so «مشاهده» still reads it
    if (S.gate && S.gate.channels && !S.channels) S.channels = S.gate.channels.slice();
  }
  /** An answer belongs to the sheet that asked: closed (or replaced) meanwhile, it changes nothing. */
  const still = (fn) => { const s = S; return (r) => S === s && s ? fn(r) : undefined; };

  function draw(first) {
    if (!S) return;
    const mine = S, html = views[S.view](S);
    // Closed while the money is moving: the answer still has to land somewhere, so the session outlives its sheet.
    if (first) JK.sheet.open(html, () => { if (S !== mine) return; if (mine.paying) mine.hidden = true; else S = null; });
    else { JK.sheet.update(html); const ov = document.getElementById('jk-ov'); if (ov) { JK.decorate(ov.firstChild); decorateControls(ov.firstChild); decorateRules(ov.firstChild); } }
    if (first) { const ov = document.getElementById('jk-ov'); if (ov) { decorateControls(ov.firstChild); decorateRules(ov.firstChild); } }
  }
  const header = (title, subtitle) => C.SheetHeader({ Title: title, Subtitle: subtitle, _cls: '' });
  const idle = () => !S.paying;

  /** What the sheet says under its title: the strongest thing true of the invoice. */
  const subtitle = (o) => {
    if (o.discount > 0) return fmt.toman(o.discount) + ' کمتر می‌پردازی.';
    if (!o.canPay && o.short > 0) return 'فقط ' + fmt.toman(o.short) + ' تا خرید فاصله داری.';
    return 'یک نگاه آخر و تمام.';
  };
  const summaryOf = (o, change) => {
    // A store product rides on a plan row too, but it is not a service: no traffic, no duration, only its own title.
    const pl = o.kind === 'store' ? null : o.plan, srv = o.server && o.server.name;
    const title = pl && o.type === 'new' ? planTitle(pl) : fmt.text(o.title);
    const meta = pl ? [srv, pl.users > 0 ? fmt.users(pl.users) : '', pl.duration].filter(Boolean).join(fmt.sep) : (srv || '');
    return C.OrderSummary({ Action: change ? 'Change' : 'None', Title: title, Meta: meta, Server: flag(srv), _cls: '', _attrs: change ? JK.act_('co-change') : '' });
  };
  const paymentOf = (o) => C.PaymentMethod({ State: o.canPay ? 'Selected' : 'Short',
    s: o.canPay ? 'موجودی ' + fmt.toman(o.wallet) : 'موجودی ' + fmt.n(o.wallet) + ' · کسری ' + fmt.toman(o.short), _cls: '' });
  const kv = (label, value, tone) => C.KeyValueRow({ Label: label, Value: value, Tone: tone || 'Default', _cls: '' });
  const priceCard = (o) => {
    let rows;
    if (o.discount > 0) {   // buyplus-08
      rows = kv('قیمت پلن', fmt.toman(o.base)) + kv('تخفیف', '\u200F−' + fmt.toman(o.discount), 'Success') + C.Divider() + kv('قابل پرداخت', fmt.toman(o.amount), 'Primary');
    } else if (!o.canPay && o.short > 0) {   // buy-05
      rows = kv('قیمت پلن', fmt.toman(o.amount)) + kv('از کیف پول', fmt.toman(o.wallet)) + kv('پرداخت الان', fmt.toman(o.short), 'Primary');
    } else rows = kv('قیمت پلن', fmt.toman(o.amount)) + kv('مانده‌ی کیف پول بعد از خرید', fmt.toman(o.wallet - o.amount), 'Success');
    return '<div class="jk-card jk-canvas jk-g8">' + rows + '</div>';
  };
  const offersCode = (o) => S.opts.code !== false && KIND_OFFERS_CODE.includes(o.kind || 'plan');
  const codeRow = (o) => o.code && o.discount > 0
    ? '<div class="jk-row jk-g10" style="background:var(--jk-mint);border-radius:var(--jk-radius-lg);padding:12px">' + // design «DiscountApplied»: mint block, 12 pad
        C.IconBox({ Tone: 'Mint', Size: 'sm', Icon: 'check' }) +
        '<div class="jk-col jk-grow"><span class="jk-label" style="color:var(--jk-green)">' + esc('کد ' + fmt.text(o.code) + ' اعمال شد') + '</span><span class="jk-muted">' + esc(fmt.toman(o.discount) + ' تخفیف') + '</span></div>' +
        '<span class="jk-label jk-tap" style="color:var(--jk-red)" role="button" tabindex="0" ' + JK.act_('co-code-remove') + '>حذف</span></div>'
    : '<div class="jk-list">' + C.ListItem({ Tone: 'Peach', Icon: 'percent', Title: 'کد تخفیف دارم', 'Show subtitle': false, _attrs: JK.act_('co-code'), _cls: '' }) + '</div>';

  /* the rules row: tick = accept, «مشاهده» = read */
  const rulesShown = () => !!((S.gate && S.gate.rules) || S.ticked);
  const rulesRow = () => !rulesShown() ? '' : C.RulesConsent({ State: S.ticked ? 'Checked' : 'Unchecked', _html: S.rules ? undefined : { t2: '' }, _attrs: 'data-rc="1"', _cls: '' });
  document.addEventListener('click', (ev) => {
    const root = ev.target.closest && ev.target.closest('[data-rc]');
    if (!root || !S) return;
    ev.preventDefault(); JK.haptic('tap');
    const spans = root.querySelectorAll(':scope > span');
    if (spans[1] && spans[1].contains(ev.target) && S.rules) { S.view = 'rules'; draw(); } else if (idle()) Promise.resolve(acceptRules()).catch(JK.fail);
  });
  function decorateRules(root) {
    root.querySelectorAll('[data-rc] [data-l="Checkbox"]').forEach((b) => { b.setAttribute('role', 'checkbox'); b.setAttribute('tabindex', '0'); b.setAttribute('aria-checked', String(!!S && S.ticked)); b.setAttribute('aria-label', 'قوانین فروشگاه را می‌پذیرم'); });
    root.querySelectorAll('[data-rc] > span:nth-of-type(2)').forEach((b) => { b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0'); });
  }
  /** Accept the rules version that was SHOWN, then say what is left (the channels). */
  function acceptRules() {
    if (!S.gate || !S.gate.rules) { S.ticked = true; S.view = 'main'; draw(); return; }
    return api('rules', { version: S.gate.rules.version }).then(still((r) => {
      setGate(r.gate); S.ticked = true;
      if (S.gate && S.gate.channels && S.gate.channels.length) { S.channels = S.channels || S.gate.channels.slice(); S.view = 'channels'; } else S.view = 'main';
      draw();
    }), still((e) => { if (e && e.gate) { setGate(e.gate); S.view = 'rules'; draw(); } JK.fail(e); }));
  }
  const pendingGate = () => !!(S.gate && ((S.gate.rules) || (S.gate.channels && S.gate.channels.length)));

  const views = {};
  /** buy-04 / buy-05 / buy-15 / buyplus-05 / 08 / 10 / 13 — the sheet. */
  views.main = (s) => {
    const o = s.order, short = !o.payInBot && !o.canPay && o.short > 0;
    if (s.chip >= amounts0(o).length) s.chip = 0;   // a bigger shortfall leaves fewer round amounts to offer
    const change = s.opts.change !== false && ['plan', 'custom'].includes(o.kind || 'plan');
    let html = header('تأیید و پرداخت', subtitle(o));
    if (s.notice) html += C.Note({ Tone: 'Cream', Title: s.notice.title, Body: s.notice.body, _cls: '' });
    html += summaryOf(o, change);
    if (!o.payInBot) html += paymentOf(o);
    if (offersCode(o)) html += codeRow(o);
    if (short) {
      const amounts = amounts0(o);
      html += '<div class="jk-col" style="gap:8px">' + section('چقدر شارژ می‌کنی؟') + '<div class="jk-split">' + amounts.map((a, i) => C.Chip({ State: s.chip === i ? 'On' : 'Off', _cls: '',
        Label: amountLabel(a) + (i === 0 ? fmt.sep + 'فقط کسری' : ''), _tag: 'button', _attrs: 'style="height:40px" data-act="co-chip" data-i="' + i + '" type="button"' })).join('') + '</div></div>';   // design: label + 8 gap
    }
    const blocked = pendingGate();
    if (!blocked) html += priceCard(o);   // buy-15: while the rules are owed the sheet shows no figures
    html += rulesRow();
    if (blocked) html += '<span ' + JK.act_('co-channels') + ' role="button" tabindex="0" class="jk-center jk-tap" style="justify-content:center;color:var(--jk-amber)">' + esc(s.gate.rules ? 'برای ادامه، قوانین فروشگاه را بپذیر.' : 'هنوز در همه‌ی کانال‌ها عضو نشده‌ای.') + '</span>';
    const amount = short ? (s.chip === 0 ? o.short : amounts0(o)[s.chip]) : o.amount;
    const label = o.payInBot ? 'انتخاب روش پرداخت در ربات' : short ? 'شارژ ' + fmt.toman(amount) + ' و ادامه' : (o.amount > 0 ? 'پرداخت ' + fmt.toman(o.amount) : 'ثبت سفارش رایگان');
    html += JK.btn(label, { act: short ? 'co-topup' : 'co-pay' }, { disabled: blocked || !!(s.notice && s.notice.fatal) });
    if (!o.payInBot && !offersCode(o) && !s.notice && !blocked) html += micro(short ? 'سفارشت نگه داشته می‌شود؛ بعد از شارژ با یک تأیید، خرید کامل می‌شود.' : 'خرید فقط با تأیید تو و از کیف پول انجام می‌شود.');
    return html;
  };
  const amounts0 = (o) => [o.short].concat(topupAmounts(o.short));

  /** buy-16 «در حال ثبت» — while the charge runs nothing else can be tapped. */
  views.submitting = (s) => header('تأیید و پرداخت', 'یک نگاه آخر و تمام.') + summaryOf(s.order, false) + paymentOf(s.order) + rulesRow() +
    JK.btn('در حال ثبت سفارش…', null, { busy: true });

  /** buy-06 «قوانین و عضویت». */
  views.rules = (s) => {
    const g = s.gate || {};
    return header('قوانین فروشگاه', 'پیش از اولین خرید، یک بار.') +
      '<div class="jk-card jk-canvas jk-g10"><span>' + lines(s.rules && s.rules.text) + '</span></div>' +
      ((g.channels || []).length ? '<div class="jk-list">' + g.channels.map((c, i) => (i ? C.Divider({ _cls: '' }) : '') + channelItem(c, false, 'عضو شو، بعد «بررسی» را بزن', true)).join('') + '</div>' : '') +
      JK.btn('می‌پذیرم؛ بررسی و ادامه', { act: 'co-rules-ok' }) + JK.btn('فعلاً نه', { act: 'co-back' }, { type: 'Secondary' });
  };
  const channelItem = (c, joined, sub, rules) => C.ListItem({ Tone: rules ? 'Lavender' : joined ? 'Mint' : 'Cream', Icon: rules ? 'link' : undefined, Title: fmt.text(c.title), Subtitle: sub, _cls: '',
    _attrs: c.url ? JK.act_('co-channel-open', { url: c.url }) : '' });
  /** buy-17 «عضویت کامل نیست». */
  views.channels = (s) => {
    const all = s.channels || [];
    const pending = new Set(((s.gate && s.gate.channels) || []).map((c) => c.title));
    return header('عضویت در کانال', 'پیش از خرید، این مرحله را کامل کن.') +
      '<div class="jk-list">' + all.map((c, i) => (i ? C.Divider({ _cls: '' }) : '') + channelItem(c, !pending.has(c.title), pending.has(c.title) ? 'هنوز عضو نیستی' : 'عضو شدی')).join('') + '</div>' +
      (pending.size ? hint('هنوز در همه‌ی کانال‌ها عضو نشده‌ای.') : '') +
      JK.btn('بررسی دوباره', { act: 'co-channels-check' }) + JK.btn('فعلاً نه', { act: 'co-back' }, { type: 'Secondary' });
  };

  /** buyplus-06 / buyplus-07 — the code entry. */
  views.code = (s) => header('کد تخفیف', 'کد را بنویس یا بچسبان.') +
    C.Field({ State: s.code.error ? 'Error' : 'Focused', Label: 'کد تخفیف', Hint: s.code.error, 'Show hint': !!s.code.error, _cls: '',
      _html: { Value: '<input class="jk-input" id="co-code" style="' + BARE + '" type="text" inputmode="text" autocapitalize="characters" autocomplete="off" maxlength="64" dir="ltr" aria-label="کد تخفیف" value="' + esc(s.code.value) + '">' } }) +
    JK.btn('اعمال کد', { act: 'co-code-apply' }) + JK.btn('انصراف', { act: 'co-back' }, { type: 'Secondary' });

  /** The card-to-card leg of a split payment: where to pay, then the receipt. */
  views.card = (s) => {
    const c = s.card;
    return header('کارت‌به‌کارت', 'مبلغ را واریز کن و رسید را بفرست.') +
      C.BankCardInfo({ t1: 'حساب فروشگاه', Number: c.cardNumber ? c.cardNumber.replace(/\D/g, '').replace(/(\d{4})(?=\d)/g, '$1  ') : '', Owner: 'مبلغ ' + fmt.toman(c.amount) + (c.exact ? ' · دقیقاً همین مبلغ' : ''), _attrs: 'data-card="1"', _cls: '' }) +
      (c.instructions ? '<div class="jk-card jk-canvas jk-g10"><span>' + lines(c.instructions) + '</span></div>' : '') +
      (c.file ? C.AttachmentChosen({ Trailing: 'Change', Title: 'رسید انتخاب شد', Sub: c.file.name, t1: 'تغییر', _attrs: JK.act_('co-pick'), _cls: '' })
        : C.UploadZone({ _attrs: JK.act_('co-pick'), _cls: '' })) +
      '<input type="file" id="co-file" class="jk-sr" accept="image/*" aria-label="رسید">' +
      JK.btn('ارسال رسید', { act: 'co-receipt' }, { disabled: !c.file }) + JK.btn('بعداً', { act: 'co-back' }, { type: 'Secondary' });
  };
  document.addEventListener('click', (ev) => {
    const t = ev.target.closest && ev.target.closest('[data-card] [data-l="Button"]');
    if (!t || !S || !S.card) return;
    ev.preventDefault(); const i = [...t.parentNode.querySelectorAll('[data-l="Button"]')].indexOf(t);
    JK.copy(i === 0 ? (S.card.cardNumber || '') : String(S.card.amountRial || S.card.amount), i === 0 ? 'شماره کارت کپی شد' : 'مبلغ کپی شد');
  });
  document.addEventListener('change', (ev) => {
    const el = ev.target;
    if (el && el.id === 'co-file' && S && S.card) { S.card.file = el.files && el.files[0] ? el.files[0] : null; draw(); }
  });

  /* ── checkout actions ───────────────────────────────────────────── */
  const need = (fn) => (el, ev) => S ? fn(el, ev) : undefined;
  JK.on('co-change', need(() => { JK.sheet.close(); }));
  JK.on('co-back', need(() => { S.view = 'main'; draw(); }));
  JK.on('co-chip', need((el) => { S.chip = +el.getAttribute('data-i'); draw(); }));
  JK.on('co-rules-ok', need((el) => { const done = JK.busy(el); return Promise.resolve(acceptRules()).finally(done); }));
  JK.on('co-channels', need(() => { if (S.gate && S.gate.rules) { S.view = 'rules'; } else { S.channels = S.channels || (S.gate.channels || []).slice(); S.view = 'channels'; } draw(); }));
  JK.on('co-channel-open', (el) => JK.openLink(el.getAttribute('data-url')));
  JK.on('co-channels-check', need((el) => {
    const done = JK.busy(el);
    return api('rules', { version: S.gate && S.gate.rules ? S.gate.rules.version : 0 }).then(still((r) => {
      setGate(r.gate);
      if (!pendingGate()) { S.view = 'main'; S.ticked = true; } draw();
    }), (e) => { done(); JK.fail(e); });
  }));

  /* discount code */
  JK.on('co-code', need(() => { S.view = 'code'; S.code.error = ''; draw(); JK.after(() => {}); const i = document.getElementById('co-code'); if (i) i.focus(); }));
  JK.on('co-code-apply', need((el) => {
    const input = document.getElementById('co-code'); const value = input ? input.value.trim() : '';
    S.code.value = value;
    if (!value) { S.code.error = 'کد تخفیف را بنویس.'; draw(); return; }
    const done = JK.busy(el);
    return api('checkoutCode', { order: S.order.id, code: value }, { raw: true }).then(still((r) => { S.order = r.order; S.code = { value: '', error: '' }; S.view = 'main'; draw(); }),
      still((e) => { done(); if (e && e.order) S.order = e.order; S.code.error = fmt.text((e && e.error) || 'کد اعمال نشد.'); draw(); if (e && e.code === 'closed') closedOrder(e); }));
  }));
  JK.on('co-code-remove', need((el) => api('checkoutCode', { order: S.order.id, code: '' }).then(still((r) => { S.order = r.order; draw(); }))));

  /** The sentence the server gave, on top of the invoice it left unpaid. */
  const NOTICE = { price_changed: 'قیمت این پلن عوض شده', discount_dropped: 'کد تخفیف برداشته شد', gone: 'این پلن دیگر در دسترس نیست' };
  const stale = (e) => { if (e.order) S.order = e.order; S.notice = { title: NOTICE[e.code] || 'پرداخت انجام نشد', body: fmt.text(e.error), fatal: e.code === 'gone' || e.code === 'review' }; S.paying = false; S.view = 'main'; draw(); };
  const closedOrder = (e) => { JK.sheet.close(); JK.toast(fmt.text(e.error), 'Warning'); };

  /** Pay: the wallet, once, at the figure that was shown. */
  JK.on('co-pay', need(() => {
    if (S.paying) return;
    const s = S, order = s.order, expect = order.amount;
    s.paying = true; s.view = 'submitting'; draw();
    return api('checkoutPay', { order: order.id, expect }).then((r) => {
      s.paying = false;
      if (r.handoff) { JK.sheet.close(); if (r.sent) JK.toast('فاکتور را در ربات برایت فرستادیم؛ از همان‌جا پرداخت کن.'); return JK.openBot(r.payload); }
      return paid(r, s);
    }, (e) => {
      s.paying = false;
      if (S !== s || s.hidden) { if (S === s) S = null; return JK.fail(e); }
      S.view = 'main';
      if (e && e.gate) { setGate(e.gate); S.ticked = false; }
      if (e && (e.code === 'price_changed' || e.code === 'discount_dropped' || e.code === 'gone' || e.code === 'review')) {
        if (e.code === 'gone') return goneOrder(order, e);
        return stale(e);
      }
      if (e && e.code === 'insufficient') { if (e.order) S.order = e.order; S.notice = null; draw(); return; }
      if (e && e.code === 'closed') return closedOrder(e);
      draw(); JK.fail(e);
    });
  }));
  /** The plan went away between the invoice and the tap (buy-18): nothing was charged. */
  function goneOrder(order, e) { JK.sheet.close(); JK.replace('order', { id: order.id, gone: e.error }); }

  /** `s` is the session that paid: its sheet may be closed by now, or another one open — the charge is real either way. */
  function paid(r, s) {
    const done = s.opts.onPaid, order = r.order;
    if (JK.me && r.wallet != null) JK.me.wallet = r.wallet;
    const seen = store.get('seen') || {}; delete seen[order.id]; store.set('seen', seen);
    const waits = store.get('wait') || {}; delete waits[order.id]; store.set('wait', waits);
    if (S !== s) { JK.toast('خریدت ثبت شد؛ در «سوابق خرید» هست.'); return; }
    JK.sheet.close(); S = null;
    if (done) done(order); else JK.go('order', { id: order.id });
  }
  /* ── the split payment: the shortfall through `topup {order}` ──── */
  const setWait = (id, rec) => { const all = store.get('wait') || {}; all[id] = rec; store.set('wait', all); };
  JK.on('co-topup', need((el) => {
    if (S.paying) return;
    const s = S, o = S.order, amounts = amounts0(o), amount = amounts[S.chip] || o.short;
    const hybrid = S.chip === 0 && !S.noHybrid;
    const body = hybrid ? { order: o.id } : { amount: Math.max(amount, 10000) };
    const done = JK.busy(el);
    S.paying = true;
    // Closing the sheet before the answer is a «no»: no bank page opens, and the invoice waits in the history.
    const left = () => { s.paying = false; if (S === s && !s.hidden) return false; if (S === s) S = null; return true; };
    return api('topup', body).then((r) => { if (!left()) return topupAnswer(r, o, amount); }, (e) => {
      if (left()) return; done();
      if (e && (e.status === 0 || e.status >= 500 || !e.status)) {   // buy-08: we cannot tell whether the bank was reached
        setWait(o.id, { kind: 'unknown', amount, at: Date.now(), price: o.amount }); JK.sheet.close(); return JK.go('order', { id: o.id });
      }
      if (e && e.order) S.order = e.order;
      if (e && ['hybrid_off', 'hybrid_unavailable', 'empty_wallet'].includes(e.code)) S.noHybrid = true;
      if (e && e.code === 'closed') return closedOrder(e);
      S.notice = { title: e && e.code === 'price_changed' ? NOTICE.price_changed : 'شارژ انجام نشد', body: fmt.text((e && e.error) || 'دوباره امتحان کن.') }; draw();
    });
  }));
  function topupAnswer(r, o, amount) {
    if (r.order) S.order = r.order;
    if (r.payUrl) {
      setWait(o.id, { kind: 'gateway', hybrid: !!r.hybrid, amount: r.amount || amount, fee: r.fee || 0, total: r.total || 0, at: Date.now(), price: o.amount });
      JK.sheet.close(); JK.openLink(r.payUrl); return JK.go('order', { id: o.id });
    }
    if (r.card) { S.card = { paymentId: r.paymentId, amount: r.amount, exact: r.exact, amountRial: r.amountRial, instructions: r.instructions, cardNumber: r.cardNumber, hybrid: !!r.hybrid, file: null }; S.view = 'card'; return draw(); }
    if (r.handoff) { JK.sheet.close(); JK.toast(r.message || 'این مبلغ را از داخل ربات پرداخت کنید.', 'Warning'); return JK.openLink(r.botLink); }
    JK.sheet.close(); JK.openBot(r.payload);   // `redirect`: nothing here takes it, the bot does
  }
  JK.on('co-pick', need(() => { const i = document.getElementById('co-file'); if (i) i.click(); }));
  JK.on('co-receipt', need((el) => {
    const c = S.card; if (!c || !c.file) return;
    const fd = new FormData(); fd.append('payment', c.paymentId); fd.append('receipt', c.file);
    const done = JK.busy(el), o = S.order;
    return api('receipt', fd).then((r) => {
      setWait(o.id, { kind: 'review', amount: c.amount, at: Date.now(), price: o.amount });
      JK.sheet.close(); if (r.message) JK.toast(r.message); JK.go('order', { id: o.id });
    }, (e) => { done(); JK.fail(e); });
  }));

  /* ═══════════════════════════ the status page ═══════════════════════════ */
  const trackingLabel = (o) => 'سفارش ' + fmt.id(o.tracking || o.id);
  const stepsCard = (a, b, c3) => '<div class="jk-card">' + a + b + c3 + '</div>';
  const plainSummary = (o) => C.OrderSummary({ Action: 'None', Title: o.plan && o.kind !== 'store' && o.type === 'new' ? planTitle(o.plan) : fmt.text(o.title),
    Meta: o.plan && o.kind !== 'store' ? [o.server && o.server.name, o.plan.users > 0 ? fmt.users(o.plan.users) : '', o.plan.duration].filter(Boolean).join(fmt.sep) : '', Server: flag(o.server && o.server.name), _cls: '' });
  const statusPage = (o, body, buttons) => ui.page(ui.header('وضعیت سفارش', trackingLabel(o), 'Plain'), body, ui.actions.apply(null, buttons), { gap: 14 });
  const headline = (title, text) => '<span class="jk-title jk-center">' + esc(title) + '</span>' + (text ? '<span class="jk-center" style="font:var(--jk-text-body);color:var(--jk-muted)">' + esc(text) + '</span>' : '');   // design: 14/23 muted, centred
  const prepStep = C.Step({ State: 'Todo', Title: 'آماده‌سازی سرویس', Subtitle: 'چند ثانیه بعد از تأیید', _cls: '' });
  const afterPaymentStep = (sub) => C.Step({ State: 'Todo', Subtitle: sub, _cls: '' });

  let pollTimer = null, polls = 0, drawn = '';
  const signature = (o) => [o.stage, o.canPay, o.amount, o.status].join('|');
  function startPoll(o, active) {
    clearInterval(pollTimer); polls = 0; drawn = signature(o);
    if (!active) return;
    pollTimer = setInterval(() => {
      const cur = JK.current();
      if (!cur || cur.name !== 'order' || +cur.params.id !== o.id || ++polls > 45) { clearInterval(pollTimer); return; }
      if (document.visibilityState && document.visibilityState !== 'visible') return;
      api('order', { id: o.id }, { raw: true }).then((r) => { if (signature(r.order) !== drawn) { clearInterval(pollTimer); JK.refresh(); } }, () => { /* the next tick tries again */ });
    }, 4000);
  }

  JK.route('order', (p) => api('order', { id: p.id }).then((r) => {
    const o = r.order; if (JK.me && r.wallet != null) JK.me.wallet = r.wallet;
    const rec = (store.get('wait') || {})[o.id];
    const seenPrice = (store.get('seen') || {})[o.id];
    if (o.stage === 'ready') { clearInterval(pollTimer); return successPage(o); }
    const html = statusFor(o, rec, seenPrice, p);
    startPoll(o, o.stage === 'review' || o.stage === 'preparing' || (o.stage === 'open' && rec && rec.kind === 'gateway'));
    return html;
  }), { loading: () => ui.page(ui.header('وضعیت سفارش', '', 'Plain'), ui.skel(150, 'xl') + ui.skel(28) + ui.skel(189) + ui.skel(82), '', { gap: 14 }) });

  function statusFor(o, rec, seenPrice, p) {
    const back = JK.btn('بازگشت؛ سفارش محفوظ می‌ماند', { go: 'back' }, { type: 'Secondary' });
    // buy-18: the plan went away (the server said so at pay, or the order is closed without a service)
    if (p.gone || (o.stage === 'closed' && !o.account) || o.stage === 'refunded') {
      const amount = rec && rec.amount ? fmt.toman(rec.amount) + 'ی که شارژ کردی در کیف پولت مانده؛ یک پلن دیگر انتخاب کن.' : 'پولی از حساب تو کم نشده؛ یک پلن دیگر انتخاب کن.';
      return statusPage(o, C.StateCard({ Tone: 'Surface', Art: 'empty', Title: o.stage === 'refunded' ? 'این سفارش بازپرداخت شد' : 'این پلن دیگر در دسترس نیست', Body: o.stage === 'refunded' ? 'مبلغ سفارش به کیف پولت برگشته است.' : (p.gone || amount), _cls: '' }),
        [JK.btn('دیدن پلن‌های فعلی', { root: 'buy' }), JK.btn('رفتن به کیف پول', { go: 'wallet' }, { type: 'Secondary' })]);
    }
    if (o.stage === 'preparing') {
      return statusPage(o, art('building', 150) + headline('آماده‌سازی سرویس', 'پرداختت تأیید شد و سرویس در حال ساخته شدن است.') +
        stepsCard(C.Step({ State: 'Done', Title: 'پرداخت', Subtitle: fmt.toman(o.amount), _cls: '' }), C.Step({ State: 'Current', Title: 'آماده‌سازی سرویس', Subtitle: 'چند ثانیه بعد از تأیید', _cls: '' }), '') + plainSummary(o),
        [JK.btn('بررسی دوباره', { act: 'order-refresh' }), JK.btn('رفتن به خانه', { root: 'home' }, { type: 'Secondary' })]);
    }
    if (o.stage === 'review' && rec && rec.kind === 'review') {   // the receipt of a card transfer: the shop decides, not a bank
      return statusPage(o, art('receipt', 150) + headline('رسیدت در حال بررسی است', 'بعد از تأیید فروشگاه، سفارش خودش کامل می‌شود. لطفاً دوباره واریز نکن.') +
        stepsCard(C.Step({ State: 'Current', Title: 'بررسی رسید', Subtitle: fmt.toman(rec.amount) + fmt.sep + 'معمولاً کمتر از یک ساعت', _cls: '' }), afterPaymentStep('بعد از تأیید فروشگاه'), prepStep) + plainSummary(o),
        [JK.btn('بررسی دوباره', { act: 'order-refresh' }), back]);
    }
    if (o.stage === 'review' || (o.stage === 'open' && rec && rec.kind === 'gateway' && !o.canPay)) {   // buy-07
      const shown = rec && rec.total ? fmt.toman(rec.total) + ' با کارمزد درگاه' : fmt.toman((rec && rec.amount) || o.short || o.amount);
      return statusPage(o, art('waiting', 150) + headline('منتظر نتیجه‌ی پرداختیم', 'نتیجه هنوز از بانک نرسیده. لطفاً دوباره پرداخت نکن.') +
        stepsCard(C.Step({ State: 'Current', Title: 'شارژ کیف پول', Subtitle: shown + ' · در حال بررسی', _cls: '' }), afterPaymentStep('بعد از رسیدن پرداخت'), prepStep) + plainSummary(o),
        [JK.btn('بررسی وضعیت پرداخت', { act: 'order-refresh' }), back]);
    }
    if (o.stage === 'open' && rec && rec.kind === 'unknown') {   // buy-08
      return statusPage(o, art('search', 150) + headline('فعلاً پرداخت را تکرار نکن', 'ارتباط با درگاه کامل نشد. این یعنی ناموفق نیست؛ اگر پول کم شده باشد، به کیف پولت می‌رسد.') +
        stepsCard(C.Step({ State: 'Failed', Title: 'شارژ کیف پول', Subtitle: 'نتیجه نامشخص · ' + fmt.toman(rec.amount), _cls: '' }), afterPaymentStep('بعد از رسیدن پرداخت'), prepStep),
        [JK.btn('بررسی دوباره همین پرداخت', { act: 'order-refresh' }), JK.btn('پیگیری از پشتیبانی', { go: 'support' }, { type: 'Secondary' })]);
    }
    if (o.stage === 'open') {
      if (o.inApp === false) {   // drawn by the bot: it is paid in the chat it was sent to
        return statusPage(o, art('wallet', 150) + headline(fmt.text(o.title), 'این فاکتور را در ربات ساخته‌ای؛ پرداختش هم در همان گفت‌وگو است.') + plainSummary(o),
          [JK.btn('ادامه در ربات', { act: 'order-bot' }), back]);
      }
      const was = (rec && rec.price) || seenPrice;
      if (was && was !== o.amount) {   // buy-10: the price moved while the customer was away
        const rows = kv('قیمت قبلی', fmt.toman(was)) + kv('قیمت جدید', fmt.toman(o.amount), 'Warning') + kv('موجودی کیف پول', fmt.toman(o.wallet)) + (o.short > 0 ? kv('کسری', fmt.toman(o.short), 'Warning') : '');
        return statusPage(o, C.Note({ Tone: 'Cream', Title: 'قیمت این پلن عوض شده', Body: 'از وقتی برای پرداخت رفتی، قیمت از ' + fmt.toman(was) + ' به ' + fmt.toman(o.amount) + ' رسیده. بدون تأیید تو خریدی انجام نمی‌شود و پولت در کیف پول می‌ماند.', _cls: '' }) +
          '<div class="jk-card jk-g8">' + rows + '</div>',
          [JK.btn(o.short > 0 ? 'شارژ ' + fmt.toman(o.short) + ' و ادامه' : 'تأیید و خرید · ' + fmt.toman(o.amount), { act: 'order-pay' }), JK.btn('انتخاب پلن دیگر', { root: 'buy' }, { type: 'Secondary' })]);
      }
      if (o.canPay && rec) {   // buy-09: the money arrived; one confirmation is left
        return statusPage(o, art('wallet', 150) + headline('پرداختت رسید؛ یک تأیید مانده', fmt.toman(rec.amount) + ' به کیف پولت اضافه شد. خرید را تأیید کن تا سرویس ساخته شود.') +
          stepsCard(C.Step({ State: 'Done', Title: 'شارژ کیف پول', Subtitle: fmt.toman(rec.amount) + fmt.sep + when(rec.at), _cls: '' }), C.Step({ State: 'Current', _cls: '' }), prepStep) + plainSummary(o),
          [JK.btn('تأیید و خرید · ' + fmt.toman(o.amount), { act: 'order-pay' }), JK.btn('فعلاً نه؛ پول در کیف پول می‌ماند', { root: 'home' }, { type: 'Secondary' })]);
      }
      // an unpaid invoice the customer came back to: the checkout sheet is where it is paid
      return statusPage(o, art('wallet', 150) + headline(fmt.text(o.title), 'این سفارش هنوز پرداخت نشده است.') + plainSummary(o),
        [JK.btn(o.canPay ? 'پرداخت ' + fmt.toman(o.amount) : 'شارژ و ادامه', { act: 'order-pay' }), back]);
    }
    return statusPage(o, C.StateCard({ Tone: 'Surface', Art: 'empty', Title: 'این سفارش بسته شده است', Body: 'برای خرید تازه، یک پلن انتخاب کن.', _cls: '' }), [JK.btn('دیدن پلن‌ها', { root: 'buy' }), back]);
  }
  JK.on('order-refresh', () => JK.refresh());
  JK.on('order-bot', () => JK.openBot());
  /** From the status page a pay is the checkout sheet over the same invoice: one place that pays. */
  JK.on('order-pay', () => api('order', { id: JK.current().params.id }).then((r) => {
    if (r.order.stage !== 'open') return JK.refresh();
    return checkout.open(r.order, { onPaid: () => JK.refresh() });
  }));

  /* ═══════════════════════════ success ═══════════════════════════════ */
  const DONE_TITLE = { new: 'سرویست آماده است!', renew: 'تمدید انجام شد', topup: 'شارژ انجام شد' };
  const successLine = (o) => o.plan && o.type === 'new' ? planTitle(o.plan) + (o.server ? fmt.sep + o.server.name : '') : fmt.text(o.title);
  function successPage(o) {
    const connect = o.account ? JK.btn('اتصال به سرویس', { go: 'connect', params: { id: o.account } }) : JK.btn('سرویس‌های من', { go: 'services' });
    const later = JK.btn('بعداً؛ رفتن به خانه', { root: 'home' }, { type: 'Secondary' });
    const title = DONE_TITLE[o.type] || (o.kind && o.kind !== 'plan' ? 'انجام شد' : 'سرویست آماده است!');
    // buy-11 «موفقیت»: the mint hero has no header; its frame is the design «Stack» 56/20/24 with a mint fill
    const hero = '<div class="jk-col" style="gap:8px;padding:56px 20px 24px;background:var(--jk-mint);border-radius:0 0 var(--jk-radius-xl) var(--jk-radius-xl)">' + art('success', 230) +
      '<span class="jk-title jk-center" style="color:var(--jk-green-strong)">' + esc(title) + '</span>' +
      '<span class="jk-center" style="font:var(--jk-text-body);color:var(--jk-green)">' + esc(successLine(o)) + '</span></div>';
    const steps = o.account && o.type === 'new' ? section('دو قدم تا اتصال') + '<div class="jk-card">' +
      C.Step({ State: 'Current', Title: 'برنامه‌ی اتصال را باز کن', Subtitle: 'با دکمه‌ی زیر، لینک خودش اضافه می‌شود', _cls: '' }) +
      C.Step({ State: 'Todo', Title: 'دکمه‌ی اتصال را در برنامه بزن', Subtitle: 'برنامه نداری؟ از «برنامه‌ها» نصب کن', _cls: '' }) + '</div>' : '';
    const foot = micro(trackingLabel(o) + fmt.sep + fmt.toman(o.amount) + ' از کیف پول');
    return '<div class="jk-page"><div class="jk-top">' + hero + '<div class="jk-body" style="padding-top:20px">' + steps + foot + '</div></div>' + ui.actions(connect, later) + '</div>';
  }
  JK.route('success', (p) => api('order', { id: p.id }).then((r) => {
    if (r.order.stage !== 'ready') return JK.routes.order.render(p);
    return successPage(r.order);
  }));
})();
