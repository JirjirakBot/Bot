/* Flow «wallet» (design row wallet: wallet-00 … wallet-24) — the wallet tab, top-up (online rail or
 * card-to-card with a receipt), transfer, gift code, the transaction history and every status page.
 *
 * Routes: wallet (tab root) · history · topup (sheet) · topup-card · topup-status · transfer ·
 * giftcode (sheet).
 * Data: `me` (wallet, transactions, txnsMore), `transactions` (paging), `topup`, `receipt` (multipart),
 * `wallet` (op transfer | gift). Money is only ever the server's figure: the fee and the total of a
 * gateway top-up are shown exactly as `topup` returns them. */
(function () {
  'use strict';
  const JK = window.JK;
  /* The shared kit (flow-0wc.js) is normally loaded first; if the load order ever differs, this file waits for it. */
  function boot() {
  const C = JK.C, ui = JK.ui, fmt = JK.fmt, wc = JK.wc;

  const TX = { topup: 'شارژ کیف پول', purchase: 'خرید اشتراک', refund: 'بازگشت وجه', commission: 'پاداش دعوت', cashback: 'بازگشت نقدی',
    adjustment: 'تعدیل', metered: 'مصرف اینترنت', late_payment: 'پرداخت روی سفارش تسویه‌شده' };
  /** What a movement was, told by its picture: [icon, tone of its box]. */
  const TX_LOOK = { topup: ['plus', 'mint'], purchase: ['buy', 'lavender'], refund: ['refresh', 'cream'], commission: ['share', 'mint'], cashback: ['percent', 'mint'],
    adjustment: ['edit', 'canvas'], sent: ['arrow-up', 'lavender'], got: ['arrow-down', 'mint'], metered: ['bolt', 'peach'], late_payment: ['clock', 'cream'] };
  const MIN_TOPUP = 10000, MAX_TOPUP = 50000000, MAX_FILE = 8 * 1024 * 1024;
  const wallet = () => +(JK.me && JK.me.wallet) || 0;

  /* the sheet a route opens over its page: closing it by hand goes back; leaving it for another page does not */
  let leaving = false;
  const openSheet = (html) => { leaving = false; JK.sheet.open(html, () => { if (!leaving) JK.back(); }); };
  const leave = (fn) => { leaving = true; JK.sheet.close(); fn(); };

  /* ── a row of the history ──────────────────────────────────────── */
  const txRow = (t) => {
    const pos = (+t.amount || 0) >= 0;
    // A transfer is booked as an adjustment whose description names the other side: say that, not «تعدیل».
    const moved = t.type === 'adjustment' && /^(انتقال|دریافت)/.test(t.desc || '');
    const look = TX_LOOK[moved ? (pos ? 'got' : 'sent') : t.type] || ['wallet', pos ? 'mint' : 'lavender'];
    return C.TransactionRow({ Icon: look[0], _attrs: 'data-tone="' + look[1] + '"', Kind: pos ? 'Credit' : 'Debit', t: (!moved && TX[t.type]) || wc.text(t.desc || t.type), Date: wc.text(t.date || ''),
      a: (pos ? '+' : '−') + fmt.n(Math.abs(t.amount)), _cls: '' });
  };
  const rowsCard = (rows) => '<div class="jk-card jk-g12">' + rows.map(txRow).join(C.Divider({ _cls: '' })) + '</div>';

  /* ── wallet-00 / wallet-01: the tab ────────────────────────────── */
  function walletPage(me) {
    const txns = me.transactions || [];
    const top = ui.header('کیف پول', 'شارژ، انتقال و کد هدیه', 'Home');
    let body = C.BalanceCard({ Balance: fmt.big(me.wallet || 0), _cls: '' });
    const pend = (me.pendingReceipt && me.pendingReceipt.amount) || 0;
    if (pend) body += C.Note({ Tone: 'Cream', Title: 'یک رسید در حال بررسی است', Body: fmt.toman(pend) + wc.sep + 'معمولاً کمتر از یک ساعت طول می‌کشد.', _cls: '' });
    if (!txns.length) body += C.StateCard({ Tone: 'Surface', Art: 'wallet', Title: 'هنوز تراکنشی نداری', Body: 'با اولین شارژ، خرید و تمدید فقط یک لمس فاصله دارد.', _cls: '' });
    else body += C.SectionHeader({ Title: 'تراکنش‌های اخیر', Side: 'همه', _attrs: JK.go_('history'), _cls: '' }) + rowsCard(txns.slice(0, 3));
    return ui.page(top, body, ui.tabs('Wallet'), { gap: 14, sky: { tone: 'wallet', art: 'wallet' } });
  }
  const walletLoading = () => ui.page(ui.header('کیف پول', 'شارژ، انتقال و کد هدیه', 'Home'), ui.skel(176, 'xl') + ui.skel(180), ui.tabs('Wallet'), { gap: 14, sky: { tone: 'wallet' } });
  JK.route('wallet', () => JK.loadMe().then(walletPage, () => JK.me ? walletPage(JK.me) : Promise.reject({ error: 'اتصال برقرار نشد.' })), { root: true, loading: walletLoading });

  /* the BalanceCard's three buttons, found by layer name */
  document.addEventListener('click', (ev) => {
    const b = ev.target.closest && ev.target.closest('.c-BalanceCard [data-l^="Button/"]'); if (!b) return;
    ev.preventDefault(); JK.haptic('tap');
    const label = b.textContent.trim();
    JK.go(/انتقال/.test(label) ? 'transfer' : /هدیه/.test(label) ? 'giftcode' : 'topup');
  });
  /* «انتقال» is gone while the shop has transfers off (me.features.transfer, TransferLimits::enabled) */
  const transferOff = () => !!(JK.me && JK.me.features && JK.me.features.transfer === false);
  JK.after(() => document.querySelectorAll('.c-BalanceCard [data-l^="Button/"]').forEach((b) => {
    if (transferOff() && /انتقال/.test(b.textContent)) { b.remove(); return; }
    b.setAttribute('role', 'button'); b.setAttribute('tabindex', '0');
  }));
  document.addEventListener('keydown', (ev) => { if (ev.key === 'Enter' && ev.target.matches && ev.target.matches('.c-BalanceCard [data-l^="Button/"]')) ev.target.click(); });

  /* ── wallet-13 / wallet-24: the history ────────────────────────── */
  const H = { rows: [], more: false, page: 0, filter: 'all', busy: false };
  const FILTERS = [['all', 'همه'], ['in', 'واریز'], ['out', 'برداشت']];
  const EMPTY = {
    all: ['هنوز تراکنشی نداری', 'با اولین شارژ، خرید و تمدید فقط یک لمس فاصله دارد.', 'wallet'],
    in: ['واریزی ثبت نشده', 'هنوز اعتبار یا شارژی به کیف پولت اضافه نشده است.', 'savings'],
    out: ['برداشتی ثبت نشده', 'هنوز خرید یا انتقالی از کیف پولت انجام نداده‌ای.', 'receipt'],
  };
  function historyView() {
    const rows = H.rows.filter((t) => H.filter === 'all' || (H.filter === 'in') === ((+t.amount || 0) >= 0));
    const chips = '<div class="jk-filters">' + FILTERS.map(([k, l]) => C.FilterChip({ State: H.filter === k ? 'On' : 'Off', Label: l, _attrs: JK.act_('wallet-hist-filter', { v: k }, 'style="height:40px"'), _cls: '' })).join('') + '</div>';
    let body = chips;
    if (!rows.length) { const e = EMPTY[H.filter]; body += C.StateCard({ Tone: 'Surface', Art: e[2], Title: e[0], Body: e[1], _cls: '' }); }
    else body += rowsCard(rows);
    if (H.more) body += JK.btn(H.busy ? 'در حال بارگذاری…' : 'نمایش بیشتر', { act: 'wallet-hist-more' }, { type: 'Secondary', busy: H.busy });
    return ui.page(ui.header('تراکنش‌ها', 'تاریخچه‌ی کامل کیف پول', 'Back'), body, '');
  }
  JK.route('history', () => JK.loadMe().then((me) => {
    Object.assign(H, { rows: me.transactions || [], more: !!me.txnsMore, page: 0, filter: 'all', busy: false });
    return historyView();
  }), { loading: () => ui.page(ui.header('تراکنش‌ها', 'تاریخچه‌ی کامل کیف پول', 'Back'), ui.skel(40, 'full') + ui.skel(180), '') });
  JK.on('wallet-hist-filter', (el) => { H.filter = el.getAttribute('data-v'); wc.mount(historyView()); });
  JK.on('wallet-hist-more', () => {
    if (H.busy) return; H.busy = true; wc.mount(historyView());
    const entry = JK.current(), here = () => JK.current() === entry;
    return JK.api('transactions', { page: H.page + 1 }, { raw: true }).then((r) => {
      H.page += 1; H.rows = H.rows.concat(r.transactions || []); H.more = !!r.hasMore; H.busy = false; if (here()) wc.mount(historyView());
    }, (e) => { H.busy = false; if (here()) { wc.mount(historyView()); JK.fail(e); } });
  });

  /* ── wallet-02 / wallet-03 / wallet-14: top-up ─────────────────── */
  const PRESETS = [[100000, '۱۰۰ هزار'], [200000, '۲۰۰ هزار'], [500000, '۵۰۰ هزار'], [1000000, '۱ میلیون']];
  const TP = { amount: 200000 };
  const tpError = (amt, raw) => !raw ? '' : amt < MIN_TOPUP ? 'حداقل شارژ ' + fmt.toman(MIN_TOPUP) + ' است.' : amt > MAX_TOPUP ? 'حداکثر شارژ ' + fmt.toman(MAX_TOPUP) + ' است.' : '';
  const tpValid = () => TP.amount >= MIN_TOPUP && TP.amount <= MAX_TOPUP;
  const tpCta = () => JK.btn(TP.amount >= MIN_TOPUP && TP.amount <= MAX_TOPUP ? 'پرداخت ' + fmt.toman(TP.amount) : 'پرداخت', { act: 'topup-pay' }, { disabled: !(TP.amount >= MIN_TOPUP && TP.amount <= MAX_TOPUP) });
  function tpChange(raw) {
    TP.amount = fmt.num(raw);
    wc.setErrLine('top', tpError(TP.amount, raw));
    const chips = document.getElementById('tp-chips'), cta = document.getElementById('tp-cta');
    if (chips) chips.innerHTML = wc.chips(PRESETS, TP.amount, 'topup-chip');
    if (cta) cta.innerHTML = tpCta();
    const note = document.getElementById('tp-note'); if (note) note.hidden = !tpValid();
  }
  wc.chipAct('topup-chip', (v) => { wc.aset('top', fmt.n(+v)); tpChange(String(v)); });
  const topupSheet = () => C.SheetHeader({ Title: 'شارژ کیف پول', Subtitle: 'مبلغ را انتخاب یا وارد کن.', _cls: '' }) +
    wc.amount('top', { unit: 'تومان', value: TP.amount ? fmt.n(TP.amount) : '', format: wc.groupDigits, onInput: tpChange }) +
    wc.errLine('top', tpError(TP.amount, TP.amount ? '1' : '')) +
    '<div id="tp-chips">' + wc.chips(PRESETS, TP.amount, 'topup-chip') + '</div>' +
    '<div id="tp-cta">' + tpCta() + '</div>' +
    '<span class="t-micro jk-muted jk-center" id="tp-note"' + (tpValid() ? '' : ' hidden') + '>اگر فروشگاه چند روش پرداخت داشته باشد، در قدم بعد یکی را انتخاب می‌کنی.</span>';

  JK.route('topup', (p) => {
    TP.amount = +p.amount || 200000;
    JK.after(() => openSheet(topupSheet()));
    return walletPage(JK.me || {});
  });

  /** What the server says when it cannot split a payment: the sheet that asked falls back to a plain amount. */
  const HYBRID_REFUSED = ['hybrid_off', 'hybrid_unavailable', 'empty_wallet'];
  /**
   * A top-up started from another page's sheet (the renew sheet), once, from the tap that asked for it.
   *   order    → `topup {order}`, the split payment (the server works the shortfall out from the invoice)
   *   amount   → `topup {amount}`, a plain top-up of that sum
   *   el       the tapped button (shown busy), release() takes the host sheet down keeping its route,
   *   refused(e) is called when a split payment is refused, so the host can offer the plain amount.
   *   renewId  the service the sheet belongs to: the status page offers to come back to it.
   */
  JK.topupFrom = (o) => {
    const done = JK.busy(o.el), entry = JK.current();
    const body = o.order ? { order: o.order } : { amount: Math.max(+o.amount || 0, MIN_TOPUP) };
    return JK.api('topup', body, { raw: true }).then((r) => { done(); afterTopup(r, !!o.order, { order: o.order, release: o.release, renewId: o.renewId, entry }); }, (e) => {
      done();
      if (e && (e.code === 'phone' || e.status === 401)) { JK.shared(e); return; }
      if (o.order && e && HYBRID_REFUSED.includes(e.code) && o.refused) { o.refused(e); return; }
      JK.fail(e);
    });
  };

  /**
   * «روش پرداخت»: every rail the shop takes this amount on, in its own order. One rail (or none, or
   * «پرداخت در ربات») goes straight to `topup` as before; several are offered to pick from — the
   * bot-only ones (Variza, CubePay, Stars) marked «پرداخت در ربات».
   */
  const TPR = { rails: [], amount: 0, entry: null, group: null };
  const topupFail = (e) => {
    if (e && (e.code === 'phone' || e.status === 401)) { JK.shared(e); return; }
    wc.setErrLine('top', wc.errText(e));
  };
  const topupWith = (el, rail) => {
    const done = JK.busy(el), entry = TPR.entry || JK.current(), body = { amount: TP.amount };
    if (rail) body.rail = rail;
    return JK.api('topup', body, { raw: true }).then((r) => { done(); afterTopup(r, false, { entry }); }, (e) => {
      done();
      if (JK.current() !== entry || !JK.sheet.isOpen()) return;
      if (rail) JK.sheet.update(topupSheet());
      topupFail(e);
    });
  };
  // The same two groups the bot's invoice has (PaymentKeyboard::GROUPS): when more than one rail of a kind
  // is ready they sit behind one row; a single ready rail of a kind stays a direct row.
  const TP_GROUPS = {
    crypto: { label: 'ارز دیجیتال', sub: 'تتر و ارزهای دیجیتال', icon: 'coin', rails: ['crypto', 'nowpay', 'plisio', 'cubecrypto', 'offlinecrypto'] },
    iran: { label: 'درگاه آنلاین', sub: 'کارت بانکی', icon: 'wallet', rails: ['gateway', 'customgw', 'hooshpay', 'tonpays', 'variza', 'cubepay', 'iranpay', 'abangateway'] },
  };
  const tpGroupOf = (rail) => Object.keys(TP_GROUPS).find(k => TP_GROUPS[k].rails.indexOf(rail) >= 0) || null;
  const railItem = (x) => C.ListItem({ Icon: x.inApp ? (x.rail === 'card' ? 'wallet' : 'coin') : 'send', Title: wc.text(x.label),
    Subtitle: x.inApp ? (x.rail === 'card' ? 'کارت‌به‌کارت و ارسال رسید، همین‌جا' : 'همین‌جا') : 'پرداخت در ربات', _attrs: JK.act_('topup-rail', { rail: x.rail }), _cls: '' });
  const railSheet = () => {
    const open = TPR.group && TP_GROUPS[TPR.group] ? TPR.group : null;
    const counts = {};
    TPR.rails.forEach(x => { const g = tpGroupOf(x.rail); if (g) counts[g] = (counts[g] || 0) + 1; });
    const items = [];
    if (open) {
      TPR.rails.filter(x => tpGroupOf(x.rail) === open).forEach(x => items.push(railItem(x)));
    } else {
      const drawn = {};
      TPR.rails.forEach(x => {
        const g = tpGroupOf(x.rail);
        if (g && counts[g] > 1) {
          if (!drawn[g]) { drawn[g] = true; items.push(C.ListItem({ Trailing: 'Chevron', Icon: TP_GROUPS[g].icon, Title: TP_GROUPS[g].label, Subtitle: TP_GROUPS[g].sub, _attrs: JK.act_('topup-group', { g }), _cls: '' })); }
          return;
        }
        items.push(railItem(x));
      });
    }
    return C.SheetHeader({ Title: open ? TP_GROUPS[open].label : 'روش پرداخت', Subtitle: 'شارژ ' + fmt.toman(TPR.amount), _cls: '' }) +
      '<div class="jk-list">' + items.join(C.Divider({ _cls: '' })) + '</div>' +
      (open ? JK.btn('بازگشت', { act: 'topup-group', data: { g: '' } }, { type: 'Secondary' }) : '') +
      JK.btn('تغییر مبلغ', { act: 'topup-amount' }, { type: 'Secondary' });
  };
  JK.on('topup-pay', (el) => {
    if (wc.isBusy(el) || !(TP.amount >= MIN_TOPUP && TP.amount <= MAX_TOPUP)) return;
    const done = JK.busy(el);
    TPR.entry = JK.current();
    // Closing the sheet while the rails load is a «no»: nothing is ordered and no bank page opens.
    const gone = () => JK.current() !== TPR.entry || !JK.sheet.isOpen();
    return JK.api('topupRails', { amount: TP.amount }, { raw: true }).then((r) => {
      done(); if (gone()) return;
      if (!r.payInBot && (r.rails || []).length > 1) { TPR.rails = r.rails; TPR.amount = TP.amount; TPR.group = null; JK.sheet.update(railSheet()); return; }
      if (!r.payInBot && !(r.rails || []).length && r.error) { wc.setErrLine('top', r.error); return; }
      return topupWith(el, null);
    }, () => { done(); return gone() ? undefined : topupWith(el, null); });
  });
  JK.on('topup-rail', (el) => { if (!wc.isBusy(el)) return topupWith(el, el.getAttribute('data-rail')); });
  JK.on('topup-group', (el) => { TPR.group = el.getAttribute('data-g') || null; JK.sheet.update(railSheet()); });
  JK.on('topup-amount', () => JK.sheet.update(topupSheet()));

  /** What the server answered: an online pay URL, a card to pay by receipt, a hand-off to the bot, or the bot itself. */
  function afterTopup(r, hybrid, p) {
    const host = !!(p && p.release);   // the top-up came from another page's sheet, which is still open
    // The answer may arrive after the customer moved on: replace the page that asked only while it is still the top one.
    const fresh = !(p && p.entry) || JK.current() === p.entry;
    const place = (name, params) => fresh ? JK.replace(name, params) : JK.go(name, params);
    const go = (fn) => host ? (fresh && p.release(), fn()) : hybrid ? fn() : leave(fn);
    if (r.payUrl) {
      const before = wallet();
      // A fee or a rounded gateway figure is said out loud before the bank page opens.
      if (r.payable > 0 && r.payable !== r.total) JK.toast('مبلغ قابل پرداخت در درگاه ' + fmt.toman(r.payable), 'Neutral');
      else if (r.fee > 0) JK.toast('مبلغ قابل پرداخت ' + fmt.toman(r.total) + ' (شامل ' + fmt.toman(r.fee) + ' کارمزد درگاه)', 'Neutral');
      else if (r.cashback) JK.toast('این پرداخت ' + fmt.toman(r.cashback) + ' بازگشت نقدی دارد');
      JK.openLink(r.payUrl);
      return go(() => place('topup-status', { kind: 'gateway', state: 'waiting', amount: r.amount, fee: r.fee || 0, total: r.total || r.amount, payable: r.payable || 0, cashback: r.cashback || 0, before, hybrid: !!r.hybrid, order: p && p.order, renewId: p && p.renewId }));
    }
    if (r.card) return go(() => place('topup-card', { r }));
    if (r.handoff) {
      const html = C.SheetHeader({ Title: 'پرداخت از داخل ربات', Subtitle: r.message || 'روش پرداخت این مبلغ فقط در ربات فعال است.', _cls: '' }) +
        wc.art('offline', 120) +
        '<span class="t-text jk-muted jk-center">' + (hybrid ? 'فاکتور سفارش در ربات باز می‌شود.' : 'با دکمه‌ی زیر، فاکتور ' + wc.esc(fmt.toman(r.amount)) + ' در ربات باز می‌شود و بعد از پرداخت، موجودی همین‌جا به‌روز می‌شود.') + '</span>' +
        JK.btn('ادامه در ربات', { act: 'topup-bot', data: { payload: r.payload || 'topup' } }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
      if (hybrid && !host) openSheet(html); else JK.sheet.update(html);
      return;
    }
    JK.toast('شارژ در ربات ادامه می‌یابد', 'Neutral');
    if (host) { JK.sheet.close(); JK.openBot(r.payload || 'topup'); } else if (!hybrid) leave(() => JK.openBot(r.payload || 'topup')); else JK.openBot(r.payload || 'topup');
  }
  /** Back to the renew sheet of the service the top-up was for. */
  JK.on('wc-renew', () => { const c = JK.current(); const id = c && c.params && c.params.renewId; if (id) JK.replace('renew', { id }); else JK.root('wallet'); });
  JK.on('topup-bot', (el) => leave(() => JK.openBot(el.getAttribute('data-payload'))));

  /* ── wallet-04 / 05 / 18 / 19: card-to-card ────────────────────── */
  const RC = { r: null, file: null, sending: false, error: '' };
  const cardNumber = (r) => String(r.cardNumber || '').replace(/[\s-]/g, '').replace(/(\d{4})(?=\d)/g, '$1\u00a0\u00a0');
  const fileSize = (n) => n >= 1048576 ? fmt.d(n / 1048576) + ' مگابایت' : fmt.n(Math.max(1, Math.round(n / 1024))) + ' کیلوبایت';
  const steps = (list) => '<div class="jk-card">' + list.map(([state, title, sub]) => C.Step({ State: state, Title: title, Subtitle: sub, _cls: '' })).join('') + '</div>';
  const payTitle = (r) => 'واریز ' + fmt.toman(r.amount);
  function cardView() {
    const r = RC.r, f = RC.file, failed = !!RC.error;
    const top = ui.header('کارت‌به‌کارت', 'شارژ ' + fmt.toman(r.amount), 'Plain');
    let body = steps([[f ? 'Done' : 'Current', payTitle(r), 'به کارت فروشگاه'], [failed ? 'Failed' : f ? 'Current' : 'Todo', 'فرستادن عکس رسید', 'همین‌جا'], ['Todo', 'بررسی فروشگاه', 'معمولاً کمتر از یک ساعت']]);
    if (failed) body += C.Note({ Tone: 'Rose', Title: 'ارسال رسید انجام نشد', Body: RC.error + ' عکس انتخاب‌شده حفظ شده؛ دوباره بفرست.', _cls: '' });
    else body += C.BankCardInfo({ _html: { Number: '<span class="jk-ltr">' + wc.esc(cardNumber(r)) + '</span>' }, Owner: r.exact ? 'مبلغ ' + fmt.toman(r.amount) + ' · دقیقاً همین مبلغ' : wc.text(r.instructions || ''), _cls: '', _attrs: 'data-copy-card' }) +
      (r.exact && r.instructions ? C.Note({ Tone: 'Lavender', Title: 'راهنمای واریز', Body: wc.text(r.instructions), _cls: '' }) : '');
    if (f) body += C.AttachmentChosen({ Trailing: 'Change', Sub: fileSize(f.size) + wc.sep + f.name, _attrs: JK.act_('pick-receipt'), _cls: '' });
    else body += C.UploadZone({ Hint: 'JPG یا PNG · حداکثر ۸ مگابایت', _attrs: JK.act_('pick-receipt'), _cls: '' });
    body += '<input type="file" accept="image/*" id="rc-file" hidden>';
    const cta = RC.sending ? JK.btn('در حال ارسال رسید…', null, { busy: true }) : JK.btn(failed ? 'تلاش دوباره برای ارسال' : 'ارسال رسید', { act: 'send-receipt' }, { disabled: !f });
    const note = !failed && r.cashback ? 'پس از تأیید، ' + fmt.toman(r.cashback) + ' بازگشت نقدی می‌گیری.' : 'ارسال رسید به معنی تأیید پرداخت نیست.';
    return ui.page(top, body, '<div class="jk-actions">' + C.Divider({ _cls: '' }) + '<div class="jk-actions-in">' + cta + '' + (RC.sending ? '' : '<span class="t-micro jk-muted jk-center">' + wc.esc(note) + '</span>') + '</div></div>');
  }
  JK.route('topup-card', (p) => { RC.r = p.r; RC.file = null; RC.sending = false; RC.error = ''; JK.after(bindCard); return cardView(); });
  function bindCard() {
    const input = document.getElementById('rc-file'); if (!input) return;
    input.addEventListener('change', () => {
      const f = input.files && input.files[0]; if (!f) return;
      if (f.size > MAX_FILE) { JK.toast('حجم فایل بیش از حد مجاز است؛ حداکثر ۸ مگابایت.', 'Danger'); return; }
      RC.file = f; RC.error = ''; wc.mount(cardView()); bindCard();
    });
  }
  document.addEventListener('click', (ev) => {
    const t = ev.target.closest && ev.target.closest('[data-copy-card] [data-l="Button"]'); if (!t || !RC.r) return;
    ev.preventDefault(); const i = [...t.parentNode.querySelectorAll('[data-l="Button"]')].indexOf(t);
    // The amount is copied in Rial, the unit a bank app asks for — the same figure the checkout's card copies.
    JK.copy(i === 0 ? String(RC.r.cardNumber || '').replace(/\D/g, '') : String(RC.r.amountRial || RC.r.amount * 10), i === 0 ? 'شماره کارت کپی شد' : 'مبلغ به ریال کپی شد');
  });
  JK.on('pick-receipt', () => { const i = document.getElementById('rc-file'); if (i) i.click(); });
  JK.on('send-receipt', () => {
    if (!RC.file || RC.sending) return;
    RC.sending = true; RC.error = ''; wc.mount(cardView()); bindCard();
    const fd = new FormData(); fd.append('payment', RC.r.paymentId); fd.append('receipt', RC.file);
    const entry = JK.current();
    const place = (params) => JK.current() === entry ? JK.replace('topup-status', params) : JK.go('topup-status', params);
    return JK.api('receipt', fd, { raw: true }).then((j) => {
      RC.sending = false; JK.haptic('success');
      const base = { kind: 'card', amount: RC.r.amount };
      if (j && j.already === 'paid') { JK.loadMe().catch(() => {}); return place(Object.assign(base, { state: 'paid', message: j.message })); }
      if (j && j.already === 'filed') return place(Object.assign(base, { state: 'filed', message: j.message }));
      place(Object.assign(base, { state: 'sent' }));
    }, (e) => {
      RC.sending = false;
      if (e && e.status === 401) { JK.shared(e); return; }
      if (JK.current() !== entry) { JK.toast('رسید فرستاده نشد؛ از کیف پول دوباره امتحان کن.', 'Danger'); return; }
      RC.error = e && e.status === 0 ? 'اتصال را بررسی کن.' : wc.errText(e, 'اتصال را بررسی کن.');
      wc.mount(cardView()); bindCard();
    });
  });

  /* ── wallet-06 / 15 / 16 / 17 / 20 / 21: where the top-up stands ─ */
  let poll = null;
  function statusView(p) {
    const gw = p.kind === 'gateway';
    const top = ui.header('وضعیت شارژ', (gw ? 'درگاه' : 'کارت‌به‌کارت') + wc.sep + fmt.toman(p.amount), 'Plain');
    const card3 = (s) => steps([['Done', payTitle(p), 'به کارت فروشگاه'], ['Done', 'فرستادن عکس رسید', 'همین‌جا'], [s, 'بررسی فروشگاه', 'معمولاً کمتر از یک ساعت']]);
    const back = JK.btn('بازگشت به کیف پول', { act: 'wc-wallet' }), help = JK.btn('پیگیری از پشتیبانی', { act: 'wc-support' }, { type: 'Secondary' });
    let body, actions;
    if (gw && p.state === 'waiting') {
      const rows = [['مبلغ شارژ', fmt.toman(p.amount)]];
      if (p.fee > 0) rows.push(['کارمزد درگاه', fmt.toman(p.fee)]);
      rows.push([p.fee > 0 ? 'مبلغ پرداخت' : 'مبلغ قابل پرداخت', fmt.toman(p.total)]);
      if (p.payable > 0 && p.payable !== p.total) rows.push(['مبلغ در درگاه', fmt.toman(p.payable)]);
      body = wc.art('waiting', 150) + wc.status('منتظر نتیجه‌ی پرداختیم', 'نتیجه هنوز از بانک نرسیده. لطفاً دوباره پرداخت نکن.') +
        steps([['Current', 'پرداخت در درگاه', 'در حال بررسی'], ['Todo', 'شارژ کیف پول', 'بعد از تأیید بانک']]) + wc.kv(rows, 'jk-g8');
      actions = JK.btn('بررسی وضعیت پرداخت', { act: 'topup-check' }) + JK.btn('بازگشت به کیف پول', { act: 'wc-wallet' }, { type: 'Secondary' });
    } else if (gw && p.state === 'unknown') {
      body = wc.art('search', 150) + wc.status('فعلاً پرداخت را تکرار نکن', 'ارتباط با درگاه کامل نشد. اگر پول از حسابت کم شده باشد، به کیف پولت می‌رسد.') +
        steps([['Failed', 'پرداخت در درگاه', 'نتیجه نامشخص'], ['Todo', 'شارژ کیف پول', 'بعد از روشن‌شدن نتیجه']]);
      actions = JK.btn('بررسی دوباره همین پرداخت', { act: 'topup-check' }) + help;
    } else if (gw) {
      const extra = p.cashback > 0 ? ' و ' + fmt.toman(p.cashback) + ' بازگشت نقدی گرفتی.' : '.';
      body = wc.art('success', 160) + wc.status('کیف پولت شارژ شد', fmt.toman(p.amount) + ' اضافه شد' + extra) +
        steps([['Done', 'پرداخت در درگاه', fmt.toman(p.total) + wc.sep + (p.at || '')], ['Done', 'شارژ کیف پول', 'موجودی جدید ' + fmt.toman(wallet())]]);
      actions = p.renewId ? JK.btn('ادامه‌ی تمدید', { act: 'wc-renew' }) : JK.btn(p.order ? 'بازگشت به سفارش' : 'بازگشت به کیف پول', { act: p.order ? 'wc-back' : 'wc-wallet' });
    } else if (p.state === 'filed') {
      body = wc.art('receipt', 160) + wc.status('این رسید قبلاً فرستاده شده', wc.text(p.message) || 'رسید این پرداخت ثبت شده و در صف بررسی فروشگاه است.') + card3('Current');
      actions = back;
    } else if (p.state === 'paid') {
      body = wc.art('success', 160) + wc.status('پرداختت قبلاً تأیید شده', wc.text(p.message) || 'این مبلغ پیش‌تر به کیف پولت اضافه شده؛ نیازی به فرستادن رسید نیست.') + card3('Done');
      actions = back;
    } else {
      body = wc.art('receipt', 160) + wc.status('رسیدت به دست ما رسید', 'بعد از تأیید فروشگاه، مبلغ به کیف پولت اضافه می‌شود و در ربات خبرت می‌کنیم.') + card3('Current');
      actions = back + help;
    }
    return ui.page(top, body, ui.actions(actions), { gap: 14 });
  }
  JK.route('topup-status', (p) => {
    clearTimeout(poll);
    JK.after(() => { if (p.kind === 'gateway' && p.state === 'waiting') schedule(p, 0); });
    return statusView(p);
  });
  /** A quiet re-check while the page waits: every 8 s, six times, then it is left to the button. */
  function schedule(p, n) {
    clearTimeout(poll);
    if (n >= 6) return;
    poll = setTimeout(() => {
      const cur = JK.current(); if (!cur || cur.name !== 'topup-status' || cur.params !== p || p.state !== 'waiting') return;
      if (document.visibilityState && document.visibilityState !== 'visible') { schedule(p, n); return; }
      check(p, true).then((moved) => { if (!moved) schedule(p, n + 1); });
    }, 8000);
  }
  /** Did the wallet grow since the bank page opened? Resolves true once the page has moved on. */
  function check(p, quiet) {
    const here = () => { const c = JK.current(); return !!c && c.params === p; };
    // A split payment never grows the wallet (the shortfall goes in and the whole invoice comes out): ask the order.
    if (p.hybrid && p.order) return JK.api('order', { id: p.order }, { raw: true }).then((r) => {
      if (r.order && r.order.stage !== 'open' && r.order.stage !== 'review') { if (here()) { JK.haptic('success'); JK.loadMe().catch(() => {}); JK.replace('order', { id: p.order }); } return true; }
      if (!quiet) JK.toast('هنوز نتیجه‌ای نرسیده؛ کمی بعد دوباره بررسی کن.', 'Neutral');
      return false;
    }, () => { if (!quiet && here()) { p.state = 'unknown'; wc.mount(statusView(p)); } return false; });
    return JK.loadMe().then((me) => {
      if (!here()) return true;
      if ((+me.wallet || 0) > p.before) {
        p.state = 'done'; p.at = wc.clock(new Date()); JK.haptic('success'); wc.mount(statusView(p)); return true;
      }
      if (!quiet) JK.toast('هنوز نتیجه‌ای نرسیده؛ کمی بعد دوباره بررسی کن.', 'Neutral');
      return false;
    }, () => { if (!quiet && here()) { p.state = 'unknown'; wc.mount(statusView(p)); } return false; });
  }
  JK.on('topup-check', (el) => {
    const cur = JK.current(); if (!cur || wc.isBusy(el)) return;
    const done = JK.busy(el); clearTimeout(poll);
    return check(cur.params, false).then((moved) => { done(); if (!moved && cur.params.state === 'waiting') schedule(cur.params, 3); });
  });

  /* ── wallet-07 / 08 / 09 / 22: transfer ────────────────────────── */
  const TR = { to: '', amt: 0 };
  const TRANSFER = [[50000, '۵۰ هزار'], [100000, '۱۰۰ هزار'], [200000, '۲۰۰ هزار'], ['all', 'همه']];
  const idText = (v) => { const n = fmt.num(v); return n ? fmt.id(String(n)) : ''; };
  function trCheck() {
    const to = String(fmt.num(wc.val('tr-to')) || ''), amt = fmt.num(wc.val('tr-amt'));
    const toErr = wc.val('tr-to') && !/^\d{4,}$/.test(to) ? 'شناسه‌ی عددی گیرنده را کامل وارد کن.' : '';
    const amtErr = amt > wallet() ? 'مبلغ از موجودی کیف پول بیشتر است.' : '';
    return { to, amt, toErr, amtErr, ok: /^\d{4,}$/.test(to) && amt > 0 && amt <= wallet() };
  }
  function trRefresh() {
    const s = trCheck(); TR.to = s.to; TR.amt = s.amt;
    wc.fieldError('tr-to', s.toErr); wc.fieldError('tr-amt', s.amtErr);
    const rows = [['موجودی فعلی', fmt.toman(wallet())]];
    if (s.amt > 0 && !s.amtErr) rows.push(['بعد از انتقال', fmt.toman(wallet() - s.amt)]);
    const kv = document.getElementById('tr-kv'), cta = document.getElementById('tr-cta'), chips = document.getElementById('tr-chips');
    if (kv) kv.innerHTML = wc.kv(rows);
    if (cta) cta.innerHTML = JK.btn('ادامه', { act: 'tr-next' }, { disabled: !s.ok });
    if (chips) chips.innerHTML = wc.chips(TRANSFER, s.amt === wallet() && s.amt ? 'all' : s.amt, 'tr-chip');
  }
  wc.chipAct('tr-chip', (v) => { const n = v === 'all' ? wallet() : +v; wc.patchField('tr-amt', { value: n ? fmt.n(n) : '' }); document.getElementById('f-tr-amt').value = n ? fmt.n(n) : ''; trRefresh(); });
  JK.route('transfer', () => {
    if (transferOff()) return ui.page(ui.header('انتقال اعتبار', '', 'Back'), C.StateCard({ Tone: 'Surface', Art: 'wallet', Title: 'انتقال موجودی خاموش است', Body: 'این فروشگاه فعلاً انتقال موجودی بین کاربران را بسته است.', _cls: '' }), '');
    TR.to = ''; TR.amt = 0;
    const body = wc.field('tr-to', { label: 'شناسه‌ی عددی گیرنده', hint: 'شناسه را از خود گیرنده بگیر؛ نام کاربری تلگرام جایش را نمی‌گیرد.', mode: 'numeric', ltr: false, format: idText, onInput: trRefresh }) +
      wc.field('tr-amt', { label: 'مبلغ (تومان)', mode: 'numeric', format: wc.groupDigits, onInput: trRefresh }) +
      '<div id="tr-chips">' + wc.chips(TRANSFER, 0, 'tr-chip') + '</div><div id="tr-kv">' + wc.kv([['موجودی فعلی', fmt.toman(wallet())]]) + '</div>';
    return ui.page(ui.header('انتقال اعتبار', 'به کاربر دیگر همین فروشگاه', 'Back'), body, ui.actions('<div id="tr-cta">' + JK.btn('ادامه', { act: 'tr-next' }, { disabled: true }) + '</div>'));
  });
  JK.on('tr-next', () => {
    const s = trCheck(); if (!s.ok) return;
    // Closing the review goes back to the form with everything still in it; only a finished transfer leaves the page.
    leaving = false; TR.sent = false;
    JK.sheet.open(trReview(s, ''), () => { if (!leaving && TR.sent) JK.root('wallet'); });
  });
  function trReview(s, error) {
    return C.SheetHeader({ Title: 'گیرنده درست است؟', Subtitle: 'انتقال برگشت ندارد.', _cls: '' }) +
      wc.kv([['گیرنده', fmt.id(s.to)], ['مبلغ', fmt.toman(s.amt)], ['موجودی بعد از انتقال', fmt.toman(wallet() - s.amt)]], 'jk-canvas jk-g10') +
      (error ? C.Note({ Tone: 'Rose', Title: 'انتقال انجام نشد', Body: error, _cls: '' }) : '') +
      JK.btn('انتقال ' + fmt.toman(s.amt), { act: 'tr-go', data: { to: s.to, amt: s.amt } }) +
      JK.btn('اصلاح گیرنده یا مبلغ', { act: 'sheet-close' }, { type: 'Secondary' });
  }
  JK.on('tr-go', (el) => {
    if (wc.isBusy(el)) return;
    const s = { to: el.getAttribute('data-to'), amt: +el.getAttribute('data-amt') }, done = JK.busy(el);
    return JK.api('wallet', { op: 'transfer', to: s.to, amount: String(s.amt) }, { raw: true }).then((r) => {
      JK.haptic('success'); TR.sent = true; if (JK.me) JK.me.wallet = r.wallet;
      if (!JK.sheet.isOpen()) { JK.toast('انتقال انجام شد'); return JK.current() && JK.current().name === 'transfer' ? JK.root('wallet') : undefined; }
      JK.sheet.update(C.SheetHeader({ Title: 'انتقال انجام شد', Subtitle: '', _cls: '' }) + wc.art('success', 150) +
        '<span class="t-body jk-center">' + wc.esc(fmt.toman(s.amt) + ' به کیف پول ' + fmt.id(s.to) + ' رفت.') + '</span>' +
        wc.kv([['موجودی جدید', fmt.toman(r.wallet)]], 'jk-canvas jk-g10') +
        JK.btn('باشه', { act: 'tr-done' }) + JK.btn('دیدن تراکنش‌ها', { act: 'tr-hist' }, { type: 'Secondary' }));
    }, (e) => { done(); if (e && e.status === 401) { JK.shared(e); return; } JK.sheet.update(trReview(s, wc.errText(e))); });
  });
  JK.on('tr-done', () => leave(() => JK.root('wallet')));
  JK.on('tr-hist', () => leave(() => { JK.root('wallet'); JK.go('history'); }));

  /* ── wallet-10 / 11 / 12 / 23: gift code ───────────────────────── */
  const giftSheet = (error, value) => C.SheetHeader({ Title: 'کد هدیه داری؟', Subtitle: 'کد هدیه اعتبار کیف پولت را شارژ می‌کند.', _cls: '' }) + wc.art('gift', 130) +
    wc.field('gift', { label: 'کد هدیه', value: value || '', error: error || '', focused: !error, ph: 'کد را وارد کن' }) +
    JK.btn('ثبت کد', { act: 'gift-go' }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' });
  JK.route('giftcode', () => { JK.after(() => openSheet(giftSheet())); return walletPage(JK.me || {}); });
  JK.on('gift-go', (el) => {
    if (wc.isBusy(el)) return;
    const code = wc.val('gift');
    if (!code) { wc.fieldError('gift', 'کد هدیه را وارد کن.'); return; }
    const done = JK.busy(el);
    return JK.api('wallet', { op: 'gift', code }, { raw: true }).then((r) => {
      JK.haptic('success'); if (JK.me) JK.me.wallet = r.wallet;
      if (JK.celebrate) JK.celebrate();
      if (r.product) {
        JK.sheet.update(C.SheetHeader({ Title: 'هدیه‌ات مبارک!', Subtitle: '', _cls: '' }) + wc.art('gift', 160) +
          '<span class="t-body jk-center">' + wc.esc('«' + wc.text(r.product) + '» به‌صورت هدیه برایت ثبت شد.') + '</span>' +
          wc.kv([['محصول هدیه', wc.text(r.product)], r.tracking ? ['شماره پیگیری', fmt.id(r.tracking)] : null], 'jk-g10') +
          JK.btn('دیدن سرویس‌های من', { act: 'gift-services' }));
      } else {
        JK.sheet.update(C.SheetHeader({ Title: 'هدیه‌ات مبارک!', Subtitle: '', _cls: '' }) + wc.art('gift', 160) +
          '<span class="t-body jk-center">' + wc.esc(fmt.toman(r.amount) + ' اعتبار هدیه به کیف پولت اضافه شد.') + '</span>' +
          wc.kv([['موجودی جدید', fmt.toman(r.wallet)]], 'jk-g10') + JK.btn('عالی', { act: 'gift-done' }));
      }
    }, (e) => {
      done(); if (e && e.status === 401) { JK.shared(e); return; }
      JK.sheet.update(giftSheet(wc.errText(e, 'این کد معتبر نیست یا مهلتش تمام شده.'), code));
    });
  });
  JK.on('gift-done', () => leave(() => JK.root('wallet')));
  JK.on('gift-services', () => leave(() => { JK.loadMe().catch(() => {}); JK.root('services'); }));
  }
  if (JK.wc) boot(); else (JK.wcWaiters = JK.wcWaiters || []).push(boot);
})();
