/* Lighthouse Admin/Manager web dashboard — dependency-free, talks only to the real API.
   All text is inserted with textContent (no innerHTML of server data) to avoid XSS. */
'use strict';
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
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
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
function toast(msg) { const el = h('div', { class: 'toast', role: 'status' }, msg); document.body.append(el); setTimeout(() => el.remove(), 3200); }
const isAdmin = () => S.user?.role === 'ADMIN';
const can = c => isAdmin() || (S.user?.capabilities || []).includes(c);

async function api(path, { method = 'GET', body, key } = {}) {
  const headers = { 'Accept': 'application/json' };
  if (S.token) headers['Authorization'] = 'Bearer ' + S.token;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (method === 'POST') headers['Idempotency-Key'] = key || idem();
  const r = await fetch(API + path, { method, headers, body: body !== undefined ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (_) {}
  if (r.status === 401 && path !== '/auth/login' && path !== '/auth/secret/change') { logout(); throw new Error(t('login')); }
  if (r.status === 403 && j.error?.code === 'secret_change_required' && S.user) { S.user.must_change_secret = true; setTimeout(render, 0); }
  if (!r.ok || j.ok === false) { const e = new Error((S.lang === 'hi' ? j.error?.message_hi : j.error?.message_en) || ('HTTP ' + r.status)); e.code = j.error?.code; e.data = j.error; throw e; }
  return j.data;
}
async function loadLang(l) { S.lang = l; localStorage.setItem('lh_lang', l); document.documentElement.lang = l; S.dict = await (await fetch('/i18n/' + l + '.json')).json(); }
function logout() { if (S.token) fetch(API + '/auth/logout', { method: 'POST', headers: { Authorization: 'Bearer ' + S.token, 'Idempotency-Key': idem() } }).catch(() => {}); S.token = null; S.user = null; sessionStorage.removeItem('lh_token'); render(); }
function clearTimers() { S.timers.forEach(clearInterval); S.timers = []; }
const errBox = e => h('div', { class: 'err', role: 'alert' }, e.message);
const empty = () => h('p', { class: 'muted' }, t('noItems'));
function langSwitch() { return h('div', { class: 'lang' }, ...['hi', 'en'].map(l => h('button', { class: S.lang === l ? 'on' : '', onclick: async () => { await loadLang(l); render(); } }, l === 'hi' ? 'हिंदी' : 'English'))); }
function field(label, input) { return h('div', {}, h('label', {}, label), input); }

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
  const msg = h('div'), chooser = h('div');
  const go = async (firm) => {
    msg.replaceChildren();
    const ident = id.value.trim();
    try {
      if (ident.includes('@')) {
        const d = await api('/platform/login', { method: 'POST', body: { email: ident, password: pw.value } });
        S.ptoken = d.token; sessionStorage.setItem('lh_ptoken', d.token); location.hash = 'platform'; S.route = 'platform'; render(); return;
      }
      const body = { phone: ident, secret: pw.value, client: 'web' };
      if (firm) body.firm = firm;
      const d = await api('/auth/login', { method: 'POST', body });
      S.token = d.token; S.user = d.user; sessionStorage.setItem('lh_token', d.token);
      if (d.user.lang && d.user.lang !== S.lang) await loadLang(d.user.lang);
      location.hash = 'home'; S.route = 'home'; render();
    } catch (e) {
      if (e.code === 'choose_firm') {
        chooser.replaceChildren(h('p', { class: 'muted', style: 'margin-top:12px' }, e.message),
          ...(e.data?.firms || []).map(f => h('button', { class: 'btn-light choose-firm', style: 'width:100%;margin-top:8px', onclick: () => go(f.slug) }, (S.lang === 'hi' ? f.name_hi : f.name_en) || f.slug)));
        return;
      }
      msg.append(errBox(e));
    }
  };
  pw.addEventListener('keydown', ev => { if (ev.key === 'Enter') go(); });
  return h('div', { class: 'login' },
    h('div', { class: 'row' }, h('div', { class: 'mark' }, 'L'), h('h1', {}, t('appName')), h('div', { class: 'right' }, langSwitch())),
    h('div', { class: 'card', style: 'margin-top:18px' }, field(t('phoneOrEmail'), id), field(t('passwordOrPin'), h('div', { class: 'pw-row' }, pw, eye)),
      h('button', { class: 'btn', style: 'width:100%;margin-top:14px', onclick: () => go() }, t('verify')), chooser, msg));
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
  ['home', '⌂', 'home', () => true], ['approvals', '✔', 'approvalQueue', () => true], ['attendance', '☑', 'attendance', () => can('attendance.approve')],
  ['map', '◎', 'map', () => can('map.view')], ['calendar', '▦', 'calendar', () => true], ['workers', '👷', 'workers', () => true],
  ['payroll', '₹', 'payroll', () => isAdmin() || can('payroll.view')], ['cashbook', '📒', 'cashbook', () => isAdmin() || can('finance.post')],
  ['stock', '📦', 'stock', () => can('stock.handoff')], ['expenses', '🧾', 'expenses', () => can('expense.submit') || can('finance.post')],
  ['devices', '📱', 'devices', () => isAdmin()], ['settings', '⚙', 'settings', () => isAdmin()],
];
function shell(content, title, actions) {
  return h('div', { class: 'shell' },
    h('aside', { class: 'side' }, h('div', { class: 'brand' }, h('div', { class: 'mark' }, 'L'), S.user?.firm?.[S.lang === 'hi' ? 'name_hi' : 'name_en'] || 'Lighthouse'),
      h('nav', { class: 'nav', 'aria-label': 'main' }, ...curNav().filter(n => n[3]()).map(([r, ic, k]) => h('a', { href: '#' + r, class: S.route === r ? 'on' : '' }, h('span', { 'aria-hidden': 'true' }, ic), t(k)))),
      h('div', { style: 'margin-top:18px;padding:0 8px' }, h('div', { class: 'muted', style: 'color:#bfe6dc' }, S.user?.name + ' · ' + S.user?.role), h('button', { class: 'btn-light btn-sm', style: 'margin-top:8px', onclick: logout }, t('logout')))),
    h('main', { class: 'main' }, h('div', { class: 'top' }, h('div', {}, h('h1', {}, title), h('div', { class: 'muted firm-name' }, (S.user?.firm?.[S.lang === 'hi' ? 'name_hi' : 'name_en'] || '') + (S.user ? ' · ' + S.user.name : ''))), h('div', { class: 'row' }, actions || null, langSwitch())), content));
}

// ---------------------------------------------------------------- views
async function homeView() {
  const d = await api('/admin/overview');
  const tiles = [
    [d.sites.length, t('whatIsHappening')], [d.on_duty.workers + d.on_duty.drivers, t('onDutyNow')],
    [d.to_approve.suggestion_groups, t('combinedReport')], [d.to_approve.attendance, t('attendancePending')],
  ];
  if (d.to_approve.advance_requests !== undefined) tiles.push([d.to_approve.advance_requests, t('advRequests')], [d.to_approve.expenses, t('expenses')], [d.to_approve.device_changes, t('devicesPending')]);
  const out = [h('div', { class: 'card hero' }, h('div', { class: 'muted' }, d.date), h('div', { class: 'kpi' }, t('whatIsHappening')), h('div', { class: 'muted' }, `${d.sites.length} ${t('site')} · ${d.on_duty.workers} ${t('workers')} · ${d.on_duty.drivers} ${t('driver')}`))];
  out.push(h('div', { class: 'grid g4', style: 'margin-top:14px' }, ...tiles.map(([n, l]) => h('div', { class: 'card' }, h('div', { class: 'kpi' }, String(n), h('small', {}, l))))));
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
  return shell(h('div', {}, ...out), isAdmin() ? t('adminDashboard') : t('managerDashboard'));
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
      try { const b = { decision, version: a.version }; if (decision === 'approve' && (a.flags.length || frac.value !== '1')) b.payable_fraction = parseFloat(frac.value); await api('/attendance/' + a.id + '/decide', { method: 'POST', body: b }); toast(t('saved')); render(); }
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
      p.lat != null ? h('a', { href: `https://www.google.com/maps?q=${p.lat},${p.lng}`, target: '_blank', rel: 'noopener noreferrer' }, t('openInMaps')) : null)),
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
  return shell(h('div', {}, h('div', { class: 'card grid g4' }, field(t('account'), a), field(t('from'), f1), field(t('to'), f2), h('div', { style: 'align-self:end' }, go)),
    h('div', { class: 'card', style: 'margin-top:12px;overflow-x:auto' }, h('div', { class: 'row muted' }, `${t('opening')}: ${inr(d.opening_paise)}`, h('span', { class: 'right' }, `${t('closing')}: ${inr(d.closing_paise)}`)),
      d.rows.length ? h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, t('date')), h('th', {}, t('kind')), h('th', {}, ''), h('th', { class: 'num' }, t('in')), h('th', { class: 'num' }, t('out')), h('th', { class: 'num' }, t('balance')))),
        h('tbody', {}, ...d.rows.map(r => h('tr', {}, h('td', {}, r.date), h('td', {}, r.kind), h('td', { class: 'muted' }, r.memo || r.party_type || ''), h('td', { class: 'num' }, r.in_paise ? inr(r.in_paise) : ''), h('td', { class: 'num' }, r.out_paise ? inr(r.out_paise) : ''), h('td', { class: 'num' }, inr(r.balance_paise)))))) : empty())), t('cashbook'));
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
      can('finance.post') ? h('div', { class: 'row', style: 'margin-top:8px' }, acct, h('button', { class: 'btn btn-sm', onclick: async () => { try { await api('/expenses/' + e.id + '/decide', { method: 'POST', key, body: { decision: 'approve_post', pay_account: acct.value } }); toast(t('posted')); render(); } catch (er) { msg.append(errBox(er)); } } }, t('approve')),
        h('button', { class: 'btn-danger btn-sm', onclick: async () => { try { await api('/expenses/' + e.id + '/decide', { method: 'POST', body: { decision: 'reject' } }); render(); } catch (er) { msg.append(errBox(er)); } } }, t('reject'))) : null, msg);
  })) : empty(), t('expenses'));
}

