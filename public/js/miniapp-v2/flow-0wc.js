/* Shared parts of the wallet flows (JK.wc): real inputs placed inside the Field and
 * AmountInput components, preset chips, segmented choices, the art block, a page redraw that keeps
 * the scroll, and the Persian formatting both flows need.
 *
 * Everything here is called while a screen renders, never while the file loads, so the load order
 * of the flow files does not matter.
 * One-off inline sizes below (chip height 40, chip gap 6, art size, the amount input's measured
 * width) are values the design frames carry and no jk-* frame class provides. */
(function () {
  'use strict';
  const JK = window.JK, C = JK.C, fmt = JK.fmt, esc = JK.esc;
  const wc = JK.wc = JK.wc || {};

  wc.esc = esc;
  wc.toman = (v) => fmt.toman(v);
  /** A server sentence: Latin digits (and the commas inside numbers) become Persian. JK.fmt.text when the runtime has it. */
  wc.text = (s) => fmt.text ? fmt.text(s) : String(s == null ? '' : s).replace(/(\d),(?=\d)/g, '$1٬').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
  wc.sep = fmt.sep || ' \u200F·\u200F ';
  /** A coin amount as the server states it («0.000123»), in Persian digits. */
  wc.coin = (v) => String(v == null ? '' : v).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]).replace('.', '٫');
  /** What the customer typed as a decimal: Persian/Arabic digits, «٫» or «,» as the point. */
  wc.dec = (s) => String(s == null ? '' : s).replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
    .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[٫،,]/g, '.').replace(/[^\d.]/g, '');
  /** «۱۲:۰۵» from a Date. */
  wc.clock = (d) => fmt.id(String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'));
  /** The first sentence of a refusal, however the server worded it (Laravel validation included). */
  wc.errText = (e, fallback) => {
    if (e && e.error) return wc.text(e.error);
    if (e && e.errors) { const k = Object.keys(e.errors)[0]; if (k && e.errors[k][0]) return wc.text(e.errors[k][0]); }
    return fallback || 'خطایی رخ داد؛ دوباره تلاش کن.';
  };
  wc.app = () => document.getElementById('app');
  /** Redraw the open page in place; the scroll stays. */
  wc.mount = (html) => {
    const app = wc.app(), y = window.scrollY;
    app.classList && app.classList.add('jk-still');
    app.innerHTML = html; JK.decorate(app);
    JK._after.splice(0).forEach((fn) => { try { fn(app); } catch (e) { console.error(e); } });
    window.scrollTo(0, y);
  };
  /** The picture at the top of a status page, at the size the frame draws it. */
  wc.art = (name, size) => '<div class="jk-art">' + JK.ui.art(name, size) + '</div>';
  /** Title + body of a status page. */
  wc.status = (title, body) => '<span class="t-title jk-center">' + esc(title) + '</span>' + (body ? '<span class="t-body jk-muted jk-center">' + esc(body) + '</span>' : '');
  /** A red line under an input (the design frames draw it in --red, 14/22). */
  wc.errLine = (id, msg) => '<span class="t-text jk-center" id="e-' + id + '" style="color:var(--jk-red)"' + (msg ? '' : ' hidden') + '>' + esc(msg || '') + '</span>';
  wc.setErrLine = (id, msg) => { const el = document.getElementById('e-' + id); if (el) { el.textContent = msg || ''; el.hidden = !msg; } };

  /* ── Field with a real input ───────────────────────────────────── */
  const fields = wc.fields = {};
  const fieldMarkup = (id) => {
    const o = fields[id];
    const state = o.error ? 'Error' : o.focused ? 'Focused' : o.value ? 'Filled' : 'Default';
    const input = '<input class="jk-input" data-fid="' + id + '" id="f-' + id + '"' + (o.mode ? ' inputmode="' + o.mode + '"' : '') +
      ' autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="' + esc(o.label) + '" placeholder="' + esc(o.ph || '') + '"' +
      (o.ltr ? ' dir="ltr"' : '') + ' value="' + esc(o.value || '') + '">';
    return C.Field({ State: state, Label: o.label, Hint: o.error || o.hint || '', 'Show hint': !!(o.error || o.hint), _html: { Value: input }, _attrs: 'data-field="' + id + '"', _cls: '' });
  };
  /** o: {label, value, hint, ph, mode, ltr, format(raw)→text, onInput(value)} */
  wc.field = (id, o) => { fields[id] = Object.assign({ value: '', error: '', focused: false }, o); return fieldMarkup(id); };
  wc.val = (id) => { const el = document.getElementById('f-' + id); return el ? el.value.trim() : (fields[id] ? fields[id].value : ''); };
  /** Change a field's state (error text, focus) without losing the input element, its value or its caret. */
  let patching = false;
  wc.patchField = (id, patch) => {
    if (patching) return; patching = true;
    try { patchNow(id, patch); } finally { patching = false; }
  };
  const patchNow = (id, patch) => {
    const o = fields[id], host = document.querySelector('[data-field="' + id + '"]'); if (!o || !host) return;
    const old = host.querySelector('input'); const had = document.activeElement === old;
    const a = old.selectionStart, b = old.selectionEnd; o.value = old.value; Object.assign(o, patch);
    const tmp = document.createElement('div'); tmp.innerHTML = fieldMarkup(id);
    const neu = tmp.firstElementChild; neu.querySelector('input').replaceWith(old); host.replaceWith(neu);
    if (had) { old.focus(); try { old.setSelectionRange(a, b); } catch (e) { /* not a text input */ } }
  };
  wc.fieldError = (id, msg) => { const o = fields[id]; if (o && o.error !== (msg || '')) wc.patchField(id, { error: msg || '' }); };
  document.addEventListener('focusin', (ev) => { const id = ev.target.getAttribute && ev.target.getAttribute('data-fid'); if (id && fields[id] && !fields[id].focused) wc.patchField(id, { focused: true }); });
  document.addEventListener('focusout', (ev) => { const id = ev.target.getAttribute && ev.target.getAttribute('data-fid'); if (id && fields[id] && fields[id].focused) wc.patchField(id, { focused: false }); });
  document.addEventListener('input', (ev) => {
    const t = ev.target, id = t.getAttribute && t.getAttribute('data-fid');
    if (id && fields[id]) { const o = fields[id]; if (o.format) { const f = o.format(t.value); if (f !== t.value) t.value = f; } o.value = t.value; o.onInput && o.onInput(t.value); }
    const aid = t.getAttribute && t.getAttribute('data-aid');
    if (aid && amounts[aid]) { const o = amounts[aid]; if (o.format) { const f = o.format(t.value); if (f !== t.value) t.value = f; } wc.fit(t); o.onInput && o.onInput(t.value); }
  });

  /* ── the big amount input ──────────────────────────────────────── */
  const amounts = wc.amounts = {};
  /** o: {label, unit, value, mode, format, onInput}. The input is as wide as its text (measured), as in design. */
  wc.amountInput = (id, o) => {
    amounts[id] = o;
    JK.after(() => { const el = document.getElementById('a-' + id); if (el) wc.fit(el); });
    return '<input class="jk-input" data-aid="' + id + '" id="a-' + id + '" inputmode="' + (o.mode || 'numeric') + '" autocomplete="off" aria-label="' + esc(o.label || o.unit || 'مبلغ') +
      '" placeholder="۰" value="' + esc(o.value || '') + '">';
  };
  wc.amount = (id, o) => C.AmountInput({ Label: o.label || '', 'Show label': !!o.label, Unit: o.unit || 'تومان', _html: { Value: wc.amountInput(id, o) }, _cls: '' });
  /** A coin amount typed with Persian digits: «۱۰٫۵». Read back with wc.dec. */
  wc.faDec = (raw) => wc.coin(wc.dec(raw));
  wc.aval = (id) => { const el = document.getElementById('a-' + id); return el ? el.value.trim() : ''; };
  wc.aset = (id, text) => { const el = document.getElementById('a-' + id); if (el) { el.value = text; wc.fit(el); } };
  let ctx = null;
  /**
   * As wide as its text. A hidden twin of the text stands beside the input and is measured by the browser itself: a
   * canvas guesses while the heavy cut of the typeface is still on its way (and Safari's canvas after it came), and
   * the first digit was cut off. When the cut arrives the twin changes size, and the input follows it.
   */
  wc.fit = (el) => {
    const text = el.value || el.placeholder || '', box = el.parentNode;
    if (box && box.appendChild && document.body) {
      let twin = el._twin;
      if (!twin || twin.parentNode !== box) {
        twin = el._twin = document.createElement('span'); twin.setAttribute('aria-hidden', 'true');
        twin.style.cssText = 'position:absolute;visibility:hidden;pointer-events:none;white-space:pre;width:max-content;left:0;top:0';
        box.appendChild(twin);
        if (window.ResizeObserver) new window.ResizeObserver(() => { el.style.width = Math.ceil(twin.offsetWidth + 4) + 'px'; }).observe(twin);
      }
      const cs = getComputedStyle(el); twin.style.font = cs.font || (cs.fontWeight + ' ' + cs.fontSize + '/1 ' + cs.fontFamily); twin.style.letterSpacing = cs.letterSpacing;
      twin.textContent = text; el.style.width = Math.ceil(twin.offsetWidth + 4) + 'px';
      return;
    }
    ctx = ctx || document.createElement('canvas').getContext('2d');
    const cs = getComputedStyle(el); ctx.font = cs.font || (cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily);
    el.style.width = Math.ceil(ctx.measureText(text).width + 4) + 'px';
  };
  /** Every big amount on a page or a sheet, whoever drew its input: as wide as its text, so the unit stays beside it. */
  wc.fitAll = (root) => (root || document).querySelectorAll('.c-AmountInput .jk-input').forEach(wc.fit);
  document.addEventListener('input', (ev) => { if (ev.target.matches && ev.target.matches('.c-AmountInput .jk-input')) wc.fit(ev.target); });
  // The first amount of a visit is measured before the heavy cut of the typeface has arrived, and its first digit was
  // cut off when the wider one came in: measure again whenever a cut arrives.
  if (document.fonts && document.fonts.addEventListener) document.fonts.addEventListener('loadingdone', () => wc.fitAll());
  /** Grouped Persian digits as the customer types: «200000» → «۲۰۰٬۰۰۰». */
  wc.groupDigits = (raw) => { const n = fmt.num(raw); return n ? fmt.n(n) : ''; };

  /* ── chips and segments ────────────────────────────────────────── */
  /** list: [[value, label]]; each chip runs `act` with data-v. */
  wc.chips = (list, selected, act) => '<div class="jk-split" style="gap:6px">' + list.map(([v, l]) =>
    C.Chip({ State: String(v) === String(selected) ? 'On' : 'Off', Label: l, _attrs: JK.act_(act, { v }, 'style="height:40px"'), _cls: '' })).join('') + '</div>';
  let segClasses = null;
  const segLook = () => {
    if (segClasses) return segClasses;
    const m = [...C.Segmented({ Count: '2', _cls: '' }).matchAll(/<div class="([^"]*)" data-l="Segment"><span class="([^"]*)"/g)];
    segClasses = { on: [m[0][1], m[0][2]], off: [m[1][1], m[1][2]] };
    return segClasses;
  };
  /** A segmented choice. labels: [text]; selected: index. Each segment runs `seg` with data-g and data-v. */
  wc.seg = (group, labels, selected) => {
    const n = Math.min(4, Math.max(2, labels.length)), p = { Count: String(n), _cls: '' };
    labels.slice(0, 4).forEach((l, i) => { p[i ? 'Label' + (i + 1) : 'Label'] = l; });
    const look = segLook(); let i = -1;
    return C.Segmented(p).replace(/<div class="[^"]*" data-l="Segment"><span class="[^"]*"/g, () => {
      i++; const c = i === selected ? look.on : look.off;
      return '<div class="' + c[0] + '" data-l="Segment" data-act="seg" data-state="' + (i === selected ? 'On' : 'Off') + '" data-g="' + group + '" data-v="' + i + '" role="button" tabindex="0"><span class="' + c[1] + '"';
    });
  };
  wc.onSeg = {};
  JK.on('seg', (el) => { const f = wc.onSeg[el.getAttribute('data-g')]; if (f) f(+el.getAttribute('data-v')); });
  wc.chipHandlers = {};
  /** Run the handler registered under the chip's act name. */
  wc.chipAct = (name, fn) => JK.on(name, (el) => fn(el.getAttribute('data-v'), el));

  /* ── small shared actions ──────────────────────────────────────── */
  JK.on('wc-copy', (el) => JK.copy(el.getAttribute('data-text'), el.getAttribute('data-done') || 'کپی شد'));
  JK.on('wc-support', () => JK.go('support'));
  JK.on('wc-wallet', () => JK.root('wallet'));
  JK.on('wc-back', () => JK.back());
  /** A key/value card (the grey KeyValueRow stack). */
  wc.kv = (rows, cls) => !rows.filter(Boolean).length ? '' : '<div class="jk-card ' + (cls || 'jk-g8') + '">' + rows.filter(Boolean).map((r) => r === 'hr' ? C.Divider({ _cls: '' }) : C.KeyValueRow({ Label: r[0], Value: r[1], Tone: r[2] || 'Default', _cls: '' })).join('') + '</div>';
  /** A button that is already doing its request. */
  wc.isBusy = (el) => { const b = el && el.closest && el.closest('.c-Button'); return !!(b && b.getAttribute('aria-busy') === 'true'); };
  (JK.wcWaiters || []).splice(0).forEach((fn) => fn());
})();
