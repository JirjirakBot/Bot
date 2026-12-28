/* Flow «rewards» (design row rewards) — purchase history and report, the lucky wheel, raffles, the
 * referral page, reseller and help.
 *
 * Data: orders, purchaseReport, lottery/lotterySpin, raffles/raffleJoin, referralClub,
 * reseller/resellerApply/resellerWithdraw/resellerMessage/resellerCreditOrder, help.
 * Server sentences are shown verbatim; money is only what the server returned. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt, esc = JK.esc, T = JK.fmt.text, escT = (s) => JK.esc(JK.fmt.text(s));

  const fail = (e, title, back) => ui.page(ui.header(title || 'مشکلی پیش آمد', '', back || 'Back'),
    C.StateCard({ Tone: 'Surface', Art: 'disconnected', Title: 'این صفحه باز نشد', Body: T((e && e.error) || 'دوباره امتحان کن.'), _cls: '' }),
    ui.actions(JK.btn('تلاش دوباره', { act: 'reload-route' }), JK.btn('بازگشت', { go: 'back' }, { type: 'Secondary' })));
  const off = (title, text) => ui.page(ui.header(title, '', 'Back'), C.StateCard({ Tone: 'Surface', Art: 'sleep', Title: 'این بخش فعلاً در دسترس نیست', Body: T(text || 'این بخش در حال حاضر غیرفعال است.'), _cls: '' }), ui.actions(JK.btn('بازگشت', { go: 'back' })));
  /** `sky`: the page that is coming opens on one, so its waiting does too — no flash from light to dark. */
  const skel = (title, sky) => ui.page(ui.header(title, '', 'Back'), ui.skel(sky ? 112 : 56, sky ? 'xl' : 'full') + ui.skel(120, 'xl') + ui.skel(120, 'xl'), '', sky ? { sky: { tone: 'gift' } } : null);
  const sheet = (title, sub, body, onClose) => JK.sheet.open(C.SheetHeader({ Title: title, Subtitle: T(sub || ''), _cls: '' }) + body, onClose);
  /** A sheet's close hook that repaints the page under it: skipped when the page is being left. */
  const redrawPage = () => JK.refresh(); redrawPage.redraw = true;
  const closeBtn = (label, type) => JK.btn(label || 'باشه', { act: 'sheet-close' }, { type: type || 'Primary' });
  const kv = (label, value, tone) => C.KeyValueRow({ Tone: tone || 'Default', Label: T(label), Value: T(value), _cls: '' });
  const art = (n, px) => '<div class="jk-art"><img src="' + (JK.art || '/img/miniapp/v2/') + n + '.svg" alt="" style="width:' + px + 'px;height:' + px + 'px"></div>'; // design box size, one-off
  const ltr = (s) => '<bdi class="jk-ltr">' + escT(s) + '</bdi>';
  JK.on('rw-copy', (el) => JK.copy(el.getAttribute('data-v')));
  JK.on('rw-link', (el) => JK.openLink(el.getAttribute('data-url')));
  JK.on('rw-bot', () => JK.openBot());

  /* ── purchase history (rewards-00, rewards-01) + report (rewards-02) ── */
  const H = { rows: [], more: false, page: 0, total: 0, filter: 'all' };
  const FILTERS = [['all', 'همه'], ['service', 'سرویس'], ['renew', 'تمدید']];
  const kindOf = (o) => o.type === 'renew' || o.kind === 'renew' ? 'renew' : 'service';
  const BADGE = { ready: ['Success', 'تحویل شد'], preparing: ['Warning', 'در صف تحویل'], review: ['Warning', 'در انتظار تأیید'], open: ['Warning', 'در انتظار پرداخت'], refunded: ['Neutral', 'برگشت خورده'], closed: ['Neutral', 'تمام شد'] };
  function histRows() {
    const rows = H.filter === 'all' ? H.rows : H.rows.filter(o => kindOf(o) === H.filter);
    if (!rows.length) return '<span class="jk-muted jk-center" style="display:block">در این دسته سفارشی نیست.</span>';
    return '<div class="jk-list">' + rows.map(o => {
      const b = BADGE[o.stage] || ['Neutral', o.stage];
      return '<div class="jk-row jk-g12" style="padding:12px 0" ' + JK.go_(o.kind === 'store' && o.stage !== 'open' ? 'store-order' : 'order', { id: o.id }) + '><div class="jk-col jk-grow"><span class="jk-label">' + escT(o.title) + '</span><span class="jk-muted">سفارش ' + esc(fmt.id(o.tracking || o.id)) + fmt.sep + esc(o.atJ || '') + fmt.sep + (o.amount ? fmt.toman(o.amount) : 'رایگان') + '</span></div>' + C.Badge({ Tone: b[0], Label: T(b[1]), _cls: '' }) + '</div>';
    }).join(C.Divider()) + '</div>' + (H.more ? JK.btn('نمایش بیشتر', { act: 'orders-hist-more' }, { type: 'Secondary' }) : '');
  }
  function histPage() {
    const top = ui.header('سوابق خرید', H.total ? fmt.n(H.total) + ' سفارش' : 'هنوز خریدی نداری', 'Back');
    if (!H.rows.length) return ui.page(top, C.StateCard({ Tone: 'Surface', Art: 'receipt', Title: 'هنوز خریدی ثبت نشده', Body: 'اولین خریدت را که انجام بدهی، با شماره‌ی پیگیری همین‌جا می‌بینی.', _cls: '' }), ui.actions(JK.btn('دیدن پلن‌ها', { go: 'buy' })));
    return ui.page(top, '<div class="jk-filters">' + FILTERS.map(f => C.FilterChip({ State: H.filter === f[0] ? 'On' : 'Off', Label: T(f[1]), _attrs: JK.act_('orders-hist-filter', { v: f[0] }) })).join('') + '</div><div id="jk-hist">' + histRows() + '</div>' + JK.btn('گزارش خرید در یک بازه', { act: 'report-open' }, { type: 'Secondary' }), '');
  }
  const histLoad = () => { H.page = 0; H.filter = 'all'; return JK.api('orders', { page: 0 }).then(d => { H.rows = d.orders || []; H.more = !!d.more; H.total = d.total || 0; return histPage(); }, e => fail(e, 'سوابق خرید')); };
  JK.route('orders', histLoad, { loading: () => skel('سوابق خرید') });
  JK.on('orders-hist-filter', (el) => { H.filter = el.getAttribute('data-v'); JK.wc.mount(histPage()); });
  JK.on('orders-hist-more', (el) => { const done = JK.busy(el); H.page++; return JK.api('orders', { page: H.page }).then(d => { H.rows = H.rows.concat(d.orders || []); H.more = !!d.more; if (JK.current() && JK.current().name === 'orders') JK.wc.mount(histPage()); }, (e) => { H.page--; done(); JK.fail(e); }); });

  const R = { preset: 'month', from: '', to: '', data: null };
  const ymd = (d) => d.getFullYear() + '/' + String(d.getMonth() + 1).padStart(2, '0') + '/' + String(d.getDate()).padStart(2, '0');
  function reportBody() {
    const seg = [['month', 'این ماه'], ['prev', 'ماه قبل'], ['3m', '۳ ماه'], ['custom', 'دلخواه']];
    let out = '<div class="jk-card jk-canvas" style="flex-direction:row;padding:4px;gap:4px;border-radius:var(--jk-radius-md);background:var(--jk-disabled)">' + seg.map(s => C.Segment({ State: R.preset === s[0] ? 'On' : 'Off', Label: T(s[1]), _attrs: JK.act_('report-preset', { v: s[0] }) + ' style=\"flex:1 1 0;min-width:0\"' })).join('') + '</div>';
    if (R.preset === 'custom') {
      const f = (id, label, v) => C.Field({ Label: label, Hint: 'مثلاً ۱۴۰۵/۰۷/۰۱', _html: { Value: '<input id="' + id + '" class="jk-input jk-ltr" inputmode="numeric" autocomplete="off" aria-label="' + label + '" value="' + esc(v) + '" style="direction:ltr">' }, _cls: '' });
      out += f('jk-rfrom', 'از تاریخ', R.from) + f('jk-rto', 'تا تاریخ', R.to) + JK.btn('نمایش گزارش', { act: 'report-run' }, { type: 'Secondary' });
    }
    const d = R.data;
    if (R.error) out += C.Note({ Tone: 'Rose', Title: T(R.error), Body: '', _cls: '' });
    else if (!d && R.preset === 'custom' && !R.from) out += '<span class="jk-muted jk-center">تاریخ شروع را بنویس و «نمایش گزارش» را بزن.</span>';
    else if (!d) out += ui.skel(120, 'lg');
    else out += '<div class="jk-card jk-canvas jk-g8">' + kv('از', d.range.fromJ) + kv('تا', d.range.toJ) + C.Divider() + kv('تعداد خرید', fmt.n(d.count)) + kv('جمع پرداخت', fmt.toman(d.paid), 'Primary') + (d.topups ? kv('شارژ کیف پول', fmt.toman(d.topups)) : '') + '</div>';
    const csv = d && d.csvUrl ? JK.btn('دریافت فایل CSV', { act: 'rw-link', data: { url: d.csvUrl } }) : JK.btn('دریافت فایل CSV', null, { disabled: true });
    return out + csv + closeBtn('بستن', 'Secondary');
  }
  let reportSeq = 0;
  function reportLoad() {
    const mine = ++reportSeq;   // presets tapped in a row: only the last one's answer is drawn
    R.error = ''; R.data = null; paintReport();
    const body = R.preset === 'month' || R.preset === 'prev' ? { preset: R.preset } : R.preset === '3m' ? { from: ymd(new Date(Date.now() - 89 * 86400000)), to: ymd(new Date()) } : { from: R.from, to: R.to };
    if (R.preset === 'custom' && !R.from) { return; }
    return JK.api('purchaseReport', body, { raw: true }).then(d => { if (mine !== reportSeq) return; R.data = d; paintReport(); }, (e) => { if (mine !== reportSeq) return; JK.shared(e); R.error = (e && e.error) || 'گزارش گرفته نشد.'; paintReport(); });
  }
  const paintReport = () => JK.sheet.update(C.SheetHeader({ Title: 'گزارش بازه‌ی زمانی', Subtitle: 'جمع پرداخت‌ها و فایل خروجی', _cls: '' }) + reportBody());
  function reportOpen() { R.preset = 'month'; R.from = R.to = ''; sheet('گزارش بازه‌ی زمانی', 'جمع پرداخت‌ها و فایل خروجی', reportBody()); return reportLoad(); }
  JK.on('report-open', reportOpen);
  JK.on('report-preset', (el) => { R.preset = el.getAttribute('data-v'); return reportLoad(); });
  JK.on('report-run', () => { R.from = document.getElementById('jk-rfrom').value.trim(); R.to = document.getElementById('jk-rto').value.trim(); R.preset = 'custom'; return reportLoad(); });

  /* ── the lucky wheel (rewards-03 … rewards-06) ──────────────────── */
  const W = { box: 260, art: JK.art || '/img/miniapp/v2/' };
  /* The layered art is the design «Illustration/wheel» split in four (Rim, Disc, Hub, Pointer), in its 240×240
   * box. Only the disc turns; the pointer, hub and rim stay put (owner's decision). One-off sizes below are the
   * layer boxes design carries, as percentages of that box. */
  const LAYER = { rim: [2, 2, 236], disc: [10, 10, 220], hub: [94, 94, 52], pointer: [105.5, 2.5, 29] };
  const layer = (n, extra) => { const b = LAYER[n]; return '<img class="jk-art" id="jk-wheel-' + n + '" src="' + W.art + 'wheel-' + n + '.svg" alt="" style="position:absolute;left:' + (b[0] / 2.4) + '%;top:' + (b[1] / 2.4) + '%;width:' + (b[2] / 2.4) + '%;height:' + (b[2] / 2.4) + '%' + (extra || '') + '">'; };
  // While the next turn is not due the whole picture is drawn faded (design rewards-06).
  const wheelArt = (faded) => '<div class="jk-art jk-wheel"><div role="img" aria-label="گردونه شانس" style="position:relative;width:min(286px,74vw);aspect-ratio:1' + (faded ? ';filter:saturate(.3) brightness(.86)' : '') + '">' + layer('rim') + layer('disc', ';transform-origin:50% 50%') + layer('hub') + layer('pointer') + '</div></div>';
  /* The server sends no landing index (the bot has no wheel picture) and the wedges carry no labels, so the
   * wedge follows the result kind by colour: strong wedges 0 (violet), 2 (green), 4 (lilac), 6 (green) are
   * prizes — service 0, code 4, wallet 2 or 6 — and the pale wedges 1, 3, 5, 7 are «nothing», picked
   * deterministically from the amount/turn so it is stable for one result. Wedge i is centred i×45° clockwise
   * from the pointer at the top. */
  const wedgeOf = (res, seed) => res.kind === 'service' ? 0 : res.kind === 'code' ? 4 : res.kind === 'wallet' ? (((+res.amount || 0) % 2) ? 6 : 2) : [1, 3, 5, 7][Math.abs(+seed || 0) % 4];
  const angleOf = (wedge) => 360 * 5 + ((360 - wedge * 45) % 360);
  const reduced = () => !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  let wheel = null, wheelTimer = null;

  const remaining = (next) => {
    if (!next || !next.at) return '';
    const s = Math.max(0, Math.round((Date.parse(next.at) - Date.now()) / 1000)); if (!s) return '';
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60);
    return (h ? fmt.n(h) + ' ساعت' + (m ? ' و ' : '') : '') + (m || !h ? fmt.n(Math.max(m, h ? 0 : 1)) + ' دقیقه' : '') + ' مانده';
  };
  JK.route('wheel', () => JK.api('lottery').then(d => { wheel = d; return wheelPage(); }, e => fail(e, 'گردونه شانس')), { loading: () => skel('گردونه شانس', true) });
  function wheelPage() {
    const d = wheel;
    if (!d.offered) return off('گردونه شانس', d.reason);
    const cool = d.cooldownHours ? 'هر ' + fmt.n(d.cooldownHours) + ' ساعت یک چرخش' : 'شانست را امتحان کن';
    const last = d.last ? kv('جایزه‌ی آخرین چرخش', d.last.blank ? 'پوچ' : d.last.label) : '';
    const wait = !d.canSpin && d.next;
    const body = wheelArt(wait) + (wait ? '<span class="jk-title jk-center" style="display:block">نوبت بعدی: ' + esc(d.next.label || '') + '</span>' : '<span class="jk-title jk-center" style="display:block">بچرخان و شانست را امتحان کن</span><span class="jk-muted jk-center" style="display:block">با هر چرخش ممکن است اعتبار کیف پول یا کد تخفیف ببری.</span>') +
      (last ? '<div class="jk-card jk-g8">' + last + '</div>' : '');
    const btn = d.canSpin ? JK.btn('بچرخان!', { act: 'wheel-spin' }) : JK.btn(remaining(d.next) || 'فعلاً نوبتی نیست', null, { disabled: true });
    return ui.page(ui.header('گردونه شانس', cool, 'Back'), body, ui.actions(btn), { sky: { tone: 'gift', cls: 'is-stage' } });
  }
  JK.on('wheel-spin', (el) => {
    const done = JK.busy(el);
    return JK.api('lotterySpin', {}, { raw: true }).then(r => spin(r, done), (e) => {
      done(); JK.shared(e);
      if (e && (e.code === 'cooldown')) { wheel.canSpin = false; wheel.next = e.next || wheel.next; JK.toast(e.error || 'هنوز نوبتت نشده', 'Warning'); JK.refresh(); }
      else JK.fail(e);
    });
  });
  function spin(r, done) {
    const res = r.result || { kind: 'nothing' };
    const disc = document.getElementById('jk-wheel-disc');
    const final = angleOf(wedgeOf(res, (wheel.last && wheel.last.label ? wheel.last.label.length : 0) + (+res.amount || 0)));
    const btn = document.querySelector('.jk-actions .c-Button'); if (btn) btn.setAttribute('aria-disabled', 'true');
    const entry = JK.current();   // the spin belongs to this page: if the customer has left it, nothing opens over the next one
    const here = () => JK.current() === entry;
    const finish = () => {
      wheel.canSpin = false; wheel.next = r.next || null; wheel.last = { blank: res.kind === 'nothing', label: res.label || '' };
      if (!here()) return;
      JK.haptic(res.kind === 'nothing' ? 'warning' : 'success'); reveal(r, res);
    }; // the page is redrawn when the result sheet closes, so the disc rests on its wedge until then
    if (!disc || reduced()) {
      // Reduced motion: no turning; the disc just rests on the winning wedge, and the result follows after 200 ms.
      if (disc) disc.style.transform = 'rotate(' + (final % 360) + 'deg)';
      done(); clearTimeout(wheelTimer); wheelTimer = setTimeout(finish, 200); return;
    }
    // 0–0.25 s wind back 10°, 0.25–4.2 s five turns plus the landing angle on --jk-ease-spin,
    // 4.2–4.6 s settle 4° back. The result sheet opens at 4.55 s. Only this disc is animated.
    const DUR = 4.6, ease = 'cubic-bezier(.12,.62,.1,1)';
    disc.animate([
      { transform: 'rotate(0deg)', offset: 0, easing: 'ease-out' },
      { transform: 'rotate(-10deg)', offset: .25 / DUR, easing: ease },
      { transform: 'rotate(' + (final + 4) + 'deg)', offset: 4.2 / DUR, easing: 'ease-out' },
      { transform: 'rotate(' + final + 'deg)', offset: 1 },
    ], { duration: DUR * 1000, fill: 'forwards' });
    for (let i = 0; i < 10; i++) setTimeout(() => { if (here()) JK.haptic('tap'); }, 400 + i * 380); // one light tap per wedge border, at most ten
    clearTimeout(wheelTimer); wheelTimer = setTimeout(() => { done(); finish(); }, 4550);
  }
  function reveal(r, res) {
    if (res.kind === 'nothing') {
      return sheet('این بار برنده نشدی', 'فردا دوباره امتحان کن.', art('sleep', 130) + (r.message ? '<span class="jk-muted jk-center" style="display:block">' + escT(r.message) + '</span>' : '') + closeBtn('باشه'), redrawPage);
    }
    const code = res.kind === 'code' && res.code ? C.CopyCard({ Value: res.code, _attrs: JK.act_('rw-copy', { v: res.code }), _cls: '' }) : '';
    const note = res.kind === 'code' ? '<span class="jk-muted jk-center" style="display:block">' + escT((res.expiresLabel ? 'تا ' + res.expiresLabel + ' معتبر است؛ ' : '') + 'موقع پرداخت «کد تخفیف دارم» را بزن.') + '</span>'
      : r.message ? '<span class="jk-muted jk-center" style="display:block">' + escT(r.message) + '</span>' : '';
    const main = res.kind === 'code' ? JK.btn('استفاده در خرید', { root: 'buy' }) : res.kind === 'service' && res.orderId ? JK.btn('دیدن سفارش', { go: 'order', params: { id: res.orderId } }) : '';
    if (JK.celebrate) JK.celebrate();
    sheet('تبریک!', res.label || '', art(res.kind === 'code' ? 'gift' : res.kind === 'wallet' ? 'wallet' : 'success', 140) + code + note + main + closeBtn('بستن', main ? 'Secondary' : 'Primary'), redrawPage);
  }

  /* ── raffle (rewards-07, rewards-08) ───────────────────────────── */
  let raffles = [];
  JK.route('raffle', (p) => JK.api('raffles', { page: 0 }).then(d => {
    raffles = d.raffles || [];
    if (!raffles.length) return ui.page(ui.header('قرعه‌کشی', 'فعلاً قرعه‌کشی فعالی نیست', 'Back'), C.StateCard({ Tone: 'Surface', Art: 'raffle', Title: 'قرعه‌کشی فعالی نیست', Body: 'وقتی قرعه‌کشی تازه‌ای شروع شود، همین‌جا می‌بینی.', _cls: '' }), ui.actions(JK.btn('بازگشت', { go: 'back' })));
    const pick = p && p.id ? raffles.find(x => x.id === p.id) : raffles.length === 1 ? raffles[0] : null;
    return pick ? raffleDetail(pick) : ui.page(ui.header('قرعه‌کشی', fmt.n(raffles.length) + ' قرعه‌کشی فعال', 'Back'), '<div class="jk-list">' + raffles.map(x => C.ListItem({ Tone: 'Peach', Icon: 'ticket', Title: T(x.title), Subtitle: T((x.endsLabel || '') + fmt.sep + fmt.n((x.prizes || []).length) + ' برنده'), _attrs: JK.go_('raffle', { id: x.id }), _cls: '' })).join(C.Divider()) + '</div>', '');
  }, e => fail(e, 'قرعه‌کشی')), { loading: () => skel('قرعه‌کشی') });
  function raffleDetail(x) {
    const prizes = (x.prizes || []).map(p => (p.rankLabel || '') + ': ' + p.label).join('؛ ');
    let steps = '';
    if (x.needsChannels) steps += C.Step({ State: 'Current', Title: 'عضویت در کانال', Subtitle: 'برای شرکت باید عضو کانال‌های فروشگاه باشی', _cls: '' });
    if (x.refusal) steps += C.Step({ State: 'Current', Title: 'شرط شرکت', Subtitle: T(x.refusal), _cls: '' });
    if (x.joined) steps += C.Step({ State: 'Done', Title: 'ثبت‌نام شدی', Subtitle: 'نتیجه را اعلام می‌کنیم', _cls: '' });
    const body = C.Hero({ Tone: 'Peach', Art: 'raffle', Title: T(x.title), Body: T(prizes), _cls: '' }) + (steps ? '<span class="jk-label">شرایط شرکت</span><div class="jk-card jk-g12">' + steps + '</div>' : '') +
      '<span class="jk-micro jk-center" style="display:block">' + fmt.n(x.entries) + ' نفر تا حالا ثبت‌نام کرده‌اند</span>';
    const can = x.canJoin && !x.joined;
    const bar = ui.actions(JK.btn(x.joined ? 'ثبت‌نام شدی' : 'شرکت در قرعه‌کشی', can ? { act: 'raffle-join', data: { id: x.id } } : null, { disabled: !can }), !can && !x.joined && x.refusal ? '<span class="jk-micro jk-center" style="display:block">' + escT(x.needsChannels ? 'اول شرایط بالا را کامل کن.' : x.refusal) + '</span>' : '');
    return ui.page(ui.header(x.title, [x.endsLabel, fmt.n((x.prizes || []).length) + ' برنده'].filter(Boolean).join(fmt.sep), 'Back'), body, bar, { sky: { tone: 'gift', art: 'raffle' } });
  }
  JK.on('raffle-join', (el) => {
    const id = +el.getAttribute('data-id'), done = JK.busy(el);
    return JK.api('raffleJoin', { raffle: id }, { raw: true }).then(d => {
      done(); JK.refresh();
      sheet(d.already ? 'قبلاً ثبت‌نام شده بودی' : 'ثبت‌نام شدی', [d.title, d.endsLabel].filter(Boolean).join(fmt.sep), art('success', 130) + '<span class="jk-muted jk-center" style="display:block">نتیجه را در ربات و همین‌جا اعلام می‌کنیم.</span>' + closeBtn('باشه'));
    }, (e) => { done(); JK.shared(e); JK.fail(e); if (e && e.status === 404) JK.refresh(); });
  });

  /* ── referral page (rewards-09) ────────────────────────────────── */
  let club = null;
  JK.route('invite', () => JK.api('referralClub').then(d => { club = d; return clubPage(d); }, e => fail(e, 'دعوت دوستان')), { loading: () => skel('دعوت دوستان', true) });
  function clubPage(d) {
    let body = C.InviteCard({ Art: 'friends', Title: 'دوستت رو دعوت کن', Body: T('هر دعوت موفق ' + d.reward + ' پاداش' + fmt.sep + 'تا حالا ' + fmt.n(d.count) + ' دعوت'), Label: 'ارسال لینک دعوت', Label2: 'کپی لینک', _cls: '' });
    if (d.welcomeCode) body += C.Note({ Tone: 'Mint', Title: T('کد خوش‌آمد دوستانت: ' + d.welcomeCode.code), Body: T(d.welcomeCode.expiresLabel ? 'تا ' + d.welcomeCode.expiresLabel + ' معتبر است.' : ''), _cls: '' });
    return ui.page(ui.header('دعوت دوستان', 'دعوت کن، جایزه بگیر', 'Back'), body, '', { sky: { tone: 'gift', art: 'friends' } });
  }
  document.addEventListener('click', (ev) => {
    const b = ev.target.closest && ev.target.closest('.c-InviteCard [data-l="Button"]');
    if (!b || !club) return;
    ev.preventDefault(); JK.haptic('tap');
    const first = b === b.parentNode.firstElementChild;
    if (first) JK.openLink('https://t.me/share/url?url=' + encodeURIComponent(club.link) + '&text=' + encodeURIComponent(club.shareText || ''));
    else JK.copy(club.link, 'لینک دعوت کپی شد');
  });

  /* ── reseller (rewards-12, rewards-13) ─────────────────────────── */
  let rs = null;
  JK.route('reseller', () => JK.api('reseller').then(d => { rs = d; return resellerPage(d); }, e => fail(e, 'نمایندگی')), { loading: () => skel('نمایندگی', true) });
  const answers = {};
  function question(q) {
    const label = q.label + (q.required || /اختیاری/.test(q.label) ? '' : ' (اختیاری)');
    if (q.type === 'choice') return '<span class="jk-label">' + escT(label) + '</span><div class="jk-chips">' + (q.options || []).map(o => C.Chip({ State: answers[q.id] === o ? 'On' : 'Off', Label: T(o), _attrs: JK.act_('rs-choice', { id: q.id, v: o }) })).join('') + '</div>';
    if (q.type === 'phone' && rs.needsPhone) return C.Note({ Tone: 'Peach', Title: 'شماره‌ات را از ربات تأیید کن', Body: 'فقط ربات دکمه‌ی ارسال شماره را دارد.', _attrs: JK.act_('rw-link', { url: rs.botLink }), _cls: '' });
    const area = q.type === 'text' || q.type === 'textarea' || q.type === 'long';
    if (area) return '<span class="jk-label">' + escT(label) + '</span>' + C.TextArea({ _html: { Value: '<textarea class="jk-input" data-q="' + q.id + '" rows="3" maxlength="' + (rs.answerMax || 500) + '" aria-label="' + esc(q.label) + '" placeholder="اینجا بنویس">' + escT(answers[q.id] || '') + '</textarea>' }, _cls: '' });
    return C.Field({ Label: label, 'Show hint': false, _html: { Value: '<input class="jk-input" data-q="' + q.id + '" inputmode="' + (q.type === 'phone' ? 'tel' : 'text') + '" maxlength="' + (rs.answerMax || 500) + '" aria-label="' + esc(q.label) + '" value="' + esc(answers[q.id] || '') + '">' }, _cls: '' });
  }
  JK.on('rs-choice', (el) => { readAns(); answers[el.getAttribute('data-id')] = el.getAttribute('data-v'); JK.refresh(); });
  const readAns = () => document.querySelectorAll('[data-q]').forEach(i => { answers[i.getAttribute('data-q')] = i.value.trim(); });
  function resellerPage(d) {
    const TITLE = 'نمایندگی';
    if (d.state === 'not_offered') return off(TITLE, 'نمایندگی در حال حاضر باز نیست.');
    if (d.state === 'inactive') return ui.page(ui.header(TITLE, '', 'Back'), C.StateCard({ Tone: 'Surface', Art: 'lock', Title: T(d.text || 'نمایندگی شما غیرفعال است.'), Body: 'برای پیگیری با پشتیبانی صحبت کن.', _cls: '' }), ui.actions(JK.btn('گفت‌وگو با پشتیبانی', { root: 'support' })));
    if (d.state === 'pending') {
      return ui.page(ui.header(TITLE, 'درخواستت در حال بررسی است', 'Back'), C.StateCard({ Tone: 'Lavender', Art: 'waiting', Title: T(d.chat && d.chat.adminReplied ? 'مدیر پاسخ داده است' : 'درخواست نمایندگی ثبت شد'), Body: T((d.application ? 'ثبت‌شده در ' + d.application.atJ + '. ' : '') + 'نتیجه را در ربات و همین‌جا اعلام می‌کنیم.'), _cls: '' }) +
        C.Field({ Label: 'پیام به مدیر', 'Show hint': false, _html: { Value: '<textarea id="jk-rs-msg" class="jk-input" rows="3" maxlength="' + ((d.chat && d.chat.messageMax) || 2000) + '" aria-label="پیام به مدیر" placeholder="پیامت را بنویس"></textarea>' }, _cls: '' }),
        ui.actions(JK.btn('ارسال پیام', { act: 'rs-message' }), JK.btn('پس گرفتن درخواست', { act: 'rs-withdraw' }, { type: 'DangerText' })));
    }
    if (d.state === 'approved') return panel(d);
    // can_apply
    const blocked = d.blocker || !d.canApply;
    let body = C.Hero({ Title: 'نماینده‌ی ' + String((JK.me && JK.me.brand) || '').replace(/^فروشگاه\s+/, '') + ' شو', Body: T(botText(d.intro)), Art: 'partner', _cls: '' }) + (d.blocker ? C.Note({ Tone: 'Peach', Title: T(d.blocker.text), Body: '', _cls: '' }) : '') + (d.questions || []).map(question).join('');
    return ui.page(ui.header(TITLE, 'با قیمت همکار بخر و بفروش', 'Back'), body, ui.actions(JK.btn('ثبت درخواست نمایندگی', blocked ? null : { act: 'rs-apply' }, { disabled: !!blocked }), JK.btn('گفت‌وگو با مدیر', { root: 'support' }, { type: 'Secondary' })), { sky: { tone: 'gift', art: 'partner' } });
  }
  JK.on('rs-apply', (el) => {
    readAns(); const done = JK.busy(el);
    return JK.api('resellerApply', { answers }, { raw: true }).then(d => { rs = d; JK.toast('درخواست نمایندگی ثبت شد'); JK.refresh(); }, (e) => {
      done(); JK.shared(e);
      if (e && e.code === 'needs_phone' && e.botLink) { JK.toast(e.error, 'Warning'); JK.openLink(e.botLink); } else if (e && e.code === 'exists') JK.refresh(); else JK.fail(e);
    });
  });
  JK.on('rs-withdraw', (el) => JK.confirm('درخواست نمایندگی پس گرفته شود؟').then(ok => { if (!ok) return; const done = JK.busy(el); return JK.api('resellerWithdraw', {}, { raw: true }).then(() => JK.refresh(), (e) => { done(); JK.fail(e); JK.refresh(); }); }));
  JK.on('rs-message', (el) => {
    const t = document.getElementById('jk-rs-msg'); const text = t ? t.value.trim() : '';
    if (!text) return JK.toast('متن پیام خالی است.', 'Warning');
    const done = JK.busy(el);
    return JK.api('resellerMessage', { text }, { raw: true }).then(() => { done(); t.value = ''; JK.toast('پیامت برای مدیر رفت'); }, (e) => { done(); JK.fail(e); });
  });
  function panel(d) {
    const rows = [kv('تخفیف سطح ' + (d.tier.label || ''), d.discount.label || fmt.n(d.discount.percent) + '٪')];
    if (d.priceLevel) rows.push(kv('لیست قیمت', d.priceLevel.name + fmt.sep + fmt.toman(d.priceLevel.perGb) + ' هر گیگ'));
    if (d.monthlyMin) rows.push(kv('حداقل خرید ماهانه', fmt.toman(d.monthlyMin)));
    if (d.creditCeiling) rows.push(kv('سقف اعتبار', fmt.toman(d.creditCeiling)));
    if (d.expiresAtJ) rows.push(kv(d.expired ? 'منقضی شد در' : 'اعتبار سطح تا', d.expiresAtJ, d.expired ? 'Warning' : 'Default'));
    const tiles = '<div class="jk-split" style="gap:8px">' + C.ActionTile({ Tone: 'Mint', Label: 'شارژ اعتبار', Icon: 'plus', _attrs: d.canTopUp ? JK.act_('rs-credit') : 'aria-disabled="true"', _cls: '' }) + C.ActionTile({ Label: 'خرید همکار', Icon: 'buy', _attrs: JK.go_('buy'), _cls: '' }) +
      C.ActionTile({ Tone: 'Cream', Label: 'سطح من', Icon: 'shield', _attrs: JK.act_('rs-level'), _cls: '' }) + C.ActionTile({ Tone: 'Peach', Label: 'ربات من', Icon: 'send', _attrs: JK.act_('rs-bots'), _cls: '' }) + '</div>';
    return ui.page(ui.header('پنل نمایندگی', 'سطح ' + (d.tier.label || ''), 'Back'), C.ValueCard({ Label: 'اعتبار فعلی', Value: fmt.n(d.credit), _cls: '' }) + tiles + '<div class="jk-card jk-g8">' + rows.join('') + '</div>', '', { sky: { tone: 'gift', art: 'partner' } });
  }
  JK.on('rs-level', () => sheet('سطح من', rs.tier.label, '<div class="jk-card jk-g12">' + (rs.capabilities || []).map(c => C.Step({ State: c.on ? 'Done' : 'Todo', Title: T(c.label), Subtitle: T(c.detail || ''), _cls: '' })).join('') + '</div>' + closeBtn('بستن', 'Secondary')));
  JK.on('rs-bots', () => {
    const b = rs.subBots || {};
    const list = (b.bots || []).length ? '<div class="jk-list">' + b.bots.map(x => C.ListItem({ Tone: 'Peach', Icon: 'send', Title: T('@' + x.username), Subtitle: T(x.stateLabel), _cls: '' })).join(C.Divider()) + '</div>' : C.StateCard({ Tone: 'Surface', Art: 'empty', Title: T(b.offered ? 'هنوز رباتی نساخته‌ای' : 'ربات اختصاصی در سطح تو نیست'), Body: T(b.offered ? 'ساخت ربات از داخل ربات اصلی انجام می‌شود.' : ''), _cls: '' });
    sheet('ربات من', b.offered ? fmt.n(b.count) + ' از ' + fmt.n(b.max) : '', list + (b.offered && b.botLink ? JK.btn('باز کردن ربات', { act: 'rw-link', data: { url: b.botLink } }) : '') + closeBtn('بستن', 'Secondary'));
  });
  function creditBody(extra) {
    return '<span class="jk-muted">از ' + fmt.toman(rs.creditMin) + ' تا ' + fmt.toman(rs.creditMax) + '</span>' + '<div class="jk-chips">' + (rs.creditSteps || []).map(v => C.Chip({ State: 'Off', Label: fmt.n(v), _attrs: JK.act_('rs-credit-pick', { v }) })).join('') + '</div>' +
      C.AmountInput({ Label: 'مبلغ شارژ', _html: { Value: '<input id="jk-credit" class="jk-input" inputmode="numeric" autocomplete="off" aria-label="مبلغ شارژ" placeholder="۰">' }, _cls: '' }) + (extra || '') + JK.btn('ادامه', { act: 'rs-credit-go' });
  }
  JK.on('rs-credit', () => sheet('شارژ اعتبار', 'پرداخت از داخل ربات انجام می‌شود', creditBody()));
  JK.on('rs-credit-pick', (el) => { const i = document.getElementById('jk-credit'); if (i) { i.value = fmt.n(el.getAttribute('data-v')); JK.wc.fit(i); } });
  JK.on('rs-credit-go', (el) => {
    const done = JK.busy(el), amount = fmt.num(document.getElementById('jk-credit').value);
    return JK.api('resellerCreditOrder', { amount }, { raw: true }).then(d => {
      done(); sheet('شارژ ' + fmt.toman(d.amount), '', C.Note({ Tone: 'Lavender', Title: T(d.note), Body: '', _cls: '' }) + JK.btn('باز کردن ربات', { act: 'rw-link', data: { url: d.botLink } }) + closeBtn('بستن', 'Secondary'));
    }, (e) => { done(); JK.shared(e); JK.fail(e); });
  });

  /* ── help (rewards-14) ─────────────────────────────────────────── */
  const HP = { cat: null, open: null, q: '' };
  JK.route('help', () => JK.api('help').then(d => { HP.d = d; HP.cat = null; HP.open = null; HP.q = ''; return helpPage(); }, e => fail(e, 'راهنما و آموزش')), { loading: () => skel('راهنما و آموزش') });
  function faqs() {
    const d = HP.d, q = HP.q.trim();
    const rows = (d.questions || []).filter(x => (HP.cat === null || x.category === HP.cat) && (!q || (x.question + ' ' + x.answer).includes(q)));
    if (!rows.length) return '<span class="jk-muted jk-center" style="display:block">' + (q ? 'چیزی پیدا نشد.' : 'پرسشی ثبت نشده.') + '</span>';
    return rows.map(x => C.FaqItem({ State: HP.open === x.id ? 'Open' : 'Closed', Question: T(x.question), a: T(x.answer), _attrs: JK.act_('help-open', { id: x.id }), _cls: '' })).join('');
  }
  /** The shop's bot text without the title it opens with and the rule under it: the page has its own header. */
  const botText = (s) => String(s || '').replace(/^[^\n]*\n[━─—_=-]{4,}[ \t]*(?:\n|$)/, '').replace(/^[━─—_=-]{4,}[ \t]*$/gm, '').trim();
  function helpPage() {
    const d = HP.d;
    if (d.empty && !(d.appGroups || []).length) return ui.page(ui.header('راهنما و آموزش', '', 'Back'), C.StateCard({ Tone: 'Surface', Art: 'support', Title: 'هنوز راهنمایی نوشته نشده', Body: T(botText(d.text) || 'از پشتیبانی بپرس.'), _cls: '' }), ui.actions(JK.btn('نوشتن تیکت', { root: 'support' })));
    const cats = d.usesCategories ? '<div class="jk-filters">' + C.FilterChip({ State: HP.cat === null ? 'On' : 'Off', Label: 'همه', _attrs: JK.act_('help-cat', { id: '' }) }) + (d.categories || []).map(c => C.FilterChip({ State: HP.cat === c.id ? 'On' : 'Off', Label: T((c.emoji ? c.emoji + ' ' : '') + c.name), _attrs: JK.act_('help-cat', { id: c.id }) })).join('') + '</div>' : '';
    const links = C.ListItem({ Icon: 'download', Title: 'برنامه‌های اتصال', Subtitle: 'نصب و راهنما', _attrs: JK.act_('help-apps'), _cls: '' }) + C.Divider() + C.ListItem({ Tone: 'Mint', Icon: 'message', Title: 'جوابم اینجا نبود', Subtitle: 'نوشتن تیکت', _attrs: JK.go_('support'), _cls: '' });
    const intro = botText(d.text), text = intro ? '<span class="jk-muted">' + escT(intro) + '</span>' : '';
    return ui.page(ui.header('راهنما و آموزش', 'پرسش‌های متداول و برنامه‌ها', 'Back'), text + C.Field({ Label: '', 'Show hint': false, _html: { Value: '<input id="jk-help-q" class="jk-input" inputmode="search" aria-label="جست‌وجو در راهنما" placeholder="جست‌وجو در راهنما" value="' + esc(HP.q) + '">' }, _cls: '' }) + cats + '<div id="jk-faq" class="jk-body" style="padding:0;gap:12px">' + faqs() + '</div><div class="jk-list">' + ((d.appGroups || []).length ? links : C.ListItem({ Tone: 'Mint', Icon: 'message', Title: 'جوابم اینجا نبود', Subtitle: 'نوشتن تیکت', _attrs: JK.go_('support'), _cls: '' })) + '</div>', '');
  }
  document.addEventListener('input', (ev) => { if (ev.target.id === 'jk-help-q' && HP.d) { HP.q = ev.target.value; const f = document.getElementById('jk-faq'); if (f) f.innerHTML = faqs(); } });
  JK.on('help-open', (el) => { const id = el.getAttribute('data-id');   // a string: HelpEntries::ref
    HP.open = HP.open === id ? null : id; document.getElementById('jk-faq').innerHTML = faqs(); });
  JK.on('help-cat', (el) => { const v = el.getAttribute('data-id'); HP.cat = v === '' ? null : v; JK.wc.mount(helpPage()); });
  JK.on('help-apps', () => sheet('برنامه‌های اتصال', 'نصب و راهنما', HP.d.appGroups.map(g => C.SectionHeader({ Title: g.label, Side: '', _cls: '' }) + '<div class="jk-list">' + g.apps.map(a => C.ListItem({ Tone: 'Lavender', Icon: 'download', Title: T(a.name), Subtitle: 'باز کردن لینک', _attrs: JK.act_('rw-link', { url: a.url }), _cls: '' })).join(C.Divider()) + '</div>').join('') + closeBtn('بستن', 'Secondary')));
})();