async function devicesView() {
  const d = await api('/admin/devices');
  return shell(d.requests.length ? h('div', { class: 'grid g2' }, ...d.requests.map(r => h('div', { class: 'card' }, h('b', {}, r.name), h('div', { class: 'muted' }, `${t('devicePrev')}: ${r.current_device || '—'} → ${t('deviceNew')}: ${r.device_label || '—'} · ${fmtTime(r.requested_at)}`), r.reason ? h('div', {}, r.reason) : null,
    h('div', { class: 'row', style: 'margin-top:8px' }, h('button', { class: 'btn btn-sm', onclick: async () => { await api('/admin/devices/' + r.id + '/decide', { method: 'POST', body: { decision: 'approve' } }); toast(t('saved')); render(); } }, t('approve')),
      h('button', { class: 'btn-danger btn-sm', onclick: async () => { await api('/admin/devices/' + r.id + '/decide', { method: 'POST', body: { decision: 'reject' } }); render(); } }, t('reject')))))) : empty(), t('devices'));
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
    await usersCard(),
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, t('securityCheck')), h('p', { class: 'muted' }, t('securityCheckNote')), (() => { const out = h('div'); return h('div', {}, h('button', { class: 'btn', onclick: async () => {
      out.replaceChildren(h('p', { class: 'muted' }, '…'));
      try { const r = await api('/admin/security-check'); out.replaceChildren(h('p', {}, h('span', { class: 'pill ' + (r.overall === 'PASS' ? 'p-green' : 'p-red') }, r.overall)), h('table', {}, h('tbody', {}, ...r.results.map(x => h('tr', {}, h('td', {}, x.path), h('td', {}, String(x.status)), h('td', {}, x.state)))))); }
      catch (e) { out.replaceChildren(errBox(e)); } } }, t('securityCheck')), out); })()),
    h('div', { class: 'card' }, h('h2', { style: 'margin-top:0' }, 'GPS'), field('Map poll (sec)', poll), h('button', { class: 'btn', style: 'margin-top:12px', onclick: async () => { try { await api('/admin/settings', { method: 'POST', body: { map_poll_sec: parseInt(poll.value, 10) } }); toast(t('saved')); } catch (e) { toast(e.message); } } }, t('save')))), t('settings'));
}

