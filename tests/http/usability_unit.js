// Run with node tests/http/usability_unit.js. Exercises real view functions with a small DOM adapter.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
class Element {
  constructor(tag, text = '') { this.tag = tag; this.attrs = {}; this.children = []; this.listeners = {}; this._text = text; this.value = ''; }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'value') this.value = String(v); }
  getAttribute(k) { return this.attrs[k]; }
  set className(v) { this.attrs.class = v; }
  get className() { return this.attrs.class || ''; }
  get classList() { return { toggle: (c, on) => { const s = new Set(this.className.split(' ').filter(Boolean)); on ? s.add(c) : s.delete(c); this.className = [...s].join(' '); } }; }
  addEventListener(k, v) { this.listeners[k] = v; }
  append(...kids) { this.children.push(...kids); }
  replaceChildren(...kids) { this._text = ''; this.children = kids; }
  set textContent(v) { this._text = String(v); this.children = []; }
  get textContent() { return this._text + this.children.map(c => c.textContent || '').join(''); }
}
const root = path.resolve(__dirname, '../..');
const context = vm.createContext({ console, URL, Node: Element, crypto: require('node:crypto').webcrypto,
  document: { createElement: t => new Element(t), createTextNode: s => new Element('#text', s), currentScript: { src: 'http://localhost/app.js' } },
  sessionStorage: { getItem: () => null }, localStorage: { getItem: () => 'en' }, location: { pathname: '/', hash: '' }, window: { addEventListener: () => {} },
});
vm.runInContext(fs.readFileSync(path.join(root, 'public_html/app.js'), 'utf8').replace(/render\(\);\s*$/, ''), context);
context.dict = JSON.parse(fs.readFileSync(path.join(root, 'public_html/i18n/en.json'), 'utf8'));
const checks = [];
const find = (el, test) => [el, ...el.children.flatMap(c => find(c, test))].filter(test);
context.find = find;
context.check = (name, condition) => { assert.ok(condition, name); checks.push(name); };
(async () => {
  await vm.runInContext(`(async () => {
    S.dict = dict; S.lang = 'en'; S.user = { role: 'ADMIN' }; shell = node => node; oneDayForm = async () => null; importBox = () => null;
    const staff = [{ id:'a', display_name:'Demo Helper', phone_type:'NONE', today:'ON_DUTY', skills:[] }, {id:'b', display_name:'Demo Manager', phone_type:'SMARTPHONE', today:'PENDING', login:{role:'MANAGER'}, skills:[]}];
    api = async p => p.startsWith('/staff') ? {staff, summary:{}, logins_without_profile:[]} : p === '/me/notifications' ? {notifications:[]} : {sites:[], on_duty:{workers:1,drivers:0}, to_approve:{suggestion_groups:0,attendance:1,advance_requests:0,expenses:0,device_changes:0}};
    let view = await staffView();
    const count = find(view, e => e.className.includes('staff-count'))[0];
    const search = find(view, e => e.className === 'staff-search')[0];
    check('Initial count includes all records', count.textContent === 'Showing 2 of 2 people');
    search.value = 'Helper'; search.listeners.input();
    check('Search updates count and cards', count.textContent === 'Showing 1 of 2 people' && find(view,e=>e.className.includes('staff-card')).length === 1);
    search.value = 'nonexistent'; search.listeners.input();
    check('No results reports zero', count.textContent === 'Showing 0 of 2 people');
    check('No results provides clear filters action', find(view,e=>e.tag==='button' && e.textContent==='Clear filters').length===1);
    let renders=0; render=()=>{renders++};
    find(view,e=>e.tag==='button' && e.textContent==='Clear filters')[0].listeners.click();
    check('Clear resets search and daily filter', S.staffFilter.q==='' && !S.staffFilter.today && renders===1);
    view=await staffView();
    const buttons=find(view,e=>e.className.includes('today-tile'));
    buttons[0].listeners.click();
    check('Daily filter exposes pressed state', buttons[0].getAttribute('aria-pressed')==='true');
    check('Daily filter updates count without rendering', find(view,e=>e.className.includes('staff-count'))[0].textContent==='Showing 1 of 2 people' && renders===1);
    buttons[0].listeners.click();
    check('Daily filter can be toggled off', buttons[0].getAttribute('aria-pressed')==='false');
    check('Select labels are human-readable', find(view,e=>e.tag==='select').map(e=>e.getAttribute('aria-label')).join('|')==='Employment status|Login access|Phone availability');
    view=await homeView();
    const links=find(view,e=>e.className.includes('dashboard-link'));
    check('Admin tiles link to all seven allowed destinations', links.length===7);
    links.find(e=>e.getAttribute('href')==='#staff').listeners.click();
    check('On-duty dashboard shortcut sets matching staff filter', S.staffFilter.today==='ON_DUTY' && S.staffFilter.q==='');
    S.user={role:'MANAGER',capabilities:[]}; view=await homeView();
    check('Manager only gets permitted dashboard links', find(view,e=>e.className.includes('dashboard-link')).map(e=>e.getAttribute('href')).join('|')==='#calendar|#staff|#approvals');
  })()`, context);
  console.log(JSON.stringify({passed:checks.length, checks},null,2));
})().catch(e => { console.error(e); process.exit(1); });
