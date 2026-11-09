/* Lighthouse Admin/Manager web dashboard — dependency-free, talks only to the real API.
   All text is inserted with textContent (no innerHTML of server data) to avoid XSS. */
'use strict';
// Release fingerprint from <script src="/app.js?v=…"> (set by tools/build_release.sh): new releases load new assets, never stale cached ones.
const ASSET_V = (() => { try { return new URL(document.currentScript.src).searchParams.get('v') || ''; } catch (_) { return ''; } })();
// Same-origin API. Uses /api/v1 (mod_rewrite) and falls back to /api/index.php/v1 if rewriting is unavailable.
let API = sessionStorage.getItem('lh_api') || '/api/v1';
async function detectApi() {
  for (const base of ['/api/v1', '/api/index.php/v1']) {
    try { const r = await fetch(base + '/health', { headers: { Accept: 'application/json' } }); const j = await r.json(); if (j && (j.ok === true || j.error?.code === 'not_installed')) { API = base; sessionStorage.setItem('lh_api', base); return j; } } catch (_) {}
  }
  return null;
}
// Clean URLs on the one domain: /login, /app, /admin/<page>, /manager/<page>, /labour/<page>, /platform all open this
// same app (the server serves index.html for them). They only pick the starting page; the role check below still decides.
(function pathAlias() {
  const m = location.pathname.replace(/\/+$/, '').match(/^\/(login|app|admin|manager|labour|platform)(?:\/([a-zA-Z]+))?$/);
  if (!m) return;
  const route = m[1] === 'platform' ? 'platform' : (m[2] || 'home');
  history.replaceState(null, '', '/' + (m[1] === 'login' ? '' : '#' + route));
})();
const S = { token: sessionStorage.getItem('lh_token'), ptoken: sessionStorage.getItem('lh_ptoken'), user: null, lang: localStorage.getItem('lh_lang') || 'hi', dict: {}, route: location.hash.slice(1) || 'home', timers: [] };

// ---------------------------------------------------------------- helpers
function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'onclickBusy') { let busy = false; el.addEventListener('click', async ev => { if (busy) return; busy = true; el.disabled = true; el.setAttribute('aria-busy', 'true'); try { await v(ev); } finally { busy = false; el.disabled = false; el.removeAttribute('aria-busy'); } }); }
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'class') el.className = v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of kids.flat()) if (c !== null && c !== undefined && c !== false) el.append(c instanceof Node ? c : document.createTextNode(String(c)));
  return el;
}
const t = (k, vars) => { let s = S.dict[k] ?? k; if (vars) for (const [a, b] of Object.entries(vars)) s = s.replace('{' + a + '}', b); return s; };
const inr = p => { const n = Math.round((p || 0) / 100); const neg = n < 0; const s = Math.abs(n).toString(); const last3 = s.slice(-3), rest = s.slice(0, -3); return (neg ? '-' : '') + '₹' + (rest ? rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' : '') + last3; };
const rupeesToPaise = v => Math.round(parseFloat(String(v).replace(/,/g, '')) * 100);
const idem = () => 'w' + crypto.getRandomValues(new Uint32Array(3)).join('');
const fmtTime = s => s ? new Date(s.replace(' ', 'T') + 'Z').toLocaleString(S.lang === 'hi' ? 'hi-IN' : 'en-IN', { timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit', day: 'numeric', month: 'short' }) : '—';
const todayIst = () => new Date(Date.now() + 5.5 * 3600e3).toISOString().slice(0, 10);
// v0.7.4: ONE reusable toast (no stacking over forms), announced politely to screen readers.
let toastEl = null, toastTimer = 0;
function toast(msg, kind = 'ok') {
  if (!toastEl || !toastEl.isConnected) { toastEl = h('div', { class: 'toast', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true' }); document.body.append(toastEl); }
  toastEl.textContent = String(msg); toastEl.dataset.kind = kind; toastEl.hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => { toastEl.hidden = true; }, 3200);
}
/**
 * v0.7.4: accessible confirmation popup (native <dialog>), Hindi/English. Cancel is focused first; Escape = cancel.
 * variant: info | warning | destructive | money. With `input` it asks for a text (reason) and resolves to it, else true;
 * cancel resolves to false (or null with input). Nothing happens until the explicit confirm button is pressed.
 */
let dlgSeq = 0;
function confirmDialog({ title, body, confirm, variant = 'warning', input = null }) {
  return new Promise(resolve => {
    const id = 'dlg' + (++dlgSeq);
    const inp = input ? h('input', { type: 'text', maxlength: String(input.max || 255), placeholder: input.placeholder || '' }) : null;
    const err = h('div', { class: 'err', hidden: true, role: 'alert' });
    const cancel = h('button', { type: 'button', class: 'btn-light', 'data-dialog': 'cancel' }, t('cancel'));
    const ok = h('button', { type: 'button', class: variant === 'destructive' ? 'btn-danger' : 'btn', 'data-dialog': 'confirm' }, confirm || t('save'));
    const dlg = h('dialog', { class: 'lv-dialog lv-' + variant, 'aria-labelledby': id + 't', 'aria-describedby': id + 'b' },
      h('h2', { id: id + 't' }, title), h('p', { id: id + 'b' }, body), inp ? field(input.label || '', inp) : null, err, h('div', { class: 'row dialog-actions' }, cancel, ok));
    let done = false;
    const finish = v => { if (done) return; done = true; try { dlg.close(); } catch (_) {} dlg.remove(); resolve(v); };
    cancel.addEventListener('click', () => finish(input ? null : false));
    dlg.addEventListener('cancel', ev => { ev.preventDefault(); finish(input ? null : false); }); // Escape key
    ok.addEventListener('click', () => {
      if (!inp) { finish(true); return; }
      const v = inp.value.trim();
      if (input.required && v.length < (input.min || 1)) { err.hidden = false; err.textContent = input.error || t('reasonPrompt'); inp.focus(); return; }
      finish(v);
    });
    document.body.append(dlg);
    if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', '');
    cancel.focus();
  });
}
const isAdmin = () => S.user?.role === 'ADMIN';
const can = c => isAdmin() || (S.user?.capabilities || []).includes(c);

async function api(path, { method = 'GET', body, key } = {}) {
  const headers = { 'Accept': 'application/json' };
  if (S.token) headers['Authorization'] = 'Bearer ' + S.token;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (method === 'POST') headers['Idempotency-Key'] = key || idem();
  let r;
  try { r = await fetch(API + path, { method, headers, body: body !== undefined ? JSON.stringify(body) : undefined }); }
  catch (_) { const e = new Error(S.lang === 'hi' ? 'सर्वर से संपर्क नहीं हो पाया। इंटरनेट जाँचें और फिर कोशिश करें।' : 'Could not reach the server. Check the internet and try again.'); e.code = 'offline'; throw e; }
  let j = {}; try { j = await r.json(); } catch (_) {}
  if (r.status >= 500 && !j.error) { const e = new Error((S.lang === 'hi' ? 'सर्वर में दिक्कत है' : 'Server problem') + ' (HTTP ' + r.status + ')'); e.code = 'server_error'; throw e; }
  if (r.status === 401 && path !== '/auth/login' && path !== '/auth/secret/change') { logout(); throw new Error(t('login')); }
  if (r.status === 403 && j.error?.code === 'secret_change_required' && S.user) { S.user.must_change_secret = true; setTimeout(render, 0); }
  if (!r.ok || j.ok === false) { const e = new Error((S.lang === 'hi' ? j.error?.message_hi : j.error?.message_en) || ('HTTP ' + r.status)); e.code = j.error?.code; e.data = j.error; throw e; }
  return j.data;
}
async function loadLang(l) { S.lang = l; localStorage.setItem('lh_lang', l); document.documentElement.lang = l; S.dict = await (await fetch('/i18n/' + l + '.json' + (ASSET_V ? '?v=' + ASSET_V : ''))).json(); }
function logout() { if (S.token) fetch(API + '/auth/logout', { method: 'POST', headers: { Authorization: 'Bearer ' + S.token, 'Idempotency-Key': idem() } }).catch(() => {}); S.token = null; S.user = null; sessionStorage.removeItem('lh_token'); render(); }
function clearTimers() { S.timers.forEach(clearInterval); S.timers = []; }
const errBox = e => h('div', { class: 'err', role: 'alert' }, e.message);
const empty = () => h('p', { class: 'muted' }, t('noItems'));
function langSwitch() { return h('div', { class: 'lang' }, ...['hi', 'en'].map(l => h('button', { class: S.lang === l ? 'on' : '', onclick: async () => { await loadLang(l); render(); } }, l === 'hi' ? 'हिंदी' : 'English'))); }
let fieldSeq = 0;
/** Label is programmatically tied to its control (also when the control is nested, e.g. password + show button). */
function field(label, input) {
  const ctl = input && (input.matches?.('input,select,textarea') ? input : input.querySelector?.('input,select,textarea'));
  if (ctl && !ctl.id) ctl.id = 'f' + (++fieldSeq);
  return h('div', {}, h('label', ctl ? { for: ctl.id } : {}, label), input);
}

// ---------------------------------------------------------------- login (password — no OTP)
// ONE login for everybody on lightvala.com: mobile number (+ password/PIN) for firm users, e-mail for the SaaS operator.
// Firm, role and permissions come from the account; nobody chooses a role. The firm is asked only if the same
// mobile + password opens accounts in more than one firm (server answers 409 choose_firm with just those firms).
function loginView() {
  const plain = { autocapitalize: 'off', autocorrect: 'off', spellcheck: 'false' }; // phone keyboards must not change what is typed
  const id = h('input', { type: 'text', inputmode: 'tel', autocomplete: 'username', 'aria-label': t('phoneOrEmail'), ...plain });
  id.addEventListener('input', () => { id.inputMode = /[a-z@]/i.test(id.value) ? 'email' : 'tel'; });
  const pw = h('input', { type: 'password', autocomplete: 'current-password', 'aria-label': t('password'), ...plain });
  const eye = h('button', { type: 'button', class: 'show-pw', 'aria-pressed': 'false', onclick: () => {
    const show = pw.type === 'password'; pw.type = show ? 'text' : 'password';
    eye.textContent = t(show ? 'hidePassword' : 'showPassword'); eye.setAttribute('aria-pressed', String(show)); pw.focus();
  } }, t('showPassword'));
  const msg = h('div', { 'aria-live': 'polite' }), chooser = h('div');
  let busy = false; // v0.7.0: one login request at a time (a double click/Enter must not count two failed attempts)
  const go = async (firm) => {
    if (busy) return;
    msg.replaceChildren();
    const ident = id.value.trim();
    // Hindi-keyboard PIN digits (१२३४५६) are the same PIN; passwords with letters are sent exactly as typed.
    if (/^[0-9\u0966-\u096F]+$/.test(pw.value)) pw.value = pw.value.replace(/[\u0966-\u096F]/g, c => String(c.charCodeAt(0) - 0x0966));
    if (!ident || !pw.value) { msg.append(errBox(new Error(t('loginMissing')))); return; }
    busy = true; loginBtn.disabled = true; loginBtn.textContent = t('checking');
    try {
      if (ident.includes('@')) {
        const d = await api('/platform/login', { method: 'POST', body: { email: ident, password: pw.value } });
        S.ptoken = d.token; sessionStorage.setItem('lh_ptoken', d.token); location.hash = 'platform'; S.route = 'platform'; render(); return;
      }
      const body = { phone: ident, secret: pw.value, client: 'web' };
      if (firm) body.firm = firm;
      const d = await api('/auth/login', { method: 'POST', body });
      S.token = d.token; S.user = d.user; sessionStorage.setItem('lh_token', d.token);
      if (d.user.role === 'ADMIN' && d.db_upgrade?.pending) setTimeout(() => toast(S.lang === 'hi' ? 'Database अपडेट लंबित है; सुरक्षित Cron Upgrade की स्थिति Admin → Settings में देखें।' : 'Database upgrade is pending; check Admin → Settings for the secure scheduled upgrade.'), 0);
      if (d.user.lang && d.user.lang !== S.lang) await loadLang(d.user.lang);
      location.hash = 'home'; S.route = 'home'; render();
    } catch (e) {
      if (e.code === 'choose_firm') {
        chooser.replaceChildren(h('p', { class: 'muted', style: 'margin-top:12px' }, e.message),
          ...(e.data?.firms || []).map(f => h('button', { class: 'btn-light choose-firm', style: 'width:100%;margin-top:8px', onclick: () => go(f.slug) }, (S.lang === 'hi' ? f.name_hi : f.name_en) || f.slug)));
        return;
      }
      msg.append(errBox(e));
    } finally {
      busy = false; loginBtn.disabled = false; loginBtn.textContent = t('verify');
    }
  };
  pw.addEventListener('keydown', ev => { if (ev.key === 'Enter') go(); });
  const loginBtn = h('button', { class: 'btn', id: 'loginBtn', style: 'width:100%;margin-top:14px', onclick: () => go() }, t('verify'));
  return h('div', { class: 'login' },
    h('div', { class: 'row' }, h('div', { class: 'mark' }, 'L'), h('h1', {}, t('appName')), h('div', { class: 'right' }, langSwitch())),
    h('div', { class: 'card', style: 'margin-top:18px' }, field(t('phoneOrEmail'), id), field(t('passwordOrPin'), h('div', { class: 'pw-row' }, pw, eye)),
      loginBtn, chooser, msg));
}
function changeSecretView() {
  const plain = { autocapitalize: 'off', autocorrect: 'off', spellcheck: 'false' };
  const cur = h('input', { type: 'password', autocomplete: 'current-password', ...plain }), n1 = h('input', { type: 'password', autocomplete: 'new-password', ...plain }), n2 = h('input', { type: 'password', autocomplete: 'new-password', ...plain });
  const msg = h('div');
  return h('div', { class: 'login' }, h('h1', {}, t('changePassword')), h('div', { class: 'card', style: 'margin-top:18px' },
    h('p', { class: 'muted' }, t('mustChange')), field(t('currentPassword'), cur), field(t('newPassword'), n1), field(t('repeatPassword'), n2),
    h('button', { class: 'btn', style: 'width:100%;margin-top:14px', onclick: async () => {
      msg.replaceChildren();
      if (n1.value !== n2.value) { msg.append(errBox(new Error(t('mismatch')))); return; }
      try { await api('/auth/secret/change', { method: 'POST', body: { current: cur.value, new: n1.value } }); S.user = null; toast(t('saved')); render(); } catch (e) { msg.append(errBox(e)); }
    } }, t('save')), h('button', { class: 'btn-light', style: 'width:100%;margin-top:8px', onclick: logout }, t('logout')), msg));
}

// ---------------------------------------------------------------- shell
const NAV = [
  ['home', '⌂', 'home', () => true], ['approvals', '✔', 'approvalQueue', () => true], ['labour', '👷', 'labourCenter', () => can('attendance.approve') || can('food.confirm') || can('work.verify')], ['attendance', '☑', 'attendance', () => can('attendance.approve')],
  ['map', '◎', 'map', () => can('map.view')], ['calendar', '▦', 'calendar', () => true], ['staff', '👥', 'staffAndLabour', () => true],
  ['payroll', '₹', 'payroll', () => isAdmin() || can('payroll.view')], ['cashbook', '📒', 'cashbook', () => isAdmin() || can('finance.post')],
  ['stock', '📦', 'stock', () => can('stock.handoff')], ['expenses', '🧾', 'expenses', () => can('expense.submit') || can('finance.post')],
  ['finance', '🏦', 'finance', () => isAdmin() || can('finance.post')], ['masters', '🗂', 'masters', () => isAdmin()],
  ['devices', '📱', 'devices', () => isAdmin()], ['audit', '🕘', 'auditLog', () => isAdmin()], ['settings', '⚙', 'settings', () => isAdmin()],
];
function shell(content, title, actions) {
  // Phones: the menu is a drawer (☰), never a horizontally scrolling strip. Desktop: fixed sidebar as before.
  const wrap = h('div', { class: 'shell' });
  const close = () => { wrap.classList.remove('menu-open'); menuBtn.setAttribute('aria-expanded', 'false'); };
  const menuBtn = h('button', { type: 'button', class: 'menu-btn', 'aria-label': t('menu'), 'aria-expanded': 'false', 'aria-controls': 'side-nav', onclick: () => { const o = wrap.classList.toggle('menu-open'); menuBtn.setAttribute('aria-expanded', String(o)); } }, '☰ ' + t('menu'));
  wrap.addEventListener('keydown', ev => { if (ev.key === 'Escape') close(); });
  wrap.append(
    h('aside', { class: 'side', id: 'side-nav' }, h('div', { class: 'brand' }, h('div', { class: 'mark' }, 'L'), S.user?.firm?.[S.lang === 'hi' ? 'name_hi' : 'name_en'] || 'Lighthouse'),
      h('nav', { class: 'nav', 'aria-label': 'main' }, ...curNav().filter(n => n[3]()).map(([r, ic, k]) => h('a', { href: '#' + r, class: S.route.split(':')[0] === r ? 'on' : '', onclick: close }, h('span', { 'aria-hidden': 'true' }, ic), t(k)))),
      h('div', { style: 'margin-top:18px;padding:0 8px' }, h('div', { class: 'muted', style: 'color:#bfe6dc' }, S.user?.name + ' · ' + S.user?.role), h('button', { class: 'btn-light btn-sm', style: 'margin-top:8px', onclick: logout }, t('logout')))),
    h('div', { class: 'backdrop', onclick: close, 'aria-hidden': 'true' }),
    h('main', { class: 'main' }, h('div', { class: 'top' }, h('div', { class: 'top-title' }, menuBtn, h('div', {}, h('h1', {}, title), h('div', { class: 'muted firm-name' }, (S.user?.firm?.[S.lang === 'hi' ? 'name_hi' : 'name_en'] || '') + (S.user ? ' · ' + S.user.name : '')))), h('div', { class: 'row' }, actions || null, langSwitch())), content));
  return wrap;
}

// ---------------------------------------------------------------- views
async function upgradeBanner() {
  if (!isAdmin()) return null;
  let n = []; try { n = (await api('/me/notifications')).notifications || []; } catch (_) { return null; }
  const recent = x => (Date.now() - new Date(String(x.created_at).replace(' ', 'T') + 'Z').getTime()) < 7 * 864e5;
  const alarm = n.filter(x => /^(BACKUP_FAILED|BACKUP_MISSING|RESTORE_TEST_FAILED|OFFSITE_FAILED)$/.test(x.kind) && !x.read_at && recent(x)).slice(0, 1)[0];
  if (alarm) return h('a', { class: 'warn upgrade-banner backup-alarm', href: '#settings', style: 'display:block;margin-bottom:12px;text-decoration:none;color:inherit' }, '⚠ ' + tt('alert_' + alarm.kind, alarm.kind) + ' · ' + fmtTime(alarm.created_at));
  const up = n.filter(x => /^SYSTEM_UPGRADE_/.test(x.kind) && recent(x)).slice(0, 1)[0];
  if (!up) return null;
  let p = {}; try { p = JSON.parse(up.payload_json || '{}'); } catch (_) {}
  const ok = up.kind === 'SYSTEM_UPGRADE_OK';
  return h('a', { class: (ok ? 'card' : 'warn') + ' upgrade-banner', href: '#settings', style: 'display:block;margin-bottom:12px;text-decoration:none;color:inherit' },
    (ok ? '✓ ' + t('upgradeOkNote') : '⚠ ' + t('upgradeFailedNote')) + ` · ${p.release || ''} · ${fmtTime(up.created_at)}`);
}
async function homeView() {
  const d = await api('/admin/overview');
  const banner = await upgradeBanner();
  const tiles = [
    [d.sites.length, t('whatIsHappening'), 'calendar'], [d.on_duty.workers + d.on_duty.drivers, t('onDutyNow'), 'staff', 'ON_DUTY'],
    [d.to_approve.suggestion_groups, t('combinedReport'), 'approvals'], [d.to_approve.attendance, t('attendancePending'), 'attendance'],
  ];
  if (d.to_approve.advance_requests !== undefined) tiles.push([d.to_approve.advance_requests, t('advRequests'), 'payroll'], [d.to_approve.expenses, t('expenses'), 'expenses'], [d.to_approve.device_changes, t('devicesPending'), 'devices']);
  const out = [banner, h('div', { class: 'card hero' }, h('div', { class: 'muted' }, d.date), h('div', { class: 'kpi' }, t('whatIsHappening')), h('div', { class: 'muted' }, `${d.sites.length} ${t('site')} · ${d.on_duty.workers} ${t('workers')} · ${d.on_duty.drivers} ${t('driver')}`))];
  const routeAllowed = route => curNav().some(n => n[0] === route && n[3]());
  out.push(h('div', { class: 'grid g4', style: 'margin-top:14px' }, ...tiles.map(([n, l, route, today]) => {
    const allowed = routeAllowed(route);
    return h(allowed ? 'a' : 'div', { class: 'card' + (allowed ? ' dashboard-link' : ''), href: allowed ? '#' + route : null,
      onclick: allowed && route === 'staff' ? () => { S.staffFilter = { q: '', status: 'ACTIVE', login: 'ALL', phone: 'ALL', today }; } : null },
      h('div', { class: 'kpi' }, String(n), h('small', {}, l)));
  })));
  out.push(h('nav', { class: 'row dashboard-actions', 'aria-label': t('quickActions') },
    ...[['calendar', 'calendar'], ['staff', 'staffAndLabour'], ['approvals', 'approvalQueue'], ['finance', 'finance'], ['cashbook', 'cashbook'], ['stock', 'stock']].filter(([r]) => routeAllowed(r))
      .map(([r, label]) => h('a', { class: 'btn-light', href: '#' + r }, t(label)))));
  if (d.money) out.push(h('h2', {}, t('cashbook')), h('div', { class: 'grid g4' }, ...[[d.money.cash_paise, t('cash')], [d.money.bank_paise, t('bank')], [d.money.upi_paise, t('upi')], [d.money.wages_payable_paise, t('wagesPayable')], [d.money.advances_outstanding_paise, t('advanceOutstanding')], [d.money.client_receivable_paise, t('receivable')], [d.money.vendor_payable_paise, t('payable')]].map(([v, l]) => h('div', { class: 'card' }, h('div', { class: 'kpi', style: 'font-size:22px' }, inr(v), h('small', {}, l))))));
  if (d.problems) {
    const p = [[d.to_approve.conflicts, t('conflicts')], [d.problems.material_discrepancies, t('discrepancy')], [d.problems.stale_gps, t('staleGps')], [d.problems.auto_off_duty_today, 'AUTO OFF']].filter(x => x[0] > 0);
    out.push(h('h2', {}, t('whereProblems')), p.length ? h('div', { class: 'grid g4' }, ...p.map(([n, l]) => h('div', { class: 'warn' }, h('b', {}, String(n)), ' ', l))) : empty());
  }
  out.push(h('h2', {}, t('todayWork')), d.sites.length ? h('div', { class: 'grid g2' }, ...d.sites.map(s => h('div', { class: 'card' },
    h('div', { class: 'row' }, h('b', {}, s.venue_hi), h('span', { class: 'pill p-purple right' }, s.status)),
    h('div', { class: 'muted' }, `${s.code} · ${s.event || ''} · ${s.client || ''}${s.vendor ? ' · ' + s.vendor : ''}`),
    h('div', { class: 'row', style: 'margin-top:8px' }, h('span', { class: 'pill p-grey' }, `${s.assigned} assigned`), h('span', { class: 'pill p-green' }, `${t('approved')} ${s.attendance.approved}`), h('span', { class: 'pill p-orange' }, `${t('pending')} ${s.attendance.pending}`), s.attendance.assisted ? h('span', { class: 'pill p-purple' }, `${t('proxyAttendance')} ${s.attendance.assisted}`) : null, h('span', { class: 'pill p-grey' }, `${t('photos')} ${s.photos_today}`)),
    foodLine(s.food)))) : empty());
  return shell(h('div', {}, ...out), isAdmin() ? t('adminDashboard') : t('managerDashboard'), isAdmin() ? addStaffBtn() : null);
}
function foodLine(f) {
  const meals = Object.entries(f?.by_meal || {});
  if (!meals.length) return null;
  return h('div', { class: 'muted', style: 'margin-top:6px' }, '🍱 ' + meals.map(([m, k]) => `${m}: ${t('materialIssued') === 'x' ? '' : ''}O ${k.ORDERED?.count ?? '-'} / R ${k.RECEIVED?.count ?? '-'} / C ${k.CONSUMED?.count ?? '-'}`).join(' · '), (f.warnings || []).length ? h('span', { class: 'pill p-orange', style: 'margin-left:6px' }, '!') : null);
}

async function approvalsView() {
  const d = await api('/approvals');
  const kindHi = { WORK_PROGRESS: t('installedQuantity'), WORK_COMPLETION: t('photoProof'), MATERIAL_RECEIPT: t('materialReceived'), FOOD: t('fuel') === 'x' ? '' : '🍱' };
  const cards = d.groups.map(g => {
    const qty = h('input', { type: 'number', min: '0', value: g.has_conflict ? '' : (g.majority_suggestion ?? ''), 'aria-label': t('quantity'), style: 'max-width:120px' });
    const reason = h('input', { placeholder: t('reason'), 'aria-label': t('reason') });
    const msg = h('div');
    const decide = async (decision) => {
      msg.replaceChildren();
      try {
        const body = { decision, version: g.version, reason: reason.value || undefined };
        if (decision === 'approve' && qty.value !== '') body.quantity = parseInt(qty.value, 10);
        await api('/approvals/' + g.id + '/decide', { method: 'POST', body });
        toast(t('saved')); render();
      } catch (e) { msg.append(errBox(e)); }
    };
    return h('div', { class: 'card' },
      h('div', { class: 'row' }, h('b', {}, `${g.venue_hi} · ${g.item_hi || g.task_title || kindHi[g.kind] || g.kind}`), h('span', { class: 'pill p-purple right' }, `${t('combinedReport')} · ${g.report_count} ${t('reports_n')}`)),
      h('div', { class: 'muted' }, `${g.site_code} · ${g.kind} · ${g.action}${g.meal ? ' · ' + g.meal + ' #' + g.batch_no : ''} · ${g.shift_kind || ''} ${g.business_date || ''}`),
      h('div', { class: 'dist' }, ...g.quantity_distribution.map((q, i) => h('span', { class: i === 0 ? 'maj' : '' }, `${q.quantity} × ${q.reports}`))),
      g.has_conflict ? h('div', { class: 'warn' }, `⚠ ${t('conflictFound')} — ${t('majority')} ${g.majority_suggestion}. ${t('notTruth')}`) : null,
      h('details', {}, h('summary', { class: 'muted' }, t('evidence') + ` (${g.reports.length}) · ${t('photos')} ${g.photo_count}`),
        h('table', {}, h('tbody', {}, ...g.reports.map(r => h('tr', {}, h('td', {}, r.worker_code || '—'), h('td', {}, r.transcript), h('td', { class: 'num' }, r.quantity ?? ''), h('td', {}, fmtTime(r.created_at))))))),
      h('div', { class: 'row', style: 'margin-top:10px' }, g.kind !== 'WORK_COMPLETION' ? field(t('quantity'), qty) : null, h('div', { style: 'flex:1;min-width:160px' }, field(t('reason'), reason))),
      h('div', { class: 'row', style: 'margin-top:10px' }, h('button', { class: 'btn', onclick: () => decide('approve') }, t('approve')), h('button', { class: 'btn-danger', onclick: () => decide('reject') }, t('reject'))), msg);
  });
  return shell(cards.length ? h('div', { class: 'grid g2' }, ...cards) : empty(), t('approvalQueue'));
}

async function attendanceView() {
  const d = await api('/attendance/pending');
  const rows = d.pending.map(a => {
    const frac = h('input', { type: 'number', step: '0.25', min: '0.25', max: '1', value: '1', style: 'max-width:90px', 'aria-label': t('fraction') });
    const msg = h('td');
    const go = async (decision) => {
      try {
        const b = { decision, version: a.version }; if (decision === 'approve' && (a.flags.length || frac.value !== '1')) b.payable_fraction = parseFloat(frac.value);
        if (decision === 'reject' || (b.payable_fraction !== undefined && b.payable_fraction < 1)) { // v0.7.5: the worker sees this reason
          const r = await confirmDialog({ title: decision === 'reject' ? t('reject') : t('fraction'), body: `${a.worker_name} · ${a.business_date} ${a.shift_kind}`, variant: decision === 'reject' ? 'destructive' : 'money', confirm: decision === 'reject' ? t('reject') : t('approve'), input: { label: t('reason'), required: true, min: 3, max: 255 } });
          if (r === null) return; b.reason = r;
        }
        await api('/attendance/' + a.id + '/decide', { method: 'POST', body: b }); toast(t('saved')); render();
      }
      catch (e) { msg.replaceChildren(errBox(e)); }
    };
    const loc = a.evidence.location_kind === 'assistant_device' ? (S.lang === 'hi' ? 'मैनेजर/ड्राइवर का फोन' : 'assistant device') : (a.evidence.distance_to_venue_m !== undefined ? `${a.evidence.distance_to_venue_m} m` : '—');
    return h('tr', {}, h('td', {}, h('b', {}, a.worker_name), h('div', { class: 'muted' }, a.worker_code)), h('td', {}, `${a.business_date} ${a.shift_kind}`), h('td', {}, a.segments.map(s => s.code).join(' → ')),
      h('td', {}, h('span', { class: 'pill p-grey' }, a.source), ' ', loc), h('td', {}, ...a.flags.map(f => h('span', { class: 'pill p-orange', style: 'margin:1px' }, f))),
      h('td', {}, frac), h('td', {}, h('div', { class: 'row' }, h('button', { class: 'btn btn-sm', onclick: () => go('approve') }, t('approve')), h('button', { class: 'btn-danger btn-sm', onclick: () => go('reject') }, t('reject')))), msg);
  });
  return shell(rows.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...['name', 'date', 'site', 'source', 'flags', 'fraction', ''].map(k => h('th', {}, k ? t(k) : '')))), h('tbody', {}, ...rows))) : empty(), t('attendancePending'));
}

/** Live duty map — self-contained (no external libraries or tiles). Positions are drawn to scale relative to known
 *  venues; each person also has an "open in maps" link (opens the phone's map app only when tapped). */
async function mapView() {
  const list = h('div', { class: 'grid g2', style: 'margin-top:14px' });
  const svgWrap = h('div', { id: 'map', role: 'img', 'aria-label': t('map') });
  const note = h('p', { class: 'muted' }, t('liveNote'));
  let venues = [];
  try { venues = (await api('/lookups')).venues.filter(v => v.lat != null); } catch (_) {}
  const draw = (people) => {
    const pts = [...venues.map(v => ({ lat: +v.lat, lng: +v.lng })), ...people.map(p => ({ lat: p.lat, lng: p.lng }))];
    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg'); svg.setAttribute('viewBox', '0 0 1000 420'); svg.setAttribute('width', '100%'); svg.setAttribute('height', '100%');
    const el = (tag, attrs, text) => { const e = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, v); if (text) e.textContent = text; svg.append(e); return e; };
    el('rect', { x: 0, y: 0, width: 1000, height: 420, fill: '#e7efee' });
    if (!pts.length) { el('text', { x: 500, y: 210, 'text-anchor': 'middle', fill: '#657789', 'font-size': 18 }, t('noItems')); svgWrap.replaceChildren(svg); return; }
    let minLat = Math.min(...pts.map(p => p.lat)), maxLat = Math.max(...pts.map(p => p.lat)), minLng = Math.min(...pts.map(p => p.lng)), maxLng = Math.max(...pts.map(p => p.lng));
    const padLat = Math.max(0.002, (maxLat - minLat) * 0.15), padLng = Math.max(0.002, (maxLng - minLng) * 0.15);
    minLat -= padLat; maxLat += padLat; minLng -= padLng; maxLng += padLng;
    const kx = Math.cos(((minLat + maxLat) / 2) * Math.PI / 180);
    const sx = 1000 / ((maxLng - minLng) * kx), sy = 420 / (maxLat - minLat), sc = Math.min(sx, sy);
    const X = lng => 500 + (lng - (minLng + maxLng) / 2) * kx * sc, Y = lat => 210 - (lat - (minLat + maxLat) / 2) * sc;
    const metres = 1000 / sc * 111320; // width of view in metres
    el('text', { x: 12, y: 405, fill: '#657789', 'font-size': 13 }, `≈ ${metres > 2000 ? (metres / 1000).toFixed(1) + ' km' : Math.round(metres) + ' m'} ↔`);
    for (const v of venues) { el('rect', { x: X(+v.lng) - 7, y: Y(+v.lat) - 7, width: 14, height: 14, rx: 3, fill: '#6657ad' }); el('text', { x: X(+v.lng) + 10, y: Y(+v.lat) + 5, fill: '#2f2a5a', 'font-size': 14, 'font-weight': 700 }, v.name_hi); }
    for (const p of people) {
      const c = p.location_state === 'LIVE' ? '#0f967d' : (p.location_state === 'MOCK_SUSPECTED' ? '#b4433a' : '#bb7526');
      el('circle', { cx: X(p.lng), cy: Y(p.lat), r: 9, fill: c, stroke: '#fff', 'stroke-width': 3 });
      el('text', { x: X(p.lng) + 12, y: Y(p.lat) - 8, fill: '#173244', 'font-size': 13 }, `${p.mode === 'DRIVER' ? '🚚 ' : ''}${p.name}`);
    }
    svgWrap.replaceChildren(svg);
  };
  const refresh = async () => {
    let d; try { d = await api('/duty/map'); } catch (e) { list.replaceChildren(errBox(e)); return; }
    note.textContent = t('liveNote') + ' · ' + t('refreshEvery', { s: d.poll_sec }) + ' · ' + fmtTime(d.generated_at);
    const stateCls = { LIVE: 'p-green', STALE: 'p-orange', NO_FIX: 'p-grey', MOCK_SUSPECTED: 'p-red' };
    draw(d.on_duty.filter(p => p.lat != null));
    list.replaceChildren(...d.on_duty.map(p => h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, p.name), h('span', { class: 'pill ' + (stateCls[p.location_state] || 'p-grey') + ' right' }, p.location_state === 'LIVE' ? t('onDuty') : (p.location_state === 'STALE' ? t('locationStale') : p.location_state))),
      h('div', { class: 'muted' }, `${p.mode === 'DRIVER' ? '🚚 ' + (p.vehicle || '') : (p.worker_code || '')} · ${p.venue_hi || '—'}`), h('div', { class: 'muted' }, `${t('lastSeen')}: ${fmtTime(p.last_seen_at)}${p.accuracy_m != null ? ' · ±' + p.accuracy_m + ' m' : ''}`),
      p.lat != null ? h('a', { href: `https://www.google.com/maps?q=${p.lat},${p.lng}`, target: '_blank', rel: 'noopener noreferrer' }, t('openInMaps')) : null,
      p.duty_id && isAdmin() ? h('button', { class: 'btn-light btn-sm', style: 'margin-top:6px', 'data-action': 'admin-end-duty', onclickBusy: async () => { // v0.7.5: phone lost / forgot Off Duty
        const r = await confirmDialog({ title: LL('इस व्यक्ति की ड्यूटी बंद करें?', 'End this person\'s duty?'), variant: 'destructive', confirm: LL('ड्यूटी बंद करें', 'End duty'),
          body: LL(`${p.name}: लोकेशन लेना बंद होगा और फोन को अगली बार बताया जाएगा। हाज़िरी/मजदूरी अपने आप नहीं बदलती।`, `${p.name}: location collection stops and the phone is told at its next upload. Attendance and wages are not changed.`), input: { label: t('reason'), required: true, min: 3 } });
        if (r === null) return;
        try { await api('/duty/' + p.duty_id + '/end', { method: 'POST', body: { reason: r } }); toast(t('saved')); refresh(); } catch (e) { toast(e.message, 'err'); }
      } }, LL('ड्यूटी बंद करें', 'End duty')) : null)),
      ...(d.off_duty || []).slice(0, 30).map(p => h('div', { class: 'card', style: 'opacity:.7' }, h('div', { class: 'row' }, h('span', {}, p.name), h('span', { class: 'pill p-grey right' }, t('offDuty'))))));
    clearTimers(); S.timers.push(setTimeout(refresh, Math.max(15, d.poll_sec || 20) * 1000));
  };
  setTimeout(refresh, 0);
  return shell(h('div', {}, svgWrap, note, list), t('map'));
}

