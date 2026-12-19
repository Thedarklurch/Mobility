'use strict';
/* Mobility – App-Oberfläche. Kein Framework, alle Texte werden als Text (nie als HTML) eingesetzt. */
(() => {
  const API = 'api.php';
  const STORE_KEY = 'mobility.v1';
  const root = document.getElementById('root');

  // ---------- Speicher auf dem Gerät ----------
  const defaults = { v: 1, op: null, wide: false, news: true, seenVersion: null, saved: [], startView: 'search', timeFmt: 'rel', textSize: 'normal', startOp: 'last', theme: 'system', favs: {}, favStops: {}, recent: {}, last: {}, opts: {} };
  let store = load();
  // Wurde die App auf diesem Gerät schon vor dieser Funktion genutzt? Dann gilt das nächste Update als neu.
  const usedBefore = !!(store.op || Object.keys(store.last || {}).length);
  if (store.opts && Array.isArray(store.opts.modes)) { delete store.opts.modes; }
  // Betriebe mit neuer interner Kennung: Rostock (rsag → vvw), Köln (kvb → vrs)
  (function migrateOpIds() {
    let changed = false;
    for (const [from, to] of [['rsag', 'vvw'], ['kvb', 'vrs']]) {
    for (const key of ['favs', 'favStops', 'recent', 'last']) {
      if (store[key] && store[key][from] && !store[key][to]) { store[key][to] = store[key][from]; delete store[key][from]; changed = true; }
    }
    if (store.opts && store.opts.modes && !Array.isArray(store.opts.modes) && store.opts.modes[from]) { store.opts.modes[to] = store.opts.modes[from]; delete store.opts.modes[from]; changed = true; }
    if (store.op === from) { store.op = to; changed = true; }
    if (store.startOp === from) { store.startOp = to; changed = true; }
    }
    if (changed) save();
  })();
  function load() {
    try { return Object.assign({}, defaults, JSON.parse(localStorage.getItem(STORE_KEY) || '{}')); }
    catch { return Object.assign({}, defaults); }
  }
  function save() { try { localStorage.setItem(STORE_KEY, JSON.stringify(store)); } catch { /* voll oder gesperrt */ } }
  const listFor = (key, op) => (store[key][op] ||= []);

  // ---------- Zustand ----------
  const S = {
    me: null, app: { name: 'Mobility', version: '' }, ops: [], map: null,
    op: null, wide: false, wideModes: null, screen: 'search', from: null, to: null,
    when: { mode: 'now', value: '' },
    dep: { stop: null, data: null, filter: 'all', loading: false, error: null },
    res: { data: null, loading: false, error: null, time: null },
    showAllFavs: false, alerts: {}, timer: null,
  };
  const opInfo = () => S.ops.find(o => o.id === S.op) || S.ops[0];
  // „Vor Ort“ nutzt die Daten des gewählten Betriebs, „Deutschlandweit“ eigene Listen unter "de".
  // Die Farben bleiben in beiden Fällen die des gewählten Betriebs.
  const key = () => (S.wide ? 'de' : S.op);
  const scopeName = () => (S.wide ? 'Deutschlandweit' : opInfo().name);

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
    bell: 'M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15zM10 20.5a2 2 0 0 0 4 0',
    next: 'M9 5l7 7-7 7', check: 'M5 12.5l4.5 4.5L19 7.5',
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
    map: 'M9 4L3 6v14l6-2 6 2 6-2V4l-6 2zM9 4v14M15 6v14',
    bookmark: 'M6 3h12v18l-6-4-6 4z',
    share: 'M18 8a3 3 0 1 0-2.8-4M6 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM18 22a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM8.6 13.5l6.8 4M15.4 6.5l-6.8 4',
    route: 'M6 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4zM18 9a2 2 0 1 0 0-4 2 2 0 0 0 0 4zM8 17h7a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h7', trash: 'M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3',
    news: 'M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 15l.8 2.2 2.2.8-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z',
    bolt: 'M13 3L5 14h6l-1 7 8-11h-6z', repeat: 'M17 2l3 3-3 3M4 11V9a4 4 0 0 1 4-4h16M7 22l-3-3 3-3M20 13v2a4 4 0 0 1-4 4H4',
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
    document.documentElement.dataset.size = ['large', 'xlarge'].includes(store.textSize) ? store.textSize : 'normal';
    applyOpTheme();
  }
  /** Färbt die App in den Farben des aktiven Verkehrsbetriebs. */
  function applyOpTheme() {
    // Anmeldung und Deutschlandweit: Grundfarbe Cyan, sonst die Farben des gewählten Betriebs
    const o = S.me && S.ops && S.ops.length && !S.wide ? opInfo() : null;
    const st = document.documentElement.style;
    if (!o) {
      ['--accent', '--accent-ink', '--accent-text', '--accent-soft'].forEach(v => st.removeProperty(v));
      const m = document.querySelector('meta[name=theme-color]'); if (m) m.setAttribute('content', '#7BD0DA');
      return;
    }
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
      S.wideModes = me.wide ? me.wide.modes : null;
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
    S.wide = !!S.wideModes && (store.startOp === 'de' || (store.startOp === 'last' && !!store.wide));
    restoreLast();
    pruneSaved(); pruneShares();
    applyOpTheme();
    const st = history.state;
    if (st && st.mobility && st.screen === 'dep') S.screen = 'dep';
    else if (!(st && st.mobility) && store.startView === 'dep') S.screen = 'dep'; // Einstellung „Ansicht beim Start“
    history.replaceState(navState(), '');
    render();
    if (S.screen === 'dep' && S.dep.stop) loadDepartures();
    if (st && st.mobility && st.screen === 'results' && S.from && S.to) search();
    const tripParam = new URLSearchParams(location.search).get('trip');
    if (tripParam) {
      history.replaceState(navState(), '', location.pathname);
      openTripByKey(tripParam);
    } else maybeShowNews();
    pushRefresh();
  }
  /** Aus einer Benachrichtigung: gemerkte Fahrt öffnen. */
  function openTripByKey(k) {
    const rec = savedList().find(x => x.key === k);
    if (rec) openTrip(rec);
    else toast('Diese Fahrt ist nicht mehr gemerkt.');
  }
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', e => {
      if (e.data && e.data.type === 'openTrip' && S.me) openTripByKey(String(e.data.key || ''));
    });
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
    const l = store.last[key()] || {};
    S.from = l.from || null; S.to = l.to || null;
    S.dep = { stop: l.depStop || null, data: null, filter: 'all', loading: false, error: null };
    S.res = { data: null, loading: false, error: null, time: null };
  }
  function rememberLast() {
    store.last[key()] = { from: S.from, to: S.to, depStop: S.dep.stop };
    store.op = S.op;
    store.wide = S.wide;
    save();
  }

  // ---------- Zurück-Geste und Zurück-Taste ----------
  // Jede Ansicht außer der Suche und jedes offene Fenster (Menü, Blatt, Karte) bekommt einen Eintrag im Verlauf.
  // So schließt „Zurück“ erst das Fenster, dann geht es zur Suche, und erst dort verlässt man die App.
  const overlays = [];
  let reuseEntry = false;   // Fenster gerade per Knopf geschlossen: sein Eintrag kann gleich weiterverwendet werden
  let pushedScreen = false; // liegt unter der aktuellen Ansicht ein Eintrag mit der Suche?
  const skips = [];         // eigene Rücksprünge, deren popstate wir nicht als „Zurück“ verstehen
  const navState = () => ({ mobility: 1, screen: S.screen });
  function goBack(n, after) { skips.push(after || null); history.go(-n); }
  function overlayOpened(close) {
    const entry = { close };
    if (reuseEntry) { reuseEntry = false; history.replaceState(navState(), ''); }
    else history.pushState(navState(), '');
    overlays.push(entry);
    return entry;
  }
  function overlayClosed(entry) {
    const i = overlays.indexOf(entry);
    if (i < 0) return;
    overlays.splice(i, 1);
    // Öffnet sich direkt danach ein anderes Fenster (z. B. aus dem Menü), nutzt es diesen Eintrag weiter.
    reuseEntry = true;
    setTimeout(() => { if (reuseEntry) { reuseEntry = false; goBack(1); } }, 0);
  }
  function setScreen(screen, noRender) {
    if (screen === S.screen) { if (!noRender) render(); return; }
    const from = S.screen;
    S.screen = screen;
    if (screen === 'search') {
      let n = reuseEntry ? 1 : 0;
      reuseEntry = false;
      if (pushedScreen) { n++; pushedScreen = false; }
      if (n) goBack(n, () => history.replaceState(navState(), ''));
      else history.replaceState(navState(), '');
    } else if (reuseEntry) {
      reuseEntry = false;
      if (from === 'search') { history.replaceState(navState(), ''); pushedScreen = true; }
      else goBack(1, () => history.replaceState(navState(), ''));
    } else if (from === 'search') {
      history.pushState(navState(), ''); pushedScreen = true;
    } else {
      history.replaceState(navState(), '');
    }
    if (!noRender) render();
    if (screen === 'dep' && S.dep.stop && !S.dep.data && !S.dep.loading) loadDepartures();
  }
  window.addEventListener('popstate', e => {
    if (skips.length) { const after = skips.shift(); if (after) after(); return; }
    if (overlays.length) { overlays.pop().close(true); return; }
    if (!S.me) return;
    let screen = (e.state && e.state.screen) || 'search';
    if (screen === 'results' && !S.res.data && !S.res.loading) screen = 'search';
    if (screen === 'trip' && !S.trip) screen = 'search';
    if (screen === 'search') pushedScreen = false;
    if (screen !== S.screen) { S.screen = screen; render(); }
  });

  /** „Bussteig A“ für eigene Buchstaben-Bussteige, sonst „Gl./Steig 3“. */
  const platformLabel = p => (/^[A-Z]$/.test(String(p)) ? `Bussteig ${p}` : `Gl./Steig ${p}`);

  // ---------- Gemerkte Fahrten ----------
  // Gespeichert auf dem Gerät, mit der ganzen Verbindung, damit sie auch ohne neue Suche angezeigt werden kann.
  const tripStart = j => new Date(j.dep || j.plannedDep).getTime();
  const tripEnd = j => new Date(j.arr || j.plannedArr).getTime();
  const lineSig = j => j.legs.filter(l => !l.walk).map(l => l.line || '').join('+');
  const savedKey = (op, from, to, j) => [op, from.id, to.id, j.plannedDep || j.dep, lineSig(j)].join('|');
  const savedList = () => (Array.isArray(store.saved) ? store.saved : []);
  const isSaved = k => savedList().some(x => x.key === k);
  function pruneSaved() {
    const cut = Date.now() - 6 * 3600e3; // sechs Stunden nach Ankunft verschwinden sie
    const keep = savedList().filter(x => x && x.j && tripEnd(x.j) > cut);
    if (keep.length !== savedList().length) { store.saved = keep; save(); pushSync(); }
  }
  function toggleSaved(j, ctx) {
    const k = ctx.key || savedKey(ctx.op, ctx.from, ctx.to, j);
    if (isSaved(k)) {
      store.saved = savedList().filter(x => x.key !== k);
      if (activeShare(k)) { endShare(k, true); toast('Nicht mehr gemerkt, Teilen beendet'); } else toast('Nicht mehr gemerkt');
    } else {
      const list = savedList().concat([{ key: k, op: ctx.op, opName: ctx.opName, from: ctx.from, to: ctx.to, j, savedAt: Date.now(), updatedAt: Date.now() }]);
      list.sort((a, b) => tripStart(a.j) - tripStart(b.j));
      store.saved = list.slice(-30);
      toast('Fahrt gemerkt');
      save();
      const old = S.altOf && S.altOf !== k ? activeShare(S.altOf) : null;
      if (old) offerReplace(S.altOf, savedList().find(x => x.key === k));
      else maybeAskPush();
    }
    save();
    pushSync();
  }

  // ---------- Benachrichtigungen ----------
  // Der Server kennt nur die gemerkten Fahrten dieses Geräts und eine zufällige Gerätekennung.
  const PUSH_DEFAULTS = { enabled: true, reminder: 30, disrupt: true, alight: true, vibFrom: 3 };
  const ua = navigator.userAgent || '';
  const isIOS = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  const isAndroid = /Android/.test(ua);
  const isStandalone = () => (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
  const pushSupported = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const pushState = () => (store.push && typeof store.push === 'object' ? store.push : (store.push = { asked: false, on: false, device: null, prefs: { ...PUSH_DEFAULTS } }));
  const pushPrefs = () => Object.assign({}, PUSH_DEFAULTS, pushState().prefs || {});
  function deviceId() {
    const ps = pushState();
    if (!ps.device) {
      const b = new Uint8Array(18); crypto.getRandomValues(b);
      ps.device = btoa(String.fromCharCode(...b)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
      save();
    }
    return ps.device;
  }
  const b64ToBytes = s => { const b = atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)); return Uint8Array.from(b, c => c.charCodeAt(0)); };
  async function pushSubscribe() {
    const reg = await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
      const { key } = await api('push.key');
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(key) });
    }
    await api('push.register', { body: { device: deviceId(), sub: sub.toJSON(), prefs: pushPrefs(), platform: isAndroid ? 'android' : isIOS ? 'ios' : 'other' } });
  }
  /** Schaltet Benachrichtigungen ein. Gibt true zurück, wenn es geklappt hat. */
  async function pushEnable() {
    if (!pushSupported()) return false;
    let perm = Notification.permission;
    if (perm === 'default') perm = await Notification.requestPermission();
    if (perm !== 'granted') { toast('Benachrichtigungen sind im Browser nicht erlaubt.'); return false; }
    try {
      await pushSubscribe();
      const ps = pushState(); ps.on = true; ps.prefs = pushPrefs(); save();
      await pushSync(true);
      return true;
    } catch (e) { toast(`Hat nicht geklappt: ${e.message || 'unbekannter Fehler'}`); return false; }
  }
  async function pushDisable() {
    const ps = pushState(); ps.on = false; save();
    try { await api('push.unregister', { body: { device: deviceId() } }); } catch { /* beim nächsten Mal */ }
    try { const reg = await navigator.serviceWorker.ready; const sub = await reg.pushManager.getSubscription(); if (sub) await sub.unsubscribe(); } catch { /* egal */ }
  }
  let syncTimer = null;
  /** Schickt die gemerkten Fahrten an den Server (kurz verzögert, damit mehrere Änderungen zusammen gehen). */
  function pushSync(now) {
    if (!pushState().on) return Promise.resolve();
    clearTimeout(syncTimer);
    const run = async () => {
      const trips = savedList().filter(x => tripEnd(x.j) > Date.now() - 900e3)
        .map(x => ({ key: x.key, op: x.op, from: x.from, to: x.to, j: x.j }));
      try {
        const r = await api('push.sync', { body: { device: deviceId(), trips } });
        if (r && r.registered === false && Notification.permission === 'granted') { await pushSubscribe(); await api('push.sync', { body: { device: deviceId(), trips } }); }
      } catch { /* nächster Versuch beim nächsten Merken oder Start */ }
    };
    if (now) return run();
    return new Promise(res => { syncTimer = setTimeout(() => run().then(res), 800); });
  }
  /** Beim Start: Anmeldung auffrischen (falls der Browser sie erneuert hat) und abgleichen. */
  async function pushRefresh() {
    const ps = pushState();
    if (!ps.on || !pushSupported()) return;
    if (Notification.permission !== 'granted') { await pushDisable(); return; } // im Browser wieder entzogen
    try { await pushSubscribe(); await pushSync(true); } catch { /* später */ }
  }
  async function savePushPrefs(patch) {
    const ps = pushState(); ps.prefs = Object.assign(pushPrefs(), patch); save();
    if (ps.on) { try { await api('push.prefs', { body: { device: deviceId(), prefs: ps.prefs } }); } catch { /* nächster Start */ } }
  }
  /** Kleines Fenster mit Titel, Inhalt und Knöpfen (wie „Was ist neu“). */
  function openDialog(badge, title, content, buttons) {
    const prevFocus = document.activeElement;
    let closed = false, ov = null;
    const box = h('div', { class: 'newsdialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'dlg-title', onclick: e => { if (e.target === box) close(); } },
      h('div', { class: 'card small', tabindex: '-1' },
        h('div', { class: 'newshead' },
          h('span', { class: 'newsbadge' }, icon('bell'), badge),
          h('button', { class: 'iconbtn closebtn', 'aria-label': 'Schließen', onclick: () => close() }, icon('close'))),
        h('h2', { id: 'dlg-title' }, title),
        content,
        h('div', { class: 'actions' }, buttons.map(([label, fn, ghost, manual]) => h('button', { class: ghost ? 'btn ghost' : 'btn grow', onclick: e => {
          // manual: die Aktion schließt das Fenster selbst (z. B. erst nach einer Abfrage, damit ein folgendes Fenster den Verlaufseintrag übernimmt)
          if (manual) { e.currentTarget.disabled = true; fn(() => close()); return; }
          close(); if (fn) fn();
        } }, label)))));
    const onKey = e => { if (e.key === 'Escape') close(); };
    function close(fromBack) {
      if (closed) return;
      closed = true;
      box.remove(); document.removeEventListener('keydown', onKey);
      if (prevFocus && prevFocus.focus) prevFocus.focus();
      if (!fromBack) overlayClosed(ov);
    }
    document.addEventListener('keydown', onKey);
    document.body.append(box);
    ov = overlayOpened(close);
    box.firstChild.focus({ preventScroll: true });
    return close;
  }
  const pushPurposes = () => h('ul', { class: 'pushlist' },
    h('li', {}, h('b', {}, 'Erinnerung'), ' vor der Abfahrt'),
    h('li', {}, h('b', {}, 'Störungen'), ': Ausfall, Verspätung, anderes Gleis oder ein gefährdeter Umstieg'),
    h('li', {}, h('b', {}, 'Aus- und Umsteigen'), ': „Noch 3 Stationen“ bis „Nächste Station aussteigen“'));
  function iosInstallSteps() {
    return [h('p', { class: 'hint', style: 'margin:0' }, 'Auf dem iPhone gehen Benachrichtigungen nur, wenn Mobility auf dem Home-Bildschirm liegt:'),
      h('ol', { class: 'steps' },
        h('li', {}, 'In Safari unten auf „Teilen“ tippen (Quadrat mit Pfeil nach oben).'),
        h('li', {}, '„Zum Home-Bildschirm“ wählen und „Hinzufügen“ tippen.'),
        h('li', {}, 'Mobility vom Home-Bildschirm aus öffnen und hier in den Einstellungen die Benachrichtigungen einschalten.'))];
  }
  /** Beim ersten Merken einmal fragen, ob die App Bescheid geben soll. */
  function maybeAskPush() {
    const ps = pushState();
    if (ps.asked || ps.on) return;
    if (isIOS && !isStandalone()) {
      ps.asked = true; save();
      openDialog('Benachrichtigungen', 'Soll ich dir Bescheid geben?', [
        h('p', { style: 'margin:0' }, 'Für gemerkte Fahrten kann Mobility dir Hinweise schicken:'), pushPurposes(), ...iosInstallSteps()],
        [['Alles klar', null]]);
      return;
    }
    if (!pushSupported() || Notification.permission === 'denied') return;
    ps.asked = true; save();
    openDialog('Benachrichtigungen', 'Soll ich dir Bescheid geben?', [
      h('p', { style: 'margin:0' }, 'Für gemerkte Fahrten kann Mobility dir Hinweise schicken:'), pushPurposes(),
      h('p', { class: 'hint', style: 'margin:0' }, 'Danach fragt dein Browser noch einmal nach. Ändern kannst du alles in den Einstellungen.')],
      [['Nein, danke', () => toast('Kein Problem. Einschalten geht jederzeit in den Einstellungen.'), true],
       ['Ja, gern', async () => { if (await pushEnable()) toast('Benachrichtigungen sind an'); }]]);
  }
  /** Bereich „Benachrichtigungen“ in den Einstellungen. */
  function pushPane() {
    const ps = pushState(), pr = pushPrefs();
    const pane = h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Benachrichtigungen'));
    if (isIOS && !isStandalone()) { pane.append(...iosInstallSteps()); return pane; }
    if (!pushSupported()) { pane.append(h('p', { class: 'hint' }, 'Dieser Browser kann keine Benachrichtigungen anzeigen.')); return pane; }
    if (Notification.permission === 'denied') {
      pane.append(h('p', { class: 'hint' }, 'Benachrichtigungen sind für diese Seite im Browser blockiert. Erlauben kannst du sie in den Website-Einstellungen deines Browsers (Schloss-Symbol neben der Adresse).'));
      return pane;
    }
    const sw = (checked, onchange) => { const el = h('input', { type: 'checkbox', class: 'switch' }); el.checked = checked; el.onchange = () => onchange(el); return el; };
    const sub = h('div', { class: 'subprefs' });
    const setSubState = on => { sub.classList.toggle('off', !on); sub.querySelectorAll('input,select').forEach(el => { el.disabled = !on; }); };
    const master = sw(!!ps.on, async el => {
      el.disabled = true;
      const ok = el.checked ? await pushEnable() : (await pushDisable(), true);
      if (el.checked && !ok) el.checked = false;
      el.disabled = false; setSubState(el.checked);
      toast(el.checked ? 'Benachrichtigungen sind an' : 'Benachrichtigungen sind aus');
    });
    const remSel = h('select', { id: 'set-rem' }, [[0, 'Aus'], [15, '15 Minuten vorher'], [30, '30 Minuten vorher'], [45, '45 Minuten vorher'], [60, '1 Stunde vorher'], [120, '2 Stunden vorher']].map(([v, t]) => h('option', { value: v }, t)));
    remSel.value = String(pr.reminder);
    remSel.onchange = () => { savePushPrefs({ reminder: +remSel.value }); toast('Gespeichert'); };
    const vibSel = h('select', { id: 'set-vib' }, [[3, 'Ab 3 Stationen vorher'], [2, 'Ab 2 Stationen vorher'], [1, 'Erst bei der letzten Station']].map(([v, t]) => h('option', { value: v }, t)));
    vibSel.value = String(pr.vibFrom);
    vibSel.onchange = () => { savePushPrefs({ vibFrom: +vibSel.value }); toast('Gespeichert'); };
    const row = (title, hint, el) => h('label', { class: 'switchrow' }, h('span', {}, h('b', {}, title), hint ? h('span', { class: 'hint' }, hint) : null), el);
    sub.append(
      h('label', { for: 'set-rem' }, h('h3', {}, 'Erinnerung vor der Abfahrt')), remSel,
      row('Störungen', 'Ausfall, Verspätung ab 5 Minuten, anderes Gleis, gefährdeter Umstieg', sw(pr.disrupt, el => { savePushPrefs({ disrupt: el.checked }); toast('Gespeichert'); })),
      row('Um- und Aussteige-Hinweise', isAndroid ? 'Ab 5 Stationen vorher still, dann mit Vibration' : 'Bei 3 und 2 Stationen vorher und vor der letzten Station', sw(pr.alight, el => { savePushPrefs({ alight: el.checked }); toast('Gespeichert'); })),
      ...(isAndroid ? [h('label', { for: 'set-vib' }, h('h3', {}, 'Vibration')), vibSel] : []));
    pane.append(row('Für gemerkte Fahrten', 'Nur für Fahrten, die du mit dem Lesezeichen merkst', master), sub);
    setSubState(!!ps.on);
    return pane;
  }

  // ---------- Alternative Verbindung & Fahrt teilen ----------
  /** Sucht dieselbe Strecke neu: vor der Abfahrt ab Start, unterwegs ab dem nächsten Umstieg. */
  function searchAlternative(rec) {
    const j = rec.j, now = Date.now();
    let from = rec.from;
    if (tripStart(j) <= now) {
      const next = j.legs.find(l => !l.walk && l.from.id && new Date(l.from.time || l.from.planned).getTime() > now);
      if (next) from = { id: next.from.id, name: next.from.name, lat: next.from.lat, lon: next.from.lon };
    }
    if (rec.op === 'de') { if (S.wideModes && !S.wide) { S.wide = true; switched(); } }
    else if (S.ops.some(o => o.id === rec.op) && (S.op !== rec.op || S.wide)) { S.op = rec.op; S.wide = false; switched(); }
    S.from = from; S.to = rec.to; rememberLast();
    S.resFilter = 'all';
    S.altOf = rec.key;
    search(new Date(Math.max(now, tripStart(j) - 20 * 60e3)).toISOString());
  }
  const sharesMap = () => (store.shares && typeof store.shares === 'object' && !Array.isArray(store.shares) ? store.shares : (store.shares = {}));
  function activeShare(k) { const s = sharesMap()[k]; return s && s.expiresAt * 1000 > Date.now() ? s : null; }
  function pruneShares() {
    const m = sharesMap();
    let changed = false;
    for (const k of Object.keys(m)) if (!(m[k] && m[k].expiresAt * 1000 > Date.now())) { delete m[k]; changed = true; }
    if (changed) save();
  }
  const shareUrl = s => new URL(s.path, location.origin + location.pathname).href;
  const firstName = () => ((S.me && S.me.name) || '').split(' ')[0] || 'Du';
  const tripPayload = rec => ({ key: rec.key, op: rec.op, from: rec.from, to: rec.to, j: rec.j });
  async function sendLink(s, rec) {
    const url = shareUrl(s);
    const text = `${firstName()} ist unterwegs: ${rec.from.name} → ${rec.to.name}. Hier kannst du mitverfolgen, wo ${firstName() === 'Du' ? 'ich' : firstName()} gerade bin:`;
    if (navigator.share) {
      try { await navigator.share({ title: 'Meine Fahrt', text, url }); return; } catch (e) { if (e && e.name === 'AbortError') return; }
    }
    try { await navigator.clipboard.writeText(url); toast('Link kopiert'); } catch { toast('Kopieren ging nicht. Halte den Link gedrückt.'); }
  }
  /** Link anlegen; closeDialog schließt das fragende Fenster erst danach, damit das Teilen-Blatt sauber im Verlauf landet. */
  async function createShare(rec, closeDialog) {
    try {
      const r = await api('share.create', { body: { trip: tripPayload(rec) } });
      sharesMap()[rec.key] = { id: r.id, token: r.token, path: r.path, expiresAt: r.expiresAt, from: rec.from.name, to: rec.to.name };
      save();
      if (closeDialog) closeDialog();
      render();
      shareSheet(rec);
    } catch (e) { if (closeDialog) closeDialog(); toast(e.message); }
  }
  async function endShare(k, quiet) {
    const s = sharesMap()[k];
    if (!s) return;
    delete sharesMap()[k]; save();
    try { await api('share.end', { body: { id: s.id, token: s.token } }); if (!quiet) toast('Teilen beendet'); }
    catch (e) { if (!quiet) toast(e.message); }
    render();
  }
  async function replaceShare(oldKey, rec) {
    const s = sharesMap()[oldKey];
    if (!s || !rec) return;
    try {
      const r = await api('share.replace', { body: { id: s.id, token: s.token, trip: tripPayload(rec) } });
      delete sharesMap()[oldKey];
      sharesMap()[rec.key] = { ...s, path: r.path, expiresAt: r.expiresAt, from: rec.from.name, to: rec.to.name };
      save(); render();
      toast('Der Link zeigt jetzt die neue Fahrt');
    } catch (e) { toast(e.message); }
  }
  /** Nach dem Merken einer Alternative: geteilten Link auf die neue Fahrt umstellen? */
  function offerReplace(oldKey, rec) {
    const s = activeShare(oldKey);
    if (!s || !rec) return;
    openDialog('Fahrt teilen', 'Geteilten Link umstellen?', [
      h('p', { style: 'margin:0' }, `Du teilst gerade ${s.from} → ${s.to}. Sollen die anderen ab jetzt die neue Fahrt um ${time(rec.j.dep)} sehen? Der Link bleibt derselbe.`)],
      [['Nein', null, true], ['Ja, umstellen', () => replaceShare(oldKey, rec)]]);
  }
  /** Teilen-Knopf einer gemerkten Fahrt. */
  function openShare(rec) {
    if (activeShare(rec.key)) return shareSheet(rec);
    pruneShares();
    const other = Object.entries(sharesMap()).find(([k]) => k !== rec.key && activeShare(k));
    if (other) {
      const [ok, os] = other;
      openDialog('Fahrt teilen', 'Neuer Link oder umstellen?', [
        h('p', { style: 'margin:0' }, `Du teilst schon ${os.from} → ${os.to}. Du kannst diesen Link auf die neue Fahrt umstellen, dann müssen die anderen nichts Neues öffnen.`)],
        [['Neuer Link', done => createShare(rec, done), true, true], ['Link umstellen', () => replaceShare(ok, rec)]]);
      return;
    }
    openDialog('Fahrt teilen', 'Fahrt teilen?', [
      h('p', { style: 'margin:0' }, `Mit dem Link kann jemand ohne Zugangscode mitverfolgen, wo du auf dieser Fahrt gerade bist. Angezeigt wird dein Name „${firstName()}“.`),
      h('p', { class: 'hint', style: 'margin:0' }, 'Der Link läuft 15 Minuten nach der Ankunft von selbst ab. Beenden kannst du ihn jederzeit.')],
      [['Abbrechen', null, true], ['Link erstellen', done => createShare(rec, done), false, true]]);
  }
  function shareSheet(rec) {
    const s = activeShare(rec.key);
    if (!s) return;
    const url = shareUrl(s);
    const field = h('input', { class: 'sharelink', readonly: 'readonly', value: url, 'aria-label': 'Link zur geteilten Fahrt', onfocus: e => e.target.select() });
    let armed = false;
    const endBtn = h('button', { class: 'btn ghost endshare', onclick: () => {
      if (!armed) { armed = true; endBtn.textContent = 'Wirklich beenden?'; setTimeout(() => { armed = false; endBtn.textContent = 'Teilen beenden'; }, 4000); return; }
      close(); endShare(rec.key);
    } }, 'Teilen beenden');
    const close = openSheet('Fahrt teilen', [h('div', { class: 'pane' },
      h('p', { style: 'margin:0' }, `${rec.from.name} → ${rec.to.name}`),
      h('p', { class: 'hint', style: 'margin:0' }, `Wer den Link hat, sieht diese Fahrt mit deinem Namen „${firstName()}“. Der Link gilt bis ${fmt.format(new Date(s.expiresAt * 1000))} Uhr.`),
      field,
      h('div', { class: 'actions' },
        h('button', { class: 'btn grow', onclick: () => sendLink(s, rec) }, icon('share'), navigator.share ? 'Link senden' : 'Link kopieren'),
        navigator.share ? h('button', { class: 'btn ghost', onclick: async () => { try { await navigator.clipboard.writeText(url); toast('Link kopiert'); } catch { field.select(); } } }, 'Kopieren') : null),
      endBtn)]);
  }
  /** Knöpfe unter einer gemerkten Fahrt. */
  function tripActions(rec, t) {
    const j = rec.j, now = Date.now();
    const ended = tripEnd(j) <= now;
    // Nur wenn die Fahrt so nicht mehr klappt: Ausfall, Ein- oder Ausstieg entfällt, Fahrt nicht mehr zu finden. Verspätungen zählen nicht.
    const trouble = t.missing || j.cancelled || j.legs.some(l => !l.walk && (l.cancelled || (l.from && l.from.cancelled) || (l.to && l.to.cancelled)));
    const onLast = tripStart(j) <= now && !j.legs.some(l => !l.walk && l.from.id && new Date(l.from.time || l.from.planned).getTime() > now);
    const s = activeShare(rec.key);
    const alt = trouble && !ended && !onLast ? h('button', { class: 'btn grow', onclick: () => searchAlternative(rec) }, icon('route'), 'Alternative suchen') : null;
    const share = tripEnd(j) + 15 * 60e3 > now ? h('button', { class: 'btn ghost grow', onclick: () => openShare(rec) }, icon('share'), s ? 'Geteilt' : 'Teilen') : null;
    if (!alt && !share) return null;
    return h('div', { class: 'tripactions' }, alt, share,
      s ? h('p', { class: 'hint', style: 'margin:0;flex-basis:100%' }, `Wird geteilt, Link gilt bis ${fmt.format(new Date(s.expiresAt * 1000))} Uhr.`) : null);
  }

  /** Nächste gemerkte Fahrt, die läuft oder in den nächsten 12 Stunden losgeht. */
  function nextSaved() {
    const now = Date.now();
    return savedList().filter(x => tripEnd(x.j) > now && tripStart(x.j) < now + 12 * 3600e3)
      .sort((a, b) => tripStart(a.j) - tripStart(b.j))[0] || null;
  }
  function openTrip(rec) {
    S.trip = { rec, loading: true, error: null, missing: false };
    setScreen('trip');
    refreshTrip();
  }
  /** Holt die Fahrt neu, um Echtzeit und Störungen zu aktualisieren. */
  async function refreshTrip() {
    const t = S.trip;
    if (!t) return;
    const rec = t.rec;
    t.loading = true;
    try {
      const time = new Date(new Date(rec.j.plannedDep || rec.j.dep).getTime() - 60000).toISOString();
      const data = await api('journeys', { body: { op: rec.op, from: rec.from, to: rec.to, time, arriveBy: false, opts: {},
        enrich: { plannedDep: rec.j.plannedDep || rec.j.dep, sig: lineSig(rec.j) } } });
      // gleiche Linien und (fast) gleiche Soll-Abfahrt; ein paar Sekunden Unterschied kommen in den Daten vor
      const want = new Date(rec.j.plannedDep || rec.j.dep).getTime();
      const match = data.journeys.find(j => lineSig(j) === lineSig(rec.j) && Math.abs(new Date(j.plannedDep || j.dep).getTime() - want) <= 90000);
      if (match) {
        rec.j = match; rec.updatedAt = Date.now();
        const stored = savedList().find(x => x.key === rec.key);
        if (stored) { stored.j = match; stored.updatedAt = rec.updatedAt; save(); }
        t.missing = false;
      } else t.missing = true;
      t.error = null;
    } catch (e) { t.error = e.message; }
    t.loading = false;
    if (S.screen === 'trip' && S.trip === t) render();
  }
  function tripStatus(j) {
    const first = j.legs.find(l => !l.walk);
    return j.cancelled ? ['Fällt aus', 'bad'] : !j.realtime ? ['Fahrplan', 'plan']
      : (first && first.delayMin > 0) ? [`+${first.delayMin} min`, 'bad'] : ['pünktlich', 'ok'];
  }
  function renderTrip() {
    const t = S.trip;
    if (!t) { S.screen = 'search'; return render(); }
    const rec = t.rec, j = rec.j;
    const ctx = { op: rec.op, opName: rec.opName, from: rec.from, to: rec.to, key: rec.key };
    const wrap = journeyCard(j, true, ctx);
    const det = wrap.querySelector('.detail'), body = wrap.querySelector('.jbody');
    if (det) { det.classList.remove('hidden'); body.setAttribute('aria-expanded', 'true'); }
    const d = new Date(tripStart(j));
    mount(
      h('header', { class: 'head' },
        h('div', { class: 'row' },
          h('button', { class: 'iconbtn', 'aria-label': 'Zurück', onclick: () => setScreen('search') }, icon('back')),
          h('div', { class: 'headtitle' }, h('b', {}, `${rec.from.name} → ${rec.to.name}`),
            h('span', {}, `Gemerkte Fahrt · ${relDay(d)}, ${fmt.format(d)} · ${rec.opName || ''}`)),
          h('button', { class: 'iconbtn', 'aria-label': 'Aktualisieren', onclick: () => { refreshTrip(); render(); } }, icon('refresh')))),
      h('div', { class: 'results', style: 'padding-top:14px' },
        t.loading ? h('p', { class: 'hint', style: 'margin:0 4px' }, 'Echtzeit wird aktualisiert …') : null,
        t.error ? h('div', { class: 'err' }, `Konnte nicht aktualisieren: ${t.error} Angezeigt wird der zuletzt bekannte Stand.`) : null,
        t.missing ? h('div', { class: 'err' }, 'Diese Fahrt ist in den aktuellen Daten nicht mehr zu finden. Vielleicht fällt sie aus oder wurde geändert. Such am besten neu.') : null,
        wrap,
        tripActions(rec, t),
        h('p', { class: 'hint', style: 'margin:6px 4px 0' }, `Stand ${fmt.format(new Date(rec.updatedAt || rec.savedAt))} Uhr.`,
          rec.j.dbRealtime ? ' Echtzeit der Züge: Deutsche Bahn.' : '')),
      h('div', { class: 'spacer' }));
    // Fortschritt und Countdown laufend nachziehen; Echtzeit alle 2 Minuten, solange die Fahrt bald losgeht oder läuft
    clearTimeout(S.tripTimer);
    S.tripTimer = setTimeout(() => {
      if (S.screen !== 'trip' || S.trip !== t) return;
      const soon = tripStart(j) - Date.now() < 3 * 3600e3 && tripEnd(j) > Date.now();
      if (soon && Date.now() - (rec.updatedAt || 0) > 110000) refreshTrip();
      render();
    }, 30000);
  }
  function openSavedList() {
    pruneSaved();
    const now = Date.now();
    const list = savedList().slice().sort((a, b) => tripStart(a.j) - tripStart(b.j));
    const row = rec => {
      const j = rec.j, d = new Date(tripStart(j)), st = tripStatus(j);
      const running = tripStart(j) <= now && tripEnd(j) > now, past = tripEnd(j) <= now;
      const mins = Math.round((tripStart(j) - now) / 60000);
      const when = past ? 'vorbei' : running ? 'läuft gerade' : mins < 60 ? `in ${mins} min` : relDay(d);
      return h('div', { class: 'savedrow' + (past ? ' past' : '') },
        h('button', { class: 'savedmain', onclick: () => { close(); openTrip(rec); } },
          h('span', { class: 'savedtop' }, h('b', {}, `${time(j.dep)} → ${time(j.arr)}`), h('span', { class: 'savedwhen' + (running ? ' run' : '') }, when)),
          h('span', { class: 'savedsub' }, `${relDay(d)} · ${rec.from.name} → ${rec.to.name}`),
          h('span', { class: 'savedsub' }, [j.legs.filter(l => !l.walk).map(l => l.line).join(' › '), rec.opName, st[0], activeShare(rec.key) ? 'geteilt' : null].filter(Boolean).join(' · '))),
        h('button', { class: 'iconbtn small', 'aria-label': `Gemerkte Fahrt ${time(j.dep)} entfernen`, onclick: () => {
          store.saved = savedList().filter(x => x.key !== rec.key); save(); pushSync();
          if (activeShare(rec.key)) endShare(rec.key, true);
          close(); openSavedList(); render();
        } }, icon('trash')));
    };
    const close = openSheet('Gemerkte Fahrten', [h('div', { class: 'pane' },
      list.length ? h('div', { class: 'savedlist' }, list.map(row))
        : h('p', { class: 'hint', style: 'margin:0' }, 'Noch keine Fahrt gemerkt. Tippe bei einer Verbindung auf das Lesezeichen oben rechts.'),
      h('p', { class: 'hint', style: 'margin:0' }, 'Gemerkte Fahrten liegen nur auf diesem Gerät und verschwinden sechs Stunden nach der Ankunft.'))]);
  }
  /** Große Karte auf der Startseite. */
  function nextTripCard() {
    const rec = nextSaved();
    if (!rec) return null;
    const j = rec.j, now = Date.now(), st = tripStatus(j);
    const running = tripStart(j) <= now;
    const mins = Math.max(0, Math.round((tripStart(j) - now) / 60000));
    const left = Math.max(0, Math.round((tripEnd(j) - now) / 60000));
    const big = running ? `noch ${left} min` : mins < 60 ? `${mins} min` : time(j.dep);
    const first = j.legs.find(l => !l.walk) || j.legs[0];
    const more = savedList().filter(x => tripEnd(x.j) > now).length - 1;
    return h('section', { class: 'section' },
      h('button', { class: 'nexttrip', onclick: () => openTrip(rec) },
        h('span', { class: 'ntlabel' }, running ? 'DEINE FAHRT LÄUFT' : 'DEINE NÄCHSTE FAHRT'),
        h('span', { class: 'ntrow' }, h('span', { class: 'ntbig' }, big), h('span', { class: 'st ' + st[1] }, st[0])),
        h('b', { class: 'ntline' }, `${time(j.dep)} ${first.line || ''} → ${rec.to.name}`),
        h('span', { class: 'ntsub' }, [`ab ${first.from.name}`, first.from.platform ? platformLabel(first.from.platform) : null, `an ${time(j.arr)}`].filter(Boolean).join(' · '))),
      more > 0 ? h('button', { class: 'linkbtn', style: 'margin:10px 4px 0', onclick: openSavedList }, `+ ${more} weitere gemerkte ${more === 1 ? 'Fahrt' : 'Fahrten'}`) : null);
  }

  // ---------- Hauptansicht ----------
  function render() {
    stopTimer();
    clearTimeout(S.tripTimer);
    if (!S.me) return renderLogin();
    if (S.screen === 'results') return renderResults();
    if (S.screen === 'trip') return renderTrip();
    if (S.screen === 'dep') return renderDepartures();
    return renderSearch();
  }

  function topRow() {
    return h('div', { class: 'row' },
      h('button', { class: 'iconbtn', 'aria-label': 'Menü öffnen', onclick: openMenu }, icon('menu')),
      h('div', { class: 'seg', role: 'group', 'aria-label': 'Ansicht' },
        h('button', { 'aria-pressed': S.screen === 'search' ? 'true' : 'false', onclick: () => setScreen('search') }, 'Suche'),
        h('button', { 'aria-pressed': S.screen === 'dep' ? 'true' : 'false', onclick: () => setScreen('dep') }, 'Abfahrten')));
  }
  /** Kleine Zeile über der Überschrift: wo gerade gesucht wird, mit „i“ für die enthaltenen Orte. Gewechselt wird über das Burger-Menü. */
  function opChip() {
    if (S.wide) return h('div', { class: 'placeline' }, icon('map'), 'Deutschlandweit');
    const o = opInfo();
    return h('div', { class: 'placeline' }, icon('pin'), o.city,
      o.places && o.places.length ? h('button', { class: 'infobtn', 'aria-label': `Welche Orte gehören zu ${o.city}?`, onclick: () => openPlaces(o) }, icon('info')) : null);
  }
  /** Kleines Fenster: welche Orte zum Suchgebiet gehören. */
  function openPlaces(o) {
    const prevFocus = document.activeElement;
    let closed = false, ov = null;
    const box = h('div', { class: 'newsdialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'places-title', onclick: e => { if (e.target === box) close(); } },
      h('div', { class: 'card small', tabindex: '-1' },
        h('div', { class: 'newshead' },
          h('span', { class: 'newsbadge' }, icon('pin'), o.name),
          h('button', { class: 'iconbtn closebtn', 'aria-label': 'Schließen', onclick: () => close() }, icon('close'))),
        h('h2', { id: 'places-title' }, o.city),
        h('p', { class: 'hint', style: 'font-size:15px;margin:0' }, `Gesucht wird im Umkreis von ${o.radiusKm} km um ${o.centerName || o.searchCity || o.city}. Dazu gehören zum Beispiel:`),
        h('ul', { class: 'placelist' }, [o.centerName || o.searchCity].filter(Boolean).concat(o.places).map(p => h('li', {}, p))),
        h('p', { class: 'hint', style: 'margin:0' }, 'Ort nicht dabei? Im Menü auf „Deutschlandweit“ umschalten, dann findest du jede Haltestelle in Deutschland.'),
        h('button', { class: 'btn', onclick: () => close() }, 'OK')));
    const onKey = e => { if (e.key === 'Escape') close(); };
    function close(fromBack) {
      if (closed) return;
      closed = true;
      box.remove(); document.removeEventListener('keydown', onKey);
      if (prevFocus && prevFocus.focus) prevFocus.focus();
      if (!fromBack) overlayClosed(ov);
    }
    document.addEventListener('keydown', onKey);
    document.body.append(box);
    ov = overlayOpened(close);
    box.firstChild.focus({ preventScroll: true });
  }

  function renderSearch() {
    const o = opInfo();
    const favs = listFor('favs', key());
    const shown = S.showAllFavs ? favs : favs.slice(0, 2);
    const whenLabel = S.when.mode === 'now' ? 'Jetzt'
      : `${S.when.mode === 'arr' ? 'An' : 'Ab'} ${fmt.format(new Date(S.when.value))}`;
    mount(
      h('header', { class: 'head big' }, topRow(), opChip(),
        h('div', { class: 'titlerow' }, h('h1', { class: 'title' }, 'Wohin fährst du?'),
          o.logo && !S.wide ? h('span', { class: 'herologo' }, h('img', { src: o.logo, alt: o.name })) : null)),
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
      nextTripCard(),
      h('section', { class: 'section' },
        h('div', { class: 'sechead' }, h('h2', {}, 'Meine Fahrten'),
          favs.length > 2 ? h('button', { class: 'linkbtn', onclick: () => { S.showAllFavs = !S.showAllFavs; render(); } }, S.showAllFavs ? 'Weniger' : `Alle anzeigen (${favs.length})`) : null),
        favs.length
          ? h('div', { class: 'grid2' }, shown.map(f => favCard(f)))
          : h('div', { class: 'empty' }, `Noch keine Favoriten für ${scopeName()}. Such eine Verbindung und tippe oben auf den Stern.`),
        h('p', { class: 'hint' }, 'Favoriten werden nur auf diesem Gerät gespeichert, getrennt nach Verkehrsbetrieb. Deutschlandweit hat eigene Favoriten.')),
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
  const isFav = (a, b) => listFor('favs', key()).some(f => favKey(f.from, f.to) === favKey(a, b));
  function toggleFav(a, b) {
    const list = listFor('favs', key());
    const i = list.findIndex(f => favKey(f.from, f.to) === favKey(a, b));
    if (i >= 0) { list.splice(i, 1); toast('Aus „Meine Fahrten“ entfernt'); }
    else { list.unshift({ from: slim(a), to: slim(b) }); toast('In „Meine Fahrten“ gespeichert'); }
    save();
  }
  const slim = s => ({ id: s.id, name: s.name, origName: s.origName || undefined, place: s.place || '', lat: s.lat, lon: s.lon });
  function pushRecent(stop) {
    const list = listFor('recent', key()).filter(s => s.id !== stop.id);
    list.unshift(slim(stop));
    store.recent[key()] = list.slice(0, 8);
    save();
  }

  // ---------- Verbindungssuche ----------
  function whenTime() { return S.when.mode === 'now' ? null : new Date(S.when.value).toISOString(); }
  async function search(timeIso) {
    if (!S.from || !S.to) { toast('Bitte Start und Ziel wählen.'); return; }
    if (S.from.id === S.to.id) { toast('Start und Ziel sind gleich.'); return; }
    if (timeIso === undefined) { S.resFilter = 'all'; S.altOf = null; } // neue Suche: Filter zurücksetzen, beim Blättern bleibt er
    S.res = { data: null, loading: true, error: null, time: timeIso ?? whenTime() };
    setScreen('results');
    try {
      const data = await api('journeys', { body: { op: key(), from: S.from, to: S.to, time: S.res.time, arriveBy: !timeIso && S.when.mode === 'arr', opts: effectiveOpts() } });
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
    const all = S.res.data ? S.res.data.journeys : [];
    // Filterleiste: Alle · Schnellste · Direkt (oder Wenigste Umstiege)
    const has = tag => j => (j.tags || []).includes(tag);
    const fast = all.filter(has('Schnellste')), few = all.filter(has('Wenigste Umstiege'));
    const fewLabel = few.length && few[0].transfers === 0 ? 'Direkt' : 'Wenigste Umstiege';
    let filter = S.resFilter || 'all';
    if ((filter === 'fast' && !fast.length) || (filter === 'few' && !few.length)) filter = 'all';
    const journeys = filter === 'fast' ? fast : filter === 'few' ? few : all;
    const fchip = (id, ic, label, n, cls) => h('button', { class: 'fchip' + (cls ? ' ' + cls : ''), 'aria-pressed': filter === id ? 'true' : 'false',
      onclick: () => { S.resFilter = id; render(); } }, ic ? icon(ic) : null, `${label} · ${n}`);
    const filterBar = !S.res.loading && (fast.length || few.length) ? h('div', { class: 'filterbar', role: 'group', 'aria-label': 'Verbindungen filtern' },
      fchip('all', null, 'Alle', all.length),
      fast.length ? fchip('fast', 'bolt', 'Schnellste', fast.length, 'fast') : null,
      few.length ? fchip('few', 'repeat', fewLabel, few.length, 'few') : null) : null;
    mount(
      h('header', { class: 'head' },
        h('div', { class: 'row' },
          h('button', { class: 'iconbtn', 'aria-label': 'Zurück', onclick: () => setScreen('search') }, icon('back')),
          h('div', { class: 'headtitle' }, h('b', {}, `${S.from.name} → ${S.to.name}`),
            h('span', {}, `${relDay(t)}, ${S.when.mode === 'arr' && !S.res.paged ? 'an' : 'ab'} ${fmt.format(t)} · ${scopeName()}`)),
          star),
        h('div', { class: 'pager' },
          h('button', { onclick: () => page(-1), disabled: !all.length }, 'Früher'),
          h('button', { onclick: () => page(1), disabled: !all.length }, 'Später'),
          h('button', { onclick: () => search(S.res.time), 'aria-label': 'Aktualisieren' }, icon('refresh')))),
      S.res.data && S.res.data.note ? h('p', { class: 'note', style: 'margin-top:14px' }, S.res.data.note) : null,
      filterBar,
      h('div', { class: 'results' },
        S.res.loading ? h('div', { class: 'loading' }, h('div', { class: 'spin' }), 'Suche Verbindungen …') : null,
        S.res.error ? h('div', { class: 'err' }, S.res.error) : null,
        !S.res.loading && !S.res.error && all.length === 0 ? h('div', { class: 'empty' }, 'Keine Verbindungen gefunden.') : null,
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
  function journeyCard(j, first, ctx) {
    ctx = ctx || { op: key(), opName: scopeName(), from: S.from, to: S.to };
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
        j.tags && j.tags.length ? h('div', { class: 'tags' }, j.tags.map(t => t === 'Schnellste' ? h('span', { class: 'tag fast' }, icon('bolt'), t)
          : t === 'Wenigste Umstiege' ? h('span', { class: 'tag few' }, icon('repeat'), t) : h('span', { class: 'tag' }, t))) : null,
        h('div', { class: 'jtop' },
          h('span', { class: 'jtimes' }, time(j.dep), lateDep ? h('s', {}, time(j.plannedDep)) : null, ' – ', time(j.arr), lateArr ? h('s', {}, time(j.plannedArr)) : null),
          h('span', { class: 'jdur' }, durText(j.durationMin))),
        h('div', { class: 'legs' }, j.legs.flatMap((l, i) => [
          l.walk ? h('span', { class: 'legchip walk' }, `${l.durationMin} min zu Fuß`) : (() => {
            const b = lineBadge(l.line, l.mode, l.color);
            if (l.cancelled) { b.classList.add('gone'); b.setAttribute('aria-label', `${l.line || 'Fahrt'} fällt aus`); }
            return b;
          })(),
          i < j.legs.length - 1 ? h('span', { class: 'sep', 'aria-hidden': 'true' }, '›') : null])),
        // Ausfälle direkt an der Verbindung, nicht nur in der Lasche darunter
        cancelInfo(j).slice(0, 2).map(c => h('div', { class: 'goneline ' + (c.severity === 'severe' ? 'bad' : 'warn') }, icon('alert'), h('span', {}, c.short))),
        h('div', { class: 'jfoot' },
          h('span', {}, (j.transfers === 0 ? 'Direkt' : j.transfers === 1 ? '1 Umstieg' : `${j.transfers} Umstiege`) + (inMin >= 0 && inMin <= 60 ? ` · in ${inMin} min` : '')),
          h('span', { class: 'st ' + status[1] }, status[0])),
        j.tightest === 'risk' ? h('div', { class: 'warnline risk' }, icon('alert'), 'Anschluss gefährdet')
          : j.tightest === 'tight' ? h('div', { class: 'warnline' }, icon('alert'), 'Knapper Umstieg') : null),
      detail);
    if (ctx.from && ctx.to) {
      const k = ctx.key || savedKey(ctx.op, ctx.from, ctx.to, j), on = isSaved(k);
      const bm = h('button', { class: 'bmbtn' + (on ? ' on' : ''), 'aria-pressed': on ? 'true' : 'false',
        'aria-label': on ? 'Gemerkte Fahrt entfernen' : 'Fahrt merken', onclick: e => { e.stopPropagation(); toggleSaved(j, ctx); render(); } }, icon('bookmark'));
      card.append(bm);
    }
    return h('div', { class: 'jwrap' }, card, cardAlerts(j));
  }
  /** Lasche unter der Karte: gelb bei Störungen, rot bei Ausfällen, blau bei reinen Hinweisen. */
  /** Was genau ausfällt: ganze Fahrten (rot) und entfallende Zwischenhalte (gelb, Ein- und Ausstieg nicht betroffen). */
  function cancelInfo(j) {
    const out = [];
    j.legs.forEach(l => {
      if (l.walk) return;
      const line = l.line || 'Fahrt';
      const dir = l.direction ? ` Richtung ${l.direction}` : '';
      if (l.cancelled) {
        out.push({ title: `${line} fällt aus`, severity: 'severe', short: `${line} fällt aus · ab ${l.from.name} ${time(l.from.planned || l.from.time)}`,
          text: `${line}${dir} ab ${l.from.name} um ${time(l.from.planned || l.from.time)} fällt aus. Wähle am besten eine andere Verbindung.` });
        return;
      }
      if (l.from.cancelled || l.to.cancelled) {
        const where = l.from.cancelled ? l.from.name : l.to.name;
        out.push({ title: `${line} hält nicht in ${where}`, severity: 'severe', short: `${line} hält nicht in ${where}`,
          text: `${line}${dir} hält heute nicht in ${where}. ${l.from.cancelled ? 'Einsteigen' : 'Aussteigen'} ist dort nicht möglich. Wähle am besten eine andere Verbindung.` });
        return;
      }
      const gone = (l.stops || []).filter(st => st.cancelled).map(st => st.name);
      if (gone.length) {
        const what = gone.length === 1 ? `Halt ${gone[0]} entfällt` : `${gone.length} Halte entfallen`;
        out.push({ title: `${line}: ${what}`, severity: 'warning', short: `${line}: ${what}`,
          text: `Entfällt: ${gone.join(', ')}. Dein Ein- und Ausstieg (${l.from.name} → ${l.to.name}) ist nicht betroffen.` });
      }
    });
    return out;
  }
  function cardAlerts(j) {
    const specific = cancelInfo(j);
    let alerts = specific.concat(j.alerts || []);
    const legGone = j.legs.some(l => !l.walk && l.cancelled);
    if (!alerts.length && !j.cancelled) return null;
    if (!alerts.length) alerts = [{ title: 'Ausfall', text: 'Mindestens eine Fahrt dieser Verbindung fällt aus. Welche, ist in den Daten nicht angegeben.', severity: 'severe' }];
    const worst = legGone ? 'severe' : alerts.reduce((m, a) => SEV[a.severity] > SEV[m] ? a.severity : m, 'info');
    const word = worst === 'info' ? 'Hinweis' : 'Störung';
    const label = alerts.length > 1 ? `${word} · ${alerts.length} Meldungen` : word;
    return alertBox(alerts, 'cardalerts', { worst, label, titles: true });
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
    const place = p => [p.name, p.platform ? platformLabel(p.platform) : null].filter(Boolean).join(', ');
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
      const accent = getComputedStyle(document.documentElement).getPropertyValue('--accent-text').trim() || '#1A6B76';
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
    // Fortschritt: Gefahrenes wird grau, „Jetzt etwa hier“ zeigt die Position laut Fahrplan und Echtzeit
    const now = Date.now(), ms = x => (x ? new Date(x).getTime() : NaN);
    const startPast = ms(l.from.time) <= now, endPast = ms(l.to.time) <= now;
    const riding = !l.walk && startPast && !endPast && !l.cancelled;
    const pastCls = past => (past ? ' past' : '');
    const timeCell = p => {
      const late = p.planned && p.time && p.planned !== p.time;
      return h('span', { class: 'lt' }, h('b', { class: late ? 'late' : '' }, time(p.time)), late ? h('s', {}, time(p.planned)) : null);
    };
    const stopRow = (p, kind) => h('div', { class: 'lrow' + pastCls(ms(p.time) <= now) },
      h('span', { class: 'lrail ' + kind }, h('i')),
      h('span', { class: 'lname' }, h('b', {}, p.name), p.platform ? h('span', {}, platformLabel(p.platform)) : null),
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
        h('span', { class: 'lmeta' }, lineBadge(l.line, l.mode, l.color), l.direction ? h('span', {}, l.direction) : null)));
      if (l.also && l.also.length) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }),
        h('span', { class: 'also' }, 'auch um ', l.also.map(a => time(a.time) + (a.line && a.line !== l.line ? ` (${a.line})` : '')).join(', '))));
      if (l.cancelled) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }),
        h('span', { class: 'cancelpill bad' }, icon('alert'), 'Diese Fahrt fällt aus')));
      const gone = stops.filter(st => st.cancelled).map(st => st.name);
      if (!l.cancelled && gone.length) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }),
        h('span', { class: 'cancelpill warn' }, icon('alert'),
          `${gone.length <= 2 ? gone.join(' und ') + (gone.length === 1 ? ' entfällt' : ' entfallen') : gone.length + ' Halte entfallen'} · Ein- und Ausstieg nicht betroffen`)));
      if (l.alerts && l.alerts.length) mid.push(h('div', { class: 'lrow' }, h('span', { class: 'lrail' }), h('div', { style: 'flex:1;min-width:0' }, alertBox(l.alerts))));
      const openList = riding || (!l.cancelled && stops.some(st => st.cancelled)); // entfallende Halte und laufende Fahrt gleich zeigen
      const list = h('div', { class: openList ? '' : 'hidden' }, stops.map(st => h('div', { class: 'lrow small' + (st.cancelled ? ' cancelled' : '') + pastCls(ms(st.time) <= now) },
        h('span', { class: 'lrail sdot' }, h('i')),
        h('span', { class: 'lname' }, st.name, st.cancelled ? ' (entfällt)' : ''),
        h('span', { class: 'lt' }, time(st.time), st.delayMin > 0 ? h('small', { class: 'st bad' }, `+${st.delayMin}`) : null))));
      const label = h('span', { class: 'lride' }, h('span', {}, `${n} ${n === 1 ? 'Halt' : 'Halte'}`), h('span', { class: 'ldur' }, `${l.durationMin} min`));
      mid.push(stops.length
        ? h('button', { class: 'lrow ridebtn', 'aria-expanded': openList ? 'true' : 'false', onclick: e => {
            e.stopPropagation();
            const open = list.classList.toggle('hidden') === false;
            e.currentTarget.setAttribute('aria-expanded', String(open));
            e.currentTarget.querySelector('.lrail').classList.toggle('dots', !open);
          } }, h('span', { class: 'lrail' + (openList ? '' : ' dots') }, h('i'), h('i'), h('i')), label, icon('down'))
        : h('div', { class: 'lrow ridebtn' }, h('span', { class: 'lrail' }), label),
        list);
      if (riding) {
        const next = stops.find(st => ms(st.time) > now && !st.cancelled) || l.to;
        const marker = h('div', { class: 'lrow nowrow' }, h('span', { class: 'lrail' }, h('i', { class: 'nowdot' })),
          h('span', { class: 'nowtxt' }, `Jetzt etwa hier · nächster Halt ${next.name}`));
        const before = [...list.children].find((row, i) => stops[i] && ms(stops[i].time) > now);
        if (before) list.insertBefore(marker, before); else list.append(marker);
      }
    }
    if (startPast) mid.forEach(row => { if (row && row.classList && row.classList.contains('lrow')) row.classList.add('past'); });
    return h('div', { class: 'leg' + (l.walk ? ' walkleg' : ''), style: `--lc:${lc}` },
      stopRow(l.from, 'start'), mid, stopRow(l.to, 'end'));
  }

  // ---------- Meldungen ----------
  const SEV = { info: 0, warning: 1, severe: 2 };
  function alertBox(alerts, extra = '', opt = {}) {
    const worst = opt.worst || alerts.reduce((m, a) => SEV[a.severity] > SEV[m] ? a.severity : m, 'info');
    const single = alerts.length === 1 && !opt.titles;
    const list = h('ul', { class: 'hidden' }, alerts.map(a => h('li', {}, single ? null : h('b', {}, a.title), a.text ? h('p', {}, a.text) : null,
      a.url ? h('a', { href: a.url, target: '_blank', rel: 'noopener noreferrer' }, 'Mehr Infos') : null)));
    const label = opt.label || (alerts.length === 1 ? alerts[0].title : `${alerts.length} Meldungen`);
    return h('div', { class: `alerts ${worst} ${extra}` },
      h('button', { 'aria-expanded': 'false', onclick: e => {
        e.stopPropagation();
        const open = list.classList.toggle('hidden') === false;
        e.currentTarget.setAttribute('aria-expanded', String(open));
      } }, icon('alert'), h('span', { style: 'flex:1;min-width:0' }, label), icon('down')),
      list);
  }
  function collectAlerts(alerts) {
    const map = (S.alerts[key()] ||= new Map());
    for (const a of alerts) map.set(a.title + '|' + a.text, a);
  }

  // ---------- Abfahrten ----------
  function renderDepartures() {
    const stop = S.dep.stop;
    const fav = stop && listFor('favStops', key()).some(s => s.id === stop.id);
    const favBtn = stop ? h('button', { class: 'star' + (fav ? ' on' : ''), 'aria-label': fav ? 'Haltestelle aus Favoriten entfernen' : 'Haltestelle als Favorit speichern', onclick: () => {
      const list = listFor('favStops', key());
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
    const favs = listFor('favStops', key());
    const recent = listFor('recent', key()).filter(r => !favs.some(f => f.id === r.id)).slice(0, 4);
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
          h('span', {}, [store.timeFmt === 'abs' ? (mins <= 0 ? 'jetzt' : mins < 60 ? `in ${mins} min` : null) : time(d.when), d.platform ? platformLabel(d.platform) : null].filter(Boolean).join(' · '))),
        h('span', { class: 'deptime' }, h('b', {}, store.timeFmt === 'abs' ? time(d.when) : mins <= 0 ? 'jetzt' : mins < 60 ? `${mins} min` : time(d.when)),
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
      const data = await api('departures', { body: { op: key(), stop: S.dep.stop } });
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
      const favs = listFor('favStops', key());
      const rec = listFor('recent', key()).filter(r => !favs.some(f => f.id === r.id));
      list.replaceChildren(...favs.map(s => item(s, 'star')), ...rec.map(s => item(s, 'clock')));
      status.textContent = favs.length || rec.length ? '' : S.wide ? 'Tippe mindestens zwei Buchstaben. Gesucht wird in ganz Deutschland, schreib am besten den Ort dazu, z. B. „Köln Hbf“.' : `Tippe mindestens zwei Buchstaben. Gesucht wird im Gebiet ${opInfo().city}.`;
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) { showDefaults(); return; }
      status.textContent = 'Suche …';
      timer = setTimeout(async () => {
        const my = ++seq;
        try {
          const data = await api('stops', { query: { op: key(), q } });
          if (my !== seq) return;
          list.replaceChildren(...data.stops.map(s => item(s, 'pin')));
          status.textContent = data.stops.length ? '' : 'Nichts gefunden. Anders schreiben?';
        } catch (e) { if (my === seq) status.textContent = e.message; }
      }, 300);
    });
    const close = openSheet(title, [h('div', { style: 'padding:6px 16px 2px' }, input), status, list], () => input.focus());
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
  const opModes = () => (S.wide ? (S.wideModes || MODE_KEYS) : (opInfo().modes || MODE_KEYS));
  const modesFor = op => (store.opts && store.opts.modes && !Array.isArray(store.opts.modes) && store.opts.modes[op]) || null;
  function effectiveOpts() {
    const o = { ...(store.opts || {}) };
    delete o.modes;
    const m = modesFor(key());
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
        ...(avail.length > 1 ? group(S.wide ? 'Verkehrsmittel (deutschlandweit)' : `Verkehrsmittel bei ${opInfo().name}`, avail.map(m => [m, m === 'tram' && S.op === 'vrs' && !S.wide ? 'Stadtbahn' : MODE[m].label]),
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
            if (o.modes) byOp[key()] = o.modes; else delete byOp[key()];
            const next = { ...o };
            delete next.modes;
            if (Object.keys(byOp).length) next.modes = byOp;
            store.opts = next; save(); close(); render();
          } }, 'Übernehmen')));
    }
    sync();
    const close = openSheet('Suchoptionen', [body, h('p', { class: 'hint', style: 'padding:0 24px' }, (avail.length > 1 ? 'Umstiege und Barrierefreiheit gelten überall, die Verkehrsmittel nur für ' + (S.wide ? 'die deutschlandweite Suche' : opInfo().name) + '.' : 'Gilt für alle Verkehrsbetriebe.') + ' Gespeichert wird auf diesem Gerät.')]);
  }

  // ---------- Vollbild-Blatt ----------
  function openSheet(title, content, onOpen) {
    const prevFocus = document.activeElement;
    const sheet = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
      h('div', { class: 'inner' },
        h('div', { class: 'sheethead' }, h('button', { class: 'iconbtn', 'aria-label': 'Schließen', onclick: () => close() }, icon('back')), h('h2', {}, title)),
        content, h('div', { class: 'spacer' })));
    const onKey = e => { if (e.key === 'Escape') close(); };
    let closed = false, entry = null;
    function close(fromBack) {
      if (closed) return;
      closed = true;
      sheet.remove(); document.removeEventListener('keydown', onKey); if (prevFocus && prevFocus.focus) prevFocus.focus(); if (S.screen === 'dep' && S.dep.data) startTimer();
      if (!fromBack) overlayClosed(entry);
    }
    document.addEventListener('keydown', onKey);
    document.body.append(sheet);
    entry = overlayOpened(close);
    (onOpen || (() => sheet.querySelector('button').focus()))();
    return close;
  }

  // ---------- Menü ----------
  function openMenu() {
    const count = S.alerts[key()] ? S.alerts[key()].size : 0;
    const scrim = h('div', { class: 'scrim', onclick: () => close() });
    const item = (ic, label, fn, extra) => h('button', { class: 'mrow', onclick: () => { close(); fn(); } },
      icon(ic), h('span', { class: 'mlabel' }, label), extra || null, h('span', { class: 'chev' }, icon('next')));
    const drawer = h('nav', { class: 'drawer', 'aria-label': 'Hauptmenü' });
    const foot = () => h('p', { class: 'foot' }, 'Angemeldet als ', h('b', {}, S.me.name), ` · Version ${S.app.version}`);
    let sub = null; // Unteransicht „Betrieb auswählen“
    function showMain() {
      const o = opInfo();
      drawer.replaceChildren(
        h('div', { class: 'mhead' },
          h('div', {}, h('span', { class: 'brand' }, S.app.name), h('span', { class: 'tagline' }, 'Dein Weg. Alles an einem Ort.')),
          h('button', { class: 'iconbtn closebtn', 'aria-label': 'Menü schließen', onclick: () => close() }, icon('close'))),
        h('div', { class: 'mbody' },
          S.wideModes ? [h('span', { class: 'label' }, 'SUCHBEREICH'),
            h('div', { class: 'scope', role: 'group', 'aria-label': 'Suchbereich' },
              h('button', { 'aria-pressed': S.wide ? 'false' : 'true', onclick: () => { close(); setScope(false); } }, icon('pin'), 'Vor Ort'),
              h('button', { 'aria-pressed': S.wide ? 'true' : 'false', onclick: () => { close(); setScope(true); } }, icon('map'), 'Deutschlandweit'))] : null,
          h('button', { class: 'opcard', onclick: () => showPicker(), 'aria-label': `${S.wide ? 'Lokalen Betrieb wechseln' : 'Verkehrsbetrieb wechseln'}, aktuell ${o.name}` },
            opLogo(o, 'opabbr big'),
            h('span', { class: 'opname' },
              h('span', { class: 'opkind' }, S.wide ? 'Lokalen Betrieb wechseln' : 'Aktiver Verkehrsbetrieb'),
              h('b', {}, o.name), h('span', {}, o.city)),
            h('span', { class: 'chev' }, icon('next'))),
          S.wide ? h('p', { class: 'hint', style: 'margin:-4px 4px 0' }, 'Deutschlandweite Suche ausgewählt. Dein lokaler Betrieb bleibt verfügbar.') : null,
          h('span', { class: 'label' }, 'UNTERWEGS'),
          h('div', { class: 'mgroup' },
            item('alert', 'Störungsmeldungen', openAlerts, count ? h('span', { class: 'count' }, count) : null),
            item('bookmark', 'Gemerkte Fahrten', openSavedList, savedList().length ? h('b', { class: 'countbadge' }, String(savedList().length)) : null)),
          h('span', { class: 'label' }, 'APP & INFOS'),
          h('div', { class: 'mgroup' },
            item('sliders', 'Einstellungen', openSettings),
            item('news', 'Was ist neu', openChangelog),
            item('info', 'Datenquellen & Credits', openCredits),
            S.me.isAdmin ? h('a', { class: 'mrow', href: 'admin.html', onclick: e => {
              // Erst den Menü-Eintrag aus dem Verlauf nehmen, damit „Zurück“ im Admin-Bereich direkt in der App landet
              e.preventDefault();
              close(true);
              const i = overlays.indexOf(entry);
              if (i >= 0) overlays.splice(i, 1);
              goBack(1, () => { location.href = 'admin.html'; });
            } }, icon('shield'), h('span', { class: 'mlabel' }, 'Admin-Bereich'), h('span', { class: 'chev' }, icon('next'))) : null)),
        foot());
    }
    function showPicker() {
      const input = h('input', { class: 'msearch', type: 'search', placeholder: 'Betrieb oder Region suchen', 'aria-label': 'Betrieb oder Region suchen', autocomplete: 'off' });
      const list = h('div', { class: 'mgroup' });
      const info = h('span', { class: 'hint', style: 'margin:0 4px' });
      const ops = S.ops.slice().sort((a, b) => a.name.localeCompare(b.name, 'de'));
      const fill = () => {
        const q = input.value.trim().toLowerCase();
        const hits = ops.filter(o => !q || [o.name, o.city, o.centerName, ...(o.places || [])].filter(Boolean).some(t => t.toLowerCase().includes(q)));
        info.textContent = q ? `${hits.length} von ${ops.length} Betrieben` : `${ops.length} Betriebe · alphabetisch`;
        list.replaceChildren(...(hits.length ? hits.map(o => h('button', { class: 'mrow oprow', 'aria-current': o.id === S.op ? 'true' : 'false', onclick: () => pick(o) },
          opLogo(o, 'opabbr'), h('span', { class: 'opname' }, h('b', {}, o.name), h('span', {}, o.city)),
          o.id === S.op ? h('span', { class: 'chev on' }, icon('check'), h('span', { class: 'sr' }, '(aktiv)')) : h('span', { class: 'chev' }, icon('next'))))
          : [h('p', { class: 'hint', style: 'margin:12px' }, 'Kein Betrieb gefunden.')]));
      };
      input.addEventListener('input', fill);
      fill();
      drawer.replaceChildren(
        h('div', { class: 'mhead' },
          h('button', { class: 'mback', onclick: () => backToMain() }, icon('back'), 'Zurück zum Menü'),
          h('button', { class: 'iconbtn closebtn', 'aria-label': 'Menü schließen', onclick: () => close() }, icon('close'))),
        h('div', { class: 'mbody' },
          h('div', {}, h('h2', { class: 'mtitle' }, 'Betrieb auswählen'), h('span', { class: 'hint' }, S.wide ? 'Für die Suche vor Ort. Deutschlandweit bleibt eingestellt.' : 'Nach Betrieb oder Region suchen.')),
          ops.length > 4 ? input : null, info, list),
        foot());
      sub = overlayOpened(fromBack => { sub = null; if (!fromBack || closed) return; showMain(); drawer.querySelector('.opcard').focus(); });
      (ops.length > 4 ? input : list.querySelector('button')).focus({ preventScroll: true });
    }
    function backToMain() {
      const e = sub; sub = null;
      if (e) overlayClosed(e);
      showMain(); drawer.querySelector('.opcard').focus();
    }
    function pick(o) {
      if (S.wide) {
        // Deutschlandweit bleibt; nur der Betrieb für „Vor Ort“ wechselt
        if (o.id !== S.op) { S.op = o.id; store.op = o.id; save(); toast(`Vor Ort: ${o.name}`); }
        backToMain();
        return;
      }
      close();
      if (o.id !== S.op) { S.op = o.id; switched(); }
      render();
    }
    showMain();
    const onKey = e => { if (e.key === 'Escape') { if (sub) backToMain(); else close(); } };
    let closed = false, entry = null;
    function close(fromBack) {
      if (closed) return;
      closed = true;
      scrim.remove(); drawer.remove(); document.removeEventListener('keydown', onKey);
      if (fromBack) return;
      if (sub) {
        // Menü und Unteransicht haben je einen Verlaufseintrag: beide auf einmal zurück
        [sub, entry].forEach(x => { const i = overlays.indexOf(x); if (i >= 0) overlays.splice(i, 1); });
        sub = null;
        goBack(2);
        return;
      }
      overlayClosed(entry);
    }
    document.addEventListener('keydown', onKey);
    document.body.append(scrim, drawer);
    entry = overlayOpened(close);
    (drawer.querySelector('[aria-current=true], .scope [aria-pressed=true]') || drawer.querySelector('button')).focus();
  }

  /** Nach Wechsel von Betrieb oder Suchgebiet: gespeicherte Eingaben laden und Farben setzen. */
  function switched() {
    S.showAllFavs = false; restoreLast(); rememberLast(); applyOpTheme();
    if (S.screen === 'results') setScreen('search', true);
    if (S.screen === 'dep' && S.dep.stop) loadDepartures();
  }
  function setScope(wide) {
    if (S.wide !== wide) { S.wide = wide; switched(); }
    render();
  }

  function openAlerts() {
    const map = S.alerts[key()];
    const alerts = map ? [...map.values()].sort((a, b) => SEV[b.severity] - SEV[a.severity]) : [];
    openSheet('Störungsmeldungen', [h('div', { class: 'pane' },
      h('p', { class: 'hint' }, `Meldungen aus deinen letzten Abfragen ${S.wide ? 'in der deutschlandweiten Suche' : 'bei ' + opInfo().name}. Je mehr Abfahrten und Verbindungen du abrufst, desto vollständiger wird die Liste.`)),
      alerts.length ? h('div', { style: 'margin:0 16px;display:flex;flex-direction:column;gap:10px' },
        alerts.map(a => h('div', { class: `alerts ${a.severity}`, style: 'padding:12px 14px' }, h('b', {}, a.title), a.text ? h('p', { style: 'margin:6px 0 0;font-size:14px;line-height:1.45;white-space:pre-line' }, a.text) : null)))
        : h('div', { class: 'empty', style: 'margin:0 16px' }, 'Bisher keine Meldungen.')]);
  }

  function openSettings() {
    const sel = (id, value, opts, onchange) => {
      const el = h('select', { id }, opts.map(([v, t]) => h('option', { value: v }, t)));
      el.value = value;
      el.onchange = () => { onchange(el.value); save(); toast('Gespeichert'); };
      return el;
    };
    const field = (id, label, el) => [h('label', { for: id }, h('h3', {}, label)), el];
    const startSel = sel('set-start', store.startOp,
      [['last', 'Zuletzt genutzter'], ...S.ops.map(o => [o.id, `${o.name} (${o.city})`]), ...(S.wideModes ? [['de', 'Deutschlandweit']] : [])],
      v => { store.startOp = v; });
    const viewSel = sel('set-view', store.startView, [['search', 'Verbindungssuche'], ['dep', 'Abfahrten']], v => { store.startView = v; });
    const themeSel = sel('set-theme', store.theme, [['system', 'Wie das Gerät'], ['light', 'Hell'], ['dark', 'Dunkel']], v => { store.theme = v; applyTheme(); });
    const sizeSel = sel('set-size', store.textSize, [['normal', 'Normal'], ['large', 'Groß'], ['xlarge', 'Sehr groß']], v => { store.textSize = v; applyTheme(); });
    const timeSel = sel('set-time', store.timeFmt, [['rel', 'Minuten bis zur Abfahrt („in 5 min“)'], ['abs', 'Uhrzeit („14:32“)']], v => { store.timeFmt = v; });
    const newsCb = h('input', { type: 'checkbox', class: 'switch' });
    newsCb.checked = store.news !== false;
    newsCb.onchange = () => { store.news = newsCb.checked; save(); toast('Gespeichert'); };

    // Zweistufiger Knopf: erst tippen, dann bestätigen
    const confirmBtn = (label, confirmLabel, action) => {
      const b = h('button', { class: 'btn ghost' }, label);
      let armed = false, t = null;
      b.onclick = () => {
        if (!armed) { armed = true; b.textContent = confirmLabel; b.classList.add('danger'); t = setTimeout(() => { armed = false; b.textContent = label; b.classList.remove('danger'); }, 4000); return; }
        clearTimeout(t); action();
      };
      return b;
    };
    const clearRecent = confirmBtn('„Zuletzt gesucht“ leeren', 'Wirklich leeren?', () => { store.recent = {}; save(); toast('„Zuletzt gesucht“ geleert'); close(); });
    const wipe = confirmBtn('Alle Daten auf diesem Gerät löschen', 'Wirklich alles löschen?', async () => {
      if (pushState().on) await pushDisable();
      try { localStorage.removeItem(STORE_KEY); } catch { /* egal */ }
      location.reload();
    });

    const close = openSheet('Einstellungen', [
      h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Beim Start'),
        field('set-start', 'Verkehrsbetrieb', startSel),
        field('set-view', 'Ansicht', viewSel)),
      h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Darstellung'),
        field('set-theme', 'Hell oder dunkel', themeSel),
        field('set-size', 'Schriftgröße', sizeSel),
        field('set-time', 'Abfahrtszeiten anzeigen als', timeSel),
        h('label', { class: 'switchrow' },
          h('span', {}, h('b', {}, 'Neuigkeiten nach Updates'), h('span', { class: 'hint' }, 'Zeigt nach einem Update einmal, was neu ist.')), newsCb)),
      pushPane(),
      favoritesPane(() => close()),
      h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Aufräumen'),
        h('p', { class: 'hint' }, '„Zuletzt gesucht“ sind die Haltestellen, die bei der Suche unter deinen Favoriten auftauchen.'), clearRecent,
        h('p', { class: 'hint' }, 'Löscht Favoriten, Verlauf und Einstellungen auf diesem Gerät. Angemeldet bleibst du. Sichere vorher deine Favoriten, wenn du sie behalten willst.'), wipe),
      h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Abmelden'),
        h('p', { class: 'hint' }, 'Meldet dieses Gerät ab. Deine Favoriten bleiben auf dem Gerät gespeichert.'),
        h('button', { class: 'btn ghost', onclick: async () => {
          if (pushState().on) await pushDisable();
          try { await api('logout', { body: {} }); } catch { /* egal */ }
          close(); S.me = null; applyOpTheme(); render();
        } }, 'Abmelden'))]);
  }

  // ---------- Was ist neu ----------
  let changelog = null;
  async function loadChangelog() {
    if (changelog) return changelog;
    const res = await fetch('changelog.json', { cache: 'no-cache' });
    if (!res.ok) throw new Error('Änderungsverlauf nicht gefunden.');
    const d = await res.json();
    changelog = Array.isArray(d.versions) ? d.versions : [];
    return changelog;
  }
  function versionBlock(v, withTitle) {
    return [
      withTitle ? h('h3', {}, v.version === S.app.version ? `Version ${v.version} · aktuell` : `Version ${v.version}`) : null,
      (v.sections || []).map(sec => h('div', { class: 'newsec' }, h('b', {}, sec.title),
        h('ul', {}, (sec.items || []).map(it => h('li', {}, it)))))];
  }
  /** Nach einem Update genau einmal: Fenster mit den Neuerungen. Danach erst wieder bei der nächsten Version. */
  async function maybeShowNews() {
    const cur = S.app.version;
    if (!cur || !S.me || store.seenVersion === cur) return;
    if (store.seenVersion === null && !usedBefore) { store.seenVersion = cur; save(); return; } // neues Gerät: nichts nachholen
    if (store.news === false) { store.seenVersion = cur; save(); return; }
    let list;
    try { list = await loadChangelog(); } catch { return; } // später noch einmal versuchen
    const entry = list.find(v => v.version === cur);
    if (!entry) { store.seenVersion = cur; save(); return; }
    const markSeen = () => { store.seenVersion = cur; save(); };
    const prevFocus = document.activeElement;
    let closed = false, ov = null;
    const okBtn = h('button', { class: 'btn grow', onclick: () => close() }, 'OK');
    const box = h('div', { class: 'newsdialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'news-title', onclick: e => { if (e.target === box) close(); } },
      h('div', { class: 'card' },
        h('div', { class: 'newshead' },
          h('span', { class: 'newsbadge' }, `Version ${cur}`),
          h('button', { class: 'iconbtn closebtn', 'aria-label': 'Schließen', onclick: () => close() }, icon('close'))),
        h('h2', { id: 'news-title' }, 'Das ist neu'),
        versionBlock(entry, false),
        h('div', { class: 'actions' },
          h('button', { class: 'btn ghost', onclick: () => { close(); openChangelog(); } }, 'Ganzer Verlauf'), okBtn),
        bobRoss(),
        h('button', { class: 'linkbtn', style: 'align-self:center', onclick: () => { store.news = false; close(); toast('Neuigkeiten abgeschaltet. Wieder einschalten: Einstellungen'); } }, 'Nicht mehr anzeigen')));
    const onKey = e => { if (e.key === 'Escape') close(); };
    function close(fromBack) {
      if (closed) return;
      closed = true;
      markSeen();
      box.remove(); document.removeEventListener('keydown', onKey);
      if (prevFocus && prevFocus.focus) prevFocus.focus();
      if (!fromBack) overlayClosed(ov);
    }
    markSeen(); // schon beim Anzeigen merken: auch wenn die App zugemacht wird, kommt das Fenster nicht noch einmal
    document.addEventListener('keydown', onKey);
    document.body.append(box);
    ov = overlayOpened(close);
    const card = box.firstChild;
    card.setAttribute('tabindex', '-1');
    card.focus({ preventScroll: true }); // oben anfangen, nicht zum OK-Knopf scrollen
    card.scrollTop = 0;
  }
  const bobRoss = () => h('p', { class: 'bobross' }, '„We don’t make mistakes, we just have happy little accidents…“', h('span', {}, '– Bob Ross'));
  async function openChangelog() {
    const body = h('div', {}, h('div', { class: 'loading' }, h('div', { class: 'spin' }), 'Lädt …'));
    openSheet('Was ist neu', [body]);
    try {
      const list = await loadChangelog();
      body.replaceChildren(...list.map(v => h('div', { class: 'pane newspane' }, versionBlock(v, true))), bobRoss());
    } catch (e) { body.replaceChildren(h('div', { class: 'err', style: 'margin:16px' }, e.message)); }
  }

  /** Favoriten als Datei sichern oder laden (in den Einstellungen). */
  function favoritesPane(closeSheet) {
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
        save(); toast('Favoriten geladen'); closeSheet(); render();
      } catch { toast('Die Datei ist keine gültige Mobility-Sicherung.'); }
    };
    const exportIt = () => {
      const blob = new Blob([JSON.stringify({ app: 'mobility', v: 1, exportedAt: new Date().toISOString(), favs: store.favs, favStops: store.favStops }, null, 2)], { type: 'application/json' });
      const a = h('a', { href: URL.createObjectURL(blob), download: `mobility-favoriten-${new Date().toISOString().slice(0, 10)}.json` });
      document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    };
    const n = Object.values(store.favs).reduce((s, l) => s + l.length, 0) + Object.values(store.favStops).reduce((s, l) => s + l.length, 0);
    return h('div', { class: 'pane' }, h('h2', { class: 'panetitle' }, 'Favoriten sichern'),
      h('p', {}, `Deine Favoriten liegen nur auf diesem Gerät (${n} Einträge). Sichere sie als Datei, um sie aufzubewahren oder auf ein anderes Gerät zu übertragen.`),
      h('button', { class: 'btn', onclick: exportIt }, 'Als Datei speichern'),
      h('p', { class: 'hint' }, 'Beim Laden werden neue Einträge ergänzt, vorhandene bleiben erhalten.'),
      file, h('label', { for: 'imp', class: 'btn ghost', style: 'display:flex;align-items:center;justify-content:center' }, 'Aus Datei laden'));
  }

  function openCredits() {
    const link = (label, url) => h('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, label);
    openSheet('Datenquellen & Credits', [
      h('div', { class: 'pane' }, h('h3', {}, 'Woher die Daten kommen'),
        h('p', {}, 'neu.sw, VVW (Rostock und Umgebung), VRS (Köln und Umgebung), vorerst HVV und die deutschlandweite Suche: ', link('Transitous', 'https://transitous.org/'), ', ein freier Routingdienst. Die einzelnen Datenquellen stehen auf der ', link('Quellenseite von Transitous', 'https://transitous.org/sources/'), '. Kartendaten © ', link('OpenStreetMap-Mitwirkende', 'https://www.openstreetmap.org/copyright'), '.'),
        h('p', {}, 'BVG: ', link('v6.bvg.transport.rest', 'https://v6.bvg.transport.rest/'), ', VBB: ', link('v6.vbb.transport.rest', 'https://v6.vbb.transport.rest/'), ', beides freie Projekte; bei Ausfall springt Transitous ein.'),
        h('p', {}, 'HVV (sobald eingerichtet): Geofox-Schnittstelle des ', link('hvv', 'https://www.hvv.de/'), '.'),
        h('p', {}, 'Echtzeit bei Zügen (sofern eingerichtet): ', link('OpenBoards der Deutschen Bahn', 'https://developers.deutschebahn.com/'), '. Bahnhofsliste: Stationsdaten der DB (CC BY 4.0) über ', link('db-stations', 'https://github.com/derhuerst/db-stations'), '.'),
        h('p', { class: 'hint' }, 'Alle Angaben ohne Gewähr. Tickets gibt es weiterhin in den Apps der Verkehrsbetriebe.')),
      h('div', { class: 'pane' }, h('h3', {}, 'Logos und Marken'),
        h('p', {}, 'Mobility ist ein privates Projekt und keine offizielle App von neu.sw, BVG, VBB, HVV, VVW, RSAG, VRS, KVB oder wupsi. Es besteht keine Verbindung zu diesen Unternehmen.'),
        h('p', {}, 'Die Namen und Logos der Verkehrsbetriebe sind Marken der jeweiligen Unternehmen. Sie werden hier nur verwendet, um den gewählten Verkehrsbetrieb zu kennzeichnen, und sind nicht Teil des öffentlichen Quellcodes.')),
      h('div', { class: 'pane' }, h('h3', {}, 'Datenschutz'),
        h('p', {}, 'Favoriten und Einstellungen bleiben auf deinem Gerät. Der Server speichert für Statistiken nur, wann ein Zugangscode welche Art Abfrage gestellt hat, und den Namen der Start- oder Abfahrtshaltestelle; nach 90 Tagen wird das gelöscht.'),
        h('p', {}, 'Nur wenn du Benachrichtigungen einschaltest, kennt der Server deine gemerkten Fahrten und die Push-Adresse deines Browsers. Fahrten löscht er 15 Minuten nach der Ankunft, alles andere, wenn du Benachrichtigungen ausschaltest oder dich abmeldest.'),
        h('p', {}, 'Wenn du eine Fahrt teilst, speichert der Server sie zusammen mit dem Namen deines Zugangscodes, bis der Link abläuft oder du ihn beendest. Wer den Link hat, sieht die Fahrt und deinen Vornamen.')),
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
        S.me = r.user; S.screen = 'search'; applyOpTheme(); render(); maybeShowNews();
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
