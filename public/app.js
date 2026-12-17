'use strict';
/* Mobility – App-Oberfläche. Kein Framework, alle Texte werden als Text (nie als HTML) eingesetzt. */
(() => {
  const API = 'api.php';
  const STORE_KEY = 'mobility.v1';
  const root = document.getElementById('root');

  // ---------- Speicher auf dem Gerät ----------
  const defaults = { v: 1, op: null, startOp: 'last', theme: 'system', favs: {}, favStops: {}, recent: {}, last: {}, opts: {} };
  let store = load();
  if (store.opts && Array.isArray(store.opts.modes)) { delete store.opts.modes; }
  function load() {
    try { return Object.assign({}, defaults, JSON.parse(localStorage.getItem(STORE_KEY) || '{}')); }
    catch { return Object.assign({}, defaults); }
  }
  function save() { try { localStorage.setItem(STORE_KEY, JSON.stringify(store)); } catch { /* voll oder gesperrt */ } }
  const listFor = (key, op) => (store[key][op] ||= []);

  // ---------- Zustand ----------
  const S = {
    me: null, app: { name: 'Mobility', version: '' }, ops: [], map: null,
    op: null, screen: 'search', from: null, to: null,
    when: { mode: 'now', value: '' },
    dep: { stop: null, data: null, filter: 'all', loading: false, error: null },
    res: { data: null, loading: false, error: null, time: null },
    showAllFavs: false, alerts: {}, timer: null,
  };
  const opInfo = () => S.ops.find(o => o.id === S.op) || S.ops[0];

  // ---------- Hilfsfunktionen ----------
  function h(tag, props, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(props || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'style') el.style.cssText = v;
      else if (k.startsWith('on')) el.addEventListener(k.slice(2).toLowerCase(), v);
      else if (k === 'text') el.textContent = v;
      else el.setAttribute(k, v === true ? '' : String(v));
    }
    add(el, kids);
    return el;
  }
  function add(el, kids) {
    for (const k of kids.flat(Infinity)) {
      if (k === null || k === undefined || k === false) continue;
      el.append(k instanceof Node ? k : document.createTextNode(String(k)));
    }
  }
  const ICONS = {
    menu: 'M4 7h16M4 12h16M4 17h16', close: 'M6 6l12 12M18 6L6 18', back: 'M15 5l-7 7 7 7',
    swap: 'M8 4v16M8 4L4 8M8 4l4 4M16 20V4M16 20l-4-4M16 20l4-4', down: 'M6 9l6 6 6-6',
    star: 'M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z',
    search: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM20 20l-4-4', alert: 'M12 3l9 16H3zM12 10v4M12 17h.01',
    gear: 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1',
    save: 'M12 3v12M7 10l5 5 5-5M5 21h14', info: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 11v6M12 7.5h.01',
    shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z', clock: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5l3 2',
    pin: 'M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11zM12 7.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z',
    walk: 'M13 4.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zM10 21l2-6 2 2v4M8 12l3-3 3 2 2 3M11 9l-1 5',
    logout: 'M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10', sliders: 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M14 4v4M8 10v4M16 16v4', transfer: 'M7 4L3 8l4 4M3 8h14M17 20l4-4-4-4M21 16H7', refresh: 'M20 11a8 8 0 1 0-2.3 5.7M20 4v7h-7',
  };
  function icon(name, extra = '') {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('class', 'i ' + extra);
    svg.setAttribute('aria-hidden', 'true');
    const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    p.setAttribute('d', ICONS[name]);
    svg.append(p);
    return svg;
  }
  const fmt = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit' });
  const fmtDay = new Intl.DateTimeFormat('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit' });
  const time = iso => iso ? fmt.format(new Date(iso)) : '–';
  const minutesUntil = iso => Math.round((new Date(iso) - Date.now()) / 60000);
  function relDay(d) {
    const t = new Date(); t.setHours(0, 0, 0, 0);
    const x = new Date(d); x.setHours(0, 0, 0, 0);
    const diff = Math.round((x - t) / 86400000);
    return diff === 0 ? 'Heute' : diff === 1 ? 'Morgen' : fmtDay.format(d);
  }
  const MODE = {
    rail: { label: 'Zug', color: '#4A5568' }, suburban: { label: 'S-Bahn', color: '#2E7D32' },
    subway: { label: 'U-Bahn', color: '#1F4E79' }, tram: { label: 'Tram', color: '#B3261E' },
    bus: { label: 'Bus', color: '#7A2B7A' }, ferry: { label: 'Fähre', color: '#0E6A7A' },
    other: { label: 'Sonstige', color: '#555B52' }, walk: { label: 'Fußweg', color: '#555B52' },
  };
  function lineBadge(line, mode, color) {
    const m = MODE[mode] || MODE.other;
    const pill = mode === 'bus' || mode === 'suburban';
    return h('span', { class: 'badge' + (pill ? ' pill' : ''), style: `background:${safeColor(color) || m.color}` }, line || '?');
  }
  const safeColor = c => (typeof c === 'string' && /^#[0-9a-fA-F]{6}$/.test(c)) ? c : null;

  const mount = (...kids) => root.replaceChildren(...kids.flat(Infinity).filter(k => k !== null && k !== undefined && k !== false));
  function toast(msg) {
    document.querySelectorAll('.toast').forEach(t => t.remove());
    const t = h('div', { class: 'toast', role: 'status' }, msg);
    document.body.append(t);
    setTimeout(() => t.remove(), 3500);
  }

  // ---------- Server ----------
  async function api(action, { body, query } = {}) {
    const qs = new URLSearchParams({ a: action, ...(query || {}) });
    const opts = body !== undefined
      ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Mobility': '1' }, body: JSON.stringify(body) }
      : { method: 'GET' };
    opts.credentials = 'same-origin';
    let res;
    try { res = await fetch(`${API}?${qs}`, opts); }
    catch { throw Object.assign(new Error('Keine Verbindung. Bist du online?'), { status: 0 }); }
    let data = {};
    try { data = await res.json(); } catch { /* leer */ }
    if (!res.ok) {
      const err = Object.assign(new Error(data.error || 'Fehler ' + res.status), { status: res.status, data });
      if (res.status === 401 && action !== 'login') { S.me = null; stopTimer(); render(); }
      throw err;
    }
    return data;
  }

  // ---------- Darstellung (hell/dunkel) ----------
  const darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
  function applyTheme() {
    const dark = store.theme === 'dark' || (store.theme === 'system' && darkQuery.matches);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    applyOpTheme();
  }
  /** Färbt die App in den Farben des aktiven Verkehrsbetriebs. */
  function applyOpTheme() {
    const o = S.ops && S.ops.length ? opInfo() : null;
    const st = document.documentElement.style;
    if (!o) { ['--accent', '--accent-ink', '--accent-text', '--accent-soft'].forEach(v => st.removeProperty(v)); return; }
    const dark = document.documentElement.dataset.theme === 'dark';
    st.setProperty('--accent', o.color);
    st.setProperty('--accent-ink', o.ink);
    st.setProperty('--accent-text', dark ? o.textDark : o.text);
    st.setProperty('--accent-soft', dark ? o.softDark : o.soft);
    const meta = document.querySelector('meta[name=theme-color]');
    if (meta) meta.setAttribute('content', o.color);
  }
  /** Logo des Betriebs (falls hochgeladen) oder Kürzel. */
  function opLogo(o, cls = '') {
    return o.logo
      ? h('span', { class: 'logo-tile img ' + cls }, h('img', { src: o.logo, alt: '' }))
      : h('span', { class: 'logo-tile ' + cls, style: `background:${o.color};color:${o.ink}` }, o.abbr);
  }
  darkQuery.addEventListener('change', applyTheme);
  applyTheme();

  // ---------- Start ----------
  async function boot() {
    try {
      const me = await api('me');
      S.me = me.user; S.app = me.app; S.ops = me.operators;
      applyNames(me.names || {});
      S.map = me.map || null;
      document.title = S.app.name;
    } catch (e) {
      mount(h('div', { class: 'login' }, h('h1', {}, 'Mobility'),
        h('div', { class: 'err' }, e.data && e.data.install ? 'Die App ist noch nicht eingerichtet. Öffne install.php.' : e.message)));
      return;
    }
    const valid = id => S.ops.some(o => o.id === id);
    S.op = valid(store.startOp) ? store.startOp : (valid(store.op) ? store.op : S.ops[0].id);
    restoreLast();
    applyOpTheme();
    render();
  }
  /** Übernimmt eigene Haltestellen-Namen (aus dem Admin-Panel) in die gespeicherten Favoriten. */
  function applyNames(names) {
    const fix = (op, s) => {
      if (!s || typeof s !== 'object') return;
      const orig = s.origName || s.name;
      const disp = names[op] && names[op][orig];
      if (disp) { s.name = disp; s.origName = orig; }
      else if (s.origName) { s.name = s.origName; delete s.origName; }
    };
    for (const op of Object.keys(store.favs)) store.favs[op].forEach(f => { fix(op, f.from); fix(op, f.to); });
    for (const key of ['favStops', 'recent']) for (const op of Object.keys(store[key])) store[key][op].forEach(s => fix(op, s));
    for (const op of Object.keys(store.last)) { const l = store.last[op] || {}; fix(op, l.from); fix(op, l.to); fix(op, l.depStop); }
    save();
  }
  function restoreLast() {
    const l = store.last[S.op] || {};
    S.from = l.from || null; S.to = l.to || null;
    S.dep = { stop: l.depStop || null, data: null, filter: 'all', loading: false, error: null };
    S.res = { data: null, loading: false, error: null, time: null };
  }
  function rememberLast() {
    store.last[S.op] = { from: S.from, to: S.to, depStop: S.dep.stop };
    store.op = S.op;
    save();
  }

  // ---------- Hauptansicht ----------
  function render() {
    stopTimer();
    if (!S.me) return renderLogin();
    if (S.screen === 'results') return renderResults();
    if (S.screen === 'dep') return renderDepartures();
    return renderSearch();
  }

  function topRow() {
    return h('div', { class: 'row' },
      h('button', { class: 'iconbtn', 'aria-label': 'Menü öffnen', onclick: openMenu }, icon('menu')),
      h('div', { class: 'seg', role: 'group', 'aria-label': 'Ansicht' },
        h('button', { 'aria-pressed': S.screen === 'search' ? 'true' : 'false', onclick: () => { S.screen = 'search'; render(); } }, 'Suche'),
        h('button', { 'aria-pressed': S.screen === 'dep' ? 'true' : 'false', onclick: () => { S.screen = 'dep'; render(); } }, 'Abfahrten')));
  }
  function opChip() {
    const o = opInfo();
    return h('button', { class: 'chip-op', onclick: openMenu, 'aria-label': `Verkehrsbetrieb: ${o.name}, ${o.city}. Wechseln` },
      opLogo(o), `${o.name} · ${o.city}`, icon('down'));
  }

  function renderSearch() {
    const o = opInfo();
    const favs = listFor('favs', S.op);
    const shown = S.showAllFavs ? favs : favs.slice(0, 2);
    const whenLabel = S.when.mode === 'now' ? 'Jetzt'
      : `${S.when.mode === 'arr' ? 'An' : 'Ab'} ${fmt.format(new Date(S.when.value))}`;
    mount(
      h('header', { class: 'head big' }, topRow(), opChip(),
        h('div', { class: 'titlerow' }, h('h1', { class: 'title' }, 'Wohin fährst du?'),
          o.logo ? h('span', { class: 'herologo' }, h('img', { src: o.logo, alt: o.name })) : null)),
      h('section', { class: 'searchcard', 'aria-label': 'Verbindung suchen' },
        h('div', { class: 'fields' },
          stopField('START', S.from, 'ring', () => openPicker('Start', s => { S.from = s; rememberLast(); render(); })),
          stopField('ZIEL', S.to, 'fill', () => openPicker('Ziel', s => { S.to = s; rememberLast(); render(); })),
          h('button', { class: 'swap', 'aria-label': 'Start und Ziel tauschen', onclick: () => { [S.from, S.to] = [S.to, S.from]; rememberLast(); render(); } }, icon('swap'))),
        h('div', { class: 'actions' },
          h('button', { class: 'btn ghost', onclick: openWhen }, whenLabel),
          h('button', { class: 'btn ghost optbtn' + (optsActive() ? ' active' : ''), onclick: openOptions, 'aria-label': optsActive() ? 'Suchoptionen (aktiv)' : 'Suchoptionen' }, icon('sliders')),
          h('button', { class: 'btn grow', onclick: () => search() }, 'Suchen')),
        optsActive() ? h('p', { class: 'hint', style: 'margin:-4px 4px 0' }, 'Aktiv: ' + optsSummary()) : null),
      h('section', { class: 'section' },
        h('div', { class: 'sechead' }, h('h2', {}, 'Meine Fahrten'),
          favs.length > 2 ? h('button', { class: 'linkbtn', onclick: () => { S.showAllFavs = !S.showAllFavs; render(); } }, S.showAllFavs ? 'Weniger' : `Alle anzeigen (${favs.length})`) : null),
        favs.length
          ? h('div', { class: 'grid2' }, shown.map(f => favCard(f)))
          : h('div', { class: 'empty' }, `Noch keine Favoriten für ${o.name}. Such eine Verbindung und tippe oben auf den Stern.`),
        h('p', { class: 'hint' }, 'Favoriten werden nur auf diesem Gerät gespeichert, getrennt nach Verkehrsbetrieb.')),
      h('div', { class: 'spacer' }));
  }
  function stopField(label, stop, dot, onclick) {
    return h('button', { class: 'field', onclick, 'aria-label': `${label}: ${stop ? stop.name : 'nicht gewählt'}` },
      h('span', { class: dot }),
      h('span', { style: 'min-width:0' }, h('span', { class: 'lbl' }, label),
        h('span', { class: 'val' + (stop ? '' : ' ph') }, stop ? stop.name : 'Haltestelle wählen')));
  }
  function favCard(f) {
    const go = () => { S.from = f.from; S.to = f.to; S.when = { mode: 'now', value: '' }; rememberLast(); search(); };
    return h('div', { class: 'fav' },
      h('button', { class: 'favroute', onclick: go, 'aria-label': `${f.from.name} nach ${f.to.name} suchen` },
        h('span', { class: 'rail' }, h('span', { class: 'ring' }), h('i'), h('span', { class: 'fill' })),
        h('span', { class: 'favnames' }, h('span', {}, f.from.name), h('span', {}, f.to.name))),
      h('div', { class: 'favfoot' },
        h('button', { class: 'linkbtn', onclick: go }, 'Jetzt suchen →'),
        h('button', { class: 'star on', 'aria-label': 'Favorit entfernen', onclick: () => { toggleFav(f.from, f.to); render(); } }, icon('star'))));
  }
  const favKey = (a, b) => `${a.id}>${b.id}`;
  const isFav = (a, b) => listFor('favs', S.op).some(f => favKey(f.from, f.to) === favKey(a, b));
  function toggleFav(a, b) {
    const list = listFor('favs', S.op);
    const i = list.findIndex(f => favKey(f.from, f.to) === favKey(a, b));
    if (i >= 0) { list.splice(i, 1); toast('Aus „Meine Fahrten“ entfernt'); }
    else { list.unshift({ from: slim(a), to: slim(b) }); toast('In „Meine Fahrten“ gespeichert'); }
    save();
  }
  const slim = s => ({ id: s.id, name: s.name, origName: s.origName || undefined, place: s.place || '', lat: s.lat, lon: s.lon });
  function pushRecent(stop) {
    const list = listFor('recent', S.op).filter(s => s.id !== stop.id);
    list.unshift(slim(stop));
    store.recent[S.op] = list.slice(0, 8);
    save();
  }

  // ---------- Verbindungssuche ----------
  function whenTime() { return S.when.mode === 'now' ? null : new Date(S.when.value).toISOString(); }
  async function search(timeIso) {
    if (!S.from || !S.to) { toast('Bitte Start und Ziel wählen.'); return; }
    if (S.from.id === S.to.id) { toast('Start und Ziel sind gleich.'); return; }
    S.screen = 'results';
    S.res = { data: null, loading: true, error: null, time: timeIso ?? whenTime() };
    render();
    try {
      const data = await api('journeys', { body: { op: S.op, from: S.from, to: S.to, time: S.res.time, arriveBy: !timeIso && S.when.mode === 'arr', opts: effectiveOpts() } });
      S.res.data = data;
      collectAlerts(data.journeys.flatMap(j => j.alerts || []), j => j);
    } catch (e) { S.res.error = e.message; }
    S.res.loading = false;
    if (S.screen === 'results') render();
  }
  function renderResults() {
    const o = opInfo();
    const t = S.res.time ? new Date(S.res.time) : new Date();
    const star = h('button', { class: 'iconbtn' + (isFav(S.from, S.to) ? ' on' : ''), 'aria-label': isFav(S.from, S.to) ? 'Favorit entfernen' : 'Als Favorit speichern',
      onclick: () => { toggleFav(S.from, S.to); render(); } }, icon('star'));
    if (isFav(S.from, S.to)) star.querySelector('svg').style.fill = 'currentColor';
    const journeys = S.res.data ? S.res.data.journeys : [];
    mount(
      h('header', { class: 'head' },
        h('div', { class: 'row' },
          h('button', { class: 'iconbtn', 'aria-label': 'Zurück', onclick: () => { S.screen = 'search'; render(); } }, icon('back')),
          h('div', { class: 'headtitle' }, h('b', {}, `${S.from.name} → ${S.to.name}`),
            h('span', {}, `${relDay(t)}, ${S.when.mode === 'arr' && !S.res.paged ? 'an' : 'ab'} ${fmt.format(t)} · ${o.name}`)),
          star),
        h('div', { class: 'pager' },
          h('button', { onclick: () => page(-1), disabled: !journeys.length }, 'Früher'),
          h('button', { onclick: () => page(1), disabled: !journeys.length }, 'Später'),
          h('button', { onclick: () => search(S.res.time), 'aria-label': 'Aktualisieren' }, icon('refresh')))),
      S.res.data && S.res.data.note ? h('p', { class: 'note', style: 'margin-top:14px' }, S.res.data.note) : null,
      h('div', { class: 'results' },
        S.res.loading ? h('div', { class: 'loading' }, h('div', { class: 'spin' }), 'Suche Verbindungen …') : null,
        S.res.error ? h('div', { class: 'err' }, S.res.error) : null,
        !S.res.loading && !S.res.error && journeys.length === 0 ? h('div', { class: 'empty' }, 'Keine Verbindungen gefunden.') : null,
        journeys.map((j, i) => journeyCard(j, i === 0))),
      sourceLine(S.res.data));
  }
  function page(dir) {
    const js = S.res.data.journeys;
    const base = dir > 0 ? new Date(js[js.length - 1].plannedDep || js[js.length - 1].dep).getTime() + 60000
      : new Date(js[0].plannedDep || js[0].dep).getTime() - 30 * 60000;
    S.res.paged = true;
    search(new Date(base).toISOString());
  }
  function journeyCard(j, first) {
    const detail = h('div', { class: 'detail hidden' }, detailLegs(j));
    const delayed = j.legs.find(l => !l.walk);
    const lateDep = j.plannedDep && j.dep && j.plannedDep !== j.dep;
    const lateArr = j.plannedArr && j.arr && j.plannedArr !== j.arr;
    const status = j.cancelled ? ['Fällt aus', 'bad'] : !j.realtime ? ['Fahrplan', 'plan']
      : (delayed && delayed.delayMin > 0) ? [`+${delayed.delayMin} min`, 'bad'] : ['pünktlich', 'ok'];
    const inMin = minutesUntil(j.dep);
    const card = h('article', { class: 'jcard' + (first ? ' first' : '') },
      h('button', { class: 'jbody', 'aria-expanded': 'false', onclick: e => {
        const open = detail.classList.toggle('hidden') === false;
        e.currentTarget.setAttribute('aria-expanded', String(open));
      } },
        j.tags && j.tags.length ? h('div', { class: 'tags' }, j.tags.map(t => h('span', { class: 'tag' }, t))) : null,
        h('div', { class: 'jtop' },
          h('span', { class: 'jtimes' }, time(j.dep), lateDep ? h('s', {}, time(j.plannedDep)) : null, ' – ', time(j.arr), lateArr ? h('s', {}, time(j.plannedArr)) : null),
          h('span', { class: 'jdur' }, durText(j.durationMin))),
        h('div', { class: 'legs' }, j.legs.flatMap((l, i) => [
          l.walk ? h('span', { class: 'legchip walk' }, `${l.durationMin} min zu Fuß`) : lineBadge(l.line, l.mode, l.color),
          i < j.legs.length - 1 ? h('span', { class: 'sep', 'aria-hidden': 'true' }, '›') : null])),
        h('div', { class: 'jfoot' },
          h('span', {}, (j.transfers === 0 ? 'Direkt' : j.transfers === 1 ? '1 Umstieg' : `${j.transfers} Umstiege`) + (inMin >= 0 && inMin <= 60 ? ` · in ${inMin} min` : '')),
          h('span', { class: 'st ' + status[1] }, status[0])),
        j.tightest === 'risk' ? h('div', { class: 'warnline risk' }, icon('alert'), 'Anschluss gefährdet')
          : j.tightest === 'tight' ? h('div', { class: 'warnline' }, icon('alert'), 'Knapper Umstieg') : null),
      detail);
    const alerts = j.alerts || [];
    return h('div', {}, card, alerts.length ? alertBox(alerts, 'cardalerts') : null);
  }
  /** Abschnitte mit Umstiegszeilen; Fußwege zwischen zwei Fahrten stecken im Umstieg. */
  function detailLegs(j) {
    const tr = j.transferInfo || [];
    const rides = j.legs.map((l, i) => l.walk ? -1 : i).filter(i => i >= 0);
    const first = rides[0], last = rides[rides.length - 1];
    const out = [];
    j.legs.forEach((l, i) => {
      if (l.walk && first !== undefined && i > first && i < last) return;
      out.push(legDetail(l));
      const t = tr.find(x => x.afterLeg === i);
      if (t) out.push(transferRow(t, j));
    });
    return out;
  }
  function transferRow(t, j) {
    const parts = [];
    if (t.walkMin) parts.push(`${t.walkMin} min zu Fuß`);
    if (t.waitMin !== null && t.waitMin !== undefined) parts.push(`${t.waitMin} min warten`);
    const label = t.status === 'risk' ? 'Anschluss gefährdet' : t.status === 'tight' ? 'Knapper Umstieg' : 'Umsteigen';
    const prev = j.legs[t.afterLeg], next = j.legs[t.beforeLeg] || j.legs[t.afterLeg + 1];
    const walks = j.legs.slice(t.afterLeg + 1, t.beforeLeg ?? t.afterLeg + 1).filter(l => l.walk);
    const info = {
      title: 'Umsteigen', minutes: t.walkMin,
      distance: walks.reduce((s, l) => s + (l.distance || 0), 0) || null,
      from: { ...prev.to }, to: { ...(next ? next.from : prev.to) },
      path: walks.flatMap(l => l.path || []),
    };
    const canMap = hasPoint(info.from) && hasPoint(info.to);
    return h(canMap ? 'button' : 'div', { class: 'transfer ' + t.status, onclick: canMap ? e => { e.stopPropagation(); openWalkMap(info); } : null,
      'aria-label': canMap ? `${label}: Fußweg auf der Karte zeigen` : null },
      h('span', { class: 'trail' }, h('i'), icon('transfer'), h('i')),
      h('span', { style: 'flex:1' }, h('b', {}, label), parts.length ? ` (${parts.join(', ')})` : ''),
      canMap ? h('span', { class: 'maplink' }, icon('pin'), 'Karte') : null);
  }
  const hasPoint = p => p && typeof p.lat === 'number' && typeof p.lon === 'number';

  // ---------- Karte für Fußwege ----------
  let leafletLoading = null;
  function loadLeaflet() {
    if (window.L) return Promise.resolve();
    return leafletLoading ||= new Promise((resolve, reject) => {
      document.head.append(h('link', { rel: 'stylesheet', href: 'vendor/leaflet/leaflet.css' }));
      const sc = h('script', { src: 'vendor/leaflet/leaflet.js' });
      sc.onload = resolve; sc.onerror = () => reject(new Error('Karte konnte nicht geladen werden.'));
      document.head.append(sc);
    });
  }
  function openWalkMap(info) {
    const box = h('div', { class: 'mapbox' });
    const meta = [info.minutes ? `${info.minutes} min zu Fuß` : null, info.distance ? `${info.distance} m` : null].filter(Boolean).join(' · ');
    const place = p => [p.name, p.platform ? `Gl./Steig ${p.platform}` : null].filter(Boolean).join(', ');
    const gmaps = `https://www.google.com/maps/dir/?api=1&origin=${info.from.lat},${info.from.lon}&destination=${info.to.lat},${info.to.lon}&travelmode=walking`;
    openSheet(info.title, [
      box,
      h('div', { class: 'pane' },
        meta ? h('h3', {}, meta) : null,
        h('div', { class: 'walkfromto' },
          h('span', {}, h('span', { class: 'ring' }), h('span', {}, h('small', {}, 'VON'), place(info.from))),
          h('span', {}, h('span', { class: 'fill' }), h('span', {}, h('small', {}, 'NACH'), place(info.to)))),
        !info.path || info.path.length < 2 ? h('p', { class: 'hint' }, 'Für diesen Weg gibt es keinen genauen Verlauf; die Karte zeigt die Luftlinie.') : null,
        h('a', { class: 'btn', href: gmaps, target: '_blank', rel: 'noopener noreferrer', style: 'display:flex;align-items:center;justify-content:center;text-decoration:none' }, 'In Google Maps öffnen'))]);
    loadLeaflet().then(() => {
      const L = window.L;
      const map = L.map(box, { zoomControl: true, attributionControl: true });
      map.attributionControl.setPrefix('Leaflet');
      L.tileLayer((S.map && S.map.tiles) || 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19, attribution: (S.map && S.map.attribution) || '© OpenStreetMap-Mitwirkende',
      }).addTo(map);
      const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent-text').trim() || '#2E5E1F';
      const pts = info.path && info.path.length >= 2 ? info.path : [[info.from.lat, info.from.lon], [info.to.lat, info.to.lon]];
      const line = L.polyline(pts, { color: accent, weight: 5, dashArray: '2 10', lineCap: 'round' }).addTo(map);
      L.circleMarker([info.from.lat, info.from.lon], { radius: 8, color: accent, weight: 3, fillColor: '#fff', fillOpacity: 1 }).addTo(map).bindTooltip(info.from.name);
      L.circleMarker([info.to.lat, info.to.lon], { radius: 8, color: accent, weight: 3, fillColor: accent, fillOpacity: 1 }).addTo(map).bindTooltip(info.to.name);
      map.fitBounds(line.getBounds(), { padding: [40, 40], maxZoom: 18 });
      setTimeout(() => map.invalidateSize(), 100);
    }).catch(e => { box.replaceChildren(h('div', { class: 'err', style: 'margin:16px' }, e.message)); });
  }
  const durText = m => m >= 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m} min`;
  function legDetail(l) {
    const lc = l.walk ? 'var(--line2)' : (safeColor(l.color) || (MODE[l.mode] || MODE.other).color);
    const timeCell = p => {
      const late = p.planned && p.time && p.planned !== p.time;
      return h('span', { class: 'lt' }, h('b', { class: late ? 'late' : '' }, time(p.time)), late ? h('s', {}, time(p.planned)) : null);
    };
    const stopRow = (p, kind) => h('div', { class: 'lrow' },
      h('span', { class: 'lrail ' + kind }, h('i')),
      h('span', { class: 'lname' }, h('b', {}, p.name), p.platform ? h('span', {}, `Gl./Steig ${p.platform}`) : null),
      timeCell(p));
    const stops = l.stops || [];
    const n = stops.length + 1;
    const mid = [];
    if (l.walk) {
      const canMap = hasPoint(l.from) && hasPoint(l.to);
      const txt = `${l.durationMin} min Fußweg` + (l.distance ? ` · ${l.distance} m` : '');
      mid.push(canMap
        ? h('button', { class: 'lrow walkbtn', onclick: e => { e.stopPropagation(); openWalkMap({ title: 'Fußweg', minutes: l.durationMin, distance: l.distance, from: l.from, to: l.to, path: l.path }); } },
            h('span', { class: 'lrail' }), h('span', { class: 'lmeta' }, icon('walk'), txt), h('span', { class: 'maplink' }, icon('pin'), 'Karte'))
        : h('div', { class: 'lrow' }, h('span', { class: 'lrail' }), h('span', { class: 'lmeta' }, icon('walk'), txt)));
    } else {
      mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }),
        h('span', { class: 'lmeta' }, lineBadge(l.line, l.mode, l.color), l.direction ? h('span', {}, l.direction) : null,
          l.cancelled ? h('b', { class: 'st bad' }, 'fällt aus') : null)));
      if (l.also && l.also.length) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }),
        h('span', { class: 'also' }, 'auch um ', l.also.map(a => time(a.time) + (a.line && a.line !== l.line ? ` (${a.line})` : '')).join(', '))));
      if (l.alerts && l.alerts.length) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }), h('div', { style: 'flex:1;min-width:0' }, alertBox(l.alerts))));
      const list = h('div', { class: 'hidden' }, stops.map(st => h('div', { class: 'lrow small' + (st.cancelled ? ' cancelled' : '') },
        h('span', { class: 'lrail sdot' }, h('i')),
        h('span', { class: 'lname' }, st.name, st.cancelled ? ' (entfällt)' : ''),
        h('span', { class: 'lt' }, time(st.time), st.delayMin > 0 ? h('small', { class: 'st bad' }, `+${st.delayMin}`) : null))));
      const label = h('span', { class: 'lride' }, h('span', {}, `${n} ${n === 1 ? 'Halt' : 'Halte'}`), h('span', { class: 'ldur' }, `${l.durationMin} min`));
      mid.push(stops.length
        ? h('button', { class: 'lrow ridebtn', 'aria-expanded': 'false', onclick: e => {
            e.stopPropagation();
            const open = list.classList.toggle('hidden') === false;
            e.currentTarget.setAttribute('aria-expanded', String(open));
            e.currentTarget.querySelector('.lrail').classList.toggle('dots', !open);
          } }, h('span', { class: 'lrail dots' }, h('i'), h('i'), h('i')), label, icon('down'))
        : h('div', { class: 'lrow ridebtn' }, h('span', { class: 'lrail' }), label),
        list);
    }
    return h('div', { class: 'leg' + (l.walk ? ' walkleg' : ''), style: `--lc:${lc}` },
      stopRow(l.from, 'start'), mid, stopRow(l.to, 'end'));
  }

  // ---------- Meldungen ----------
  const SEV = { info: 0, warning: 1, severe: 2 };
  function alertBox(alerts, extra = '') {
    const worst = alerts.reduce((m, a) => SEV[a.severity] > SEV[m] ? a.severity : m, 'info');
    const single = alerts.length === 1;
    const list = h('ul', { class: 'hidden' }, alerts.map(a => h('li', {}, single ? null : h('b', {}, a.title), a.text ? h('p', {}, a.text) : null,
      a.url ? h('a', { href: a.url, target: '_blank', rel: 'noopener noreferrer' }, 'Mehr Infos') : null)));
    const label = alerts.length === 1 ? alerts[0].title : `${alerts.length} Meldungen`;
    return h('div', { class: `alerts ${worst} ${extra}` },
      h('button', { 'aria-expanded': 'false', onclick: e => {
        e.stopPropagation();
        const open = list.classList.toggle('hidden') === false;
        e.currentTarget.setAttribute('aria-expanded', String(open));
      } }, icon('alert'), h('span', { style: 'flex:1;min-width:0' }, label), icon('down')),
      list);
  }
  function collectAlerts(alerts) {
    const map = (S.alerts[S.op] ||= new Map());
    for (const a of alerts) map.set(a.title + '|' + a.text, a);
  }

  // ---------- Abfahrten ----------
  function renderDepartures() {
    const stop = S.dep.stop;
    const fav = stop && listFor('favStops', S.op).some(s => s.id === stop.id);
    const favBtn = stop ? h('button', { class: 'star' + (fav ? ' on' : ''), 'aria-label': fav ? 'Haltestelle aus Favoriten entfernen' : 'Haltestelle als Favorit speichern', onclick: () => {
      const list = listFor('favStops', S.op);
      const i = list.findIndex(s => s.id === stop.id);
      if (i >= 0) list.splice(i, 1); else list.unshift(slim(stop));
      save(); render();
    } }, icon('star')) : null;
    const data = S.dep.data;
    const deps = data ? data.departures : [];
    const modes = [...new Set(deps.map(d => d.mode))];
    const filtered = S.dep.filter === 'all' ? deps : deps.filter(d => d.mode === S.dep.filter);

    mount(
      h('header', { class: 'head' }, topRow(), opChip(),
        h('div', { class: 'stopfield' }, icon('search'),
          h('button', { class: 'pick', onclick: () => openPicker('Haltestelle', s => { S.dep.stop = s; S.dep.filter = 'all'; rememberLast(); loadDepartures(); }) },
            h('span', { class: 'lbl', style: 'display:block;font-size:12px;font-weight:600;color:var(--muted);letter-spacing:.6px' }, 'HALTESTELLE'),
            h('span', { class: 'val', style: 'display:block;font-size:17px;font-weight:700' }, stop ? stop.name : 'Haltestelle wählen')),
          favBtn)),
      stop ? null : favStopsBlock(),
      stop && modes.length > 1 ? h('div', { class: 'chips', role: 'group', 'aria-label': 'Verkehrsmittel filtern' },
        ['all', ...modes].map(m => h('button', { class: 'chip', 'aria-pressed': S.dep.filter === m ? 'true' : 'false', onclick: () => { S.dep.filter = m; render(); } },
          m === 'all' ? 'Alle' : (MODE[m] || MODE.other).label))) : null,
      stop ? h('div', { class: 'livebar' },
        h('span', {}, S.dep.loading ? 'Lädt …' : data ? `Stand ${fmt.format(new Date(data._at))}` : ''),
        data && deps.some(d => d.realtime) ? h('span', { class: 'live' }, h('i'), 'Echtzeit') : null) : null,
      data && data.note ? h('p', { class: 'note', style: 'margin-bottom:10px' }, data.note) : null,
      S.dep.error ? h('div', { class: 'err', style: 'margin:0 16px' }, S.dep.error) : null,
      stop && S.dep.loading && !data ? h('div', { class: 'loading' }, h('div', { class: 'spin' }), 'Lade Abfahrten …') : null,
      stop && data && !filtered.length ? h('div', { class: 'empty', style: 'margin:0 16px' }, 'Keine Abfahrten in nächster Zeit.') : null,
      filtered.length ? h('div', { class: 'list' }, filtered.map(depRow)) : null,
      stop ? sourceLine(data) : h('div', { class: 'spacer' }));
    if (stop && S.dep.data && !S.dep.loading) startTimer();
  }
  function favStopsBlock() {
    const favs = listFor('favStops', S.op);
    const recent = listFor('recent', S.op).filter(r => !favs.some(f => f.id === r.id)).slice(0, 4);
    const choose = s => { S.dep.stop = s; rememberLast(); loadDepartures(); };
    return h('section', { class: 'section' },
      h('h2', {}, 'Deine Haltestellen'),
      favs.length || recent.length
        ? h('div', { class: 'picklist' }, [...favs, ...recent].map(s => h('button', { class: 'pickitem', onclick: () => choose(s) },
            icon(favs.includes(s) ? 'star' : 'clock'), h('span', {}, h('b', {}, s.name), s.place ? h('span', {}, s.place) : null))))
        : h('div', { class: 'empty' }, 'Wähle oben eine Haltestelle. Mit dem Stern speicherst du sie hier.'));
  }
  function depRow(d) {
    const mins = minutesUntil(d.when);
    const st = d.cancelled ? ['fällt aus', 'bad'] : d.delayMin === null ? ['Fahrplan', 'plan']
      : d.delayMin > 0 ? [`+${d.delayMin}`, 'bad'] : d.delayMin < 0 ? [`${d.delayMin}`, 'ok'] : ['pünktlich', 'ok'];
    return h('div', { class: 'dep' + (d.cancelled ? ' cancelled' : '') },
      h('div', { class: 'deprow' }, lineBadge(d.line, d.mode, d.color),
        h('span', { class: 'depmain' }, h('b', {}, d.direction || '–'),
          h('span', {}, [time(d.when), d.platform ? `Gl./Steig ${d.platform}` : null].filter(Boolean).join(' · '))),
        h('span', { class: 'deptime' }, h('b', {}, mins <= 0 ? 'jetzt' : mins < 60 ? `${mins} min` : time(d.when)),
          h('span', { class: 'st ' + st[1] }, st[0]))),
      d.alerts && d.alerts.length ? alertBox(d.alerts) : null);
  }
  async function loadDepartures(silent = false) {
    if (!S.dep.stop) return;
    pushRecent(S.dep.stop);
    S.dep.loading = true; S.dep.error = null;
    if (!silent) S.dep.data = null;
    if (S.screen === 'dep') render();
    try {
      const data = await api('departures', { body: { op: S.op, stop: S.dep.stop } });
      data._at = Date.now();
      S.dep.data = data;
      collectAlerts(data.departures.flatMap(d => d.alerts || []));
    } catch (e) { S.dep.error = e.message; }
    S.dep.loading = false;
    if (S.screen === 'dep') render();
  }
  function startTimer() {
    stopTimer();
    S.timer = setTimeout(() => {
      if (document.visibilityState === 'visible' && S.screen === 'dep' && !document.querySelector('.sheet,.drawer')) loadDepartures(true);
      else startTimer();
    }, 30000);
  }
  function stopTimer() { if (S.timer) clearTimeout(S.timer); S.timer = null; }
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && S.me && S.screen === 'dep' && S.dep.stop && S.dep.data && Date.now() - S.dep.data._at > 30000) loadDepartures(true);
  });

  function sourceLine(data) {
    const links = data && data.attribution ? data.attribution : [];
    return h('p', { class: 'source' }, links.length ? 'Daten: ' : '',
      links.flatMap((l, i) => [i ? ' · ' : '', h('a', { href: l.url, target: '_blank', rel: 'noopener noreferrer' }, l.label)]),
      links.length ? ' · ' : '', 'ohne Gewähr');
  }

  // ---------- Haltestellen-Auswahl ----------
  function openPicker(title, onPick) {
    let timer = null, seq = 0;
    const input = h('input', { class: 'searchinput', type: 'search', placeholder: `${title} suchen`, autocomplete: 'off', enterkeyhint: 'search', 'aria-label': `${title} suchen` });
    const list = h('div', { class: 'picklist' });
    const status = h('p', { class: 'hint', style: 'padding:0 20px' });
    const pick = s => { close(); pushRecent(s); onPick(slim(s)); };
    const item = (s, ic) => h('button', { class: 'pickitem', onclick: () => pick(s) }, icon(ic), h('span', {}, h('b', {}, s.name), s.place ? h('span', {}, s.place) : null));
    const showDefaults = () => {
      const favs = listFor('favStops', S.op);
      const rec = listFor('recent', S.op).filter(r => !favs.some(f => f.id === r.id));
      list.replaceChildren(...favs.map(s => item(s, 'star')), ...rec.map(s => item(s, 'clock')));
      status.textContent = favs.length || rec.length ? '' : `Tippe mindestens zwei Buchstaben. Gesucht wird im Gebiet ${opInfo().city}.`;
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { showDefaults(); return; }
      status.textContent = 'Suche …';
      timer = setTimeout(async () => {
        const my = ++seq;
        try {
          const data = await api('stops', { query: { op: S.op, q } });
          if (my !== seq) return;
          list.replaceChildren(...data.stops.map(s => item(s, 'pin')));
          status.textContent = data.stops.length ? '' : 'Nichts gefunden. Anders schreiben?';
        } catch (e) { if (my === seq) status.textContent = e.message; }
      }, 300);
    });
    const close = openSheet(title, [h('div', { style: 'padding:0 16px' }, input), status, list], () => input.focus());
    showDefaults();
  }

  // ---------- Zeit wählen ----------
  function openWhen() {
    let mode = S.when.mode === 'arr' ? 'arr' : 'dep';
    const d = S.when.mode === 'now' ? new Date() : new Date(S.when.value);
    const local = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    const input = h('input', { type: 'datetime-local', value: local, 'aria-label': 'Datum und Uhrzeit' });
    const b1 = h('button', { class: 'chip' }, 'Abfahrt'); const b2 = h('button', { class: 'chip' }, 'Ankunft');
    const sync = () => { b1.setAttribute('aria-pressed', String(mode === 'dep')); b2.setAttribute('aria-pressed', String(mode === 'arr')); };
    b1.onclick = () => { mode = 'dep'; sync(); }; b2.onclick = () => { mode = 'arr'; sync(); };
    sync();
    const close = openSheet('Wann?', [h('div', { class: 'pane when' }, h('div', { class: 'opts' }, b1, b2), input,
      h('div', { class: 'actions' },
        h('button', { class: 'btn ghost', onclick: () => { S.when = { mode: 'now', value: '' }; close(); render(); } }, 'Jetzt'),
        h('button', { class: 'btn grow', onclick: () => {
          if (!input.value) return;
          S.when = { mode, value: new Date(input.value).toISOString() }; close(); render();
        } }, 'Übernehmen')))]);
  }

  // ---------- Suchoptionen ----------
  const MODE_KEYS = ['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'];
  // Verkehrsmittel werden pro Betrieb gespeichert, der Rest gilt für alle.
  const opModes = () => (opInfo().modes || MODE_KEYS);
  const modesFor = op => (store.opts && store.opts.modes && !Array.isArray(store.opts.modes) && store.opts.modes[op]) || null;
  function effectiveOpts() {
    const o = { ...(store.opts || {}) };
    delete o.modes;
    const m = modesFor(S.op);
    if (m && opModes().length > 1) o.modes = m;
    return o;
  }
  const optsActive = () => Object.keys(effectiveOpts()).length > 0;
  function optsSummary() {
    const o = effectiveOpts(), parts = [];
    if (o.maxTransfers !== undefined) parts.push(o.maxTransfers === 0 ? 'nur direkt' : `max. ${o.maxTransfers} Umstieg${o.maxTransfers > 1 ? 'e' : ''}`);
    if (o.extraTransfer) parts.push('entspannt umsteigen');
    if (o.modes) {
      const off = opModes().filter(m => !o.modes.includes(m));
      parts.push(off.length <= 2 ? 'ohne ' + off.map(m => MODE[m].label).join(' und ') : 'nur ' + o.modes.map(m => MODE[m].label).join(', '));
    }
    if (o.accessible) parts.push('barrierefrei');
    return parts.join(' · ');
  }
  function openOptions() {
    const o = JSON.parse(JSON.stringify(effectiveOpts()));
    const avail = opModes();
    const group = (label, items, isOn, onTap) => {
      const btns = items.map(([val, text]) => h('button', { class: 'chip', 'aria-pressed': String(isOn(val)), onclick: e => { onTap(val); sync(); } }, text));
      return [h('h3', {}, label), h('div', { class: 'opts', role: 'group', 'aria-label': label }, btns)];
    };
    const body = h('div', { class: 'pane' });
    function sync() {
      body.replaceChildren(
        ...group('Umstiege', [[null, 'Beliebig'], [0, 'Nur direkt'], [1, 'Höchstens 1'], [2, 'Höchstens 2']],
          v => (o.maxTransfers ?? null) === v, v => { if (v === null) delete o.maxTransfers; else o.maxTransfers = v; }),
        ...group('Umsteigen', [[0, 'Normal'], [5, 'Entspannt (+5 min)']],
          v => (o.extraTransfer || 0) === v, v => { if (v) o.extraTransfer = v; else delete o.extraTransfer; }),
        h('p', { class: 'hint' }, 'Mit „Entspannt“ plant die Suche mehr Puffer ein, damit Anschlüsse auch bei kleinen Verspätungen klappen.'),
        ...(avail.length > 1 ? group(`Verkehrsmittel bei ${opInfo().name}`, avail.map(m => [m, m === 'tram' && S.op === 'kvb' ? 'Stadtbahn' : MODE[m].label]),
          m => !o.modes || o.modes.includes(m),
          m => {
            const cur = o.modes || [...avail];
            const next = cur.includes(m) ? cur.filter(x => x !== m) : [...cur, m];
            if (next.length === 0) return;
            if (next.length === avail.length) delete o.modes; else o.modes = next;
          }) : []),
        ...group('Barrierefreiheit', [[false, 'Egal'], [true, 'Nur stufenfreie Wege']],
          v => !!o.accessible === v, v => { if (v) o.accessible = true; else delete o.accessible; }),
        h('div', { class: 'actions' },
          h('button', { class: 'btn ghost', onclick: () => { for (const k of Object.keys(o)) delete o[k]; sync(); } }, 'Zurücksetzen'),
          h('button', { class: 'btn grow', onclick: () => {
            const byOp = (store.opts && store.opts.modes && !Array.isArray(store.opts.modes)) ? { ...store.opts.modes } : {};
            if (o.modes) byOp[S.op] = o.modes; else delete byOp[S.op];
            const next = { ...o };
            delete next.modes;
            if (Object.keys(byOp).length) next.modes = byOp;
            store.opts = next; save(); close(); render();
          } }, 'Übernehmen')));
    }
    sync();
    const close = openSheet('Suchoptionen', [body, h('p', { class: 'hint', style: 'padding:0 24px' }, (avail.length > 1 ? 'Umstiege und Barrierefreiheit gelten für alle Betriebe, die Verkehrsmittel nur für ' + opInfo().name + '.' : 'Gilt für alle Verkehrsbetriebe.') + ' Gespeichert wird auf diesem Gerät.')]);
  }

  // ---------- Vollbild-Blatt ----------
  function openSheet(title, content, onOpen) {
    const prevFocus = document.activeElement;
    const sheet = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      h('div', { class: 'inner' },
        h('div', { class: 'sheethead' }, h('button', { class: 'iconbtn', 'aria-label': 'Schließen', onclick: () => close() }, icon('back')), h('h2', {}, title)),
        content, h('div', { class: 'spacer' })));
    const onKey = e => { if (e.key === 'Escape') close(); };
    function close() { sheet.remove(); document.removeEventListener('keydown', onKey); if (prevFocus && prevFocus.focus) prevFocus.focus(); if (S.screen === 'dep' && S.dep.data) startTimer(); }
    document.addEventListener('keydown', onKey);
    document.body.append(sheet);
    (onOpen || (() => sheet.querySelector('button').focus()))();
    return close;
  }

  // ---------- Menü ----------
  function openMenu() {
    const count = S.alerts[S.op] ? S.alerts[S.op].size : 0;
    const scrim = h('div', { class: 'scrim', onclick: () => close() });
    const item = (ic, label, fn, extra) => h('button', { class: 'menuitem', onclick: () => { close(); fn(); } }, icon(ic), h('span', {}, label), extra || null);
    const drawer = h('nav', { class: 'drawer', 'aria-label': 'Hauptmenü' },
      h('div', { class: 'row', style: 'justify-content:space-between;padding:0 4px' },
        h('span', { class: 'brand' }, S.app.name),
        h('button', { class: 'iconbtn closebtn', 'aria-label': 'Menü schließen', onclick: () => close() }, icon('close'))),
      h('div', { style: 'display:flex;flex-direction:column;gap:8px' },
        h('span', { class: 'label' }, 'VERKEHRSBETRIEB'),
        S.ops.map(o => h('button', { class: 'opbtn', 'aria-current': o.id === S.op ? 'true' : 'false', onclick: () => {
          close();
          if (o.id !== S.op) { S.op = o.id; S.showAllFavs = false; restoreLast(); rememberLast(); applyOpTheme(); if (S.screen === 'results') S.screen = 'search'; if (S.screen === 'dep' && S.dep.stop) loadDepartures(); }
          render();
        } },
          opLogo(o, 'opabbr'),
          h('span', { class: 'opname', style: 'flex:1;min-width:0' }, h('b', {}, o.name), h('span', {}, o.city)),
          o.id === S.op ? h('span', { class: 'sr' }, '(aktiv)') : null))),
      h('div', { class: 'divider' }),
      h('div', {},
        item('alert', 'Störungsmeldungen', openAlerts, count ? h('span', { class: 'count' }, count) : null),
        item('gear', 'Einstellungen', openSettings),
        item('save', 'Favoriten sichern', openBackup),
        item('info', 'Datenquellen & Credits', openCredits),
        S.me.isAdmin ? h('a', { class: 'menuitem', href: 'admin.html' }, icon('shield'), h('span', {}, 'Admin-Bereich')) : null),
      h('p', { class: 'foot' }, `Version ${S.app.version} · Angemeldet mit „${S.me.name}“`));
    const onKey = e => { if (e.key === 'Escape') close(); };
    function close() { scrim.remove(); drawer.remove(); document.removeEventListener('keydown', onKey); }
    document.addEventListener('keydown', onKey);
    document.body.append(scrim, drawer);
    drawer.querySelector('[aria-current=true]').focus();
  }

  function openAlerts() {
    const map = S.alerts[S.op];
    const alerts = map ? [...map.values()].sort((a, b) => SEV[b.severity] - SEV[a.severity]) : [];
    openSheet('Störungsmeldungen', [h('div', { class: 'pane' },
      h('p', { class: 'hint' }, `Meldungen aus deinen letzten Abfragen bei ${opInfo().name}. Je mehr Abfahrten und Verbindungen du abrufst, desto vollständiger wird die Liste.`)),
      alerts.length ? h('div', { style: 'margin:0 16px;display:flex;flex-direction:column;gap:10px' },
        alerts.map(a => h('div', { class: `alerts ${a.severity}`, style: 'padding:12px 14px' }, h('b', {}, a.title), a.text ? h('p', { style: 'margin:6px 0 0;font-size:14px;line-height:1.45;white-space:pre-line' }, a.text) : null)))
        : h('div', { class: 'empty', style: 'margin:0 16px' }, 'Bisher keine Meldungen.')]);
  }

  function openSettings() {
    const startSel = h('select', { id: 'set-start' },
      h('option', { value: 'last' }, 'Zuletzt genutzter'),
      S.ops.map(o => h('option', { value: o.id }, `${o.name} (${o.city})`)));
    startSel.value = store.startOp;
    startSel.onchange = () => { store.startOp = startSel.value; save(); toast('Gespeichert'); };
    const themeSel = h('select', { id: 'set-theme' },
      h('option', { value: 'system' }, 'Wie das Gerät'), h('option', { value: 'light' }, 'Hell'), h('option', { value: 'dark' }, 'Dunkel'));
    themeSel.value = store.theme;
    themeSel.onchange = () => { store.theme = themeSel.value; save(); applyTheme(); };
    const close = openSheet('Einstellungen', [
      h('div', { class: 'pane' },
        h('label', { for: 'set-start' }, h('h3', {}, 'Verkehrsbetrieb beim Start')), startSel,
        h('label', { for: 'set-theme' }, h('h3', {}, 'Darstellung')), themeSel),
      h('div', { class: 'pane' }, h('h3', {}, 'Abmelden'),
        h('p', { class: 'hint' }, 'Meldet dieses Gerät ab. Deine Favoriten bleiben auf dem Gerät gespeichert.'),
        h('button', { class: 'btn ghost', onclick: async () => {
          try { await api('logout', { body: {} }); } catch { /* egal */ }
          close(); S.me = null; render();
        } }, 'Abmelden'))]);
  }

  function openBackup() {
    const file = h('input', { type: 'file', accept: 'application/json,.json', class: 'sr', id: 'imp' });
    file.onchange = async () => {
      const f = file.files[0];
      if (!f) return;
      try {
        const data = JSON.parse(await f.text());
        if (!data || data.app !== 'mobility' || typeof data.favs !== 'object') throw new Error();
        for (const key of ['favs', 'favStops']) {
          for (const [op, list] of Object.entries(data[key] || {})) {
            if (!Array.isArray(list)) continue;
            const mine = listFor(key, op);
            for (const x of list) {
              const id = key === 'favs' ? (x && x.from && x.to ? favKey(x.from, x.to) : null) : (x && x.id);
              if (!id) continue;
              const exists = mine.some(m => (key === 'favs' ? favKey(m.from, m.to) : m.id) === id);
              if (!exists) mine.push(x);
            }
          }
        }
        save(); toast('Favoriten importiert'); close(); render();
      } catch { toast('Die Datei ist keine gültige Mobility-Sicherung.'); }
    };
    const exportIt = () => {
      const blob = new Blob([JSON.stringify({ app: 'mobility', v: 1, exportedAt: new Date().toISOString(), favs: store.favs, favStops: store.favStops }, null, 2)], { type: 'application/json' });
      const a = h('a', { href: URL.createObjectURL(blob), download: `mobility-favoriten-${new Date().toISOString().slice(0, 10)}.json` });
      document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    };
    const n = Object.values(store.favs).reduce((s, l) => s + l.length, 0) + Object.values(store.favStops).reduce((s, l) => s + l.length, 0);
    const close = openSheet('Favoriten sichern', [h('div', { class: 'pane' },
      h('p', {}, `Deine Favoriten liegen nur auf diesem Gerät (${n} Einträge). Sichere sie als Datei, um sie aufzubewahren oder auf ein anderes Gerät zu übertragen.`),
      h('button', { class: 'btn', onclick: exportIt }, 'Als Datei speichern'),
      h('p', { class: 'hint' }, 'Beim Laden werden neue Einträge ergänzt, vorhandene bleiben erhalten.'),
      file, h('label', { for: 'imp', class: 'btn ghost', style: 'display:flex;align-items:center;justify-content:center' }, 'Aus Datei laden'))]);
  }

  function openCredits() {
    const link = (label, url) => h('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, label);
    openSheet('Datenquellen & Credits', [
      h('div', { class: 'pane' }, h('h3', {}, 'Woher die Daten kommen'),
        h('p', {}, 'neu.sw, RSAG, KVB und vorerst HVV: ', link('Transitous', 'https://transitous.org/'), ', ein freier Routingdienst. Die einzelnen Datenquellen stehen auf der ', link('Quellenseite von Transitous', 'https://transitous.org/sources/'), '. Kartendaten © ', link('OpenStreetMap-Mitwirkende', 'https://www.openstreetmap.org/copyright'), '.'),
        h('p', {}, 'BVG: ', link('v6.bvg.transport.rest', 'https://v6.bvg.transport.rest/'), ', ein freies Projekt; bei Ausfall springt Transitous ein.'),
        h('p', {}, 'HVV (sobald eingerichtet): Geofox-Schnittstelle des ', link('hvv', 'https://www.hvv.de/'), '.'),
        h('p', { class: 'hint' }, 'Alle Angaben ohne Gewähr. Tickets gibt es weiterhin in den Apps der Verkehrsbetriebe.')),
      h('div', { class: 'pane' }, h('h3', {}, 'Logos und Marken'),
        h('p', {}, 'Mobility ist ein privates Projekt und keine offizielle App von neu.sw, BVG, HVV, RSAG oder KVB. Es besteht keine Verbindung zu diesen Unternehmen.'),
        h('p', {}, 'Die Namen und Logos der Verkehrsbetriebe sind Marken der jeweiligen Unternehmen. Sie werden hier nur verwendet, um den gewählten Verkehrsbetrieb zu kennzeichnen, und sind nicht Teil des öffentlichen Quellcodes.')),
      h('div', { class: 'pane' }, h('h3', {}, 'Datenschutz'),
        h('p', {}, 'Favoriten und Einstellungen bleiben auf deinem Gerät. Der Server speichert für Statistiken nur, wann ein Zugangscode welche Art Abfrage gestellt hat, und den Namen der Start- oder Abfahrtshaltestelle; nach 90 Tagen wird das gelöscht.')),
      h('div', { class: 'pane' }, h('h3', {}, 'Software'),
        h('p', {}, `${S.app.name} ${S.app.version}, Open Source unter MIT-Lizenz. `, S.app.source ? link('Quellcode auf GitHub', S.app.source) : null, '.'),
        h('p', { class: 'hint' }, 'Schrift: Inter (SIL Open Font License). Karte: Leaflet (BSD-Lizenz).'))]);
  }

  // ---------- Anmeldung ----------
  function renderLogin() {
    const input = h('input', { id: 'code', autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false', placeholder: 'XXXX-XXXX-XXXX-XXXX', 'aria-describedby': 'code-hint' });
    const err = h('div', { class: 'err hidden', role: 'alert' });
    const btn = h('button', { class: 'btn', type: 'submit' }, 'Anmelden');
    const form = h('form', { class: 'login', onsubmit: async e => {
      e.preventDefault();
      btn.disabled = true; err.classList.add('hidden');
      try {
        const r = await api('login', { body: { code: input.value } });
        S.me = r.user; S.screen = 'search'; render();
      } catch (x) { err.textContent = x.message; err.classList.remove('hidden'); btn.disabled = false; }
    } },
      h('img', { class: 'logo', src: 'app-icons/icon-192.png', alt: '' }),
      h('h1', {}, S.app.name),
      h('p', { id: 'code-hint', class: 'hint', style: 'font-size:15px' }, 'Gib deinen Zugangscode ein. Du bekommst ihn von der Person, die diese App betreibt. Dieses Gerät bleibt danach angemeldet.'),
      h('label', { for: 'code', class: 'sr' }, 'Zugangscode'), input, err, btn);
    mount(form);
    input.focus();
  }

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('sw.js').catch(() => {}));
  }
  boot();
})();