async function calendarView() {
  const now = new Date(Date.now() + 5.5 * 3600e3);
  const ym = S.calMonth || now.toISOString().slice(0, 7);
  const [y, m] = ym.split('-').map(Number);
  const last = new Date(y, m, 0).getDate();
  const d = await api(`/calendar?from=${ym}-01&to=${ym}-${String(last).padStart(2, '0')}`);
  const first = (new Date(y, m - 1, 1).getDay() + 6) % 7;
  const cells = [];
  for (let i = 0; i < first; i++) cells.push(h('div', { style: 'background:transparent;border:0' }));
  for (let day = 1; day <= last; day++) {
    const ds = `${ym}-${String(day).padStart(2, '0')}`;
    const evs = d.sites.filter(s => s.start_date <= ds && s.end_date >= ds);
    cells.push(h('div', {}, h('div', { class: 'dn' }, String(day)), ...evs.slice(0, 3).map(s => h('span', { class: 'ev', title: `${s.title} · ${s.client || ''}` }, `${s.name_hi} (${s.workers_assigned})`)), evs.length > 3 ? h('span', { class: 'muted' }, `+${evs.length - 3}`) : null)); // empty days stay blank
  }
  const form = (isAdmin() || can('events.manage')) ? await eventForm() : null;
  const nav = (delta) => { const dt = new Date(y, m - 1 + delta, 1); S.calMonth = `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}`; render(); };
  return shell(h('div', {}, h('div', { class: 'card' }, h('div', { class: 'cal' }, ...['सो', 'मं', 'बु', 'गु', 'शु', 'श', 'र'].map(w => h('div', { style: 'min-height:auto;border:0;background:transparent;font-weight:800;text-align:center' }, w)), ...cells)), form), `${t('calendar')} · ${ym}`,
    h('div', { class: 'row' }, h('button', { class: 'btn-light btn-sm', onclick: () => nav(-1) }, '‹'), h('button', { class: 'btn-light btn-sm', onclick: () => nav(1) }, '›')));
}

/** New event + job site (+ venue on the fly) + assign workers to a shift. Multi-day events and many sites per day are allowed. */
async function eventForm() {
  const L = await api('/lookups');
  const ws = await api('/workers?category=ALL');
  const title = h('input'), d1 = h('input', { type: 'date', value: todayIst() }), d2 = h('input', { type: 'date', value: todayIst() });
  const client = h('select', {}, h('option', { value: '' }, '—'), ...L.parties.filter(p => p.kind === 'CLIENT').map(p => h('option', { value: p.id }, p.name)));
  const vendor = h('select', {}, h('option', { value: '' }, '—'), ...L.parties.filter(p => p.kind === 'VENDOR').map(p => h('option', { value: p.id }, p.name)));
  const venue = h('select', {}, ...L.venues.map(v => h('option', { value: v.id }, v.name_hi + ' / ' + v.name_en)), h('option', { value: '__new' }, '+ नई जगह'));
  const vHi = h('input', { placeholder: 'नाम (हिंदी)' }), vEn = h('input', { placeholder: 'Name (English)' }), vLat = h('input', { placeholder: 'lat' }), vLng = h('input', { placeholder: 'lng' });
  const newVenue = h('div', { class: 'grid g4', hidden: L.venues.length > 0 }, vHi, vEn, vLat, vLng);
  venue.addEventListener('change', () => { newVenue.hidden = venue.value !== '__new'; });
  if (!L.venues.length) venue.value = '__new';
  const shiftSel = h('select', {}, h('option', { value: 'DAY' }, t('day')), h('option', { value: 'NIGHT' }, t('night')));
  const picks = ws.workers.map(w => { const cb = h('input', { type: 'checkbox', value: w.id, style: 'width:auto;min-height:auto' }); return [cb, h('label', { style: 'display:inline-flex;gap:6px;margin:4px 12px 4px 0;color:var(--ink)' }, cb, `${w.name_hi} (${w.code})`)]; });
  const msg = h('div');
  const create = async () => {
    msg.replaceChildren();
    try {
      let venueId = venue.value;
      if (venueId === '__new') venueId = (await api('/venues', { method: 'POST', body: { name_hi: vHi.value, name_en: vEn.value || vHi.value, lat: vLat.value || undefined, lng: vLng.value || undefined } })).venue.id;
      const ev = (await api('/events', { method: 'POST', body: { title: title.value, start_date: d1.value, end_date: d2.value, client_party_id: client.value || undefined } })).event;
      const toUtc = (d, hm) => new Date(`${d}T${hm}:00+05:30`).toISOString();
      const site = (await api('/sites', { method: 'POST', body: { event_id: ev.id, venue_id: venueId, vendor_party_id: vendor.value || undefined, starts_at: toUtc(d1.value, '06:00'), ends_at: toUtc(d2.value, '23:59') } })).site;
      const chosen = picks.filter(([cb]) => cb.checked).map(([cb]) => cb.value);
      const warns = [];
      for (let d = new Date(d1.value); d <= new Date(d2.value); d.setDate(d.getDate() + 1)) {
        for (const w of chosen) { const r = await api('/assignments', { method: 'POST', body: { worker_id: w, event_site_id: site.id, business_date: d.toISOString().slice(0, 10), shift_kind: shiftSel.value } }); warns.push(...r.warnings); }
      }
      toast(t('saved') + (warns.some(x => x.type === 'MULTI_SITE_SAME_SHIFT') ? ' · ⚠ एक ही शिफ्ट में दूसरी साइट भी (मजदूरी एक ही)' : ''));
      render();
    } catch (e) { msg.append(errBox(e)); }
  };
  return h('div', { class: 'card', style: 'margin-top:16px' }, h('h2', { style: 'margin-top:0' }, S.lang === 'hi' ? 'नया इवेंट / साइट' : 'New event / site'),
    h('div', { class: 'grid g4' }, field(t('event'), title), field(t('from'), d1), field(t('to'), d2), field(S.lang === 'hi' ? 'ग्राहक' : 'Client', client), field(t('venue'), venue), field(S.lang === 'hi' ? 'वेंडर' : 'Vendor', vendor), field(t('shiftKind'), shiftSel)),
    newVenue, h('label', {}, t('workers')), h('div', {}, ...picks.map(p => p[1])),
    h('button', { class: 'btn', style: 'margin-top:12px', onclick: create }, t('save')), msg);
}

async function workersView() {
  const cat = S.workerCat || 'PERMANENT';
  const d = await api('/workers?category=' + cat);
  const tabs = h('div', { class: 'row' }, ...['PERMANENT', 'ONE_DAY', 'ALL'].map(c => h('button', { class: c === cat ? 'btn btn-sm' : 'btn-light btn-sm', onclick: () => { S.workerCat = c; render(); } }, c === 'ONE_DAY' ? t('temporaryLabour') : c)));
  const rows = d.workers.map(w => h('tr', {}, h('td', {}, w.code), h('td', {}, h('b', {}, w.name_hi), w.name_en ? h('div', { class: 'muted' }, w.name_en) : null), h('td', {}, w.phone_type === 'NONE' ? t('noPhone') : (w.phone_type === 'FEATURE' ? t('featurePhone') : '📱')),
    w.balance ? h('td', { class: 'num' }, inr(w.balance.pending_wages_paise)) : null, w.balance ? h('td', { class: 'num' }, inr(w.balance.advance_outstanding_paise)) : null, w.balance ? h('td', { class: 'num' }, String(w.balance.unpaid_workday_count)) : null,
    isAdmin() ? h('td', {}, h('a', { href: '#payroll', onclick: () => { S.payWorker = w.id; } }, t('settlement'))) : null));
  const content = [tabs, h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, rows.length ? h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, 'ID'), h('th', {}, t('name')), h('th', {}, t('phone')), ...(d.workers[0]?.balance ? [h('th', { class: 'num' }, t('wagesPending')), h('th', { class: 'num' }, t('advanceOutstanding')), h('th', { class: 'num' }, t('daysUnpaid'))] : []), isAdmin() ? h('th', {}) : null)), h('tbody', {}, ...rows)) : empty())];
  if (isAdmin()) content.push(await oneDayForm());
  return shell(h('div', {}, ...content), t('workers'));
}
async function oneDayForm() {
  const L = await api('/lookups');
  const cal = await api(`/calendar?from=${todayIst()}&to=${todayIst()}`);
  const name = h('input'), phone = h('input', { inputmode: 'numeric', placeholder: t('optional') }), rate = h('input', { type: 'number', value: '800' }), date = h('input', { type: 'date', value: todayIst() });
  const site = h('select', {}, ...cal.sites.map(s => h('option', { value: s.id }, `${s.name_hi} · ${s.code}`)));
  const shiftSel = h('select', {}, h('option', { value: 'DAY' }, t('day')), h('option', { value: 'NIGHT' }, t('night')));
  const msg = h('div');
  const submit = async (confirmNew) => {
    msg.replaceChildren();
    try {
      const r = await api('/workers/quick-one-day', { method: 'POST', body: { name_hi: name.value, phone: phone.value || undefined, rate_paise: rupeesToPaise(rate.value), event_site_id: site.value, business_date: date.value, shift_kind: shiftSel.value, confirm_new: confirmNew, phone_type: phone.value ? 'FEATURE' : 'NONE' } });
      if (r.needs_decision) { msg.append(h('div', { class: 'warn' }, t('repeatWorkerMatch') + ': ' + r.matches.map(m => `${m.worker.name_hi} (${m.worker.code}, ${m.evidence.join('+')})`).join(', '), h('button', { class: 'btn-light btn-sm', style: 'margin-left:8px', onclick: () => submit(true) }, t('addTemporaryLabour')))); return; }
      toast(t('saved')); render();
    } catch (e) { msg.append(errBox(e)); }
  };
  void L;
  return h('div', { class: 'card', style: 'margin-top:16px' }, h('h2', { style: 'margin-top:0' }, t('oneDayQuick')), h('div', { class: 'grid g4' }, field(t('name'), name), field(t('phone'), phone), field(t('rate'), rate), field(t('date'), date), field(t('site'), site), field(t('shiftKind'), shiftSel)),
    h('button', { class: 'btn', style: 'margin-top:12px', onclick: () => submit(false) }, t('addTemporaryLabour')), msg);
}

async function payrollView() {
  const ws = await api('/workers?category=ALL');
  const advs = isAdmin() ? await api('/advances?status=REQUESTED') : { advance_requests: [] };
  const approved = isAdmin() ? await api('/advances?status=APPROVED') : { advance_requests: [] };
  const byId = Object.fromEntries(ws.workers.map(w => [w.id, w]));
  const sel = h('select', { 'aria-label': t('select') }, ...ws.workers.map(w => h('option', { value: w.id, selected: S.payWorker === w.id }, `${w.name_hi} · ${w.code}`)));
  const box = h('div');
  const show = async () => {
    S.payWorker = sel.value;
    const d = await api('/workers/' + sel.value + '/ledger');
    const b = d.balance;
    const adv = h('input', { type: 'number', min: '0', value: String(Math.min(b.advance_outstanding_paise, b.pending_wages_paise) / 100) });
    const pay = h('input', { type: 'number', min: '0', value: '0' });
    const acct = h('select', {}, ...['CASH', 'UPI', 'BANK'].map(a => h('option', { value: a }, t(a.toLowerCase()) || a)));
    const prev = h('div'); const msg = h('div');
    const key = idem();
    box.replaceChildren(h('div', { class: 'card hero', style: 'margin-top:12px' }, h('div', { class: 'muted' }, t('wagesPending')), h('div', { class: 'kpi' }, inr(b.pending_wages_paise)),
      h('div', { class: 'muted' }, `${t('grossEarnings')} ${inr(b.gross_earned_paise)} · ${t('wagesPaid')} ${inr(b.wage_paid_paise)} · ${t('advanceApplied')} ${inr(b.advance_applied_paise)} · ${t('advanceOutstanding')} ${inr(b.advance_outstanding_paise)} · ${t('netDueAfterAdvance')} ${inr(b.net_due_after_advance_paise)} · ${t('daysUnpaid')} ${b.unpaid_workday_count}`)),
      h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('h2', { style: 'margin-top:0' }, t('payDayAllocation')), h('table', {}, h('tbody', {}, ...d.days.map(e => h('tr', {}, h('td', {}, `${e.business_date} ${e.shift}`), h('td', { class: 'num' }, inr(e.amount_paise)), h('td', { class: 'num' }, inr(e.settled_paise)),
        h('td', {}, h('span', { class: 'pill ' + ({ FULL: 'p-green', PARTIAL: 'p-orange', UNPAID: 'p-red' })[e.status] }, ({ FULL: t('fullyPaid'), PARTIAL: t('partPaid'), UNPAID: t('paymentDue') })[e.status]))))))),
      isAdmin() || can('finance.post') ? h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', { style: 'margin-top:0' }, t('quickSettlement')), h('div', { class: 'grid g4' }, field(t('applyAdvance') + ' (₹)', adv), field(t('payAmount') + ' (₹)', pay), field(t('account'), acct)),
        h('div', { class: 'row', style: 'margin-top:12px' }, h('button', { class: 'btn-light', onclick: async () => { prev.replaceChildren(); try { const p = await api(`/payroll/preview?worker_id=${sel.value}&apply_advance_paise=${rupeesToPaise(adv.value || 0)}&pay_paise=${rupeesToPaise(pay.value || 0)}`); prev.append(h('div', { class: 'muted' }, p.plan.allocations.map(a => `${a.business_date}: ${inr(a.amount_paise)}`).join(' · '))); } catch (e) { prev.append(errBox(e)); } } }, t('preview')),
          h('button', { class: 'btn', onclick: async () => { msg.replaceChildren(); try { await api('/payroll/settle', { method: 'POST', key, body: { worker_id: sel.value, apply_advance_paise: rupeesToPaise(adv.value || 0), pay_paise: rupeesToPaise(pay.value || 0), pay_account: acct.value } }); toast(t('posted')); show(); } catch (e) { msg.append(errBox(e)); } } }, t('payNow'))), prev, msg) : null);
  };
  sel.addEventListener('change', show);
  const advCard = (a, mode) => {
    const amt = h('input', { type: 'number', value: String((a.approved_paise ?? a.amount_paise) / 100), style: 'max-width:120px' });
    const acct = h('select', {}, ...['CASH', 'UPI', 'BANK'].map(x => h('option', { value: x }, x)));
    const msg = h('div'); const key = idem();
    return h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, byId[a.worker_id]?.name_hi || a.worker_id), h('span', { class: 'pill p-orange right' }, a.status)), h('div', { class: 'muted' }, `${inr(a.amount_paise)} · ${a.via} · ${fmtTime(a.created_at)}`),
      h('div', { class: 'row', style: 'margin-top:8px' }, amt, mode === 'pay' ? acct : null,
        mode === 'decide' ? h('button', { class: 'btn btn-sm', onclick: async () => { try { await api('/advances/' + a.id + '/decide', { method: 'POST', body: { decision: 'approve', approved_paise: rupeesToPaise(amt.value) } }); render(); } catch (e) { msg.append(errBox(e)); } } }, t('approve')) : h('button', { class: 'btn btn-sm', onclick: async () => { try { await api('/advances/pay', { method: 'POST', key, body: { worker_id: a.worker_id, amount_paise: a.approved_paise, pay_account: acct.value, advance_request_id: a.id } }); toast(t('posted')); render(); } catch (e) { msg.append(errBox(e)); } } }, t('pay')),
        mode === 'decide' ? h('button', { class: 'btn-danger btn-sm', onclick: async () => { try { await api('/advances/' + a.id + '/decide', { method: 'POST', body: { decision: 'reject' } }); render(); } catch (e) { msg.append(errBox(e)); } } }, t('reject')) : null), msg);
  };
  setTimeout(() => { if (sel.value) show(); }, 0);
  return shell(h('div', {}, (advs.advance_requests.length || approved.advance_requests.length) ? h('div', {}, h('h2', { style: 'margin-top:0' }, t('advRequests')), h('div', { class: 'grid g2' }, ...advs.advance_requests.map(a => advCard(a, 'decide')), ...approved.advance_requests.map(a => advCard(a, 'pay'))), h('p', { class: 'muted' }, S.lang === 'hi' ? 'मंज़ूरी से पैसा नहीं जाता। असली भुगतान होने पर ही "भुगतान" दबाएँ।' : 'Approval does not move money. Press Pay only when money is actually handed over.')) : null,
    h('h2', {}, t('workerLedger')), sel, box), t('payroll'));
}