// ---------------------------------------------------------------- router
// ---------------------------------------------------------------- Labour self-service on the website (own data only)
// The server allows a Labour WEB session only these reads + advance request + PIN change (AuthService::LABOUR_WEB_ROUTES).
// Duty, GPS, attendance marking, voice reports and photos stay on the one Admin-approved phone (Lighthouse app).
const isLabour = () => S.user?.role === 'LABOUR';
const LNAV = [['home', '⌂', 'home', () => true], ['myAttendance', '☑', 'attendance', () => true], ['myMoney', '₹', 'myMoney', () => true], ['myJobs', '▦', 'myJobs', () => true], ['myPin', '🔑', 'changePassword', () => true]];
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
    if (!confirm(t('confirmAdvance').replace('{amount}', inr(rupees * 100)))) return;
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
    } }, t('save')), msg), t('changePassword'));
}
const LVIEWS = { home: labourHomeView, myAttendance: myAttendanceView, myMoney: myMoneyView, myJobs: myJobsView, myPin: myPinView };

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
    h('td', {}, x.status === 'ACTIVE' ? h('button', { class: 'btn-light btn-sm', onclick: () => { if (confirm(t('confirmSuspend'))) setStatus(x.id, 'SUSPENDED'); } }, t('suspend')) : h('button', { class: 'btn-sm', onclick: () => setStatus(x.id, 'ACTIVE') }, t('activate')))));
  return h('div', { class: 'platform' },
    h('div', { class: 'top' }, h('h1', {}, t('platformConsole')), h('div', { class: 'row' }, langSwitch(), h('button', { class: 'btn-light btn-sm', onclick: () => platformLogout() }, t('logout')))),
    h('p', { class: 'muted' }, t('platformNote')),
    h('div', { class: 'card', style: 'overflow-x:auto' }, h('table', {}, h('thead', {}, h('tr', {}, ...['firmCode', 'firmName', 'status', 'plan', 'expires', 'users', ''].map(k => h('th', {}, k ? t(k) : '')))), h('tbody', {}, ...rows))),
    h('h2', {}, t('newFirm')),
    h('div', { class: 'card grid g2' }, field(t('firmCode'), f.slug), field(t('trialDays'), f.trial_days), field(t('firmNameHi'), f.name_hi), field(t('firmNameEn'), f.name_en),
      field(t('adminName'), f.admin_name), field(t('phone'), f.admin_phone), field(t('adminFirstPassword'), f.admin_password),
      h('div', {}, h('button', { class: 'btn', style: 'width:100%;margin-top:22px', onclick: create }, t('createFirm')), msg)));
}

const VIEWS = { home: homeView, approvals: approvalsView, attendance: attendanceView, map: mapView, calendar: calendarView, workers: workersView, payroll: payrollView, cashbook: cashbookView, stock: stockView, expenses: expensesView, devices: devicesView, settings: settingsView };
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
    const nav = curNav().find(n => n[0] === S.route);
    if (!views[S.route] || (nav && !nav[3]())) { S.route = 'home'; if (location.hash !== '#home') history.replaceState(null, '', '#home'); }
    const v = views[S.route];
    const node = await v();
    if (S.readOnly) node.querySelector('main')?.prepend(h('div', { class: 'warn', style: 'margin-bottom:12px' }, t('readOnly')));
    app.replaceChildren(node);
  } catch (e) { app.replaceChildren(shell(errBox(e), t('error'))); }
}
window.addEventListener('hashchange', () => { S.route = location.hash.slice(1) || 'home'; render(); });
render();
