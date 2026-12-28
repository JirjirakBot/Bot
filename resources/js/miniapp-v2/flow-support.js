/* Flow «support» (design row support: support-00 … support-17) — the tickets list, a ticket's chat, a new
 * ticket and a message's attachment.
 *
 * Routes: support (tab root) · ticket {id} · ticket-new · ticket-file {id, mid}
 * Data:   tickets {page} · ticket {id} · ticketPoll {id, after_id, since} · ticketCreate / ticketReply
 *         (multipart: body, file) · ticketReact {message, emoji} · ticketEdit {message, body}
 *         (MiniAppController, «tickets (support)»). `me.support` is the shop's own support account.
 *
 * Inline styles are used only where design draws a frame the shared stylesheet has no name for and are
 * marked «design frame»: the dock (a sticky stack of actions over the tab bar) and the chat bubble rows. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, ui = JK.ui, fmt = JK.fmt;

  /* ── Jalali dates as the server writes them («۱۴۰۵/۰۸/۲۰ - ۲۱:۰۵») ─────────────────────────── */
  const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
  const latin = (s) => String(s || '').replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
  const parts = (str) => { const m = latin(str).match(/(\d{4})\/(\d{1,2})\/(\d{1,2})(?:\s*-\s*(\d{1,2}:\d{2}))?/); return m ? { y: +m[1], m: +m[2], d: +m[3], t: m[4] || '' } : null; };
  const dayOf = (str, withYear) => { const p = parts(str); return p ? fmt.n(p.d) + ' ' + MONTHS[p.m - 1] + (withYear ? ' ' + fmt.id(p.y) : '') : (str || ''); };
  const timeOf = (str) => { const p = parts(str); return p && p.t ? fmt.id(p.t) : ''; };
  const dayKey = (str) => { const p = parts(str); return p ? p.y + '/' + p.m + '/' + p.d : str; };
  const kb = (n) => n >= 1048576 ? fmt.d(n / 1048576) + ' مگابایت' : fmt.n(Math.max(1, Math.round(n / 1024))) + ' کیلوبایت';
  const offlineText = 'اینترنت یا سرور موقتاً در دسترس نیست. دوباره تلاش کن.';
  const failBody = (e) => fmt.text((e && e.status && e.error) || offlineText);

  /** design frame «Stack»: the actions that stay on screen over the tab bar (support-00). */
  const dock = (inner) => '<div style="position:sticky;bottom:0;z-index:10;padding-bottom:env(safe-area-inset-bottom)">' + inner + '</div>';
  const dockCta = (btn) => '<div style="padding:0 20px 4px">' + btn + '</div>';

  /** The shop's support account as something to tap: a t.me link, or null when it is only an id. */
  const contactLink = (raw) => {
    raw = String(raw || '').trim(); if (!raw) return null;
    if (/^(https?:\/\/)?(t\.me|telegram\.me)\//i.test(raw)) return /^http/i.test(raw) ? raw : 'https://' + raw.replace(/^\/+/, '');
    const u = raw.replace(/^@/, ''); return /^[A-Za-z][A-Za-z0-9_]{4,31}$/.test(u) ? 'https://t.me/' + u : null;
  };

  /* ── the tickets list (support-00, 01, 07, 08, 09) ───────────────────────────────────────── */
  const FILTERS = [['all', 'همه'], ['open', 'باز'], ['answered', 'پاسخ داده شد'], ['closed', 'بسته']];
  let L = { tickets: [], more: false, page: 0, filter: 'all', reason: null };
  let cacheOnce = false;
  const tone = (t) => t.status === 'closed' ? 'Closed' : (t.unread > 0 || t.status === 'pending') ? 'Answered' : 'Open';
  const lineOf = (t) => ({ Closed: 'دیدن گفت‌وگو', Open: 'منتظر پاسخ پشتیبانی', Answered: t.unread > 0 ? fmt.n(t.unread) + ' پیام تازه را ببین' : 'آخرین پیام را ببین' }[tone(t)]);

  const listHeader = (sub) => ui.header((JK.cfg && JK.cfg.texts && JK.cfg.texts.support_ttl) || 'پشتیبانی', sub, 'Home');
  const skeleton = () => ui.page(listHeader('در حال دریافت گفت‌وگوها…'),
    ui.skel(128, 'xl') + ui.skel(44, 'full') + ui.skel(108) + ui.skel(108) + ui.skel(108), ui.tabs('Support'));
  /** support-07 */
  const listError = (e) => ui.page(listHeader('اتصال برقرار نشد'),
    C.StateCard({ Tone: 'Surface', Art: 'disconnected', Title: 'این بار نشد وصل بشیم', Body: failBody(e), _cls: '' }),
    dock(dockCta(JK.btn('تلاش دوباره', { act: 'tk-reload' })) + ui.tabs('Support')));
  JK.on('tk-reload', () => JK.refresh());

  function listPage() {
    const sub = !L.tickets.length ? 'هنوز گفت‌وگویی نداری' : 'پاسخ در همین مینی‌اپ';
    const contact = (JK.me && JK.me.support) || '';
    const link = contactLink(contact);
    let body = '';
    if (L.reason) {
      // support-09: the shop's own sentence, as the server wrote it (it names the support contact).
      body += C.Note({ Tone: 'Cream', Title: 'فعلاً تیکت جدید پذیرفته نمی‌شود', Body: fmt.text(L.reason), _cls: '' });
    }
    if (!L.tickets.length) {
      if (!L.reason) body += C.StateCard({ Tone: 'Surface', Art: 'support', Title: 'از همین‌جا بپرس', Body: 'درباره‌ی سرویس یا پرداخت هر سؤالی داری بنویس؛ پاسخ همین‌جا می‌آید.', _cls: '' });
    } else {
      if (!L.reason) body += C.Hero({ Tone: 'Mint', _cls: '' });
      body += '<div class="jk-filters" role="group" aria-label="فیلتر تیکت‌ها">' + FILTERS.map(([k, label]) =>
        C.FilterChip({ State: L.filter === k ? 'On' : 'Off', Label: label, _tag: 'button', _attrs: JK.act_('tk-filter', { f: k }).replace(' role="button"', '') + ' aria-pressed="' + (L.filter === k) + '"' })).join('') + '</div>';
      const shown = L.tickets.filter(t => L.filter === 'all' || { open: 'Open', answered: 'Answered', closed: 'Closed' }[L.filter] === tone(t));
      body += shown.map(t => C.TicketCard({ Status: tone(t), Subject: t.subject, Meta: 'تیکت ' + fmt.id(t.id) + fmt.sep + dayOf(t.date), l: lineOf(t), _attrs: JK.go_('ticket', { id: t.id }), _cls: '' })).join('');
      if (!shown.length) body += C.Note({ Tone: 'Canvas', Title: 'گفت‌وگویی در این دسته نیست', Body: 'دسته‌ی دیگری را انتخاب کن.', _cls: '' });
      if (L.more) body += JK.btn('نمایش بیشتر', { act: 'tk-more' }, { type: 'Secondary' });
    }
    let cta = '';
    if (!L.reason) cta = dockCta(JK.btn(L.tickets.length ? 'تیکت جدید' : 'اولین تیکت را بنویس', { go: 'ticket-new' }));
    else if (link || contact) cta = dockCta(JK.btn('پیام مستقیم به پشتیبانی', { act: 'tk-contact' }, { type: 'Secondary' }));
    return ui.page(listHeader(sub), body, dock(cta + ui.tabs('Support')), L.tickets.length ? { sky: { tone: 'help', art: 'support' } } : null);
  }

  JK.route('support', () => {
    if (cacheOnce) { cacheOnce = false; return listPage(); }
    return JK.api('tickets', { page: 0 }).then(d => {
      L = { tickets: d.tickets || [], more: !!d.hasMore, page: 0, filter: 'all', reason: d.closedReason || null };
      return listPage();
    }).catch(e => listError(e));
  }, { root: true, loading: skeleton });

  JK.on('tk-filter', (el) => { L.filter = el.getAttribute('data-f'); cacheOnce = true; JK.refresh(); });
  JK.on('tk-more', (el) => {
    const done = JK.busy(el);
    return JK.api('tickets', { page: L.page + 1 }).then(d => {
      L.page += 1; L.more = !!d.hasMore; L.reason = d.closedReason || null;
      const seen = new Set(L.tickets.map(t => t.id));
      L.tickets = L.tickets.concat((d.tickets || []).filter(t => !seen.has(t.id)));
      cacheOnce = true; JK.refresh();
    }, (e) => { done(); JK.fail(e); });
  });
  JK.on('tk-contact', () => {
    const raw = (JK.me && JK.me.support) || ''; const link = contactLink(raw);
    if (link) JK.openLink(link); else JK.copy(raw, 'شناسه‌ی پشتیبانی کپی شد');
  });

  /* ── the chat (support-03, 04, 14, 15, 16) ───────────────────────────────────────────────── */
  let T = null;                       // the open thread
  const LIVE = { gen: 0, timer: null, fails: 0 };
  const EVERY = 3000, MAX = 30000;

  const statusLabel = (t) => t.status === 'closed' ? 'بسته' : t.status === 'pending' ? 'پاسخ داده شد' : 'باز';
  const threadHeader = (id, subtitle) => ui.header('تیکت ' + fmt.id(id), subtitle, 'Plain');
  const tkHeader = () => threadHeader(T.id, T.subject + (T.offline ? '' : fmt.sep + statusLabel(T)));

  function chatSkeleton(p) {
    const row = (align, w, h) => '<div style="display:flex;justify-content:' + align + '">' + ui.skel(h, '', ';width:' + w + 'px') + '</div>'; /* design frame «line» */
    return ui.page(threadHeader(p.id, 'در حال دریافت پیام‌ها…'),
      ui.skel(18, 'sm', ';width:96px;align-self:center') + row('flex-start', 290, 81) + row('flex-end', 290, 104) + row('flex-start', 290, 81),
      '<div class="jk-actions">' + C.Composer({ _cls: '' }) + '</div>');
  }

  const reactionOf = (m) => [m.reaction, m.staffReaction].filter(Boolean).map(r => fmt.sep + r).join('');
  function bubble(m) {
    const t = timeOf(m.date);
    const mine = m.sender !== 'admin';
    const meta = mine ? [t, m.read ? 'خوانده شد' : 'ارسال شد'].filter(Boolean).join(fmt.sep) + (m.edited ? fmt.sep + 'ویرایش شد' : '') + reactionOf(m)
      : [t, 'پشتیبانی'].filter(Boolean).join(fmt.sep) + (m.edited ? fmt.sep + 'ویرایش شد' : '') + reactionOf(m);
    let html = '';
    if (m.att) {
      const media = m.att.media === 'audio' ? '<audio controls preload="none" src="' + JK.esc(m.att.url) + '" style="width:100%"></audio>'
        : m.att.media === 'video' ? '<video controls preload="none" playsinline src="' + JK.esc(m.att.url) + '" style="width:100%;border-radius:var(--jk-radius-md)"></video>' : '';
      html += '<div style="display:flex;flex-direction:column;align-items:' + (mine ? 'flex-start' : 'flex-end') + ';gap:8px">' +
        C.ChatAttachment({ File: m.att.name, Action: m.att.image ? 'عکس پیوست · مشاهده' : 'پیوست · مشاهده', _attrs: JK.go_('ticket-file', { id: T.id, mid: m.id }) }) + media + '</div>';
    }
    if (m.body) html += C.ChatBubble({ Side: mine ? 'Me' : 'Support', b: m.body, m: meta, _attrs: JK.act_('tk-msg', { id: m.id }) + ' aria-label="گزینه‌های پیام"' });
    return '<div style="display:flex;flex-direction:column;align-items:' + (mine ? 'flex-start' : 'flex-end') + ';gap:8px">' + html + '</div>'; /* design frame «line» */
  }
  function threadHtml() {
    let out = '', last = null;
    T.messages.forEach(m => {
      const k = dayKey(m.date);
      if (k !== last) { out += '<span class="jk-micro jk-center">' + JK.esc(dayOf(m.date, true)) + '</span>'; last = k; }
      out += bubble(m);
    });
    if (T.typing) out += '<div style="display:flex;justify-content:flex-end">' + C.ChatTyping({}) + '</div>';
    return out;
  }
  function bottomHtml() {
    if (T.status === 'closed') {
      return '<div class="jk-actions">' + C.Divider({ _cls: '' }) + '<div class="jk-actions-in">' + JK.btn('تیکت جدید', { go: 'ticket-new' }) + '</div></div>';
    }
    if (T.closedReason) return '';
    const chosen = T.file ? '<div style="padding:8px 12px 0;background:var(--jk-surface)">' + C.AttachmentChosen({ Trailing: 'Remove', Title: T.file.name, Sub: kb(T.file.size), _attrs: JK.act_('tk-unfile'), _cls: '' }) + '</div>' : '';
    const toast = T.offline ? '<div style="padding:0 20px 8px">' + C.Toast({ Tone: 'Warning', Message: 'اتصال گفت‌وگو قطع شد؛ دوباره تلاش می‌کنیم.', _cls: '' }) + '</div>' : '';
    return toast + chosen +
      '<div id="tk-emo" hidden style="background:var(--jk-surface);padding:0 12px">' + C.EmojiPanel({ _cls: '' }) + '</div>' +
      C.Composer({ _html: { Value: '<textarea class="jk-input" id="tk-msg" rows="1" enterkeyhint="send" aria-label="پاسخ خود را بنویسید…" placeholder="پاسخ خود را بنویسید…" data-grow>' + JK.esc(T.draft) + '</textarea>' }, _cls: '' }) +
      '<input type="file" id="tk-file" hidden accept="image/*,.pdf,.zip,.txt">';
  }
  const noteHtml = () => {
    if (T.status === 'closed') return C.Note({ Tone: 'Disabled', Title: 'این گفت‌وگو بسته شده است', Body: 'برای پیگیری تازه، یک تیکت جدید بنویس.', _cls: '' });
    if (T.closedReason) return C.Note({ Tone: 'Cream', Title: 'فعلاً پیام جدید پذیرفته نمی‌شود', Body: fmt.text(T.closedReason), _cls: '' });
    return '';
  };
  function chatPage() {
    return ui.page(tkHeader(), '<div id="jk-thread" class="jk-contents" data-ticket="' + T.id + '">' + threadHtml() + '</div>' + '<div id="tk-note" class="jk-contents">' + noteHtml() + '</div>',
      '<div id="tk-bottom" style="position:sticky;bottom:0;z-index:10">' + bottomHtml() + '</div>');
  }

  JK.route('ticket', (p) => {
    liveStop();
    return JK.api('ticket', { id: p.id }).then(d => {
      T = { id: d.id, subject: d.subject, status: d.status, closedReason: d.closedReason || null, reactions: d.reactions || [], messages: d.messages || [],
        typing: !!d.typing, since: d.since, after: Math.max(0, ...(d.messages || []).map(m => m.id)), draft: '', file: null, offline: false, sending: false };
      if (JK.me && d.unread != null) JK.me.unread = d.unread;
      const id = T.id;
      // The after-hook runs on the next mount, which may be a different screen if the customer left before
      // this response arrived — it starts the poll only when THIS thread is the one on screen.
      JK.after(() => { const h = document.getElementById('jk-thread'); if (h && h.getAttribute('data-ticket') === String(id)) { wireInputs(document); window.scrollTo(0, document.body.scrollHeight); liveStart(id); } });
      return chatPage();
    }).catch(e => ui.page(threadHeader(p.id, 'اتصال برقرار نشد'),
      C.StateCard({ Tone: 'Surface', Art: e && e.status === 404 ? 'search' : 'disconnected', Title: e && e.status === 404 ? 'این تیکت پیدا نشد' : 'این بار نشد وصل بشیم', Body: failBody(e), _cls: '' }),
      ui.actions(JK.btn('تلاش دوباره', { act: 'tk-reload' }), JK.btn('بازگشت به تیکت‌ها', { root: 'support' }, { type: 'Secondary' }))));
  }, { loading: chatSkeleton });

  function redrawThread() {
    const host = document.getElementById('jk-thread'); if (!host || !T) return;
    const near = window.innerHeight + window.scrollY >= document.body.scrollHeight - 100;
    host.innerHTML = threadHtml();
    JK.decorate(host);
    if (near) window.scrollTo(0, document.body.scrollHeight);
  }
  function redrawChrome() {
    const app = document.getElementById('app'); if (!app || !T) return;
    const head = app.querySelector('.c-AppHeader'); if (head) head.outerHTML = tkHeader();
    const note = document.getElementById('tk-note'); if (note) note.innerHTML = noteHtml();
    const bottom = document.getElementById('tk-bottom'); if (bottom) { const keep = document.getElementById('tk-msg'); if (keep) T.draft = keep.value; bottom.innerHTML = bottomHtml(); }
    JK.decorate(app); wireInputs(app);
  }

  /* ── live polling: only while this thread is on screen and the app is visible, backing off on errors ── */
  function liveStop() { LIVE.gen++; clearTimeout(LIVE.timer); LIVE.timer = null; }
  function liveStart(id) { liveStop(); LIVE.fails = 0; schedule(LIVE.gen, id, EVERY); }
  function schedule(gen, id, ms) { if (gen !== LIVE.gen) return; clearTimeout(LIVE.timer); LIVE.timer = setTimeout(() => tick(gen, id), ms); }
  function tick(gen, id) {
    if (gen !== LIVE.gen) return;
    const host = document.getElementById('jk-thread');
    if (!host || host.getAttribute('data-ticket') !== String(id) || !T || T.id !== id) { liveStop(); return; }
    if (document.visibilityState !== 'visible') { schedule(gen, id, EVERY); return; }
    JK.api('ticketPoll', { id: id, after_id: T.after, since: T.since }, { raw: true }).then(d => {
      if (gen !== LIVE.gen) return;                       // the customer left this thread while the poll was in flight
      LIVE.fails = 0;
      const wasOffline = T.offline; T.offline = false;
      const byId = new Map(T.messages.map(m => [m.id, m]));
      (d.messages || []).concat(d.changed || []).forEach(m => byId.set(m.id, m));
      T.messages = Array.from(byId.values()).sort((a, b) => a.id - b.id);
      T.after = Math.max(T.after, ...T.messages.map(m => m.id));
      T.typing = !!d.typing; T.since = d.since;
      const statusChanged = d.status && d.status !== T.status; if (d.status) T.status = d.status;
      if (JK.me && d.unread != null) JK.me.unread = d.unread;
      redrawThread();
      if (statusChanged || wasOffline) redrawChrome();
      schedule(gen, id, EVERY);
    }, (e) => {
      if (gen !== LIVE.gen) return;                       // a late failure of a thread the customer already left
      if (e && (e.status === 401 || e.status === 403 || e.status === 404)) { liveStop(); JK.shared(e); return; }
      LIVE.fails += 1;
      if (!T.offline) { T.offline = true; redrawChrome(); }
      schedule(gen, id, Math.min(MAX, EVERY * Math.pow(2, LIVE.fails)));
    });
  }
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && LIVE.timer && T) schedule(LIVE.gen, T.id, 0);
  });

  /* ── composing: caret-aware emoji, auto-growing box, attachments ─────────────────────────── */
  function insertAtCaret(ta, text) {
    const s = ta.selectionStart == null ? ta.value.length : ta.selectionStart, e = ta.selectionEnd == null ? s : ta.selectionEnd;
    ta.value = ta.value.slice(0, s) + text + ta.value.slice(e);
    ta.selectionStart = ta.selectionEnd = s + text.length;
    ta.dispatchEvent(new Event('input', { bubbles: true }));
  }
  const grow = (ta) => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; };
  /** Make the real <textarea> fill the component's text layer and give the keys and buttons a role. */
  function wireInputs(root) {
    root.querySelectorAll('textarea[data-grow], textarea[data-fill]').forEach(ta => {
      const host = ta.parentElement; host.style.flex = '1 1 auto'; host.style.alignSelf = 'stretch'; host.style.minWidth = '0'; // the text layer is a shrink-wrapped span
      ta.style.display = 'block'; ta.style.resize = 'none'; ta.style.outline = 'none'; // the component draws its own focus ring
      if (ta.hasAttribute('data-fill')) ta.style.height = '100%'; else grow(ta);
    });
    root.querySelectorAll('.c-Composer [data-l="IconBox"], .c-Composer [data-l="Button"]').forEach((el, i) => {
      el.setAttribute('role', 'button'); el.setAttribute('tabindex', '0');
      el.setAttribute('aria-label', ['ایموجی', 'پیوست', 'ارسال'][i] || '');
    });
    root.querySelectorAll('.c-EmojiPanel > div > div').forEach(k => { k.setAttribute('role', 'button'); k.setAttribute('tabindex', '0'); k.setAttribute('aria-label', k.textContent.trim()); });
  }
  document.addEventListener('pointerdown', (ev) => { if (ev.target.closest && ev.target.closest('.c-EmojiPanel, .c-Composer [data-l="IconBox"]')) ev.preventDefault(); });
  document.addEventListener('input', (ev) => {
    const ta = ev.target; if (!ta.matches || !ta.matches('textarea[data-grow], textarea[data-fill]')) return;
    if (ta.hasAttribute('data-grow')) grow(ta);
    if (ta.id === 'tk-msg' && T) T.draft = ta.value;
    if (ta.id === 'nt-body') { NT.body = ta.value; saveDraft(); syncNew(); }
  });
  document.addEventListener('click', (ev) => {
    const t = ev.target; if (!t.closest) return;
    const emoji = t.closest('.c-EmojiPanel > div > div');
    if (emoji) { const ta = document.getElementById('tk-msg') || document.getElementById('nt-body'); if (ta) insertAtCaret(ta, emoji.textContent.trim()); return; }
    const box = t.closest('.c-Composer [data-l="IconBox"], .c-Composer [data-l="Button"]');
    if (box && box.closest('#tk-bottom')) {   // the staff thread draws the same composer and answers for itself
      const all = Array.from(box.parentElement.children);
      const which = box.getAttribute('data-l') === 'Button' ? 'send' : (all.indexOf(box) === 0 ? 'emoji' : 'attach');
      ev.preventDefault();
      if (which === 'emoji') { const p = document.getElementById('tk-emo'); if (p) p.hidden = !p.hidden; }
      else if (which === 'attach') { const f = document.getElementById('tk-file'); if (f) f.click(); }
      else sendReply(box);
    }
  });
  document.addEventListener('change', (ev) => {
    const f = ev.target;
    if (!f.matches || !f.matches('#tk-file, #nt-file') || !f.files || !f.files[0]) return;
    const file = f.files[0]; f.value = '';
    if (f.id === 'tk-file' && T) { T.file = file; redrawChrome(); }
    else { NT.file = file; syncNew(true); }
  });
  JK.on('tk-unfile', () => { if (T) { T.file = null; redrawChrome(); } });

  function sendReply(btn) {
    if (!T || T.sending) return;
    const ta = document.getElementById('tk-msg'); const body = ta ? ta.value.trim() : '';
    if (!body && !T.file) return;
    const th = T;   // a slow upload that lands after the customer opened another thread belongs to this one
    T.sending = true; const done = JK.busy(btn);
    const fd = new FormData(); fd.append('id', T.id); fd.append('body', body); if (T.file) fd.append('file', T.file);
    return JK.api('ticketReply', fd).then(d => {
      th.sending = false; th.draft = ''; th.file = null;
      if (T !== th) return;
      const box = document.getElementById('tk-msg'); if (box && box.value.trim() === body) box.value = '';   // redrawChrome keeps whatever the box holds
      if (d.message && !T.messages.some(m => m.id === d.message.id)) { T.messages.push(d.message); T.after = Math.max(T.after, d.message.id); }
      T.status = T.status === 'pending' ? 'open' : T.status;
      redrawThread(); redrawChrome(); window.scrollTo(0, document.body.scrollHeight);
    }, (e) => {
      th.sending = false; done();
      if (T !== th || !document.getElementById('jk-thread')) return JK.fail(e);
      if (e && e.code === 'tickets_off') { T.closedReason = e.error; redrawChrome(); }
      else if (e && e.status === 422 && /بسته/.test(e.error || '')) { T.status = 'closed'; redrawChrome(); }
      JK.fail(e);                                           // the server's own refusal (size, type, budget), the text is kept
    });
  }

  /* ── a message: reactions, edit, copy (support-05, 13) ───────────────────────────────────── */
  const msgOf = (id) => T && T.messages.find(m => m.id === +id);
  JK.on('tk-msg', (el) => {
    const m = msgOf(el.getAttribute('data-id')); if (!m) return;
    const mine = m.sender !== 'admin';
    const r = T.reactions.slice(0, 5);
    const items = [];
    if (mine && m.editable && !T.closedReason) items.push(C.ListItem({ Title: 'ویرایش پیام', 'Show subtitle': false, Subtitle: '', Icon: 'edit', _attrs: JK.act_('tk-edit', { id: m.id }), _cls: '' }));
    if (m.body) items.push(C.ListItem({ Title: 'کپی متن', 'Show subtitle': false, Subtitle: '', Icon: 'copy', _attrs: JK.act_('tk-copy', { id: m.id }), _cls: '' }));
    const picker = C.ReactionPicker({ r: r[0], r1: r[1], r2: r[2], r3: r[3], r4: r[4], _attrs: 'data-mid="' + m.id + '" data-cur="' + JK.esc(m.reaction || '') + '"', _cls: '' });
    if (!T.reactions.length) { /* a server that offers no reactions draws no picker */ }
    JK.after((root) => {
      const pk = root.querySelector('.c-ReactionPicker'); if (!pk) return;
      const kids = Array.from(pk.children); if (kids.length < 2) return;
      const on = kids[0].className, off = kids[1].className;
      kids.forEach((k, i) => { const e = r[i]; k.className = e && e === m.reaction ? on : off; k.setAttribute('role', 'button'); k.setAttribute('tabindex', '0'); k.setAttribute('aria-label', e || ''); k.setAttribute('data-emoji', e || ''); });
    });
    JK.sheet.open(C.SheetHeader({ Title: mine ? 'پیام تو' : 'پیام پشتیبانی', Subtitle: mine && m.editable ? 'تا پیش از پاسخ پشتیبانی می‌توانی ویرایشش کنی.' : '', _cls: '' }) +
      (T.reactions.length ? picker : '') +
      (items.length ? '<div class="jk-list">' + items.join(C.Divider({ _cls: '' })) + '</div>' : '') +
      JK.btn('بستن', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  document.addEventListener('click', (ev) => {
    const k = ev.target.closest && ev.target.closest('.c-ReactionPicker [data-emoji]'); if (!k) return;
    const pk = k.closest('.c-ReactionPicker'); const id = +pk.getAttribute('data-mid'); const emoji = k.getAttribute('data-emoji'); const cur = pk.getAttribute('data-cur');
    if (!emoji) return; ev.preventDefault();
    const next = emoji === cur ? '' : emoji;
    JK.api('ticketReact', { message: id, emoji: next }).then(d => {
      const m = msgOf(id); if (m) m.reaction = d.reaction || null;
      JK.sheet.close(); redrawThread();
    }, JK.fail);
  });
  JK.on('tk-copy', (el) => { const m = msgOf(el.getAttribute('data-id')); JK.sheet.close(); if (m) JK.copy(m.body, 'متن کپی شد'); });
  JK.on('tk-edit', (el) => {
    const m = msgOf(el.getAttribute('data-id')); if (!m) return;
    JK.after((root) => { wireInputs(root); const ta = root.querySelector('#ed-body'); if (ta) { ta.focus(); ta.setSelectionRange(ta.value.length, ta.value.length); } });
    JK.sheet.update(C.SheetHeader({ Title: 'ویرایش پیام', Subtitle: 'تا پیش از پاسخ پشتیبانی می‌توانی اصلاحش کنی.', _cls: '' }) +
      C.TextArea({ State: 'Focused', _html: { Value: '<textarea class="jk-input" id="ed-body" aria-label="ویرایش پیام" data-fill>' + JK.esc(m.body) + '</textarea>' } }) +
      '<span class="jk-micro jk-center">بعد از ذخیره، پیام با برچسب «ویرایش شد» دیده می‌شود.</span>' +
      JK.btn('ذخیره تغییرات', { act: 'tk-edit-save', data: { id: m.id } }) + JK.btn('انصراف', { act: 'sheet-close' }, { type: 'Secondary' }));
  });
  JK.on('tk-edit-save', (el) => {
    const id = +el.getAttribute('data-id'); const ta = document.getElementById('ed-body'); const v = ta ? ta.value.trim() : '';
    const m = msgOf(id); if (!m) return;
    if (!v && !m.att) return JK.fail({ error: 'متن پیام خالی است.' });
    const done = JK.busy(el);
    return JK.api('ticketEdit', { message: id, body: v }).then(d => {
      if (d.message) Object.assign(m, d.message);
      JK.sheet.close(); redrawThread();
    }, (e) => { done(); JK.fail(e); });
  });

  /* ── an attachment (support-06, 17) ──────────────────────────────────────────────────────── */
  JK.route('ticket-file', (p) => {
    const m = msgOf(p.mid); const a = m && m.att;
    if (!a) return ui.page(threadHeader(p.id, 'پیوست پیام'), C.StateCard({ Tone: 'Surface', Art: 'search', Title: 'این پیوست پیدا نشد', Body: 'به گفت‌وگو برگرد و دوباره باز کن.', _cls: '' }), ui.actions(JK.btn('بازگشت به گفت‌وگو', { act: 'tk-back' })));
    const box = a.image
      ? '<img src="' + JK.esc(a.url) + '" alt="' + JK.esc(a.name) + '" style="width:100%;border-radius:var(--jk-radius-xl);display:block">'
      : C.IconBox({ Tone: 'Lavender', Size: 'lg', Icon: 'paperclip' });
    return ui.page(ui.header('پیوست پیام', a.name + (a.size ? fmt.sep + kb(a.size) : ''), 'Plain'),
      '<div class="jk-art jk-pad">' + box + '</div>',
      ui.actions(JK.btn('دریافت فایل', { act: 'tk-download', data: { url: a.url } }), JK.btn('بازگشت به گفت‌وگو', { act: 'tk-back' }, { type: 'Secondary' })));
  });
  JK.on('tk-download', (el) => JK.openLink(el.getAttribute('data-url')));
  JK.on('tk-back', () => JK.back());

  /* ── a new ticket (support-02, 10, 11, 12) ───────────────────────────────────────────────── */
  const CATS = ['اتصال', 'پرداخت', 'تمدید', 'سؤال دیگر'];
  const DRAFT_KEY = 'jk-ticket-draft';
  let NT = { body: '', cat: 'سؤال دیگر', file: null, emoji: false, reason: null };
  const loadDraft = () => { try { const d = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || 'null'); NT.body = d ? d.body || '' : ''; NT.cat = d && CATS.includes(d.cat) ? d.cat : 'سؤال دیگر'; } catch (e) { /* no storage: keep what is in memory */ } };
  const saveDraft = () => { try { if (NT.body.trim() || NT.cat !== 'سؤال دیگر') sessionStorage.setItem(DRAFT_KEY, JSON.stringify({ body: NT.body, cat: NT.cat })); else sessionStorage.removeItem(DRAFT_KEY); } catch (e) { /* no storage */ } };
  const clearDraft = () => { NT = { body: '', cat: 'سؤال دیگر', file: null, emoji: false, reason: null }; try { sessionStorage.removeItem(DRAFT_KEY); } catch (e) { /* no storage */ } };
  const hasDraft = () => !!(NT.body.trim() || NT.file);

  function newForm() {
    if (NT.reason) {
      return C.SheetHeader({ Title: 'تیکت جدید', Subtitle: 'هر چه دقیق‌تر بنویسی، زودتر حل می‌شود.', _cls: '' }) +
        C.Note({ Tone: 'Cream', Title: 'فعلاً تیکت جدید پذیرفته نمی‌شود', Body: fmt.text(NT.reason), _cls: '' }) + JK.btn('بازگشت به تیکت‌ها', { act: 'tk-back' }, { type: 'Secondary' });
    }
    const empty = !NT.body.trim() && !NT.file;
    return C.SheetHeader({ Title: 'تیکت جدید', Subtitle: 'هر چه دقیق‌تر بنویسی، زودتر حل می‌شود.', _cls: '' }) +
      '<div id="nt-cats" class="jk-contents"' + (NT.emoji ? ' hidden' : '') + '><span class="jk-label">درباره‌ی چیست؟</span><div class="jk-filters" role="group" aria-label="موضوع">' + CATS.map(c =>
        C.FilterChip({ State: NT.cat === c ? 'On' : 'Off', Label: c, _tag: 'button', _attrs: JK.act_('nt-cat', { c: c }).replace(' role="button"', '') + ' aria-pressed="' + (NT.cat === c) + '"' })).join('') + '</div></div>' +
      C.TextArea({ State: NT.body.trim() ? 'Focused' : 'Default', _html: { Value: '<textarea class="jk-input" id="nt-body" aria-label="متن تیکت" placeholder="پیام خود را بنویسید…" data-fill>' + JK.esc(NT.body) + '</textarea>' } }) +
      '<div id="nt-emo" class="jk-contents"' + (NT.emoji ? '' : ' hidden') + '>' + C.EmojiPanel({ _cls: '' }) + '</div>' +
      '<div id="nt-file-row" class="jk-contents">' + (NT.file ? C.AttachmentChosen({ Trailing: 'Remove', Title: NT.file.name, Sub: kb(NT.file.size), _attrs: JK.act_('nt-unfile'), _cls: '' }) : '') + '</div>' +
      '<div id="nt-tip" class="jk-contents"' + (empty && !NT.emoji ? '' : ' hidden') + '>' + C.Note({ Tone: 'Mint', Title: 'کمک کن سریع‌تر بررسی کنیم', Body: 'نام سرویس و تصویر خطا را بفرست؛ رمز یا اطلاعات محرمانه لازم نیست.', _cls: '' }) + '</div>' +
      '<div class="jk-row" id="nt-actions">' + JK.btn('ارسال تیکت', { act: 'nt-send' }, { disabled: empty, cls: 'jk-grow' }) +
        C.IconBox({ Tone: 'Lavender', Size: 'md', Icon: 'paperclip', _attrs: JK.act_('nt-attach') + ' aria-label="پیوست"' }) +
        C.IconBox({ Tone: 'Lavender', Size: 'md', Icon: 'smile', _attrs: JK.act_('nt-emoji') + ' aria-label="ایموجی"' }) + '</div>' +
      '<span class="jk-micro jk-center" id="nt-hint"' + (empty || NT.emoji ? ' hidden' : '') + '>رمز یا اطلاعات محرمانه نفرست.</span>' +
      '<input type="file" id="nt-file" hidden accept="image/*,.pdf,.zip,.txt">';
  }
  /** support-02 … 11 as a page: the canvas with the sheet at the bottom, exactly as design frames it. */
  JK.route('ticket-new', () => {
    loadDraft(); JK.after(() => wireInputs(document));
    // design frame «Sheet»: the shared sheet class, laid out in the page instead of over it (no slide-in).
    return '<div class="jk-page"><div class="jk-top"></div><div class="jk-sheet" id="nt-sheet" style="transform:none;transition:none;max-height:none">' + newForm() + '</div></div>';
  });
  /** Keep what is on screen in step with the draft without re-rendering the box the customer is typing in. */
  function syncNew(rebuildFile) {
    const q = (id) => document.getElementById(id); if (!q('nt-sheet')) return;
    const empty = !NT.body.trim() && !NT.file;
    if (q('nt-tip')) q('nt-tip').hidden = !(empty && !NT.emoji);
    if (q('nt-hint')) q('nt-hint').hidden = empty || NT.emoji;
    if (q('nt-cats')) q('nt-cats').hidden = NT.emoji;
    if (q('nt-emo')) q('nt-emo').hidden = !NT.emoji;
    const b = q('nt-actions') && q('nt-actions').querySelector('.c-Button');
    if (b) { b.outerHTML = JK.btn('ارسال تیکت', { act: 'nt-send' }, { disabled: empty, cls: 'jk-grow' }); }
    if (rebuildFile && q('nt-file-row')) { q('nt-file-row').innerHTML = NT.file ? C.AttachmentChosen({ Trailing: 'Remove', Title: NT.file.name, Sub: kb(NT.file.size), _attrs: JK.act_('nt-unfile'), _cls: '' }) : ''; JK.decorate(q('nt-sheet')); wireInputs(q('nt-sheet')); }
  }
  JK.on('nt-cat', (el) => { NT.cat = el.getAttribute('data-c'); saveDraft(); redrawNew(); });
  function redrawNew() { const s = document.getElementById('nt-sheet'); if (!s) return; const ta = document.getElementById('nt-body'); if (ta) NT.body = ta.value; s.innerHTML = newForm(); JK.decorate(s); wireInputs(s); }
  JK.on('nt-emoji', () => { NT.emoji = !NT.emoji; syncNew(); });
  JK.on('nt-attach', () => { const f = document.getElementById('nt-file'); if (f) f.click(); });
  JK.on('nt-unfile', () => { NT.file = null; syncNew(true); });
  JK.on('nt-send', (el) => {
    if (el.getAttribute('aria-disabled') === 'true' || NT.sending) return;
    const text = NT.body.trim(); if (!text && !NT.file) return;
    NT.sending = true; const done = JK.busy(el);
    const fd = new FormData(); fd.append('body', text ? '[' + NT.cat + ']\n' + text : ''); if (NT.file) fd.append('file', NT.file);
    return JK.api('ticketCreate', fd).then(d => { clearDraft(); cacheOnce = false; JK.replace('ticket', { id: d.id }); },
      (e) => { NT.sending = false; done(); if (e && e.code === 'tickets_off') { NT.reason = e.error; redrawNew(); } else JK.fail(e); });
  });
  /** The sheet's «×»: with something written, ask before throwing it away (support-12). */
  document.addEventListener('click', (ev) => {
    const close = ev.target.closest && ev.target.closest('#nt-sheet .c-SheetHeader [data-l="Close"]'); if (!close) return;
    ev.stopPropagation(); ev.preventDefault();
    if (!hasDraft()) { JK.back(); return; }
    JK.sheet.open(C.SheetHeader({ Align: 'Start', Title: 'پیامت را نگه داریم؟', Subtitle: 'هنوز ارسال نشده. با ادامه‌ی نوشتن، متن و فایل انتخاب‌شده حفظ می‌شود.', _cls: '' }) +
      JK.btn('ادامه‌ی نوشتن', { act: 'sheet-close' }) + JK.btn('خروج و حذف پیش‌نویس', { act: 'nt-discard' }, { type: 'DangerText' }));
  }, true);
  JK.on('nt-discard', () => { clearDraft(); JK.sheet.close(); JK.back(); });

  (JK.test = JK.test || {});   // fixture hooks (app_diff)
  JK.test.support = { liveStart, liveStop, LIVE, state: () => T, tickNow: () => tick(LIVE.gen, T.id) };
})();