async function cashbookView() {
  const acct = S.cbAcct || 'CASH', from = S.cbFrom || todayIst().slice(0, 8) + '01', to = S.cbTo || todayIst();
  const d = await api(`/finance/cashbook?account=${acct}&from=${from}&to=${to}`);
  const a = h('select', {}, ...['CASH', 'BANK', 'UPI', 'CARD'].map(x => h('option', { value: x, selected: x === acct }, x)));
  const f1 = h('input', { type: 'date', value: from }), f2 = h('input', { type: 'date', value: to });
  const go = h('button', { class: 'btn btn-sm', onclick: () => { S.cbAcct = a.value; S.cbFrom = f1.value; S.cbTo = f2.value; render(); } }, t('search'));
  const csv = h('button', { type: 'button', class: 'btn-light btn-sm', onclick: () => downloadCsv(`lightvala_cashbook_${acct}_${from}_${to}.csv`, ['date', 'kind', 'memo', 'in_rupees', 'out_rupees', 'balance_rupees', 'entry_id'],
    d.rows.map(r => [r.date, r.kind, r.memo || r.party_type || '', (r.in_paise / 100).toFixed(2), (r.out_paise / 100).toFixed(2), (r.balance_paise / 100).toFixed(2), r.entry_id])) }, 'CSV ⬇');
  const revBox = h('div');
  // Admin reversal: a compensating entry; the original is never edited or deleted (server: one reversal per entry)
  const reverseBtn = r => (!isAdmin() || r.kind === 'REVERSAL' || r.kind === 'EARNING') ? '' : h('button', { type: 'button', class: 'btn-light btn-sm', onclick: () => {
    const reason = h('input', { type: 'text', maxlength: '255', placeholder: LL('कारण (ज़रूरी)', 'Reason (required)') });
    const key = idem();
    const [b, box] = confirmButton(LL('उल्टी एंट्री बनाएँ', 'Create reversal'), () => reason.value.trim().length < 3 ? new Error(LL('कारण लिखें।', 'Write a reason.')) : `${r.date} · ${r.kind} · ${inr(r.in_paise || r.out_paise)} ${LL('उलटेंगे', 'will be reversed')}`,
      async () => { await api('/finance/entries/' + r.entry_id + '/reverse', { method: 'POST', key, body: { reason: reason.value.trim() } }); setTimeout(render, 800); });
    revBox.replaceChildren(h('div', { class: 'card', style: 'margin-top:10px' }, h('b', {}, LL('एंट्री उलटें', 'Reverse entry')), reason, b, box));
    revBox.scrollIntoView({ block: 'nearest' });
  } }, LL('उलटें', 'Reverse'));
  return shell(h('div', {}, h('div', { class: 'card grid g4' }, field(t('account'), a), field(t('from'), f1), field(t('to'), f2), h('div', { style: 'align-self:end' }, go, ' ', csv)), revBox,
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('div', { class: 'row muted' }, `${t('opening')}: ${inr(d.opening_paise)}`, h('span', { class: 'right' }, `${t('closing')}: ${inr(d.closing_paise)}`)),
      d.rows.length ? h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, t('date')), h('th', {}, t('kind')), h('th', {}, ''), h('th', { class: 'num' }, t('in')), h('th', { class: 'num' }, t('out')), h('th', { class: 'num' }, t('balance')), h('th', {}, ''))),
        h('tbody', {}, ...d.rows.map(r => h('tr', {}, h('td', {}, r.date), h('td', {}, r.kind), h('td', { class: 'muted' }, r.memo || r.party_type || ''), h('td', { class: 'num' }, r.in_paise ? inr(r.in_paise) : ''), h('td', { class: 'num' }, r.out_paise ? inr(r.out_paise) : ''), h('td', { class: 'num' }, inr(r.balance_paise)), h('td', {}, reverseBtn(r)))))) : empty())), t('cashbook'));
}

async function stockView() {
  const [b, L, cal] = await Promise.all([api('/stock/balances'), api('/lookups').catch(() => ({ items: [], vehicles: [] })), api(`/calendar?from=${todayIst()}&to=${todayIst()}`)]);
  const site = h('select', {}, ...cal.sites.map(s => h('option', { value: s.id }, `${s.name_hi} · ${s.code}`)));
  const rec = h('div');
  const showRec = async () => {
    try {
      const r = await api('/stock/sites/' + site.value + '/reconcile');
      const head = h('thead', {}, h('tr', {}, ...['SKU', 'dispatched', 'received', 'not received', 'at site', 'installed (verified)', 'returned', 'damaged'].map(x => h('th', {}, x))));
      const body = h('tbody', {}, ...r.items.map(i => h('tr', {}, h('td', {}, i.name_hi),
        ...[i.dispatched, i.received, i.not_confirmed_received, i.at_site_now, i.installed_verified, i.returned_good + i.returned_from_vehicle, i.returned_damaged].map(v => h('td', { class: 'num' }, String(v))))));
      const note = r.exceptions.length
        ? h('div', { class: 'warn', style: 'margin-top:8px' }, r.exceptions.map(e => `${e.type} ${e.sku} ${e.qty}`).join(' · ') + ' — ' + (S.lang === 'hi' ? 'सिर्फ़ अलर्ट, नुकसान अपने आप दर्ज नहीं होगा।' : 'Alert only; nothing written off automatically.'))
        : h('span', { class: 'pill p-green' }, 'OK');
      rec.replaceChildren(h('table', {}, head, body), note);
    } catch (e) { rec.replaceChildren(errBox(e)); }
  };
  setTimeout(() => { if (site.value) showRec(); }, 0);
  site.addEventListener('change', showRec);
  const kind = h('select', {}, ...[['DISPATCH', 'गोदाम → गाड़ी'], ['RECEIVE', 'गाड़ी → साइट (प्राप्त)'], ['TRANSFER', 'साइट → साइट'], ['RETURN', 'साइट → गोदाम'], ['RETURN_DAMAGED', 'साइट → खराब'], ...(isAdmin() ? [['STOCK_IN', 'नया स्टॉक गोदाम में']] : [])].map(([v, l]) => h('option', { value: v }, l)));
  const item = h('select', {}, ...L.items.map(i => h('option', { value: i.id }, `${i.name_hi} (${i.sku})`)));
  const qty = h('input', { type: 'number', min: '1', value: '1' }), expected = h('input', { type: 'number', min: '1', placeholder: S.lang === 'hi' ? 'भेजे गए (सिर्फ़ प्राप्ति में)' : 'expected (receive only)' });
  const veh = h('select', {}, ...L.vehicles.map(v => h('option', { value: v.id }, v.reg_no)));
  const msite = h('select', { 'aria-label': t('site') }, ...cal.sites.map(s => h('option', { value: s.id }, `${s.name_hi} · ${s.code}`)));
  const site2 = h('select', {}, ...cal.sites.map(s => h('option', { value: s.id }, `${s.name_hi} · ${s.code}`)));
  const smsg = h('div'); let skey = idem();
  const post = async () => {
    smsg.replaceChildren();
    const k = kind.value, S1 = { kind: 'SITE', id: msite.value }, V1 = { kind: 'VEHICLE', id: veh.value };
    try {
      if (k === 'RECEIVE') await api('/stock/receive', { method: 'POST', key: skey, body: { item_id: item.value, expected_qty: parseInt(expected.value || qty.value, 10), received_qty: parseInt(qty.value, 10), vehicle_id: veh.value, event_site_id: msite.value } });
      else {
        const map = { DISPATCH: [{ kind: 'WAREHOUSE' }, V1], TRANSFER: [S1, { kind: 'SITE', id: site2.value }], RETURN: [S1, { kind: 'WAREHOUSE' }], RETURN_DAMAGED: [S1, { kind: 'DAMAGED' }], STOCK_IN: [null, { kind: 'WAREHOUSE' }] };
        const [from, to] = map[k];
        await api('/stock/movements', { method: 'POST', key: skey, body: { kind: k === 'RETURN_DAMAGED' ? 'RETURN' : k, item_id: item.value, qty: parseInt(qty.value, 10), from: from || undefined, to, event_site_id: msite.value } });
      }
      skey = idem(); toast(t('saved')); render();
    } catch (e) { smsg.append(errBox(e)); }
  };
  const moveCard = h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', { style: 'margin-top:0' }, S.lang === 'hi' ? 'सामान की आवाजाही दर्ज करें' : 'Record stock movement'),
    h('div', { class: 'grid g4' }, field(t('kind'), kind), field(t('item'), item), field(t('quantity'), qty), field(t('materialIssued'), expected), field(t('vehicle'), veh), field(t('site'), msite), field(t('to') + ' ' + t('site'), site2)),
    h('button', { class: 'btn', style: 'margin-top:12px', onclick: post }, t('move')), h('p', { class: 'muted' }, S.lang === 'hi' ? 'लेबर की बोली हुई संख्या से स्टॉक नहीं बदलता — सिर्फ़ यहाँ की पक्की एंट्री से।' : 'Voice reports never change stock — only confirmed movements here.'), smsg);
  return shell(h('div', {}, moveCard, h('div', { class: 'card', style: 'overflow-x:auto;margin-top:12px' }, h('h2', { style: 'margin-top:0' }, t('inventory')), b.balances.length ? h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, t('item')), h('th', {}, t('venue')), h('th', { class: 'num' }, t('quantity')))),
    h('tbody', {}, ...b.balances.map(r => h('tr', {}, h('td', {}, `${r.name_hi} (${r.sku})`), h('td', {}, r.kind === 'SITE' ? `${t('site')} ${r.site_code}` : r.kind === 'VEHICLE' ? `🚚 ${r.reg_no}` : r.location_name), h('td', { class: 'num' }, String(r.qty)))))) : empty()),
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('h2', { style: 'margin-top:0' }, t('reconcile')), site, rec)), t('stock'));
}

async function expensesView() {
  const d = await api('/expenses?status=SUBMITTED');
  return shell(d.expenses.length ? h('div', { class: 'grid g2' }, ...d.expenses.map(e => {
    const acct = h('select', {}, ...['CASH', 'UPI', 'BANK', 'VENDOR_CREDIT'].map(x => h('option', { value: x, selected: x === e.pay_account }, x)));
    const msg = h('div'); const key = idem();
    return h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, `${e.category} · ${inr(e.amount_paise)}`), h('span', { class: 'pill p-orange right' }, e.status)), h('div', { class: 'muted' }, `${e.occurred_on} · ${e.note || ''}`),
      can('finance.post') ? h('div', { class: 'row', style: 'margin-top:8px' }, acct, h('button', { class: 'btn btn-sm', onclickBusy: async () => { if (!(await confirmDialog({ title: t('posted'), variant: 'money', confirm: LL('मंज़ूर करके पोस्ट करें', 'Approve and post'), body: `${e.category} · ${inr(e.amount_paise)} · ${acct.value} · ${e.occurred_on}` }))) return; try { await api('/expenses/' + e.id + '/decide', { method: 'POST', key, body: { decision: 'approve_post', pay_account: acct.value } }); toast(t('posted')); render(); } catch (er) { msg.append(errBox(er)); } } }, t('approve')),
        h('button', { class: 'btn-danger btn-sm', onclickBusy: async () => { if (!(await confirmDialog({ title: t('reject'), variant: 'destructive', confirm: t('reject'), body: `${e.category} · ${inr(e.amount_paise)}` }))) return; try { await api('/expenses/' + e.id + '/decide', { method: 'POST', body: { decision: 'reject' } }); render(); } catch (er) { msg.append(errBox(er)); } } }, t('reject'))) : null, msg);
  })) : empty(), t('expenses'));
}

async function devicesView() {
  const d = await api('/admin/devices');
  return shell(d.requests.length ? h('div', { class: 'grid g2' }, ...d.requests.map(r => h('div', { class: 'card' }, h('b', {}, r.name), h('div', { class: 'muted' }, `${t('devicePrev')}: ${r.current_device || '—'} → ${t('deviceNew')}: ${r.device_label || '—'} · ${fmtTime(r.requested_at)}`), r.reason ? h('div', {}, r.reason) : null,
    h('div', { class: 'row', style: 'margin-top:8px' }, h('button', { class: 'btn btn-sm', onclickBusy: async () => { await api('/admin/devices/' + r.id + '/decide', { method: 'POST', body: { decision: 'approve' } }); toast(t('saved')); render(); } }, t('approve')),
      h('button', { class: 'btn-danger btn-sm', onclickBusy: async () => { if (!(await confirmDialog({ title: t('reject'), body: `${r.name} · ${r.device_label || ''}`, confirm: t('reject'), variant: 'destructive' }))) return; await api('/admin/devices/' + r.id + '/decide', { method: 'POST', body: { decision: 'reject' } }); render(); } }, t('reject')))))) : empty(), t('devices'));
}

/** Admin: every login of the firm; set / reset PIN (labour) or password (staff). Sessions of that user are revoked. */
async function usersCard() {
  const d = await api('/users');
  const rows = d.users.map(u => {
    const inp = h('input', { type: 'password', autocomplete: 'new-password', placeholder: u.role === 'LABOUR' ? t('pin') : t('newPassword'), style: 'max-width:200px' });
    const msg = h('td');
    return h('tr', {}, h('td', {}, h('b', {}, u.name), h('div', { class: 'muted' }, `${u.role}${u.worker_code ? ' · ' + u.worker_code : ''} · ${u.phone}`)),
      h('td', {}, u.has_secret ? (u.locked_until ? h('span', { class: 'pill p-red' }, 'LOCKED') : h('span', { class: 'pill p-green' }, 'OK')) : h('span', { class: 'pill p-orange' }, t('none'))),
      h('td', {}, inp), h('td', {}, h('button', { class: 'btn btn-sm', onclick: async () => { try { await api('/users/' + u.id + '/secret', { method: 'POST', body: { secret: inp.value } }); inp.value = ''; msg.replaceChildren(h('span', { class: 'pill p-green' }, t('saved'))); } catch (e) { msg.replaceChildren(errBox(e)); } } }, t('resetSecret'))), msg);
  });
  // create a new login: Manager (site manager / driver template) with a temporary password, or Labour (PIN) for an existing worker
  const ws = await api('/workers?category=ALL');
  const kind = h('select', {}, h('option', { value: 'site_manager' }, S.lang === 'hi' ? 'मैनेजर (साइट)' : 'Manager (site)'), h('option', { value: 'driver' }, S.lang === 'hi' ? 'ड्राइवर (मैनेजर)' : 'Driver (manager)'), h('option', { value: 'labour' }, S.lang === 'hi' ? 'लेबर (PIN)' : 'Labour (PIN)'));
  const nm = h('input'), ph = h('input', { inputmode: 'numeric' }), sec = h('input', { type: 'password', autocomplete: 'new-password' });
  const wsel = h('select', {}, ...ws.workers.map(w => h('option', { value: w.id }, `${w.name_hi} (${w.code})`)));
  const nmsg = h('div');
  const create = async () => {
    nmsg.replaceChildren();
    try {
      if (kind.value === 'labour') await api('/workers/' + wsel.value + '/link-login', { method: 'POST', body: { phone: ph.value, pin: sec.value } });
      else await api('/staff', { method: 'POST', body: { role: 'MANAGER', template: kind.value, name: nm.value, phone: ph.value, password: sec.value } });
      toast(t('saved')); render();
    } catch (e) { nmsg.append(errBox(e)); }
  };
  return h('div', { class: 'grid', style: 'grid-column:1/-1' }, h('div', { class: 'card', style: 'overflow-x:auto' }, h('h2', { style: 'margin-top:0' }, t('resetSecret')), h('table', {}, h('tbody', {}, ...rows))),
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, S.lang === 'hi' ? 'नया लॉगिन बनाएँ' : 'Create a login'),
    h('div', { class: 'grid g4' }, field(t('kind'), kind), field(t('name') + ' (manager)', nm), field(t('workers') + ' (labour)', wsel), field(t('phone'), ph), field(S.lang === 'hi' ? 'अस्थायी पासवर्ड / PIN' : 'Temporary password / PIN', sec)),
    h('p', { class: 'muted' }, S.lang === 'hi' ? 'मैनेजर पहली बार लॉगिन पर अपना पासवर्ड बदलेगा। लेबर का PIN 6–8 अंक।' : 'Managers must change the password at first login. Labour PIN: 6–8 digits.'),
    h('button', { class: 'btn', onclick: create }, t('save')), nmsg));
}

/** Backups: per category (count / kept / newest), last restore test, offsite copy, alerts. Read-only. */
function backupSection(b) {
  if (!b) return null;
  const ok = (st) => h('span', { class: 'pill ' + (st === 'OK' || st === 'PASSED' ? 'p-green' : st ? 'p-red' : 'p-grey') }, st ? tt('bk_' + st, st) : '—');
  const rt = b.last_restore_test;
  const rows = ['scheduled', 'manual', 'preupgrade'].map(c => { const x = b.categories[c] || {}; return h('tr', {}, h('td', {}, t('bkcat_' + c)), h('td', {}, String(x.count ?? 0) + (x.legacy ? ` (${x.legacy} ${t('legacyKept')})` : '')), h('td', {}, String(x.keep ?? '—')), h('td', {}, x.newest ? fmtTime(String(x.newest).replace('T', ' ').slice(0, 19)) : '—')); });
  return h('div', { class: 'backup-section' }, h('h3', {}, t('backupsTitle')),
    h('div', { class: 'grid g4' },
      h('div', { class: 'card' }, h('div', { class: 'muted' }, t('lastBackupRun')), b.last_run ? h('div', {}, ok(b.last_run.status), ' ', t('bkcat_' + b.last_run.category), ' · ', fmtTime(b.last_run.started_at)) : h('b', {}, '—')),
      h('div', { class: 'card' }, h('div', { class: 'muted' }, t('lastRestoreTest')), !b.restore_test_configured ? h('b', {}, t('notConfigured')) : rt ? h('div', {}, ok(rt.status), ' ', fmtTime(rt.tested_at), h('div', { class: 'muted' }, `${rt.backup_name} · ${rt.rows_count ?? '?'} rows`)) : h('b', {}, t('notYet'))),
      h('div', { class: 'card' }, h('div', { class: 'muted' }, t('offsiteCopy')), !b.offsite.configured ? h('b', {}, t('notConfigured')) : b.offsite.last ? h('div', {}, ok(b.offsite.last.offsite_status), ' ', fmtTime(b.offsite.last.started_at)) : h('b', {}, t('notYet'))),
      h('div', { class: 'card' }, h('div', { class: 'muted' }, t('lastBackupFailure')), b.last_failure ? h('div', {}, ok('FAILED'), ' ', fmtTime(b.last_failure.started_at)) : h('b', {}, t('none')))),
    h('table', { style: 'margin-top:10px' }, h('thead', {}, h('tr', {}, ...[t('category'), t('backupsKeptNow'), t('retentionKeep'), t('newestBackup')].map(x => h('th', {}, x)))), h('tbody', {}, ...rows)),
    h('p', { class: 'muted' }, t('retentionNote')));
}
/** Admin → Settings → System & upgrades: versions, last automatic upgrade, backups, migration history (read-only). */
async function systemCard() {
  let d; try { d = await api('/admin/system'); } catch (e) { return h('div', { class: 'card system-card' }, errBox(e)); }
  const lu = d.last_upgrade;
  const pill = st => h('span', { class: 'pill ' + ({ SUCCEEDED: 'p-green', NOOP: 'p-grey', FAILED: 'p-red' }[st] || 'p-orange') }, tt('up_' + st, st));
  const kv = (k, v) => h('div', { class: 'card' }, h('div', { class: 'muted' }, k), h('b', {}, v ?? '—'));
  return h('div', { class: 'card system-card', style: 'grid-column:1/-1' }, h('h2', { style: 'margin-top:0' }, t('systemUpgrades')),
    h('div', { class: 'grid g4' }, kv(t('appVersion'), d.app_version + (d.app_commit ? ' · ' + String(d.app_commit).slice(0, 7) : '')), kv(t('dbVersion'), d.db_version),
      kv(t('lastUpgrade'), lu ? h('span', {}, pill(lu.status), ' ', fmtTime(lu.finished_at || lu.started_at)) : '—'),
      kv(t('backupStatus'), d.last_scheduled_backup ? fmtTime(String(d.last_scheduled_backup.created_at).replace('T', ' ').slice(0, 19)) + ' ✓🔒' : t('noScheduledBackupYet'))),
    d.pending.length ? h('div', { class: 'warn', style: 'margin-top:10px' }, t('upgradePendingNote') + ' ' + d.pending.join(', ')) : h('p', { class: 'muted' }, t('upgradeAutoNote')),
    h('p', { class: 'muted' }, S.lang === 'hi' ? 'हर Admin Login पर Database Version Check होता है। बदलाव सिर्फ़ सुरक्षित Cron/CLI से, Encrypted Backup और Migration Lock के बाद होते हैं; Login Request में कभी Migration नहीं चलती।' : 'Each Admin login checks database version. Only the locked, backup-verified CLI/cron runner may apply migrations.'),
    backupSection(d.backup),
    h('h3', {}, t('upgradeHistory')), d.runs.length ? h('div', { style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...[t('date'), t('release'), t('status'), t('dbVersion'), t('appliedMigrations'), t('preUpgradeBackup')].map(x => h('th', {}, x)))),
      h('tbody', {}, ...d.runs.map(r => h('tr', {}, h('td', {}, fmtTime(r.started_at)), h('td', {}, r.release || '—'), h('td', {}, pill(r.status), r.problem ? h('div', { class: 'muted' }, t('upgradeFailedSafe')) : null),
        h('td', {}, `${r.from || '—'} → ${r.to || '—'}`), h('td', {}, (r.applied || []).join(', ') || '—'), h('td', {}, r.backup ? r.backup + (r.backup_verified ? ' ✓' : '') : '—')))))) : empty(),
    h('details', { style: 'margin-top:10px' }, h('summary', {}, t('migrationHistory') + ` (${d.migrations.length})`), h('table', {}, h('tbody', {}, ...d.migrations.map(m => h('tr', {}, h('td', {}, m.version), h('td', {}, fmtTime(m.applied_at)), h('td', { class: 'muted' }, String(m.checksum || '').slice(0, 12))))))));
}
/** Admin-controlled Android version policy for THIS firm only (v0.7.3). The app (build 73+) checks it on start, login and resume. */
async function androidUpdateCard() {
  const L = (hi, en) => S.lang === 'hi' ? hi : en;
  let p;
  try { p = await api('/admin/mobile-updates'); }
  catch (e) { return h('div', { class: 'card' }, h('h2', {}, L('Android ऐप अपडेट', 'Android app updates')), errBox(e)); }
  const enabled = h('input', { type: 'checkbox', checked: p.enabled, 'aria-label': L('अपडेट जाँच चालू', 'Update checks on') });
  const force = h('input', { type: 'checkbox', checked: p.force_update, 'aria-label': L('पुराना ऐप ज़रूरी अपडेट', 'Force old builds to update') });
  const tested = h('input', { type: 'checkbox', 'aria-label': L('नया बिल्ड टेस्ट हो चुका है', 'Newer build tested') });
  const num = v => h('input', { type: 'number', inputmode: 'numeric', min: '1', max: '2147483647', step: '1', value: String(v) });
  const latest = num(p.latest_build), minimum = num(p.minimum_build);
  const url = h('input', { type: 'url', value: p.download_url || '', placeholder: 'https://play.google.com/store/apps/details?id=com.lightvala.lighthouse' });
  const hi = h('textarea', { rows: '2', maxlength: '300' }, p.message_hi || '');
  const en = h('textarea', { rows: '2', maxlength: '300' }, p.message_en || '');
  const result = h('div', { role: 'status', 'aria-live': 'polite' });
  let saving = false;
  const save = h('button', { type: 'button', class: 'btn', onclick: async () => {
    if (saving) return;
    const a = Number(latest.value), b = Number(minimum.value);
    let problem = null;
    if (!Number.isSafeInteger(a) || !Number.isSafeInteger(b) || b < 1 || a < b) problem = L('Latest Build, Minimum Build से कम नहीं हो सकता (पूरे अंक)।', 'Latest Build must be >= Minimum Build (whole numbers).');
    else if (enabled.checked && !url.value.trim()) problem = L('अपडेट चालू करने के लिए आधिकारिक Download/Play Store लिंक भरें।', 'Enter the official download / Play Store link.');
    else if (force.checked && !enabled.checked) problem = L('Force Update के लिए पहले अपडेट जाँच चालू करें।', 'Turn on update checks first.');
    else if (force.checked && !tested.checked) problem = L('Force Update से पहले पुष्टि करें कि नया ऐप टेस्ट हो चुका है।', 'Confirm the newer build was tested before forcing.');
    if (problem) { result.replaceChildren(errBox(new Error(problem))); return; }
    saving = true; save.disabled = true; result.replaceChildren();
    try {
      await api('/admin/mobile-updates', { method: 'POST', body: {
        enabled: enabled.checked, force_update: force.checked, latest_build: a, minimum_build: b,
        download_url: url.value.trim(), message_hi: hi.value, message_en: en.value, ...(force.checked ? { confirm_tested_build: tested.checked } : {})
      }});
      result.replaceChildren(h('p', { class: 'pill p-green' }, L('अपडेट पॉलिसी सेव हो गई।', 'Update policy saved.')));
    } catch (e) { result.replaceChildren(errBox(e)); }
    finally { saving = false; save.disabled = false; }
  } }, t('save'));
  const hist = (p.history || []).slice(0, 5).map(r => h('li', {}, fmtTime(r.at), ' · ', r.after ? `${r.after.enabled ? 'ON' : 'OFF'}${r.after.force_update ? ' · FORCE' : ''} · min ${r.after.minimum_build} · latest ${r.after.latest_build}` : '—'));
  return h('div', { class: 'card', style: 'grid-column:1/-1' },
    h('h2', { style: 'margin-top:0' }, L('Android ऐप · अपडेट कंट्रोल', 'Android app · update control')),
    h('p', { class: 'muted' }, L('सिर्फ़ इस फर्म के लिए। ऐप बिल्ड 73 (v0.7.3) से ऐप खुलते, लॉगिन और वापस आने पर यह जाँचता है। इंटरनेट न हो तो काम नहीं रुकता।',
      'This firm only. App build 73 (v0.7.3) and newer check this on start, login and resume; no lock-out when offline.')),
    h('div', { class: 'grid g2' },
      field(L('अपडेट जाँच चालू', 'Enable update checks'), enabled), field(L('पुराना ऐप ज़रूरी अपडेट (Force)', 'Force older builds to update'), force),
      field(L('नया Android बिल्ड (Latest)', 'Latest Android build'), latest), field(L('न्यूनतम चलने वाला बिल्ड (Minimum)', 'Minimum supported build'), minimum),
      field(L('आधिकारिक HTTPS लिंक (lightvala.com / Play Store)', 'Official HTTPS link (lightvala.com / Play Store)'), url),
      field(L('हिंदी संदेश', 'Hindi message'), hi), field(L('English संदेश', 'English message'), en),
      field(L('मैंने नया बिल्ड फ़ोन पर इंस्टॉल करके टेस्ट किया है', 'I installed and tested the newer build'), tested)),
    save, result,
    hist.length ? h('div', { style: 'margin-top:10px' }, h('b', {}, L('पिछले बदलाव', 'Recent changes')), h('ul', {}, ...hist)) : null);
}
/** Existing operational controls: persisted in the tenant's settings_json (no schema migration). */
async function operationsSettingsCard() {
  let d;
  try { d = await api('/admin/settings'); }
  catch (e) { return h('div', { class: 'card' }, h('h2', {}, 'काम की सेटिंग / Operations settings'), errBox(e)); }
  const s = d.settings || {};
  const rows = [
    ['day_shift_start','दिन शिफ्ट शुरू / Day shift start','time'], ['day_shift_end','दिन शिफ्ट खत्म / Day shift end','time'],
    ['night_shift_start','रात शिफ्ट शुरू / Night shift start','time'], ['night_shift_end','रात शिफ्ट खत्म / Night shift end','time'],
    ['gps_interval_moving_sec','GPS चलते समय (सेकंड) / moving','number',10,600],
    ['gps_interval_still_sec','GPS रुके रहने पर (सेकंड) / still','number',30,1800],
    ['map_poll_sec','लाइव मैप रिफ्रेश (सेकंड) / map refresh','number',15,120],
    ['gps_retention_days','GPS कितने दिन रखें / retention (days)','number',1,365],
    ['geofence_default_m','साइट दायरा (मीटर) / geofence (m)','number',25,2000],
    ['auto_off_grace_min','ड्यूटी अपने-आप बंद (मिनट) / auto-end grace','number',0,360],
    ['duty_reminder_before_end_min','ड्यूटी खत्म याद दिलाएँ (मिनट) / end reminder','number',0,180],
  ];
  const fields = rows.map(([name,label,type,min,max]) => [name, h('input', {
    type, value: String(s[name] ?? ''), ...(min === undefined ? {} : {min: String(min),max: String(max),step:'1'})
  }), label,type,min,max]);
  const result = h('div', { role:'status', 'aria-live':'polite' });
  const save = h('button', {type:'button',class:'btn',onclick:async()=>{
    const payload={};
    for(const [name,el,label,type,min,max] of fields){
      if(type === 'number'){
        const n = Number(el.value);
        if(!Number.isInteger(n) || n<min || n>max){ result.replaceChildren(errBox(new Error(label+' is invalid')));return; }
        payload[name]=n;
      } else payload[name]=el.value;
    }
    save.disabled=true; result.replaceChildren();
    try { await api('/admin/settings',{method:'POST',body:payload}); result.replaceChildren(h('p',{class:'pill p-green'},t('saved'))); }
    catch(e){result.replaceChildren(errBox(e));}
    finally {save.disabled=false;}
  }},t('save'));
  return h('div',{class:'card',style:'grid-column:1/-1'},
    h('h2',{style:'margin-top:0'},S.lang==='hi'?'कार्य संचालन सेटिंग्स':'Operations Settings'),
    h('p',{class:'muted'},S.lang==='hi'?'ये सेटिंग केवल आपकी फर्म पर लागू होंगी। सभी सीमाएँ सर्वर पर भी जाँची जाती हैं।':'Changes are firm-scoped and validated on the server.'),
    h('div',{class:'grid g2'},...fields.map(([,el,label])=>field(label,el))),save,result);
}
async function settingsView() {
  const ai = await api('/admin/ai');
  const prov = h('select', {}, ...['none', 'openai', 'gemini'].map(p => h('option', { value: p, selected: p === ai.provider }, p)));
  const model = h('input', { value: ai.model || '', placeholder: 'gpt-4o-mini / gemini-2.5-flash' });
  const key = h('input', { type: 'password', autocomplete: 'off', placeholder: ai.has_key ? '•••••• (saved)' : '' });
  const poll = h('input', { type: 'number', min: '15', max: '120', value: '20' });
  const msg = h('div');
  return shell(h('div', { class: 'grid g2' },
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, t('aiProvider')), field(t('aiProvider'), prov), field(t('model'), model), field(t('apiKey'), key),
      h('button', { class: 'btn', style: 'margin-top:12px', onclick: async () => { msg.replaceChildren(); try { const b = { provider: prov.value, model: model.value || undefined }; if (key.value) b.api_key = key.value; await api('/admin/ai', { method: 'POST', body: b }); key.value = ''; toast(t('saved')); } catch (e) { msg.append(errBox(e)); } } }, t('save')), msg,
      h('p', { class: 'muted' }, S.lang === 'hi' ? 'Key सिर्फ़ सर्वर पर encrypted रहती है, मोबाइल ऐप में कभी नहीं जाती। AI सिर्फ़ सुझाव बनाता है, पैसा/स्टॉक खुद दर्ज नहीं करता।' : 'The key stays encrypted on the server and never reaches the app. AI only creates suggestions.')),
    await systemCard(),
    await androidUpdateCard(),
    await operationsSettingsCard(),
    await usersCard(),
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, t('securityCheck')), h('p', { class: 'muted' }, t('securityCheckNote')), (() => { const out = h('div'); return h('div', {}, h('button', { class: 'btn', onclick: async () => {
      out.replaceChildren(h('p', { class: 'muted' }, '…'));
      try { const r = await api('/admin/security-check'); out.replaceChildren(h('p', {}, h('span', { class: 'pill ' + (r.overall === 'PASS' ? 'p-green' : 'p-red') }, r.overall)), h('table', {}, h('tbody', {}, ...r.results.map(x => h('tr', {}, h('td', {}, x.path), h('td', {}, String(x.status)), h('td', {}, x.state)))))); }
      catch (e) { out.replaceChildren(errBox(e)); } } }, t('securityCheck')), out); })()),
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'GPS'), field('Map poll (sec)', poll), h('button', { class: 'btn', style: 'margin-top:12px', onclick: async () => { try { await api('/admin/settings', { method: 'POST', body: { map_poll_sec: parseInt(poll.value, 10) } }); toast(t('saved')); } catch (e) { toast(e.message); } } }, t('save')))), t('settings'));
}

// ---------------------------------------------------------------- router
// ---------------------------------------------------------------- Staff & Labour (Admin: full; Manager: names only)
// One employee profile per person (phone optional) + an optional login (ADMIN / MANAGER / LABOUR only).
// Driver = MANAGER login with the driver template; Electrician/Truss/... are staff types, never roles.
const STAFF_TYPES = ['ELECTRICIAN', 'LIGHT_TECHNICIAN', 'PAR_LIGHT', 'TRUSS', 'MOVING_HEAD', 'LED', 'DRIVER', 'GENERAL_LABOUR', 'SUPERVISOR', 'OFFICE', 'OTHER'];
const tt = (k, fb) => { const v = t(k); return v === k ? (fb ?? k) : v; };
function addStaffBtn() { return h('a', { class: 'btn add-staff', href: '#staffNew', onclick: () => { S.wiz = null; } }, '+ ' + t('addStaff')); }
const rolePill = l => !l ? h('span', { class: 'pill p-grey' }, t('noLogin')) : h('span', { class: 'pill ' + (l.status === 'ACTIVE' ? 'p-green' : 'p-orange') },
  (l.role === 'MANAGER' && l.template === 'driver' ? t('driverRole') : tt('role_' + l.role, l.role)) + (l.status !== 'ACTIVE' ? ' · ' + tt('st_' + l.status, l.status) : '') + (l.locked ? ' · 🔒' : ''));
const phoneIcon = pt => pt === 'NONE' ? t('noPhone') : (pt === 'FEATURE' ? t('featurePhone') : '📱');

async function staffView() {
  S.staffFilter = S.staffFilter || { q: '', status: 'ACTIVE', login: 'ALL', phone: 'ALL' };
  const F = S.staffFilter;
  const d = await api('/staff?status=' + F.status);
  const list = h('div', { class: 'grid g2 staff-list' });
  const count = h('div', { class: 'muted staff-count', role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true', style: 'margin:10px 2px' });
  const todayButtons = [];
  const q = h('input', { type: 'search', value: F.q, placeholder: t('searchStaff'), 'aria-label': t('searchStaff'), class: 'staff-search' });
  const sel = (key, opts) => { const el = h('select', { 'aria-label': t('staffFilter_' + key) }, ...opts.map(([v, l]) => h('option', { value: v, selected: F[key] === v }, l))); el.addEventListener('change', () => { F[key] = el.value; key === 'status' ? render() : draw(); }); return el; };
  const draw = () => {
    const term = F.q.trim().toLowerCase();
    const rows = d.staff.filter(w => (!term || [w.name_hi, w.name_en, w.display_name, w.code, w.phone, w.staff_type, ...(w.skills || [])].some(x => x && String(x).toLowerCase().includes(term)))
      && (F.login === 'ALL' || (F.login === 'NONE' ? !w.login : w.login && (F.login === 'DRIVER' ? w.login.template === 'driver' : w.login.role === F.login)))
      && (F.phone === 'ALL' || w.phone_type === F.phone)
      && (!F.today || (F.today === 'NO_PHONE' ? w.phone_type === 'NONE' : F.today === 'DEVICE' ? w.login?.device_pending : w.today === F.today)));
    count.textContent = t('staffResultCount', { shown: rows.length, total: d.staff.length });
    todayButtons.forEach(([button, value]) => { button.classList.toggle('on', F.today === value); button.setAttribute('aria-pressed', String(F.today === value)); });
    list.replaceChildren(...(rows.length ? rows.map(w => h('a', { class: 'card staff-card', href: '#staffProfile:' + w.id, 'data-worker': w.id },
      h('div', { class: 'row' }, h('b', {}, w.display_name || w.name_hi), h('span', { class: 'muted' }, w.code), w.today ? h('span', { class: 'pill ' + ({ ON_DUTY: 'p-green', PRESENT: 'p-green', PENDING: 'p-orange', NOT_REPORTED: 'p-red' }[w.today] || 'p-grey') }, tt('today_' + w.today, w.today)) : null, h('span', { class: 'right' }, rolePill(w.login))),
      h('div', { class: 'muted' }, [w.staff_type ? tt('type_' + w.staff_type, w.staff_type) : null, phoneIcon(w.phone_type), ...(w.skills || [])].filter(Boolean).join(' · ')),
      w.balance ? h('div', { class: 'row', style: 'margin-top:6px' }, h('span', { class: 'pill p-grey' }, t('wagesPending') + ' ' + inr(w.balance.pending_wages_paise)), w.balance.advance_outstanding_paise ? h('span', { class: 'pill p-orange' }, t('advanceOutstanding') + ' ' + inr(w.balance.advance_outstanding_paise)) : null) : null,
      w.login?.device_pending ? h('div', { class: 'warn', style: 'margin-top:6px' }, t('devicesPending')) : null)) : [h('div', { class: 'card staff-empty' },
        h('h2', {}, t('noStaffMatches')), h('p', { class: 'muted' }, t('tryStaffFilters')),
        h('button', { type: 'button', class: 'btn-light', onclick: () => { S.staffFilter = { q: '', status: 'ACTIVE', login: 'ALL', phone: 'ALL' }; render(); } }, t('resetStaffFilters')))]));
  };
  q.addEventListener('input', () => { F.q = q.value; draw(); });
  draw();
  const SUM = [['on_duty', 'ON_DUTY', t('onDutyNow')], ['present', 'PRESENT', t('presentToday')], ['pending', 'PENDING', t('attendancePending')], ['not_reported', 'NOT_REPORTED', t('notReported')], ['no_phone', 'NO_PHONE', t('noPhone')], ['device_pending', 'DEVICE', t('devicesPending')]];
  const out = [
    h('div', { class: 'grid g6 today-board' }, ...SUM.map(([k, f, l]) => {
      const button = h('button', { type: 'button', 'aria-pressed': String(F.today === f), class: 'card today-tile' + (F.today === f ? ' on' : ''), onclick: () => { F.today = F.today === f ? null : f; draw(); } }, h('div', { class: 'kpi' }, String(d.summary[k]), h('small', {}, l)));
      todayButtons.push([button, f]); return button;
    })),
    h('div', { class: 'card staff-filters' }, q, h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap;margin-top:8px' },
      sel('status', [['ACTIVE', t('activeStaff')], ['INACTIVE', t('inactiveStaff')], ['ALL', t('all')]]),
      sel('login', [['ALL', t('allLogins')], ['LABOUR', tt('role_LABOUR')], ['MANAGER', tt('role_MANAGER')], ['DRIVER', t('driverRole')], ['ADMIN', tt('role_ADMIN')], ['NONE', t('noLogin')]]),
      sel('phone', [['ALL', t('allPhones')], ['SMARTPHONE', '📱 ' + t('smartphone')], ['FEATURE', t('featurePhone')], ['NONE', t('noPhone')]]))),
    count, list];
  if (isAdmin() && d.logins_without_profile.length) out.push(h('h2', {}, t('loginsWithoutProfile')), h('div', { class: 'grid g2' }, ...d.logins_without_profile.map(u => h('div', { class: 'card' },
    h('div', { class: 'row' }, h('b', {}, u.name), h('span', { class: 'right' }, rolePill(u))), h('div', { class: 'muted' }, u.phone), loginActions(u)))));
  if (isAdmin()) out.push(h('details', { class: 'card', style: 'margin-top:16px' }, h('summary', {}, t('bulkImport')), importBox()));
  if (isAdmin()) out.push(h('details', { class: 'card', style: 'margin-top:16px' }, h('summary', {}, t('oneDayQuick')), await oneDayForm()));
  return shell(h('div', {}, ...out), t('staffAndLabour'), isAdmin() ? addStaffBtn() : null);
}

// ---- bulk import: CSV (UTF-8) → preview/validation → confirm. Profiles only (logins are enabled per person later).
const IMPORT_COLS = ['name_hi', 'name_en', 'phone', 'phone_type', 'staff_type', 'skills', 'rate', 'rate_from', 'joined_on', 'notes'];
function parseCsv(text) {
  const rows = []; let row = [], cur = '', q = false;
  text = text.replace(/^﻿/, '');
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (q) { if (ch === '"') { if (text[i + 1] === '"') { cur += '"'; i++; } else q = false; } else cur += ch; }
    else if (ch === '"') q = true; else if (ch === ',') { row.push(cur); cur = ''; } else if (ch === '\n' || ch === '\r') { if (ch === '\r' && text[i + 1] === '\n') i++; row.push(cur); rows.push(row); row = []; cur = ''; } else cur += ch;
  }
  if (cur !== '' || row.length) { row.push(cur); rows.push(row); }
  return rows.filter(r => r.some(c => c.trim() !== ''));
}
const csvCell = v => /[",\n]/.test(String(v ?? '')) ? '"' + String(v).replace(/"/g, '""') + '"' : String(v ?? '');
function downloadCsv(name, rows) { const a = h('a', { href: URL.createObjectURL(new Blob(['﻿' + rows.map(r => r.map(csvCell).join(',')).join('\n')], { type: 'text/csv' })), download: name }); document.body.append(a); a.click(); a.remove(); }
function importBox() {
  const box = h('div'), msg = h('div');
  const file = h('input', { type: 'file', accept: '.csv,text/csv', 'aria-label': t('chooseCsv') });
  let rows = [], key = 'imp-' + idem();
  const show = (pv) => {
    const allow = new Set();
    const tbl = h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, '#'), h('th', {}, t('status')), h('th', {}, t('fullName')), h('th', {}, t('phone')), h('th', {}, t('staffType')), h('th', {}, t('ratePerShift')), h('th', {}, ''))),
      h('tbody', {}, ...pv.rows.map(r => h('tr', { class: 'imp-' + r.status.toLowerCase() }, h('td', {}, String(r.row)), h('td', {}, statusPill(r.status === 'OK' ? 'APPROVED' : r.status === 'DUPLICATE' ? 'PENDING' : 'REJECTED'), ' ', r.status),
        h('td', {}, r.data?.name_hi || '—'), h('td', {}, r.data?.phone || '—'), h('td', {}, r.data?.staff_type || '—'), h('td', {}, r.data?.rate_paise ? inr(r.data.rate_paise) : '—'),
        h('td', { class: 'muted' }, r.status === 'ERROR' ? r.errors.join(', ') : r.status === 'DUPLICATE' ? h('label', { class: 'row', style: 'gap:6px' }, (() => { const c = h('input', { type: 'checkbox', disabled: r.duplicate.some(x => x.startsWith('PHONE_REPEATED')) }); c.addEventListener('change', () => c.checked ? allow.add(r.row) : allow.delete(r.row)); return c; })(), r.duplicate.join(', ')) : '')))));
    box.replaceChildren(h('p', {}, `${t('importOk')}: ${pv.ok} · ${t('importDup')}: ${pv.duplicates} · ${t('importErr')}: ${pv.errors}`), h('div', { style: 'overflow-x:auto' }, tbl),
      h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap;margin-top:10px' },
        h('button', { class: 'btn', onclick: async () => { msg.replaceChildren(); try { const r = await api('/staff/import/commit', { method: 'POST', body: { rows, allow_duplicate_rows: [...allow] }, key }); toast(`${r.created.length} ${t('people')} ✓`); key = 'imp-' + idem(); render(); } catch (e) { msg.append(errBox(e)); } } }, t('importConfirm')),
        pv.errors + pv.duplicates ? h('button', { class: 'btn-light', onclick: () => downloadCsv('lightvala_import_problems.csv', [['row', 'status', 'problem', ...IMPORT_COLS], ...pv.rows.filter(r => r.status !== 'OK').map(r => [r.row, r.status, (r.errors.length ? r.errors : r.duplicate).join('; '), ...IMPORT_COLS.map(k => rows[r.row - 1]?.[k] ?? '')])]) }, t('downloadProblems')) : null));
  };
  file.addEventListener('change', async () => {
    msg.replaceChildren(); box.replaceChildren();
    const f = file.files[0]; if (!f) return;
    const grid = parseCsv(await f.text());
    if (grid.length < 2) { msg.append(errBox(new Error(t('csvEmpty')))); return; }
    const head = grid[0].map(x => x.trim().toLowerCase());
    if (!head.includes('name_hi')) { msg.append(errBox(new Error(t('csvHeader')))); return; }
    rows = grid.slice(1).map(r => Object.fromEntries(head.map((k, i) => [k, (r[i] ?? '').trim()])).valueOf()).map(o => Object.fromEntries(IMPORT_COLS.map(k => [k, o[k] ?? ''])));
    try { show(await api('/staff/import/preview', { method: 'POST', body: { rows } })); } catch (e) { msg.append(errBox(e)); }
  });
  return h('div', {}, h('p', { class: 'muted' }, t('importNote')),
    h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap' }, h('button', { class: 'btn-light', onclick: () => downloadCsv('lightvala_staff_template.csv', [IMPORT_COLS, ['रमेश', 'Ramesh', '9876543210', 'SMARTPHONE', 'ELECTRICIAN', 'PAR;Truss', '800', todayIst(), todayIst(), ''], ['भोला', '', '', 'NONE', 'GENERAL_LABOUR', '', '700', todayIst(), '', 'no phone']]) }, t('downloadTemplate')), file),
    msg, box);
}

// ---- 3-step wizard. Draft (never the PIN/password) is kept in this browser tab; one Idempotency-Key per new person.
async function staffWizardView() {
  if (!isAdmin()) { location.hash = 'staff'; return shell(empty(), t('staffAndLabour')); }
  let draft = {}; try { draft = JSON.parse(sessionStorage.getItem('lh_staff_draft') || '{}'); } catch (_) {}
  const W = S.wiz = S.wiz || { step: 1, key: 'ob-' + idem(), v: Object.assign({ phone_type: 'SMARTPHONE', staff_type: 'GENERAL_LABOUR', category: 'PERMANENT', rate: '', rate_from: todayIst(), joined_on: todayIst(), shift_preference: 'ANY', login_on: true, role: 'LABOUR', template: 'site_manager' }, draft), result: null };
  const v = W.v;
  const save = () => { const { secret, ...rest } = v; void secret; try { sessionStorage.setItem('lh_staff_draft', JSON.stringify(rest)); } catch (_) {} };
  const msg = h('div');
  const inp = (k, a = {}) => { const el = h('input', { value: v[k] ?? '', ...a }); el.addEventListener('input', () => { v[k] = a.type === 'checkbox' ? el.checked : el.value; save(); }); if (a.type === 'checkbox') { el.checked = !!v[k]; el.addEventListener('change', () => { v[k] = el.checked; save(); }); } return el; };
  const choice = (k, opts, onPick) => h('div', { class: 'choice', role: 'radiogroup' }, ...opts.map(([val, label]) => h('button', { type: 'button', role: 'radio', 'aria-checked': String(v[k] === val), class: v[k] === val ? 'btn' : 'btn-light', onclick: () => { v[k] = val; save(); onPick && onPick(); render(); } }, label)));
  const steps = h('ol', { class: 'steps' }, ...[t('stepProfile'), t('stepPay'), t('stepLogin')].map((l, i) => h('li', { class: W.step === i + 1 ? 'on' : (W.step > i + 1 ? 'done' : '') }, l)));
  if (W.result) return shell(wizardSummary(W.result), t('addStaff'));
  let body;
  if (W.step === 1) {
    body = [field(t('fullName') + ' *', inp('name_hi', { autocomplete: 'off', 'aria-required': 'true' })), field(t('nameEnglish'), inp('name_en')), field(t('displayName'), inp('display_name')),
      h('label', {}, t('phoneAvailability')), choice('phone_type', [['SMARTPHONE', '📱 ' + t('smartphone')], ['FEATURE', t('featurePhone')], ['NONE', t('noPhone')]], () => { if (v.phone_type !== 'SMARTPHONE' && v.role === 'LABOUR') v.login_on = false; }),
      v.phone_type !== 'NONE' ? field(t('phone') + ' *', inp('phone', { type: 'tel', inputmode: 'numeric', autocomplete: 'off' })) : h('p', { class: 'muted' }, t('noPhoneNote')),
      field(t('staffType'), (() => { const el = h('select', {}, ...STAFF_TYPES.map(x => h('option', { value: x, selected: v.staff_type === x }, tt('type_' + x, x)))); el.addEventListener('change', () => { v.staff_type = el.value; save(); }); return el; })()),
      field(t('skillsComma'), inp('skills', { placeholder: 'PAR, Truss, LED' })), field(t('joinedOn'), inp('joined_on', { type: 'date' })), field(t('notes'), inp('notes'))];
  } else if (W.step === 2) {
    body = [h('div', { class: 'card hint' }, t('rateRule')), field(t('ratePerShift') + ' (₹)', inp('rate', { type: 'number', inputmode: 'numeric', min: '1', placeholder: '800' })), field(t('rateFrom'), inp('rate_from', { type: 'date' })),
      h('label', {}, t('shiftPreference')), choice('shift_preference', [['ANY', t('any')], ['DAY', t('day')], ['NIGHT', t('night')]]),
      h('label', {}, t('category')), choice('category', [['PERMANENT', t('permanent')], ['TEMPORARY', t('temporary')]]),
      h('label', { class: 'row', style: 'gap:8px;margin-top:12px' }, inp('pickup_available', { type: 'checkbox' }), t('pickupAvailable'))];
  } else {
    const canLabour = v.phone_type === 'SMARTPHONE';
    const sec = inp('secret', { type: 'password', autocomplete: 'new-password', autocapitalize: 'off', inputmode: v.role === 'LABOUR' ? 'numeric' : 'text' });
    body = [h('label', { class: 'row', style: 'gap:8px' }, (() => { const c = h('input', { type: 'checkbox' }); c.checked = !!v.login_on; c.disabled = v.phone_type === 'NONE'; c.addEventListener('change', () => { v.login_on = c.checked; save(); render(); }); return c; })(), h('b', {}, t('enableLogin'))),
      v.phone_type === 'NONE' ? h('p', { class: 'muted' }, t('noLoginNoPhone')) : null];
    if (v.login_on && v.phone_type !== 'NONE') {
      if (!canLabour && v.role === 'LABOUR') v.role = 'MANAGER';
      body.push(h('label', {}, t('loginRole')), choice('role', [...(canLabour ? [['LABOUR', tt('role_LABOUR')]] : []), ['MANAGER', tt('role_MANAGER')], ['ADMIN', tt('role_ADMIN')]]),
        v.role === 'MANAGER' ? h('div', {}, h('label', {}, t('managerKind')), choice('template', [['site_manager', t('siteManager')], ['driver', t('driverRole')]]), h('p', { class: 'muted' }, v.template === 'driver' ? t('driverNote') : t('siteManagerNote'))) : null,
        v.role === 'ADMIN' ? h('div', { class: 'warn' }, t('adminWarn')) : null,
        field(v.role === 'LABOUR' ? t('firstPin') : t('firstPassword'), sec), h('p', { class: 'muted' }, v.role === 'LABOUR' ? t('pinNote') : t('passwordNote')));
    }
  }
  const back = W.step > 1 ? h('button', { class: 'btn-light', onclick: () => { W.step--; render(); } }, t('back')) : h('a', { class: 'btn-light', href: '#staff' }, t('cancel'));
  const validate = () => {
    if (W.step === 1 && !String(v.name_hi || '').trim()) return t('nameRequired');
    if (W.step === 1 && v.phone_type !== 'NONE' && !String(v.phone || '').trim()) return t('phoneRequired');
    if (W.step === 2 && v.rate !== '' && !(parseFloat(v.rate) > 0)) return t('enterAmount');
    return null;
  };
  const submit = async (confirmDup) => {
    msg.replaceChildren();
    const body = { name_hi: v.name_hi.trim(), name_en: v.name_en || null, display_name: v.display_name || null, phone_type: v.phone_type, phone: v.phone_type === 'NONE' ? null : v.phone,
      staff_type: v.staff_type, skills: String(v.skills || '').split(',').map(x => x.trim()).filter(Boolean), joined_on: v.joined_on || null, notes: v.notes || null,
      rate_paise: v.rate !== '' ? rupeesToPaise(v.rate) : null, rate_from: v.rate_from || null, shift_preference: v.shift_preference, category: v.category, pickup_available: !!v.pickup_available,
      login: v.login_on && v.phone_type !== 'NONE' ? { enabled: true, role: v.role, template: v.role === 'MANAGER' ? v.template : null, secret: v.secret || '' } : { enabled: false } };
    if (confirmDup) body.confirm_duplicate = true;
    try {
      const r = await api('/staff/onboard', { method: 'POST', body, key: W.key + (confirmDup ? '-c' : '') });
      if (r.needs_decision) {
        msg.append(h('div', { class: 'warn' }, h('b', {}, t('possibleDuplicate')), h('ul', {}, ...r.matches.map(m => h('li', {}, h('a', { href: '#staffProfile:' + m.worker.id }, `${m.worker.name_hi} (${m.worker.code})`), ' · ' + m.evidence.join('+')))),
          h('button', { class: 'btn-light btn-sm', onclick: () => submit(true) }, t('createAnyway'))));
        return;
      }
      W.result = r; v.secret = ''; try { sessionStorage.removeItem('lh_staff_draft'); } catch (_) {} render();
    } catch (e) { msg.append(errBox(e)); }
  };
  const next = W.step < 3 ? h('button', { class: 'btn', onclick: () => { const e = validate(); if (e) { msg.replaceChildren(errBox(new Error(e))); return; } W.step++; render(); } }, t('next'))
    : h('button', { class: 'btn wizard-save', onclick: () => submit(false) }, t('saveStaff'));
  return shell(h('div', { class: 'wizard' }, steps, h('div', { class: 'card' }, ...body.filter(Boolean)), h('div', { class: 'row wizard-nav' }, back, h('span', { class: 'right' }, next)), msg), t('addStaff'));
}
function wizardSummary(r) {
  const w = r.worker, u = r.user;
  const rows = [[t('employeeCode'), w.code], [t('fullName'), w.name_hi], [t('staffType'), w.staff_type ? tt('type_' + w.staff_type, w.staff_type) : '—'], [t('phone'), w.phone_type === 'NONE' ? t('noPhone') : (w.phone || '') + ' · ' + phoneIcon(w.phone_type)],
    [t('ratePerShift'), r.rate_paise ? inr(r.rate_paise) + ' (' + r.rate_from + ')' : '—'], [t('loginRole'), u ? (u.template === 'driver' ? t('driverRole') : tt('role_' + u.role, u.role)) : t('noLogin')],
    [t('loginState'), u ? t('loginReadyMustChange') : t('assistedOnly')], [t('permissions'), u && u.capabilities.length ? u.capabilities.join(', ') : '—']];
  return h('div', { class: 'card wizard-summary' }, h('h2', { style: 'margin-top:0' }, '✓ ' + t('staffCreated')),
    h('table', {}, h('tbody', {}, ...rows.map(([k, val]) => h('tr', {}, h('th', {}, k), h('td', {}, val))))),
    h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap;margin-top:14px' },
      h('button', { class: 'btn', onclick: () => { S.wiz = null; render(); } }, t('saveAndAddAnother')),
      h('a', { class: 'btn-light', href: '#staffProfile:' + w.id, onclick: () => { S.wiz = null; } }, t('openProfile')),
      h('a', { class: 'btn-light', href: '#calendar', onclick: () => { S.wiz = null; } }, t('assignDuty'))));
}

// ---- profile with tabs; every action is enforced again by the server (Admin only)
function loginActions(u, onDone) {
  const done = onDone || (() => render());
  const sec = h('input', { type: 'password', autocomplete: 'new-password', autocapitalize: 'off', placeholder: u.role === 'LABOUR' ? t('newPin') : t('newPassword'), style: 'max-width:220px' });
  const m = h('div');
  const call = async (path, body, okMsg) => { m.replaceChildren(); try { await api(path, { method: 'POST', body }); toast(okMsg || t('saved')); done(); } catch (e) { m.append(errBox(e)); } };
  return h('div', { class: 'login-actions' },
    h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap;margin-top:8px' }, sec, h('button', { class: 'btn btn-sm', onclick: () => call('/users/' + u.user_id + '/secret', { secret: sec.value }, t('resetDone')) }, u.role === 'LABOUR' ? t('resetPin') : t('resetPassword'))),
    h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap;margin-top:8px' },
      u.status === 'ACTIVE' ? h('button', { class: 'btn-light btn-sm', onclick: async () => { const why = await confirmDialog({ title: t('suspendLogin'), variant: 'destructive', confirm: t('suspendLogin'), body: LL('इस व्यक्ति का लॉगिन बंद होगा और उसके सभी सत्र खत्म होंगे। डेटा और हिसाब वैसे ही रहेंगे।', 'This login will be suspended and all its sessions ended. Data and accounts stay unchanged.'), input: { label: t('reasonPrompt') } }); if (why !== null) call('/users/' + u.user_id + '/status', { status: 'SUSPENDED', reason: why || undefined }); } }, t('suspendLogin'))
        : h('button', { class: 'btn-light btn-sm', onclick: () => call('/users/' + u.user_id + '/status', { status: 'ACTIVE' }) }, t('activateLogin')),
      u.role !== 'ADMIN' ? h('button', { class: 'btn-light btn-sm', onclick: async () => { if (await confirmDialog({ title: t('revokeDevice'), body: t('confirmRevokeDevice'), confirm: t('revokeDevice'), variant: 'destructive' })) call('/users/' + u.user_id + '/device/revoke', { reason: 'admin' }); } }, t('revokeDevice')) : null,
      u.status === 'ACTIVE' ? h('button', { class: 'btn-light btn-sm', 'data-action': 'logout-everywhere', onclick: async () => { if (await confirmDialog({ title: LL('सभी जगह से लॉगआउट', 'Log out everywhere'), variant: 'warning', confirm: LL('लॉगआउट करें', 'Log out'), body: LL('इस व्यक्ति के फ़ोन और वेबसाइट के सभी सत्र अभी खत्म होंगे। फ़ोन की मंज़ूरी बनी रहेगी; वह फिर से लॉगिन कर सकेगा।', 'All phone and website sessions of this person end now. The approved phone stays approved; they can log in again.') })) call('/users/' + u.user_id + '/sessions/revoke', {}, LL('सभी सत्र खत्म।', 'All sessions ended.')); } }, LL('सभी जगह से लॉगआउट', 'Log out everywhere')) : null,
      u.role === 'MANAGER' ? (() => { const s2 = h('select', {}, ...[['site_manager', t('siteManager')], ['driver', t('driverRole')]].map(([k, l]) => h('option', { value: k, selected: u.template === k }, l)));
        return h('span', { class: 'row', style: 'gap:6px' }, s2, h('button', { class: 'btn-light btn-sm', onclick: () => call('/users/' + u.user_id + '/capabilities', { template: s2.value }) }, t('setPermissions'))); })() : null), m);
}
async function staffProfileView() {
  if (!isAdmin()) { location.hash = 'staff'; return shell(empty(), t('staffAndLabour')); }
  const id = S.param;
  const d = await api('/staff/workers/' + id);
  const w = d.worker, u = d.user, b = d.balance || {};
  const tab = S.staffTab || 'overview';
  const tabs = h('div', { class: 'tabs', role: 'tablist' }, ...[['overview', t('overview')], ['attendance', t('attendance')], ['money', t('wagesAndAdvances')], ['access', t('devicesAndAccess')], ['audit', t('auditHistory')]]
    .map(([k, l]) => h('button', { role: 'tab', 'aria-selected': String(tab === k), class: tab === k ? 'btn btn-sm' : 'btn-light btn-sm', onclick: () => { S.staffTab = k; render(); } }, l)));
  const m = h('div');
  const post = async (path, body) => { m.replaceChildren(); try { await api(path, { method: 'POST', body }); toast(t('saved')); render(); } catch (e) { m.append(errBox(e)); } };
  let body;
  if (tab === 'overview') {
    const e = { name_hi: h('input', { value: w.name_hi }), name_en: h('input', { value: w.name_en || '' }), display_name: h('input', { value: w.display_name || '' }), notes: h('input', { value: w.notes || '' }),
      skills: h('input', { value: (w.skills || []).join(', ') }), joined_on: h('input', { type: 'date', value: w.joined_on || '' }),
      staff_type: h('select', {}, h('option', { value: '' }, '—'), ...STAFF_TYPES.map(x => h('option', { value: x, selected: w.staff_type === x }, tt('type_' + x, x)))),
      phone_type: h('select', {}, ...['SMARTPHONE', 'FEATURE', 'NONE'].map(x => h('option', { value: x, selected: w.phone_type === x }, phoneIcon(x)))) };
    const rate = h('input', { type: 'number', min: '1', inputmode: 'numeric', placeholder: d.current_rate_paise ? String(d.current_rate_paise / 100) : '800' }), rateFrom = h('input', { type: 'date', value: todayIst() });
    body = [h('div', { class: 'grid g4' }, ...[[t('employeeCode'), w.code], [t('staffType'), w.staff_type ? tt('type_' + w.staff_type, w.staff_type) : '—'], [t('phone'), (w.phone || '') + ' ' + phoneIcon(w.phone_type)], [t('ratePerShift'), d.current_rate_paise ? inr(d.current_rate_paise) : '—'], [t('joinedOn'), w.joined_on || '—'], [t('status'), tt('st_' + w.status, w.status)]].map(([k, val]) => h('div', { class: 'card' }, h('div', { class: 'muted' }, k), h('b', {}, val)))),
      h('h2', {}, t('editProfile')), h('div', { class: 'card grid g2' }, field(t('fullName'), e.name_hi), field(t('nameEnglish'), e.name_en), field(t('displayName'), e.display_name), field(t('staffType'), e.staff_type), field(t('skillsComma'), e.skills), field(t('joinedOn'), e.joined_on), field(t('phoneAvailability'), e.phone_type), field(t('notes'), e.notes),
        h('div', {}, h('button', { class: 'btn', style: 'margin-top:20px', onclick: () => post('/staff/workers/' + id + '/update', { name_hi: e.name_hi.value, name_en: e.name_en.value || null, display_name: e.display_name.value || null, notes: e.notes.value || null, staff_type: e.staff_type.value || null, skills: e.skills.value.split(',').map(x => x.trim()).filter(Boolean), joined_on: e.joined_on.value || null, phone_type: e.phone_type.value, reason: 'profile edit' }) }, t('save')))),
      h('h2', {}, t('changeRate')), h('div', { class: 'card row', style: 'gap:8px;flex-wrap:wrap;align-items:flex-end' }, field(t('ratePerShift') + ' (₹)', rate), field(t('rateFrom'), rateFrom), h('button', { class: 'btn', onclick: () => post('/workers/' + id + '/rate', { rate_paise: rupeesToPaise(rate.value), effective_from: rateFrom.value }) }, t('save')), h('p', { class: 'muted', style: 'flex-basis:100%' }, t('rateProspective'))),
      h('h2', {}, t('employment')), h('div', { class: 'card' }, w.status === 'ACTIVE'
        ? h('button', { class: 'btn-danger', onclick: async () => { const why = await confirmDialog({ title: t('deactivate'), variant: 'destructive', confirm: t('deactivate'), body: LL('यह व्यक्ति निष्क्रिय होगा (नए काम/हाज़िरी नहीं)। पुराना हिसाब, हाज़िरी और भुगतान सुरक्षित रहेंगे; बाद में फिर सक्रिय कर सकते हैं।', 'This person becomes inactive (no new work/attendance). Past accounts, attendance and payments are kept; you can reactivate later.'), input: { label: t('reasonPrompt') } }); if (why !== null) post('/staff/workers/' + id + '/status', { status: 'INACTIVE', reason: why || undefined }); } }, t('deactivate'))
        : h('button', { class: 'btn', onclick: () => post('/staff/workers/' + id + '/status', { status: 'ACTIVE', reason: 'rehire' }) }, t('rehire')), h('p', { class: 'muted' }, t('deactivateNote')))];
  } else if (tab === 'attendance') {
    body = [h('h2', {}, t('attendance')), d.attendance.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('tbody', {}, ...d.attendance.map(a => h('tr', {}, h('td', {}, a.business_date), h('td', {}, tt('shift_' + a.kind, a.kind)), h('td', {}, a.source), h('td', {}, statusPill(a.status))))))) : empty(),
      h('h2', {}, t('workHistory')), d.jobs.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('tbody', {}, ...d.jobs.map(j => h('tr', {}, h('td', {}, j.business_date), h('td', {}, tt('shift_' + j.kind, j.kind)), h('td', {}, j.name_hi + ' · ' + j.code)))))) : empty()];
  } else if (tab === 'money') {
    body = [h('div', { class: 'grid g4' }, ...[[b.gross_earned_paise, t('earned')], [b.wage_paid_paise, t('wagePaid')], [b.pending_wages_paise, t('wagesPayable')], [b.advance_outstanding_paise, t('advanceOutstanding')], [b.net_due_after_advance_paise, t('netDue')]].map(([v2, l]) => h('div', { class: 'card' }, h('div', { class: 'kpi', style: 'font-size:22px' }, inr(v2), h('small', {}, l))))),
      h('div', { class: 'row', style: 'margin-top:10px' }, h('a', { class: 'btn-light', href: '#payroll', onclick: () => { S.payWorker = id; } }, t('settlement'))),
      h('h2', {}, t('rateHistory')), h('div', { class: 'card' }, h('table', {}, h('tbody', {}, ...d.rates.map(r2 => h('tr', {}, h('td', {}, r2.effective_from), h('td', {}, inr(r2.rate_paise))))))),
      h('h2', {}, t('advRequests')), d.advances.length ? h('div', { class: 'card' }, h('table', {}, h('tbody', {}, ...d.advances.map(a => h('tr', {}, h('td', {}, fmtTime(a.created_at)), h('td', {}, inr(a.amount_paise)), h('td', {}, statusPill(a.paid ? 'PAID' : a.status))))))) : empty()];
  } else if (tab === 'access') {
    if (u) body = [h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, u.phone), h('span', { class: 'right' }, rolePill(u))), h('div', { class: 'muted' }, (u.capabilities || []).join(', ') || '—'), u.must_change ? h('div', { class: 'muted' }, t('mustChangePending')) : null, loginActions(u)),
      h('h2', {}, t('devices')), d.devices.length ? h('div', { class: 'card' }, h('table', {}, h('tbody', {}, ...d.devices.map(x => h('tr', {}, h('td', {}, x.device_label || x.platform), h('td', {}, statusPill(x.status)), h('td', {}, fmtTime(x.requested_at))))))) : empty(),
      d.devices.some(x => x.status === 'PENDING') ? h('a', { class: 'btn', href: '#devices' }, t('devicesPending')) : null];
    else {
      const ph = h('input', { type: 'tel', inputmode: 'numeric', value: w.phone || '' }), sec = h('input', { type: 'password', autocomplete: 'new-password' });
      const kind = h('select', {}, h('option', { value: 'LABOUR' }, tt('role_LABOUR')), h('option', { value: 'site_manager' }, t('siteManager')), h('option', { value: 'driver' }, t('driverRole')));
      body = [h('div', { class: 'card' }, h('p', {}, t('noLoginYet')), h('div', { class: 'grid g4' }, field(t('loginRole'), kind), field(t('phone'), ph), field(t('firstPinOrPassword'), sec)),
        h('button', { class: 'btn', style: 'margin-top:10px', onclick: () => kind.value === 'LABOUR' ? post('/workers/' + id + '/link-login', { phone: ph.value, pin: sec.value, pin_must_change: true })
          : post('/staff', { role: 'MANAGER', template: kind.value, name: w.display_name || w.name_hi, phone: ph.value, password: sec.value, worker_id: id }) }, t('enableLogin')))];
    }
  } else {
    body = [d.audit.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('tbody', {}, ...d.audit.map(a => h('tr', {}, h('td', {}, fmtTime(a.at)), h('td', {}, tt('audit_' + a.action, a.action)), h('td', {}, a.by), h('td', { class: 'muted audit-detail' }, auditText(a.detail))))))) : empty()];
  }
  return shell(h('div', {}, h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap' }, h('a', { href: '#staff' }, '← ' + t('staffAndLabour')), h('span', { class: 'pill ' + (w.status === 'ACTIVE' ? 'p-green' : 'p-grey') }, tt('st_' + w.status, w.status)), rolePill(u ? { ...u } : null)),
    tabs, h('div', { style: 'margin-top:12px' }, ...body.filter(Boolean)), m), (w.display_name || w.name_hi) + ' · ' + w.code);
}
function auditText(det) {
  if (!det || typeof det !== 'object') return '';
  if (det.changes) return Object.entries(det.changes).map(([k, c]) => `${k}: ${c.old ?? '—'} → ${c.new ?? '—'}`).join('; ') + (det.reason ? ` (${det.reason})` : '');
  return Object.entries(det).filter(([k, x]) => x !== null && x !== '' && !/secret|pin|password/i.test(k)).map(([k, x]) => `${k}: ${typeof x === 'object' ? JSON.stringify(x) : x}`).join('; ');
}

// ---------------------------------------------------------------- Labour self-service on the website (own data only)
// The server allows a Labour WEB session only these reads + advance request + PIN change (AuthService::LABOUR_WEB_ROUTES).
// Duty, GPS, attendance marking, voice reports and photos stay on the one Admin-approved phone (Lighthouse app).
const isLabour = () => S.user?.role === 'LABOUR';
const LNAV = [['home', '⌂', 'home', () => true], ['myAttendance', '☑', 'attendance', () => true], ['myMoney', '₹', 'myMoney', () => true], ['myJobs', '▦', 'myJobs', () => true], ['myRequests', '✎', 'myRequests', () => true], ['myPin', '🔑', 'changePassword', () => true]];
const curNav = () => isLabour() ? LNAV : NAV;
const statusPill = st => h('span', { class: 'pill ' + ({ APPROVED: 'p-green', PAID: 'p-green', PENDING: 'p-orange', PENDING_VERIFICATION: 'p-orange', REJECTED: 'p-grey' }[st] || 'p-grey') }, t('st_' + st) !== 'st_' + st ? t('st_' + st) : st);
function appOnlyNote() { return h('div', { class: 'warn app-only', style: 'margin-top:12px' }, t('labourAppOnly')); }
async function labourHomeView() {
  const d = await api('/me/dashboard');
  const on = d.duty && d.duty.status && d.duty.status !== 'OFF_DUTY';
  const b = d.balance || {};
  const out = [
    h('div', { class: 'card hero' }, h('div', { class: 'muted' }, d.today), h('div', { class: 'kpi' }, on ? t('dutyOn') : t('dutyOff')), h('div', { class: 'muted' }, t('dutyFromApp'))),
    h('div', { class: 'grid g4', style: 'margin-top:14px' },
      h('a', { class: 'card big-tile', href: '#myMoney' }, h('div', { class: 'kpi' }, inr(b.net_due_after_advance_paise), h('small', {}, t('myNetDue')))),
      h('a', { class: 'card big-tile', href: '#myAttendance' }, h('div', { class: 'kpi' }, String(d.approved_days_this_month ?? 0), h('small', {}, t('daysThisMonth')))),
      h('a', { class: 'card big-tile', href: '#myAttendance' }, h('div', { class: 'kpi' }, String(d.attendance_pending_verification ?? 0), h('small', {}, t('attendancePending')))),
      h('a', { class: 'card big-tile', href: '#myMoney' }, h('div', { class: 'kpi' }, inr(b.advance_outstanding_paise), h('small', {}, t('advanceOutstanding'))))),
    h('h2', {}, t('todayWork')),
    (d.today_jobs || []).length ? h('div', { class: 'grid g2' }, ...d.today_jobs.map(jobCard)) : empty(),
  ];
  if (d.next_job) out.push(h('h2', {}, t('nextJob')), h('div', { class: 'card' }, h('b', {}, d.next_job.name_hi || d.next_job.name_en), h('div', { class: 'muted' }, `${d.next_job.business_date} · ${t('shift_' + d.next_job.kind)} · ${d.next_job.code}`)));
  out.push(appOnlyNote());
  return shell(h('div', {}, ...out), t('labourDashboard'));
}
function jobCard(j) {
  return h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, (S.lang === 'hi' ? j.name_hi : j.name_en) || j.name_hi), h('span', { class: 'pill p-purple right' }, t('shift_' + j.kind))),
    h('div', { class: 'muted' }, `${j.business_date} · ${j.code}${j.title ? ' · ' + j.title : ''}`), j.address ? h('div', { class: 'muted' }, j.address) : null);
}
async function myAttendanceView() {
  const d = await api('/me/attendance');
  const rows = (d.attendance || []).map(a => h('tr', {}, h('td', {}, a.business_date), h('td', {}, t('shift_' + a.shift)), h('td', {}, statusPill(a.status))));
  return shell(h('div', {}, rows.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, t('date')), h('th', {}, t('shift')), h('th', {}, t('status')))), h('tbody', {}, ...rows))) : empty(), appOnlyNote()), t('attendance'));
}
async function myMoneyView() {
  const [L, A] = await Promise.all([api('/me/ledger'), api('/me/advances')]);
  const b = L.balance || {};
  const msg = h('div');
  const amt = h('input', { type: 'number', inputmode: 'numeric', min: '1', step: '1', placeholder: '₹', 'aria-label': t('advanceAmount'), class: 'big-input' });
  const ask = async () => {
    msg.replaceChildren();
    const rupees = parseInt(amt.value, 10);
    if (!(rupees > 0)) { msg.append(errBox(new Error(t('enterAmount')))); return; }
    if (!(await confirmDialog({ title: t('requestAdvance'), variant: 'money', confirm: t('requestAdvance'), body: t('confirmAdvance').replace('{amount}', inr(rupees * 100)) }))) return;
    try { await api('/me/advances', { method: 'POST', body: { amount_paise: rupees * 100, client_submission_id: 'web-' + idem() } }); toast(t('advanceSent')); render(); } catch (e) { msg.append(errBox(e)); }
  };
  const quick = [500, 1000, 2000].map(v => h('button', { class: 'btn-light', onclick: () => { amt.value = String(v); } }, inr(v * 100)));
  const tx = (L.transactions || []).slice().reverse().slice(0, 60).map(x => h('tr', {}, h('td', {}, x.date), h('td', {}, t('tx_' + x.kind) !== 'tx_' + x.kind ? t('tx_' + x.kind) : x.kind),
    h('td', {}, x.effect_on_pending_wages_paise ? inr(x.effect_on_pending_wages_paise) : ''), h('td', {}, x.effect_on_advance_paise ? inr(x.effect_on_advance_paise) : '')));
  const adv = (A.advance_requests || []).map(a => h('tr', {}, h('td', {}, fmtTime(a.created_at)), h('td', {}, inr(a.amount_paise)), h('td', {}, statusPill(a.paid ? 'PAID' : a.status))));
  return shell(h('div', {},
    h('div', { class: 'grid g4' }, ...[[b.gross_earned_paise, t('earned')], [b.wage_paid_paise, t('wagePaid')], [b.pending_wages_paise, t('wagesPayable')], [b.advance_outstanding_paise, t('advanceOutstanding')], [b.net_due_after_advance_paise, t('myNetDue')]]
      .map(([v, l]) => h('div', { class: 'card' }, h('div', { class: 'kpi', style: 'font-size:22px' }, inr(v), h('small', {}, l))))),
    h('h2', {}, t('askAdvance')),
    h('div', { class: 'card' }, h('p', { class: 'muted' }, t('askAdvanceNote')), h('div', { class: 'row', style: 'gap:8px;flex-wrap:wrap' }, ...quick), amt,
      h('button', { class: 'btn', style: 'width:100%;margin-top:12px', onclick: ask }, t('sendRequest')), msg),
    h('h2', {}, t('myAdvanceRequests')), adv.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('tbody', {}, ...adv))) : empty(),
    h('h2', {}, t('myTransactions')), tx.length ? h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, t('date')), h('th', {}, ''), h('th', {}, t('wagesPayable')), h('th', {}, t('advance')))), h('tbody', {}, ...tx))) : empty()
  ), t('myMoney'));
}
async function myJobsView() {
  const d = await api('/me/jobs');
  const today = todayIst();
  const up = (d.jobs || []).filter(j => j.business_date >= today), past = (d.jobs || []).filter(j => j.business_date < today).reverse();
  return shell(h('div', {}, h('h2', {}, t('upcoming')), up.length ? h('div', { class: 'grid g2' }, ...up.map(jobCard)) : empty(),
    h('h2', {}, t('previousJobs')), past.length ? h('div', { class: 'grid g2' }, ...past.map(jobCard)) : empty()), t('myJobs'));
}
async function myPinView() {
  const cur = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'current-password' }), n1 = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'new-password' }), n2 = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'new-password' });
  const msg = h('div');
  return shell(h('div', { class: 'card', style: 'max-width:420px' }, field(t('currentPassword'), cur), field(t('newPin'), n1), field(t('repeatPassword'), n2),
    h('button', { class: 'btn', style: 'width:100%;margin-top:14px', onclick: async () => {
      msg.replaceChildren();
      if (n1.value !== n2.value) { msg.append(errBox(new Error(t('mismatch')))); return; }
      try { await api('/auth/secret/change', { method: 'POST', body: { current: cur.value, new: n1.value } }); toast(t('saved')); location.hash = 'home'; } catch (e) { msg.append(errBox(e)); }
    } }, t('save')), msg,
    h('button', { class: 'btn-light', style: 'width:100%;margin-top:14px', 'data-action': 'logout-others', onclickBusy: async () => {
      if (!(await confirmDialog({ title: LL('बाकी सब जगह से लॉगआउट', 'Log out other sessions'), body: LL('इस ब्राउज़र को छोड़कर आपके सभी सत्र (दूसरे फ़ोन/कंप्यूटर) खत्म होंगे।', 'All your sessions except this browser end now.'), confirm: LL('लॉगआउट करें', 'Log out') }))) return;
      try { const r = await api('/auth/logout-all', { method: 'POST', body: {} }); toast(LL(`${r.sessions_revoked} सत्र खत्म।`, `${r.sessions_revoked} session(s) ended.`)); } catch (e) { msg.append(errBox(e)); }
    } }, LL('बाकी सब जगह से लॉगआउट', 'Log out other sessions'))), t('changePassword'));
}
const LVIEWS = { home: labourHomeView, myAttendance: myAttendanceView, myMoney: myMoneyView, myJobs: myJobsView, myPin: myPinView, myRequests: myRequestsView };

// ---------------------------------------------------------------- SaaS platform console (same website, separate operator login)
async function papi(path, opts = {}) {
  const headers = { Accept: 'application/json', Authorization: 'Bearer ' + S.ptoken };
  if (opts.body !== undefined) headers['Content-Type'] = 'application/json';
  if ((opts.method || 'GET') === 'POST') headers['Idempotency-Key'] = idem();
  const r = await fetch(API + path, { method: opts.method || 'GET', headers, body: opts.body !== undefined ? JSON.stringify(opts.body) : undefined });
  let j = {}; try { j = await r.json(); } catch (_) {}
  if (r.status === 401) { platformLogout(false); throw new Error(t('login')); }
  if (!r.ok || j.ok === false) { const e = new Error((S.lang === 'hi' ? j.error?.message_hi : j.error?.message_en) || ('HTTP ' + r.status)); e.code = j.error?.code; throw e; }
  return j.data;
}
function platformLogout(callServer = true) {
  if (callServer && S.ptoken) fetch(API + '/platform/logout', { method: 'POST', headers: { Authorization: 'Bearer ' + S.ptoken, 'Idempotency-Key': idem() } }).catch(() => {});
  S.ptoken = null; sessionStorage.removeItem('lh_ptoken'); location.hash = 'home'; S.route = 'home'; render();
}
async function platformView() {
  const d = await papi('/platform/tenants');
  const msg = h('div');
  const inp = (k, a = {}) => h('input', { name: k, autocapitalize: 'off', autocorrect: 'off', spellcheck: 'false', ...a });
  const f = { slug: inp('slug', { placeholder: 'my-firm' }), name_hi: inp('name_hi'), name_en: inp('name_en'), admin_name: inp('admin_name'), admin_phone: inp('admin_phone', { type: 'tel', inputmode: 'numeric' }), admin_password: inp('admin_password', { type: 'password', autocomplete: 'new-password' }), trial_days: inp('trial_days', { type: 'number', min: '0', max: '365', value: '0' }) };
  const create = async () => {
    msg.replaceChildren();
    try {
      const body = Object.fromEntries(Object.entries(f).map(([k, el]) => [k, el.value.trim()]));
      body.trial_days = parseInt(body.trial_days || '0', 10) || 0;
      await papi('/platform/tenants', { method: 'POST', body }); toast(t('saved')); render();
    } catch (e) { msg.append(errBox(e)); }
  };
  const setStatus = async (id, status) => { try { await papi(`/platform/tenants/${id}/status`, { method: 'POST', body: { status } }); toast(t('saved')); render(); } catch (e) { toast(e.message); } };
  const rows = d.tenants.map(x => h('tr', {}, h('td', {}, x.slug), h('td', {}, (S.lang === 'hi' ? x.name_hi : x.name_en) || x.name_en), h('td', {}, h('span', { class: 'pill ' + (x.status === 'ACTIVE' ? 'p-green' : 'p-orange') }, x.status)),
    h('td', {}, x.plan || '—'), h('td', {}, x.service_expires_at ? fmtTime(x.service_expires_at) : '—'), h('td', {}, String(x.users)),
    h('td', {}, x.status === 'ACTIVE' ? h('button', { class: 'btn-light btn-sm', onclick: async () => { if (await confirmDialog({ title: t('suspend') + ' · ' + x.slug, body: t('confirmSuspend'), confirm: t('suspend'), variant: 'destructive' })) setStatus(x.id, 'SUSPENDED'); } }, t('suspend')) : h('button', { class: 'btn-sm', onclick: () => setStatus(x.id, 'ACTIVE') }, t('activate')))));
  return h('div', { class: 'platform' },
    h('div', { class: 'top' }, h('h1', {}, t('platformConsole')), h('div', { class: 'row' }, langSwitch(), h('button', { class: 'btn-light btn-sm', onclick: () => platformLogout() }, t('logout')))),
    h('p', { class: 'muted' }, t('platformNote')),
    h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...['firmCode', 'firmName', 'status', 'plan', 'expires', 'users', ''].map(k => h('th', {}, k ? t(k) : '')))), h('tbody', {}, ...rows))),
    h('h2', {}, t('newFirm')),
    h('div', { class: 'card grid g2' }, field(t('firmCode'), f.slug), field(t('trialDays'), f.trial_days), field(t('firmNameHi'), f.name_hi), field(t('firmNameEn'), f.name_en),
      field(t('adminName'), f.admin_name), field(t('phone'), f.admin_phone), field(t('adminFirstPassword'), f.admin_password),
      h('div', {}, h('button', { class: 'btn', style: 'width:100%;margin-top:22px', onclick: create }, t('createFirm')), msg)));
}


// ---------------------------------------------------------------- v0.7.3 Admin Control Center pages (finance postings, masters, audit)
const LL = (hi, en) => S.lang === 'hi' ? hi : en;
/** CSV with formula-injection protection (cells starting with = + - @ are prefixed with '). */
function downloadCsv(name, header, rows) {
  const cell = v => { let x = v === null || v === undefined ? '' : String(v); if (/^[=+\-@\t\r]/.test(x)) x = "'" + x; return '"' + x.replace(/"/g, '""') + '"'; };
  const csv = '﻿' + [header, ...rows].map(r => r.map(cell).join(',')).join('\r\n');
  const a = h('a', { href: URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' })), download: name });
  document.body.append(a); a.click(); setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 0);
}
/** Two-step confirm (no browser dialogs): first click shows the summary, second click posts. */
function confirmButton(label, summary, run) {
  const box = h('div');
  let armed = false, busy = false;
  const btn = h('button', { type: 'button', class: 'btn', onclick: async () => {
    if (busy) return;
    const sm = summary();
    if (sm instanceof Error) { box.replaceChildren(errBox(sm)); return; }
    if (!armed) { armed = true; btn.textContent = LL('पक्का करें ✓', 'Confirm ✓'); box.replaceChildren(h('div', { class: 'warn' }, sm)); return; }
    busy = true; btn.disabled = true;
    try { await run(); box.replaceChildren(h('p', { class: 'pill p-green' }, t('saved'))); armed = false; btn.textContent = label; }
    catch (e) { box.replaceChildren(errBox(e)); }
    finally { busy = false; btn.disabled = false; }
  } }, label);
  return [btn, box, () => { armed = false; btn.textContent = label; box.replaceChildren(); }];
}
const MONEY_ACCTS = ['CASH', 'BANK', 'UPI', 'CARD'];
const EXP_CATS = ['FUEL', 'FOOD', 'TOLL', 'VEHICLE_HIRE', 'RENTAL', 'REPAIR', 'PURCHASE', 'MISC'];
function paiseFrom(v) { const p = rupeesToPaise(v); return Number.isSafeInteger(p) && p > 0 && p <= 10_000_000_000 ? p : null; }

async function financeView() {
  const L = await api('/lookups').catch(() => ({ parties: [] }));
  const parties = L.parties || [];
  const type = h('select', {}, ...[['client-invoice', LL('ग्राहक बिल (उधार)', 'Client invoice')], ['client-receipt', LL('ग्राहक से पैसा मिला', 'Client receipt')],
    ['vendor-bill', LL('वेंडर बिल (उधार)', 'Vendor bill')], ['vendor-payment', LL('वेंडर को भुगतान', 'Vendor payment')], ['transfer', LL('खाते से खाते में', 'Transfer')],
    ...(isAdmin() ? [['opening', LL('शुरुआती बैलेंस', 'Opening balance')]] : [])].map(([v, l]) => h('option', { value: v }, l)));
  const party = h('select', {}), amount = h('input', { type: 'text', inputmode: 'decimal', placeholder: '₹' });
  const acct = h('select', {}, ...MONEY_ACCTS.map(x => h('option', { value: x }, x))), to = h('select', {}, ...MONEY_ACCTS.map(x => h('option', { value: x, selected: x === 'BANK' }, x)));
  const cat = h('select', {}, ...EXP_CATS.map(x => h('option', { value: x }, x)));
  const date = h('input', { type: 'date', value: todayIst() }), memo = h('input', { type: 'text', maxlength: '255' });
  const fParty = field(LL('पार्टी', 'Party'), party), fAcct = field(t('account'), acct), fTo = field(LL('किस खाते में', 'To account'), to), fCat = field(LL('खर्च का प्रकार', 'Category'), cat);
  const refresh = () => {
    const k = type.value, kind = k.startsWith('client') ? 'CLIENT' : k.startsWith('vendor') ? 'VENDOR' : null;
    party.replaceChildren(...parties.filter(x => x.kind === kind).map(x => h('option', { value: x.id }, x.name)));
    fParty.hidden = !kind; fAcct.hidden = !['client-receipt', 'vendor-payment', 'opening', 'transfer'].includes(k); fTo.hidden = k !== 'transfer'; fCat.hidden = k !== 'vendor-bill';
    fAcct.querySelector('label').textContent = k === 'transfer' ? LL('किस खाते से', 'From account') : t('account');
    reset();
  };
  let key = idem();
  const body = () => {
    const k = type.value, p = paiseFrom(amount.value);
    const b = { amount_paise: p, date: date.value, memo: memo.value.trim() || undefined };
    if (!fParty.hidden) b.party_id = party.value;
    if (k === 'client-receipt' || k === 'vendor-payment' || k === 'opening') b.account = acct.value;
    if (k === 'transfer') { b.from = acct.value; b.to = to.value; }
    if (k === 'vendor-bill') b.category = cat.value;
    return b;
  };
  const [postBtn, postBox, reset] = confirmButton(LL('दर्ज करें', 'Post'), () => {
    const b = body();
    if (!b.amount_paise) return new Error(LL('सही राशि भरें (₹)।', 'Enter a valid amount (₹).'));
    if (!fParty.hidden && !b.party_id) return new Error(LL('पहले Masters में पार्टी जोड़ें।', 'Add the party in Masters first.'));
    if (b.from && b.from === b.to) return new Error(LL('दोनों खाते अलग चुनें।', 'Choose two different accounts.'));
    return `${type.selectedOptions[0].textContent} · ${inr(b.amount_paise)} · ${b.date}${b.party_id ? ' · ' + party.selectedOptions[0].textContent : ''}${b.account ? ' · ' + b.account : ''}${b.from ? ` · ${b.from} → ${b.to}` : ''}`;
  }, async () => { await api('/finance/' + type.value, { method: 'POST', key, body: body() }); key = idem(); amount.value = ''; memo.value = ''; });
  [type, party, amount, acct, to, cat, date, memo].forEach(el => el.addEventListener('input', reset));
  type.addEventListener('change', refresh); refresh();
  const postCard = h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, LL('लेन-देन दर्ज करें', 'Record a transaction')),
    h('p', { class: 'muted' }, LL('हर एंट्री डबल-एंट्री जर्नल में जाती है; गलती हो तो Admin “उलटें” से उल्टी एंट्री बनाते हैं — असली एंट्री कभी मिटती नहीं।', 'Every entry goes to the double-entry journal; mistakes are reversed by the Admin with a reversal entry — never deleted.')),
    h('div', { class: 'grid g4' }, field(t('kind'), type), fParty, field(LL('राशि ₹', 'Amount ₹'), amount), fAcct, fTo, fCat, field(t('date'), date), field(LL('नोट', 'Memo'), memo)), postBtn, postBox);
  // party ledger
  const lp = h('select', {}, h('option', { value: '' }, '—'), ...parties.map(x => h('option', { value: x.kind + ':' + x.id }, `${x.name} (${x.kind === 'CLIENT' ? LL('ग्राहक', 'client') : LL('वेंडर', 'vendor')})`)));
  const lOut = h('div');
  lp.addEventListener('change', async () => {
    if (!lp.value) { lOut.replaceChildren(); return; }
    const [k, id] = lp.value.split(':');
    try {
      const d = await api(`/finance/party/${k}/${id}`);
      const bal = k === 'CLIENT' ? d.balance_paise : -d.balance_paise;
      lOut.replaceChildren(h('p', {}, h('b', {}, (k === 'CLIENT' ? LL('ग्राहक से बाकी', 'Receivable') : LL('वेंडर को देना बाकी', 'Payable')) + ': ' + inr(bal))),
        d.entries.length ? h('div', { style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...[t('date'), t('kind'), LL('खाता', 'Account'), t('in'), t('out')].map(x => h('th', {}, x)))),
          h('tbody', {}, ...d.entries.map(e => h('tr', {}, h('td', {}, e.occurred_on), h('td', {}, e.kind), h('td', {}, e.account), h('td', { class: 'num' }, +e.debit_paise ? inr(+e.debit_paise) : ''), h('td', { class: 'num' }, +e.credit_paise ? inr(+e.credit_paise) : '')))))) : empty());
    } catch (e) { lOut.replaceChildren(errBox(e)); }
  });
  const ledgerCard = h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', { style: 'margin-top:0' }, LL('पार्टी खाता (लेजर)', 'Party ledger')), lp, lOut);
  // month P&L + trial balance (Admin)
  let reports = null;
  if (isAdmin()) {
    const month = h('input', { type: 'month', value: todayIst().slice(0, 7) }), pOut = h('div');
    const showPnl = async () => { try { const d = await api('/finance/pnl?month=' + month.value); pOut.replaceChildren(h('p', {}, `${LL('आमदनी', 'Income')}: ${inr(d.income_paise)} · ${LL('खर्च', 'Expenses')}: ${inr(Object.values(d.expenses_paise).reduce((a, b) => a + b, 0))} · `, h('b', {}, `${LL('मुनाफ़ा', 'Profit')}: ${inr(d.profit_paise)}`)),
      h('div', { class: 'muted' }, Object.entries(d.expenses_paise).map(([k, v]) => `${k} ${inr(v)}`).join(' · '))); } catch (e) { pOut.replaceChildren(errBox(e)); } };
    month.addEventListener('change', showPnl); setTimeout(showPnl, 0);
    const tb = await api('/finance/trial-balance').catch(e => ({ error: e }));
    reports = h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', { style: 'margin-top:0' }, LL('महीने का नफ़ा-नुकसान', 'Monthly P&L')), month, pOut,
      h('h3', {}, LL('ट्रायल बैलेंस', 'Trial balance')), tb.error ? errBox(tb.error) : h('p', {}, `Dr ${inr(tb.total_dr)} · Cr ${inr(tb.total_cr)} · `, h('span', { class: 'pill ' + (tb.balanced ? 'p-green' : 'p-orange') }, tb.balanced ? LL('बराबर ✓', 'Balanced ✓') : LL('बराबर नहीं!', 'NOT balanced!'))));
  }
  return shell(h('div', {}, postCard, ledgerCard, reports), t('finance'));
}

async function mastersView() {
  const L = await api('/lookups');
  const inp = (attrs = {}) => h('input', { type: 'text', ...attrs });
  const form = (title, fields, path, mk, list) => {
    let key = idem(); const msg = h('div'); let busy = false;
    const btn = h('button', { type: 'button', class: 'btn btn-sm', onclick: async () => {
      if (busy) return; const b = mk(); if (b instanceof Error) { msg.replaceChildren(errBox(b)); return; }
      busy = true; btn.disabled = true; msg.replaceChildren();
      try { await api(path, { method: 'POST', key, body: b }); key = idem(); toast(t('saved')); render(); } catch (e) { msg.replaceChildren(errBox(e)); } finally { busy = false; btn.disabled = false; }
    } }, LL('जोड़ें', 'Add'));
    return h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, title), h('div', { class: 'grid g2' }, ...fields), btn, msg,
      h('div', { class: 'muted', style: 'margin-top:8px' }, list.length ? list.slice(0, 50).join(' · ') : t('noItems')));
  };
  const req = (v, name) => v.trim() ? v.trim() : new Error(LL(`${name} भरें।`, `${name} is required.`));
  const vHi = inp({ maxlength: '160' }), vEn = inp({ maxlength: '160' }), vLat = inp({ inputmode: 'decimal' }), vLng = inp({ inputmode: 'decimal' }), vRad = h('input', { type: 'number', min: '30', max: '5000', value: '150' });
  const pKind = h('select', {}, h('option', { value: 'CLIENT' }, LL('ग्राहक', 'Client')), h('option', { value: 'VENDOR' }, LL('वेंडर', 'Vendor'))), pName = inp({ maxlength: '160' }), pPhone = inp({ inputmode: 'tel', maxlength: '20' });
  const iSku = inp({ maxlength: '40' }), iHi = inp({ maxlength: '120' }), iEn = inp({ maxlength: '120' }), iUnit = inp({ maxlength: '12', value: 'pcs' });
  const iCat = h('select', {}, ...['PAR', 'MOVING_HEAD', 'LED', 'TRUSS', 'RIGGING', 'CABLE', 'POWER', 'CONTROLLER', 'DMX', 'JHALAR', 'DECOR', 'ACCESSORY'].map(x => h('option', { value: x }, x)));
  const hReg = inp({ maxlength: '20', placeholder: 'RJ02AB1234' }), hLabel = inp({ maxlength: '80' });
  const num = (v, lo, hi) => { if (!v.trim()) return undefined; const n = Number(v); return Number.isFinite(n) && n >= lo && n <= hi ? n : NaN; };
  return shell(h('div', { class: 'grid g2' },
    form(LL('जगह / वेन्यू', 'Venue'), [field(LL('नाम (हिंदी)', 'Name (Hindi)'), vHi), field(LL('नाम (English)', 'Name (English)'), vEn), field(LL('अक्षांश (lat)', 'Latitude'), vLat), field(LL('देशांतर (lng)', 'Longitude'), vLng), field(LL('दायरा (मीटर)', 'Radius (m)'), vRad)], '/venues', () => {
      const a = req(vHi.value, LL('हिंदी नाम', 'Hindi name')); if (a instanceof Error) return a; const lat = num(vLat.value, -90, 90), lng = num(vLng.value, -180, 180);
      if (Number.isNaN(lat) || Number.isNaN(lng) || (lat === undefined) !== (lng === undefined)) return new Error(LL('lat/lng दोनों सही भरें या दोनों खाली छोड़ें।', 'Enter both lat/lng correctly, or neither.'));
      return { name_hi: a, name_en: vEn.value.trim() || a, lat, lng, radius_m: parseInt(vRad.value, 10) || undefined };
    }, (L.venues || []).map(v => v.name_hi)),
    form(LL('ग्राहक / वेंडर', 'Client / vendor'), [field(t('kind'), pKind), field(LL('नाम', 'Name'), pName), field(t('phone'), pPhone)], '/parties', () => {
      const n = req(pName.value, LL('नाम', 'Name')); return n instanceof Error ? n : { kind: pKind.value, name: n, phone: pPhone.value.trim() || undefined };
    }, (L.parties || []).map(p => `${p.name} (${p.kind === 'CLIENT' ? LL('ग्राहक', 'client') : LL('वेंडर', 'vendor')})`)),
    form(LL('सामान (आइटम)', 'Item'), [field('SKU', iSku), field(LL('नाम (हिंदी)', 'Name (Hindi)'), iHi), field(LL('नाम (English)', 'Name (English)'), iEn), field(LL('प्रकार', 'Category'), iCat), field(LL('इकाई', 'Unit'), iUnit)], '/items', () => {
      const sku = req(iSku.value, 'SKU'); if (sku instanceof Error) return sku; const hi = req(iHi.value, LL('हिंदी नाम', 'Hindi name')); if (hi instanceof Error) return hi;
      return { sku, name_hi: hi, name_en: iEn.value.trim() || hi, category: iCat.value, unit: iUnit.value.trim() || undefined };
    }, (L.items || []).map(i => `${i.name_hi} (${i.sku})`)),
    form(LL('गाड़ी', 'Vehicle'), [field(LL('गाड़ी नंबर', 'Registration no.'), hReg), field(LL('नाम/मॉडल', 'Label'), hLabel)], '/vehicles', () => {
      const r = req(hReg.value, LL('गाड़ी नंबर', 'Registration no.')); return r instanceof Error ? r : { reg_no: r.toUpperCase().replace(/\s+/g, ''), label: hLabel.value.trim() || undefined };
    }, (L.vehicles || []).map(v => v.reg_no + (v.label ? ' · ' + v.label : '')))), t('masters'));
}

async function auditView() {
  const d = await api('/admin/audit');
  const q = h('input', { type: 'search', placeholder: LL('खोजें (जैसे secret, finance, device)', 'Filter (e.g. secret, finance, device)') });
  const body = h('tbody');
  const draw = () => {
    const f = q.value.trim().toLowerCase();
    const rows = d.audit.filter(r => !f || (r.action + ' ' + r.entity_type).toLowerCase().includes(f));
    body.replaceChildren(...rows.map(r => h('tr', {}, h('td', {}, fmtTime(r.created_at)), h('td', {}, r.action), h('td', { class: 'muted' }, r.entity_type || ''), h('td', { class: 'muted', style: 'max-width:340px;overflow-wrap:anywhere' }, (r.detail_json || '').slice(0, 220)))));
  };
  q.addEventListener('input', draw); draw();
  const csv = h('button', { type: 'button', class: 'btn-light btn-sm', onclick: () => downloadCsv('lightvala_audit.csv', ['time_utc', 'action', 'entity', 'entity_id', 'detail'], d.audit.map(r => [r.created_at, r.action, r.entity_type, r.entity_id, r.detail_json])) }, 'CSV ⬇');
  return shell(h('div', { class: 'card', style: 'overflow-x:auto' }, h('div', { class: 'row' }, q, h('span', { class: 'right' }, csv)), h('p', { class: 'muted' }, LL('सिर्फ़ इसी फर्म के आख़िरी 300 बदलाव। PIN/पासवर्ड कभी दर्ज नहीं होते।', 'Last 300 changes of this firm only. PINs/passwords are never recorded.')),
    h('table', {}, h('thead', {}, h('tr', {}, ...[t('date'), LL('काम', 'Action'), LL('किस पर', 'Entity'), LL('विवरण', 'Detail')].map(x => h('th', {}, x)))), body)), t('auditLog'));
}

// ---------------------------------------------------------------- v0.7.5 Labour 360: Admin Labour Control Center
// One page, tabs: overview · attendance review · Day/Night rates · tiffin · corrections · work updates · rules.
// Every number and action comes from the server, which re-checks role, firm and site scope (nothing is UI-only).
const FLAG_HI = { LATE: ['देर से', 'Late'], EARLY_LEAVE: ['जल्दी गया', 'Left early'], UNASSIGNED_SITE: ['बिना असाइन साइट', 'Unassigned site'], MOCK_GPS: ['नकली GPS शक', 'Mock GPS'], NO_GPS: ['बिना GPS', 'No GPS'],
  GPS_FAR: ['GPS दूर', 'GPS far'], ASSISTED: ['मदद से हाज़िरी', 'Assisted'], AUTO_OFF: ['अपने आप बंद', 'Auto off'], NO_MANAGER_ON_SITE: ['साइट पर मैनेजर नहीं', 'No manager on site'], MULTI_SITE: ['एक से ज़्यादा साइट', 'Multi-site'] };
const flagText = f => FLAG_HI[f] ? LL(FLAG_HI[f][0], FLAG_HI[f][1]) : f;
const ST_HI = { PENDING_VERIFICATION: ['जाँच बाकी', 'Pending'], APPROVED: ['मंज़ूर', 'Approved'], REJECTED: ['अस्वीकार', 'Rejected'], SUBMITTED: ['भेजी गई', 'Submitted'], UNDER_REVIEW: ['जाँच में', 'Under review'],
  NEEDS_INFO: ['जानकारी चाहिए', 'Needs info'], CLOSED: ['बंद', 'Closed'], RECORDED: ['दर्ज', 'Recorded'], VERIFIED: ['जाँचा', 'Verified'], CONFLICT: ['अलग-अलग जानकारी', 'Conflict'], NEEDS_CORRECTION: ['सुधार चाहिए', 'Needs correction'] };
const stText = s => ST_HI[s] ? LL(ST_HI[s][0], ST_HI[s][1]) : s;
const stPill = s => h('span', { class: 'pill ' + ({ APPROVED: 'p-green', VERIFIED: 'p-green', REJECTED: 'p-red', CONFLICT: 'p-red', NEEDS_INFO: 'p-orange', NEEDS_CORRECTION: 'p-orange' }[s] || 'p-grey') }, stText(s));
const shiftText = k => k === 'NIGHT' ? LL('रात', 'Night') : (k === 'DAY' ? LL('दिन', 'Day') : (k || ''));
const LTABS = [['overview', () => can('attendance.approve'), ['सारांश', 'Overview']], ['review', () => can('attendance.approve'), ['हाज़िरी जाँच', 'Attendance review']],
  ['rates', () => isAdmin(), ['दिन/रात दर', 'Day/Night rates']], ['meals', () => can('food.confirm'), ['टिफिन', 'Tiffin']], ['disputes', () => isAdmin(), ['शिकायतें', 'Corrections']],
  ['work', () => can('work.verify'), ['काम अपडेट', 'Work updates']], ['rules', () => isAdmin(), ['नियम व सूचना', 'Rules & alerts']]];

async function labourView() {
  const tabs = LTABS.filter(x => x[1]());
  const tab = tabs.some(x => x[0] === S.param) ? S.param : tabs[0]?.[0];
  const bar = h('div', { class: 'tabs', role: 'tablist', 'aria-label': t('labourCenter') }, ...tabs.map(([k, , l]) =>
    h('a', { role: 'tab', href: '#labour:' + k, 'aria-selected': String(tab === k), class: tab === k ? 'btn btn-sm' : 'btn-light btn-sm' }, LL(l[0], l[1]))));
  const body = await ({ overview: lcOverview, review: lcReview, rates: lcRates, meals: lcMeals, disputes: lcDisputes, work: lcWork, rules: lcRules }[tab] || (async () => empty()))();
  return shell(h('div', {}, bar, h('div', { style: 'margin-top:12px' }, body)), t('labourCenter'));
}

async function lcOverview() {
  const date = S.lcDate || todayIst();
  const d = await api('/labour/overview?date=' + encodeURIComponent(date));
  const pick = h('input', { type: 'date', value: date, onchange: e => { S.lcDate = e.target.value; render(); } });
  const tile = (n, label, href, money) => h(href ? 'a' : 'div', { class: 'card' + (href ? ' dashboard-link' : ''), href: href || null }, h('div', { class: 'kpi', style: money ? 'font-size:22px' : null }, money ? inr(n) : String(n ?? 0), h('small', {}, label)));
  const tiles = [tile(d.active_workers, LL('सक्रिय लेबर', 'Active workers')), tile(d.scheduled_day, LL('आज दिन शिफ्ट', 'Day shift scheduled')), tile(d.scheduled_night, LL('आज रात शिफ्ट', 'Night shift scheduled')),
    tile(d.on_duty_now, LL('अभी ड्यूटी पर', 'On duty now'), can('map.view') ? '#map' : null), tile(d.location_stale, LL('लोकेशन पुरानी (15 मिनट+)', 'Location stale (15 min+)')),
    tile(d.attendance_pending, LL('हाज़िरी जाँच बाकी', 'Attendance pending'), '#labour:review'), tile(d.meal_conflicts, LL('टिफिन में फर्क', 'Tiffin conflicts'), can('food.confirm') ? '#labour:meals' : null),
    tile(d.work_updates_pending, LL('काम अपडेट जाँच बाकी', 'Work updates to review'), can('work.verify') ? '#labour:work' : null)];
  if (d.wages_outstanding_paise !== undefined) tiles.push(tile(d.wages_outstanding_paise, LL('बाकी मजदूरी (कुल)', 'Wages outstanding (total)'), '#payroll', true), tile(d.unpaid_workers, LL('जिनका भुगतान बाकी', 'Workers with unpaid wages'), '#payroll'), tile(d.advance_requests_pending, LL('एडवांस अनुरोध', 'Advance requests'), '#payroll'));
  if (d.disputes_open !== undefined) tiles.push(tile(d.disputes_open, LL('खुली शिकायतें', 'Open corrections'), '#labour:disputes'));
  return h('div', {}, h('div', { class: 'row' }, field(t('date'), pick), h('span', { class: 'muted' }, d.scope === 'FIRM' ? LL('पूरी फर्म', 'Whole firm') : LL('सिर्फ़ आपकी साइटें', 'Only your sites'))),
    h('div', { class: 'grid g4', style: 'margin-top:12px' }, ...tiles),
    h('p', { class: 'muted' }, LL('GPS सिर्फ़ सबूत है — हाज़िरी और मजदूरी हमेशा मंज़ूरी के बाद ही बनती है। ओवरटाइम और टिफिन कटौती मालिक की नीति तय होने तक बंद हैं।', 'GPS is supporting evidence only — attendance and wages are created only after approval. Overtime and tiffin deductions stay off until the owner sets a policy.')));
}

async function lcReview() {
  const f = S.lcReview || (S.lcReview = { status: 'PENDING_VERIFICATION', from: '', to: '', shift: '', flag: '', q: '' });
  const qs = new URLSearchParams(Object.entries(f).filter(([, v]) => v)).toString();
  const d = await api('/labour/attendance-review?limit=200&' + qs);
  const sel = (key, opts, label) => field(label, h('select', { onchange: e => { f[key] = e.target.value; render(); } }, ...opts.map(([v, l]) => h('option', { value: v, selected: f[key] === v ? true : null }, l))));
  const q = h('input', { type: 'search', value: f.q, placeholder: LL('नाम या कोड', 'Name or code') });
  q.addEventListener('change', () => { f.q = q.value.trim(); render(); });
  const filters = h('div', { class: 'row staff-filters' },
    sel('status', [['PENDING_VERIFICATION', stText('PENDING_VERIFICATION')], ['APPROVED', stText('APPROVED')], ['REJECTED', stText('REJECTED')], ['ALL', LL('सभी', 'All')]], LL('स्थिति', 'Status')),
    sel('shift', [['', LL('दोनों शिफ्ट', 'Both shifts')], ['DAY', shiftText('DAY')], ['NIGHT', shiftText('NIGHT')]], LL('शिफ्ट', 'Shift')),
    sel('flag', [['', LL('कोई भी', 'Any')], ...Object.keys(FLAG_HI).map(k => [k, flagText(k)])], t('flags')),
    field(LL('से', 'From'), h('input', { type: 'date', value: f.from, onchange: e => { f.from = e.target.value; render(); } })),
    field(LL('तक', 'To'), h('input', { type: 'date', value: f.to, onchange: e => { f.to = e.target.value; render(); } })),
    field(t('search'), q));
  const msg = h('div');
  const decide = async (a, decision) => {
    msg.replaceChildren();
    let body = { decision, version: a.version };
    if (decision === 'approve') {
      const flagged = a.all_flags.some(x => x !== 'MULTI_SITE');
      if (flagged || a.needs_admin) {
        const frac = await confirmDialog({ title: LL('हाज़िरी मंज़ूर करें', 'Approve attendance'), variant: 'money', confirm: t('approve'),
          body: LL(`${a.worker_name} · ${a.business_date} ${shiftText(a.shift_kind)} · झंडे: ${a.all_flags.map(flagText).join(', ') || '—'}। पूरी शिफ्ट = 1, आधी = 0.5। 1 से कम पर कारण अगले कदम में।`, `${a.worker_name} · ${a.business_date} ${shiftText(a.shift_kind)} · flags: ${a.all_flags.map(flagText).join(', ') || '—'}. Full shift = 1, half = 0.5. Below 1 needs a reason next.`),
          input: { label: LL('शिफ्ट का हिस्सा (0.25–1)', 'Payable fraction (0.25–1)'), placeholder: '1', required: true, min: 1 } });
        if (frac === null) return;
        const n = parseFloat(frac);
        if (!(n >= 0.25 && n <= 1)) { msg.append(errBox(new Error(LL('0.25 से 1 के बीच लिखें', 'Enter a value between 0.25 and 1')))); return; }
        body.payable_fraction = n;
        if (n < 1) {
          const r = await confirmDialog({ title: LL('आधी/कम शिफ्ट का कारण', 'Reason for partial shift'), variant: 'money', confirm: t('approve'), body: LL('लेबर को यही कारण दिखेगा।', 'The worker sees this reason.'),
            input: { label: t('reason'), required: true, min: 3, max: 255 } });
          if (r === null) return;
          body.reason = r;
        }
      } else body.payable_fraction = 1;
    } else {
      const r = await confirmDialog({ title: decision === 'correct' ? LL('हाज़िरी सुधारें (एडमिन)', 'Correct attendance (Admin)') : LL('हाज़िरी अस्वीकार करें', 'Reject attendance'), variant: 'destructive',
        confirm: decision === 'correct' ? LL('सुधार करें', 'Correct') : t('reject'),
        body: decision === 'correct' ? LL('पहले की मजदूरी उलटी एंट्री से हटेगी (मूल रिकॉर्ड रहेगा), फिर नए हिस्से से दोबारा एक बार बनेगी। हिस्सा खाली = अस्वीकार।', 'The earlier wage is reversed by a compensating entry (original kept) and re-accrued once with the new fraction. Empty fraction = reject.')
          : LL(`${a.worker_name} · ${a.business_date} ${shiftText(a.shift_kind)} — कोई मजदूरी नहीं बनेगी।`, `${a.worker_name} · ${a.business_date} ${shiftText(a.shift_kind)} — no wage will be created.`),
        input: { label: t('reason'), required: true, min: 3, max: 255 } });
      if (r === null) return;
      body.reason = r;
      if (decision === 'correct') {
        const frac = await confirmDialog({ title: LL('नया शिफ्ट हिस्सा', 'New payable fraction'), variant: 'money', confirm: t('save'), body: LL('0.25–1 लिखें। खाली छोड़ें = अस्वीकार।', 'Enter 0.25–1. Leave empty = reject.'), input: { label: LL('हिस्सा', 'Fraction'), placeholder: '1' } });
        if (frac === null) return;
        if (frac !== '') { const n = parseFloat(frac); if (!(n >= 0.25 && n <= 1)) { msg.append(errBox(new Error(LL('0.25 से 1 के बीच लिखें', 'Enter a value between 0.25 and 1')))); return; } body.payable_fraction = n; }
      }
    }
    try { await api('/attendance/' + a.id + '/decide', { method: 'POST', body }); toast(t('saved')); render(); }
    catch (e) { msg.append(errBox(e)); if (e.code === 'stale_version') setTimeout(render, 1200); }
  };
  const rows = d.attendance.map(a => h('tr', {},
    h('td', {}, h('b', {}, a.worker_name), h('div', { class: 'muted' }, a.worker_code)),
    h('td', {}, a.business_date, ' ', shiftText(a.shift_kind)),
    h('td', {}, a.segments.map(s => s.code).join(' → ') || '—'),
    h('td', {}, h('span', { class: 'pill p-grey' }, a.source)),
    h('td', {}, ...a.all_flags.map(x => h('span', { class: 'pill ' + (x === 'MULTI_SITE' ? 'p-purple' : 'p-orange'), style: 'margin:1px' }, flagText(x)))),
    h('td', {}, stPill(a.status), a.decision_reason ? h('div', { class: 'muted' }, a.decision_reason) : null),
    h('td', { class: 'num' }, a.earning ? inr(a.earning.amount_paise) : '—', a.earning ? h('div', { class: 'muted' }, `${inr(a.earning.rate_paise)} × ${a.earning.fraction} · ${a.earning.rate_source === 'WORKER' ? LL('सामान्य दर', 'general rate') : shiftText(a.earning.rate_source.replace('SHIFT_', '')) + ' ' + LL('दर', 'rate')}`) : null),
    h('td', {}, h('div', { class: 'row' },
      a.status === 'PENDING_VERIFICATION' ? h('button', { class: 'btn btn-sm', onclickBusy: () => decide(a, 'approve') }, t('approve')) : null,
      a.status === 'PENDING_VERIFICATION' ? h('button', { class: 'btn-danger btn-sm', onclickBusy: () => decide(a, 'reject') }, t('reject')) : null,
      a.status !== 'PENDING_VERIFICATION' && isAdmin() ? h('button', { class: 'btn-light btn-sm', onclickBusy: () => decide(a, 'correct') }, LL('सुधार', 'Correct')) : null))));
  const csv = h('button', { type: 'button', class: 'btn-light btn-sm', onclick: () => downloadCsv('lightvala_attendance.csv', ['date', 'shift', 'worker_code', 'worker', 'sites', 'source', 'flags', 'status', 'fraction', 'amount_rupees', 'rate_source'],
    d.attendance.map(a => [a.business_date, a.shift_kind, a.worker_code, a.worker_name, a.segments.map(s => s.code).join(' > '), a.source, a.all_flags.join(' '), a.status, a.payable_fraction ?? '', a.earning ? (a.earning.amount_paise / 100).toFixed(2) : '', a.earning?.rate_source || ''])) }, 'CSV ⬇');
  return h('div', {}, filters, msg, h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('div', { class: 'row' }, h('span', { class: 'muted' }, `${d.attendance.length}${d.has_more ? '+' : ''} ${LL('रिकॉर्ड', 'records')}`), h('span', { class: 'right' }, csv)),
    rows.length ? h('table', {}, h('thead', {}, h('tr', {}, ...[t('name'), t('date'), t('site'), t('source'), t('flags'), LL('स्थिति', 'Status'), LL('मजदूरी', 'Wage'), ''].map(x => h('th', {}, x)))), h('tbody', {}, ...rows)) : empty()));
}

async function lcRates() {
  const ws = (await api('/workers?category=ALL')).workers;
  const sel = h('select', { onchange: e => { S.lcRateWorker = e.target.value; render(); } }, h('option', { value: '' }, LL('लेबर चुनें', 'Choose worker')), ...ws.map(w => h('option', { value: w.id, selected: S.lcRateWorker === w.id ? true : null }, `${w.name_hi} · ${w.code}`)));
  const out = [h('div', { class: 'card' }, field(LL('लेबर', 'Worker'), sel), h('p', { class: 'muted' }, LL('दिन और रात की दर अलग रख सकते हैं। नियम: उस तारीख पर लागू दिन/रात दर → नहीं तो सामान्य दर → नहीं तो मंज़ूरी रुकेगी। नई दर पुरानी मंज़ूर/भुगतान हुई मजदूरी कभी नहीं बदलती।', 'Day and Night rates can differ. Rule: the Day/Night rate in force on that date → else the general rate → else approval is refused. A new rate never re-prices approved or paid wages.')))];
  if (!S.lcRateWorker) return h('div', {}, ...out);
  const r = await api('/workers/' + S.lcRateWorker + '/rates');
  const cur = k => r.current[k] ? `${inr(r.current[k].rate_paise)} (${r.current[k].source === 'WORKER' ? LL('सामान्य', 'general') : shiftText(k)} · ${r.current[k].effective_from})` : LL('दर नहीं', 'No rate');
  const kind = h('select', {}, h('option', { value: 'DAY' }, shiftText('DAY')), h('option', { value: 'NIGHT' }, shiftText('NIGHT')), h('option', { value: '' }, LL('सामान्य (दोनों)', 'General (both)')));
  const amt = h('input', { type: 'number', min: '1', step: '1', inputmode: 'numeric', placeholder: '800' });
  const from = h('input', { type: 'date', value: todayIst() });
  const note = h('input', { type: 'text', maxlength: '255' });
  const msg = h('div');
  const save = async () => {
    msg.replaceChildren();
    const p = rupeesToPaise(amt.value);
    if (!(p >= 100)) { msg.append(errBox(new Error(LL('सही रुपये लिखें', 'Enter a valid amount')))); return; }
    const ok = await confirmDialog({ title: LL('नई मजदूरी दर', 'New wage rate'), variant: 'money', confirm: t('save'),
      body: LL(`${inr(p)} प्रति ${kind.value ? shiftText(kind.value) + ' शिफ्ट' : 'शिफ्ट (दिन व रात)'}, ${from.value} से। इससे पहले की मंज़ूर मजदूरी नहीं बदलेगी।`, `${inr(p)} per ${kind.value ? shiftText(kind.value) + ' shift' : 'shift (Day and Night)'}, from ${from.value}. Wages approved before this are not changed.`) });
    if (!ok) return;
    try { await api('/workers/' + S.lcRateWorker + '/rate', { method: 'POST', body: { rate_paise: p, effective_from: from.value, shift_kind: kind.value || undefined, note: note.value.trim() || undefined } }); toast(t('saved')); render(); }
    catch (e) { msg.append(errBox(e)); }
  };
  out.push(h('div', { class: 'grid g2', style: 'margin-top:12px' }, h('div', { class: 'card' }, h('div', { class: 'kpi', style: 'font-size:22px' }, cur('DAY'), h('small', {}, LL('आज दिन की दर', 'Day rate today')))), h('div', { class: 'card' }, h('div', { class: 'kpi', style: 'font-size:22px' }, cur('NIGHT'), h('small', {}, LL('आज रात की दर', 'Night rate today'))))),
    h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', {}, LL('दर बदलें', 'Set a rate')), h('div', { class: 'grid g2' }, field(LL('शिफ्ट', 'Shift'), kind), field(LL('रुपये प्रति शिफ्ट', 'Rupees per shift'), amt), field(LL('किस तारीख से', 'Effective from'), from), field(LL('नोट (वैकल्पिक)', 'Note (optional)'), note)),
      h('div', { class: 'row', style: 'margin-top:10px' }, h('button', { class: 'btn', onclickBusy: save }, t('save'))), msg),
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('h2', {}, LL('दर का इतिहास', 'Rate history')), h('table', {}, h('thead', {}, h('tr', {}, ...[LL('से', 'From'), LL('शिफ्ट', 'Shift'), LL('दर', 'Rate'), LL('नोट', 'Note'), LL('कब डाला', 'Added')].map(x => h('th', {}, x)))),
      h('tbody', {}, ...r.rates.map(x => h('tr', {}, h('td', {}, x.effective_from), h('td', {}, x.shift_kind ? shiftText(x.shift_kind) : LL('सामान्य', 'General')), h('td', { class: 'num' }, inr(x.rate_paise)), h('td', { class: 'muted' }, x.note || ''), h('td', { class: 'muted' }, fmtTime(x.created_at))))))));
  return h('div', {}, ...out);
}

async function lcMeals() {
  const date = S.lcMealDate || todayIst();
  const d = await api('/labour/meals?date=' + encodeURIComponent(date));
  const msg = h('div');
  const act = async (m, decision) => {
    msg.replaceChildren();
    let note = null;
    if (decision === 'reject') { note = await confirmDialog({ title: LL('टिफिन एंट्री अस्वीकार', 'Reject tiffin entry'), variant: 'destructive', confirm: t('reject'), body: `${m.worker_name} · ${m.meal === 'MORNING' ? LL('सुबह', 'Morning') : LL('शाम', 'Evening')}`, input: { label: t('reason'), required: true, min: 3 } }); if (note === null) return; }
    let received;
    if (m.status === 'CONFLICT' && decision === 'verify') {
      const yes = await confirmDialog({ title: LL('सही जानकारी चुनें', 'Choose the correct answer'), variant: 'info', confirm: LL('हाँ, टिफिन मिला', 'Yes, received'), body: LL('लेबर और सुपरवाइज़र की जानकारी अलग है। रद्द = "नहीं मिला" चुनने के लिए फिर से खोलें।', 'Worker and supervisor reports differ. Cancel to choose "not received" instead.') });
      if (!yes) { const no = await confirmDialog({ title: LL('नहीं मिला दर्ज करें?', 'Record not received?'), variant: 'info', confirm: LL('नहीं मिला', 'Not received'), body: m.worker_name }); if (!no) return; received = false; } else received = true;
    }
    try { await api('/labour/meals/' + m.id + '/verify', { method: 'POST', body: { decision, version: m.version, note: note || undefined, received } }); toast(t('saved')); render(); } catch (e) { msg.append(errBox(e)); }
  };
  const pick = h('input', { type: 'date', value: date, onchange: e => { S.lcMealDate = e.target.value; render(); } });
  return h('div', {}, h('div', { class: 'row' }, field(t('date'), pick), h('span', { class: 'muted' }, LL('टिफिन मजदूरी से नहीं कटता (नीति तय होने तक)।', 'Tiffin is never deducted from wages (until a policy is set).'))), msg,
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('h2', {}, LL('साइट मिलान', 'Site reconciliation')),
      d.by_site.length ? h('table', {}, h('thead', {}, h('tr', {}, ...[t('site'), LL('लेबर सुबह', 'Workers morning'), LL('लेबर शाम', 'Workers evening'), LL('साइट पर मिले बैच', 'Site batches received')].map(x => h('th', {}, x)))),
        h('tbody', {}, ...d.by_site.map(s => h('tr', {}, h('td', {}, s.site_code || LL('साइट नहीं', 'No site')), h('td', { class: 'num' }, s.workers_morning), h('td', { class: 'num' }, s.workers_evening), h('td', { class: 'muted' }, Object.entries(s.site_received_batches).map(([k, v]) => `${k}: ${v}`).join(' · ') || '—'))))) : empty()),
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('h2', {}, LL('हर लेबर का टिफिन', 'Per-worker tiffin')),
      d.meals.length ? h('table', {}, h('thead', {}, h('tr', {}, ...[t('name'), LL('समय', 'Meal'), LL('मिला?', 'Received?'), t('source'), LL('स्थिति', 'Status'), ''].map(x => h('th', {}, x)))),
        h('tbody', {}, ...d.meals.map(m => h('tr', {}, h('td', {}, h('b', {}, m.worker_name), h('div', { class: 'muted' }, m.worker_code)), h('td', {}, m.meal === 'MORNING' ? LL('सुबह', 'Morning') : LL('शाम', 'Evening')),
          h('td', {}, m.received ? '✓' : '✗', m.reports.length ? h('div', { class: 'muted' }, m.reports.map(r => `${r.source}: ${r.received ? '✓' : '✗'}`).join(' · ')) : null), h('td', {}, m.source), h('td', {}, stPill(m.status), m.review_note ? h('div', { class: 'muted' }, m.review_note) : null),
          h('td', {}, ['RECORDED', 'CONFLICT'].includes(m.status) ? h('div', { class: 'row' }, h('button', { class: 'btn btn-sm', onclickBusy: () => act(m, 'verify') }, LL('सही', 'Verify')), h('button', { class: 'btn-danger btn-sm', onclickBusy: () => act(m, 'reject') }, t('reject'))) : null))))) : empty()));
}

async function lcDisputes() {
  const st = S.lcDispStatus || 'OPEN';
  const d = await api('/labour/disputes?status=' + st);
  const msg = h('div');
  const act = async (x, action, label) => {
    msg.replaceChildren();
    let reason;
    if (action !== 'review') {
      reason = await confirmDialog({ title: label, variant: action === 'reject' ? 'destructive' : 'info', confirm: label,
        body: LL('लेबर को यही कारण दिखेगा। "मंज़ूर" से हाज़िरी/पैसा अपने आप नहीं बदलता — सुधार "हाज़िरी जाँच" या कैशबुक की उलटी एंट्री से करें।', 'The worker sees this reason. "Approve" does not change attendance or money by itself — correct it in Attendance review or with a cashbook reversal.'),
        input: { label: t('reason'), required: true, min: 3, max: 500 } });
      if (reason === null) return;
    }
    try { await api('/labour/disputes/' + x.id + '/decide', { method: 'POST', body: { action, version: x.version, reason } }); toast(t('saved')); render(); } catch (e) { msg.append(errBox(e)); }
  };
  const filter = h('select', { onchange: e => { S.lcDispStatus = e.target.value; render(); } }, ...[['OPEN', LL('खुली', 'Open')], ['APPROVED', stText('APPROVED')], ['REJECTED', stText('REJECTED')], ['CLOSED', stText('CLOSED')], ['ALL', LL('सभी', 'All')]].map(([v, l]) => h('option', { value: v, selected: st === v ? true : null }, l)));
  const btn = (x, a, l, cls = 'btn-light btn-sm') => h('button', { class: cls, onclickBusy: () => act(x, a, l) }, l);
  return h('div', {}, h('div', { class: 'row' }, field(LL('स्थिति', 'Status'), filter), h('span', { class: 'muted' }, LL(`जवाब का समय: ${d.sla_hours} घंटे (देर होने पर सिर्फ़ निशान, अपने आप मंज़ूरी नहीं)`, `Response time: ${d.sla_hours} h (late = marker only, never auto-approved)`))), msg,
    d.disputes.length ? h('div', { class: 'grid g2', style: 'margin-top:12px' }, ...d.disputes.map(x => h('div', { class: 'card' },
      h('div', { class: 'row' }, h('b', {}, x.worker_name), h('span', { class: 'muted' }, x.worker_code), h('span', { class: 'right' }, stPill(x.status)), x.overdue ? h('span', { class: 'pill p-red' }, LL('देर', 'Overdue')) : null),
      h('div', { class: 'muted' }, `${x.category === 'ATTENDANCE' ? LL('हाज़िरी', 'Attendance') : LL('पैसे', 'Money')} · ${x.business_date || ''} ${shiftText(x.shift_kind)}`),
      h('p', {}, x.message), x.requested_change ? h('p', { class: 'muted' }, LL('माँग: ', 'Asks: ') + x.requested_change) : null,
      h('ul', { class: 'muted' }, ...x.events.map(e => h('li', {}, `${stText(e.to_status)} · ${fmtTime(e.created_at)}${e.note ? ' — ' + e.note : ''}`))),
      h('div', { class: 'row' }, ...({ SUBMITTED: [['review', LL('जाँच शुरू', 'Start review')], ['need_info', LL('जानकारी माँगें', 'Ask for info')], ['approve', t('approve')], ['reject', t('reject')]],
        UNDER_REVIEW: [['need_info', LL('जानकारी माँगें', 'Ask for info')], ['approve', t('approve')], ['reject', t('reject')]], NEEDS_INFO: [['approve', t('approve')], ['reject', t('reject')], ['close', LL('बंद करें', 'Close')]],
        APPROVED: [['close', LL('बंद करें', 'Close')]], REJECTED: [['close', LL('बंद करें', 'Close')]] }[x.status] || []).map(([a, l]) => btn(x, a, l, a === 'approve' ? 'btn btn-sm' : (a === 'reject' ? 'btn-danger btn-sm' : 'btn-light btn-sm'))))))) : empty());
}

async function lcWork() {
  const st = S.lcWorkStatus || 'SUBMITTED';
  const d = await api('/labour/work-updates?status=' + st);
  const msg = h('div');
  const KIND = { WORK_STARTED: ['काम शुरू', 'Work started'], WORK_DONE: ['काम पूरा', 'Work done'], MATERIAL_RECEIVED: ['सामान मिला', 'Material received'], MATERIAL_RETURNED: ['सामान लौटाया', 'Material returned'], PHOTO: ['फोटो', 'Photo'], NOTE: ['बात', 'Note'] };
  const act = async (u, decision) => {
    msg.replaceChildren();
    let note;
    if (decision === 'needs_correction') { note = await confirmDialog({ title: LL('सुधार माँगें', 'Ask for correction'), variant: 'warning', confirm: LL('भेजें', 'Send'), body: LL('लेबर को यही दिखेगा।', 'The worker sees this.'), input: { label: LL('क्या सुधारना है', 'What to fix'), required: true, min: 3 } }); if (note === null) return; }
    try { await api('/labour/work-updates/' + u.id + '/decide', { method: 'POST', body: { decision, version: u.version, note } }); toast(t('saved')); render(); } catch (e) { msg.append(errBox(e)); }
  };
  const filter = h('select', { onchange: e => { S.lcWorkStatus = e.target.value; render(); } }, ...[['SUBMITTED', stText('SUBMITTED')], ['APPROVED', stText('APPROVED')], ['NEEDS_CORRECTION', stText('NEEDS_CORRECTION')], ['ALL', LL('सभी', 'All')]].map(([v, l]) => h('option', { value: v, selected: st === v ? true : null }, l)));
  return h('div', {}, h('div', { class: 'row' }, field(LL('स्थिति', 'Status'), filter), h('span', { class: 'muted' }, LL('मंज़ूरी से स्टॉक या पैसा नहीं बदलता।', 'Approving never moves stock or money.'))), msg,
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, d.work_updates.length ? h('table', {}, h('thead', {}, h('tr', {}, ...[t('name'), t('site'), LL('क्या', 'What'), LL('बात', 'Note'), LL('कब', 'When'), LL('स्थिति', 'Status'), ''].map(x => h('th', {}, x)))),
      h('tbody', {}, ...d.work_updates.map(u => h('tr', {}, h('td', {}, h('b', {}, u.worker_name), h('div', { class: 'muted' }, u.worker_code)), h('td', {}, u.site_code || '—'), h('td', {}, KIND[u.kind] ? LL(KIND[u.kind][0], KIND[u.kind][1]) : u.kind),
        h('td', {}, u.note || '', u.media_id ? h('div', {}, h('a', { href: '#', onclick: async ev => { ev.preventDefault(); try { const m = await api('/media/' + u.media_id + '/url'); window.open(m.url, '_blank', 'noopener'); } catch (e) { msg.append(errBox(e)); } } }, LL('फोटो देखें', 'View photo'))) : null),
        h('td', { class: 'muted' }, fmtTime(u.created_at)), h('td', {}, stPill(u.status), u.review_note ? h('div', { class: 'muted' }, u.review_note) : null),
        h('td', {}, u.status === 'SUBMITTED' ? h('div', { class: 'row' }, h('button', { class: 'btn btn-sm', onclickBusy: () => act(u, 'approve') }, t('approve')), h('button', { class: 'btn-light btn-sm', onclickBusy: () => act(u, 'needs_correction') }, LL('सुधार', 'Fix'))) : null))))) : empty()));
}

async function lcRules() {
  const d = await api('/admin/labour-settings');
  const s = d.settings;
  const chk = (key, label) => { const i = h('input', { type: 'checkbox', checked: s[key] ? true : null, 'data-key': key }); return h('label', { class: 'row' }, i, label); };
  const num = (key, label, min, max) => field(label, h('input', { type: 'number', min: String(min), max: String(max), value: String(s[key]), 'data-key': key }));
  const time = (key, label) => field(label, h('input', { type: 'time', value: s[key], 'data-key': key }));
  const GROUP = { attendance_pending: ['हाज़िरी जाँच बाकी (स्टाफ़)', 'Attendance waiting (staff)'], attendance_decision: ['हाज़िरी का फ़ैसला (लेबर)', 'Attendance decision (worker)'], advance: ['एडवांस', 'Advances'], payment: ['भुगतान', 'Payments'],
    duty_reminder: ['शिफ्ट खत्म — ड्यूटी बंद याद', 'Shift end reminder'], duty_auto_off: ['ड्यूटी अपने आप/एडमिन से बंद', 'Duty auto/admin off'], dispute: ['शिकायत', 'Corrections'], meal: ['टिफिन में फर्क', 'Tiffin conflict'], work_update: ['काम अपडेट', 'Work updates'], expense: ['खर्च', 'Expenses'], material: ['सामान', 'Material'] };
  const rules = h('tbody', {}, ...d.groups.map(g => { const r = s.notify[g] || {}; return h('tr', { 'data-group': g }, h('td', {}, GROUP[g] ? LL(GROUP[g][0], GROUP[g][1]) : g),
    h('td', {}, h('input', { type: 'checkbox', checked: r.enabled === false ? null : true, 'data-f': 'enabled', 'aria-label': LL('चालू', 'Enabled') })),
    h('td', {}, h('input', { type: 'number', min: '0', max: '1440', value: String(r.cooldown_min || 0), 'data-f': 'cooldown_min', style: 'max-width:110px', 'aria-label': LL('दोबारा भेजने से पहले मिनट', 'Cooldown minutes') }))); }));
  const form = h('div', { class: 'card' }, h('h2', {}, LL('लेबर नीति', 'Labour policy')),
    chk('manager_can_approve_clean', LL('मैनेजर अपनी साइट की साफ़ (बिना झंडे) हाज़िरी मंज़ूर कर सकते हैं', 'Managers may approve clean (unflagged) attendance of their own sites')),
    chk('meal_self_report', LL('लेबर खुद "टिफिन मिला" बता सकते हैं', 'Workers may report their own tiffin')),
    h('div', { class: 'grid g2' }, num('dispute_sla_hours', LL('शिकायत का जवाब (घंटे)', 'Correction response time (hours)'), 1, 720), num('meal_backdate_days', LL('टिफिन कितने दिन पीछे तक', 'Tiffin back-dating (days)'), 0, 7)),
    h('h2', {}, LL('शांत समय', 'Quiet hours')), chk('quiet_enabled', LL('शांत समय में सूचना सिर्फ़ ऐप में (फोन पर आवाज़ नहीं)', 'During quiet hours notices stay in the app only')),
    h('div', { class: 'grid g2' }, time('quiet_start', LL('से', 'From')), time('quiet_end', LL('तक', 'To'))),
    h('h2', {}, LL('सूचना नियम', 'Notification rules')), h('p', { class: 'muted' }, LL('एक ही बात बार-बार न भेजने के लिए "मिनट" डालें। सुरक्षा/लॉगिन/फोन की सूचनाएँ हमेशा जाती हैं।', 'Set minutes to avoid repeats. Security / login / device notices are always sent.')),
    h('div', { style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...[LL('किसकी सूचना', 'Notice'), LL('चालू', 'On'), LL('दोबारा भेजने से पहले (मिनट)', 'Cooldown (min)')].map(x => h('th', {}, x)))), rules)));
  const msg = h('div');
  const save = async () => {
    msg.replaceChildren();
    const out = { notify: {} };
    form.querySelectorAll('[data-key]').forEach(i => { out[i.dataset.key] = i.type === 'checkbox' ? i.checked : (i.type === 'number' ? parseInt(i.value, 10) : i.value); });
    rules.querySelectorAll('tr').forEach(tr => { out.notify[tr.dataset.group] = { enabled: tr.querySelector('[data-f=enabled]').checked, cooldown_min: parseInt(tr.querySelector('[data-f=cooldown_min]').value || '0', 10) }; });
    const ok = await confirmDialog({ title: LL('नियम सेव करें?', 'Save rules?'), variant: 'warning', confirm: t('save'), body: LL('बदलाव तुरंत लागू होंगे और ऑडिट में पहले/बाद के साथ दर्ज होंगे।', 'Changes apply immediately and are audited with before/after.') });
    if (!ok) return;
    try { await api('/admin/labour-settings', { method: 'POST', body: { version: d.version, settings: out } }); toast(t('saved')); render(); }
    catch (e) { msg.append(errBox(e)); if (e.code === 'stale_version') msg.append(h('button', { class: 'btn-light btn-sm', onclick: render }, LL('नई सेटिंग खोलें', 'Reload settings'))); }
  };
  const fixed = h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', {}, LL('तय नीतियाँ (बदल नहीं सकते)', 'Fixed policies (not editable)')), h('ul', {},
    h('li', {}, LL('ओवरटाइम: बंद — मालिक की नीति तय होने तक', 'Overtime: off — until the owner sets a policy')), h('li', {}, LL('टिफिन से मजदूरी कटौती: बंद', 'Tiffin wage deduction: off')),
    h('li', {}, LL('ड्यूटी बंद होने पर GPS: हमेशा बंद', 'GPS when off duty: always off')), h('li', {}, LL('आधी शिफ्ट: एडमिन हिस्सा व कारण तय करते हैं', 'Half shift: Admin sets fraction and reason'))));
  const hist = h('div', { class: 'card', style: 'margin-top:12px' }, h('h2', {}, LL('बदलाव का इतिहास', 'Change history')), d.history.length ? h('ul', {}, ...d.history.map(x => h('li', {}, `${fmtTime(x.at)} · v${x.detail.version}`))) : empty());
  return h('div', {}, form, h('div', { class: 'row', style: 'margin-top:12px' }, h('button', { class: 'btn', onclickBusy: save }, t('save')), h('span', { class: 'muted' }, 'v' + d.version)), msg, fixed, hist);
}

// ---- labour (web): own correction requests only
async function myRequestsView() {
  const d = await api('/me/disputes');
  const cat = h('select', {}, h('option', { value: 'ATTENDANCE' }, LL('हाज़िरी गलत है', 'Attendance is wrong')), h('option', { value: 'WAGE' }, LL('पैसे में फर्क है', 'Money is wrong')));
  const date = h('input', { type: 'date', value: todayIst(), max: todayIst() });
  const shift = h('select', {}, h('option', { value: 'DAY' }, shiftText('DAY')), h('option', { value: 'NIGHT' }, shiftText('NIGHT')));
  const text = h('textarea', { rows: '3', maxlength: '1000' });
  const msg = h('div');
  const key = 'disp-' + idem();
  const send = async () => {
    msg.replaceChildren();
    if (text.value.trim().length < 3) { msg.append(errBox(new Error(LL('क्या गड़बड़ है, लिखें', 'Say what is wrong')))); return; }
    try { await api('/me/disputes', { method: 'POST', key, body: { category: cat.value, business_date: date.value, shift_kind: shift.value, message: text.value.trim(), client_submission_id: key } }); toast(LL('आपकी शिकायत दर्ज हुई। जवाब यहीं मिलेगा।', 'Recorded. The answer will appear here.')); render(); }
    catch (e) { msg.append(errBox(e)); }
  };
  return shell(h('div', {}, h('div', { class: 'card' }, h('h2', {}, LL('नई शिकायत', 'New request')), h('div', { class: 'grid g2' }, field(LL('किस बारे में', 'About'), cat), field(t('date'), date), field(LL('शिफ्ट', 'Shift'), shift)),
    field(LL('क्या गड़बड़ है?', 'What is wrong?'), text), h('div', { class: 'row', style: 'margin-top:10px' }, h('button', { class: 'btn', onclickBusy: send }, LL('भेजें', 'Send'))), msg),
    d.disputes.length ? h('div', { class: 'grid g2', style: 'margin-top:12px' }, ...d.disputes.map(x => h('div', { class: 'card' }, h('div', { class: 'row' }, h('b', {}, x.category === 'ATTENDANCE' ? LL('हाज़िरी', 'Attendance') : LL('पैसे', 'Money')), h('span', { class: 'right' }, stPill(x.status))),
      h('div', { class: 'muted' }, `${x.business_date || ''} ${shiftText(x.shift_kind)}`), h('p', {}, x.message), x.decision_reason ? h('p', {}, h('b', {}, LL('जवाब: ', 'Answer: ')), x.decision_reason) : null))) : null), t('myRequests'));
}

const VIEWS = { staff: staffView, staffNew: staffWizardView, staffProfile: staffProfileView, home: homeView, approvals: approvalsView, attendance: attendanceView, map: mapView, calendar: calendarView, workers: workersView, payroll: payrollView, cashbook: cashbookView, stock: stockView, expenses: expensesView, devices: devicesView, settings: settingsView, finance: financeView, masters: mastersView, audit: auditView, labour: labourView };
async function render() {
  clearTimers();
  const app = document.getElementById('app');
  if (!S.dict.appName) await loadLang(S.lang);
  if (!S.apiChecked) { const hlth = await detectApi(); S.apiChecked = true; S.notInstalled = hlth?.error?.code === 'not_installed'; S.apiDown = !hlth; }
  if (S.notInstalled) { app.replaceChildren(h('div', { class: 'login' }, h('div', { class: 'card' }, h('h1', {}, t('appName')), h('p', {}, t('notInstalled')), h('a', { href: '/install/' }, '/install/')))); return; }
  if (S.apiDown) { app.replaceChildren(h('div', { class: 'login' }, h('div', { class: 'card' }, h('p', { class: 'err' }, t('apiDown'))))); return; }
  if (S.ptoken) { try { app.replaceChildren(await platformView()); } catch (e) { app.replaceChildren(h('div', { class: 'login' }, errBox(e))); } return; }
  if (!S.token) { app.replaceChildren(loginView()); return; }
  try {
    if (!S.user) { const me = await api('/me'); S.user = me.user; S.readOnly = me.read_only; }
    if (S.user.must_change_secret) { app.replaceChildren(changeSecretView()); return; }
    // only pages this account may use; anything else (old bookmark, typed URL) goes to its own dashboard
    const views = isLabour() ? LVIEWS : VIEWS;
    if (S.route === 'workers') S.route = 'staff'; // old bookmark
    const [base, param] = S.route.split(':'); S.param = param || null;
    const nav = curNav().find(n => n[0] === base);
    if (!views[base] || (nav && !nav[3]())) { S.route = 'home'; S.param = null; if (location.hash !== '#home') history.replaceState(null, '', '#home'); }
    const v = views[S.route.split(':')[0]];
    const node = await v();
    if (S.readOnly) node.querySelector('main')?.prepend(h('div', { class: 'warn', style: 'margin-bottom:12px' }, t('readOnly')));
    app.replaceChildren(node);
  } catch (e) { app.replaceChildren(e.code === 'upgrade_pending' ? await upgradePendingView(e) : shell(errBox(e), t('error'))); }
}
/** v0.7.5 (OPS-001): new files uploaded, database upgrade not yet run. Admin sees what is pending and how it runs. */
async function upgradePendingView(err) {
  const box = h('div', { class: 'warn', role: 'status' }, h('b', {}, LL('सिस्टम अपडेट बाकी है', 'System update pending')), h('p', {}, err.message));
  if (isAdmin()) {
    try {
      const s = await api('/admin/system');
      box.append(h('p', {}, LL('डेटाबेस बदलाव बाकी: ', 'Pending database changes: '), h('code', {}, (s.pending || []).join(', ') || '—')),
        h('p', {}, LL('यह अपने-आप सुरक्षित तरीके से चलता है: पहले पूरा एन्क्रिप्टेड बैकअप + जाँच, फिर बदलाव (Hostinger cron)। cron न हो तो प्लेटफ़ॉर्म ऑपरेटर /install/?action=upgrade खोलकर UPGRADE लिखे। लॉगिन से डेटाबेस कभी नहीं बदलता।',
          'It runs safely on its own: full encrypted backup + verify first, then the changes (Hostinger cron). Without cron the platform operator opens /install/?action=upgrade and types UPGRADE. Logging in never changes the database.')),
        s.last_upgrade ? h('p', { class: 'muted' }, LL('पिछला अपडेट: ', 'Last update: ') + (s.last_upgrade.status || '') + ' · ' + fmtTime(s.last_upgrade.finished_at || s.last_upgrade.started_at)) : null);
    } catch (_) {}
  }
  box.append(h('div', { class: 'row', style: 'margin-top:8px' }, h('button', { class: 'btn', onclick: () => render() }, LL('फिर से देखें', 'Check again')), h('button', { class: 'btn-light', onclick: logout }, t('logout'))));
  return h('div', { class: 'login' }, h('div', { class: 'card' }, h('h1', {}, t('appName')), box));
}
window.addEventListener('hashchange', () => { S.route = location.hash.slice(1) || 'home'; render(); });
render();

