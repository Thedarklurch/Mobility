'use strict';
/* Mobility – Admin-Panel */
(() => {
  const root = document.getElementById('admin');
  let days = 7;
  let data = null;

  try {
    const st = JSON.parse(localStorage.getItem('mobility.v1') || '{}');
    const dark = st.theme === 'dark' || ((st.theme || 'system') === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  } catch { /* egal */ }

  function h(tag, props, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(props || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'style') el.style.cssText = v;
      else if (k.startsWith('on')) el.addEventListener(k.slice(2).toLowerCase(), v);
      else el.setAttribute(k, v === true ? '' : String(v));
    }
    for (const c of kids.flat(Infinity)) {
      if (c === null || c === undefined || c === false) continue;
      el.append(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return el;
  }
  function shield() {
    const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('class', 'i'); s.setAttribute('aria-hidden', 'true');
    const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    p.setAttribute('d', 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z'); s.append(p);
    return s;
  }
  const nf = new Intl.NumberFormat('de-DE');
  const dfmt = new Intl.DateTimeFormat('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
  function ago(ts) {
    if (!ts) return 'nie';
    const s = Math.round(Date.now() / 1000 - ts);
    if (s < 120) return 'gerade eben';
    if (s < 3600) return `vor ${Math.round(s / 60)} Min.`;
    if (s < 86400) return `vor ${Math.round(s / 3600)} Std.`;
    if (s < 172800) return 'gestern';
    if (s < 86400 * 14) return `vor ${Math.round(s / 86400)} Tagen`;
    return dfmt.format(new Date(ts * 1000));
  }
  function toast(msg) {
    document.querySelectorAll('.toast').forEach(t => t.remove());
    const t = h('div', { class: 'toast', role: 'status' }, msg);
    document.body.append(t); setTimeout(() => t.remove(), 3500);
  }

  async function api(action, { body, query } = {}) {
    const qs = new URLSearchParams({ a: action, ...(query || {}) });
    const opts = body !== undefined
      ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Mobility': '1' }, body: JSON.stringify(body) }
      : {};
    const res = await fetch(`api.php?${qs}`, { ...opts, credentials: 'same-origin' });
    let d = {};
    try { d = await res.json(); } catch { /* leer */ }
    if (!res.ok) throw Object.assign(new Error(d.error || 'Fehler ' + res.status), { status: res.status });
    return d;
  }

  /** Kam man aus der App, geht „Zur App“ im Verlauf zurück, statt die App ein zweites Mal zu öffnen. */
  function backToApp(e) {
    try {
      const ref = document.referrer ? new URL(document.referrer) : null;
      if (ref && ref.origin === location.origin && !ref.pathname.endsWith('admin.html') && history.length > 1) {
        e.preventDefault();
        history.back();
      }
    } catch { /* normaler Link */ }
  }

  async function load() {
    try {
      data = await api('admin.stats', { query: { days } });
      render();
    } catch (e) {
      root.replaceChildren(h('div', { class: 'box' }, h('h1', {}, 'Admin-Panel'),
        h('div', { class: 'err' }, e.status === 401 || e.status === 403 ? 'Bitte melde dich in der App mit einem Admin-Code an.' : e.message),
        h('a', { href: './', onclick: backToApp, class: 'btn', style: 'display:inline-flex;align-items:center;justify-content:center;text-decoration:none;align-self:flex-start' }, 'Zur App')));
    }
  }

  function render() {
    const k = data.kpis;
    const diff = k.yesterday ? Math.round(100 * (k.today - k.yesterday) / k.yesterday) : null;
    root.replaceChildren(
      h('header', { class: 'adm-head' },
        h('div', { class: 'adm-brand' }, h('span', { class: 'adm-logo' }, shield()),
          h('div', {}, h('h1', {}, 'Admin-Panel'), h('div', { class: 'sub' }, `Statistiken, Zugangscodes und Datenquellen · Version ${data.version}`))),
        h('div', { class: 'adm-tools', role: 'group', 'aria-label': 'Zeitraum' },
          [[1, 'Heute'], [7, '7 Tage'], [30, '30 Tage']].map(([d, l]) =>
            h('button', { class: 'chip', 'aria-pressed': days === d ? 'true' : 'false', onclick: () => { days = d; load(); } }, l)),
          h('button', { class: 'chip', onclick: load }, 'Aktualisieren'),
          h('a', { class: 'chip', href: './', onclick: backToApp }, 'Zur App'))),
      h('section', { class: 'kpis' },
        kpi('Anfragen heute', nf.format(k.today), diff === null ? `${nf.format(k.rangeTotal)} im Zeitraum` : `${diff >= 0 ? '+' : ''}${diff} % ggü. gestern`, diff !== null && diff >= 0 ? 'up' : ''),
        kpi('Aktive Codes', `${k.activeCodes} von ${k.totalCodes}`, k.totalCodes - k.activeCodes ? `${k.totalCodes - k.activeCodes} gesperrt` : 'alle aktiv'),
        kpi('Cache-Trefferquote', k.cacheHitRate === null ? '–' : `${k.cacheHitRate} %`, 'spart Anfragen an die Datenquellen'),
        kpi('Ø Antwortzeit', k.avgMs === null ? '–' : `${nf.format(k.avgMs)} ms`, k.errors24h ? `${k.errors24h} Fehler in 24 h` : 'keine Fehler in 24 h', k.errors24h ? 'bad' : '')),
      h('div', { class: 'wrap' },
        h('section', { class: 'box wide' },
          h('div', { class: 'boxhead' }, h('h2', {}, days === 1 ? 'Anfragen pro Stunde' : 'Anfragen pro Tag'), h('span', {}, days === 1 ? 'heute' : `letzte ${days} Tage`)),
          barChart(data.series.map(s => s.value), data.series.map(s => s.label), true)),
        h('section', { class: 'box narrow' }, h('h2', {}, 'Nach Verkehrsbetrieb'), operators())),
      h('div', { class: 'wrap' },
        h('section', { class: 'box wide' },
          h('div', { class: 'boxhead' }, h('h2', {}, 'Stoßzeiten'), h('span', {}, `Ø Anfragen je Uhrzeit, ${days === 1 ? 'heute' : `letzte ${days} Tage`}`)),
          barChart(data.hours, data.hours.map((_, i) => i % 3 === 0 ? `${i}` : ''), false)),
        h('section', { class: 'box narrow' }, h('h2', {}, 'Top-Haltestellen'), topStops())),
      codesBox(),
      namesBox(),
      platformsBox(),
      logosBox(),
      h('div', { class: 'wrap' },
        h('section', { class: 'box wide' }, h('h2', {}, 'Datenquellen (letzte 24 Stunden)'), data.providers.map(source)),
        h('section', { class: 'box narrow' }, h('h2', {}, 'Transitous-Kontingent'),
          h('p', { class: 'hint' }, `Verbindungssuchen heute. Ab etwa ${data.transitous.budget} pro Tag bittet Transitous um Absprache.`),
          h('div', { class: 'big' }, nf.format(data.transitous.today), ' ', h('span', {}, `/ ${nf.format(data.transitous.budget)}`)),
          h('div', { class: 'track', style: 'height:12px' }, h('i', { style: `width:${Math.min(100, 100 * data.transitous.today / data.transitous.budget)}%;background:${data.transitous.today > data.transitous.budget * 0.8 ? 'var(--bad)' : 'var(--accent)'}` })),
          h('p', { class: 'hint' }, data.limitedToday ? `Rate-Limit heute ${data.limitedToday}× ausgelöst.` : 'Rate-Limit heute nicht ausgelöst.'),
          h('button', { class: 'mini', style: 'align-self:flex-start', onclick: async () => {
            if (!confirm('Zwischenspeicher leeren? Die nächsten Abfragen gehen dann wieder direkt an die Datenquellen.')) return;
            const r = await api('admin.cache.clear', { body: {} }); toast(`${r.removed} Einträge gelöscht`);
          } }, 'Cache leeren'))),
      pushBox(data.push));
  }

  /** Benachrichtigungen: läuft der Cronjob, wie viel schickt er? */
  function pushBox(p) {
    if (!p) return null;
    const last = p.last, today = p.today && p.today.date === new Date().toISOString().slice(0, 10) ? p.today : null;
    const ago = last ? Math.round((p.now - last.ts) / 60) : null;
    const running = ago !== null && ago <= 3;
    const row = (label, value) => h('div', { class: 'kv' }, h('span', {}, label), h('b', {}, value));
    return h('div', { class: 'wrap' },
      h('section', { class: 'box wide' },
        h('div', { class: 'boxhead' }, h('h2', {}, 'Benachrichtigungen'),
          h('span', { class: 'state', style: `font-weight:600;color:${running ? 'var(--ok)' : 'var(--bad)'}` }, running ? 'Cronjob läuft' : last ? `Letzter Lauf vor ${ago} min` : 'Cronjob noch nie gelaufen')),
        running ? null : h('p', { class: 'hint' }, 'Der Cronjob soll jede Minute laufen (cron.php, siehe README). Ohne ihn kommen keine Benachrichtigungen.'),
        h('div', { class: 'kvgrid' },
          row('Geräte mit Benachrichtigungen', nf.format(p.devices)),
          row('Überwachte Fahrten', nf.format(p.trips)),
          row('Gerade geteilte Fahrten', nf.format(p.shares || 0)),
          row('Benachrichtigungen heute', nf.format(today ? today.pushes : 0)),
          row('Abfragen des Cronjobs heute', nf.format(p.apiToday)),
          row('Letzter Lauf', last ? `${new Date(last.ts * 1000).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })} · ${last.ms} ms` : '–'),
          row('Längster Lauf heute', today ? `${today.maxMs} ms` : '–')),
        h('p', { class: 'hint' }, 'Abfragen des Cronjobs zählen beim Transitous-Kontingent mit. Gleiche Fahrten mehrerer Geräte werden nur einmal abgefragt.')));
  }

  function kpi(label, value, note, cls = '') {
    return h('div', { class: 'kpi' }, h('span', {}, label), h('b', {}, value), h('small', { class: cls }, note));
  }
  function barChart(values, labels, showValues) {
    const max = Math.max(1, ...values);
    const peak = values.indexOf(Math.max(...values));
    return [
      h('div', { class: 'bars', role: 'img', 'aria-label': values.map((v, i) => `${labels[i] || i}: ${v}`).join(', ') },
        values.map((v, i) => h('div', { class: 'bar' + (i === values.length - 1 && showValues ? ' hi' : (!showValues && v >= max * 0.8 && v > 0 ? ' hi' : '')) },
          showValues && values.length <= 31 && v > 0 && (values.length <= 14 || i === peak) ? h('em', {}, nf.format(v)) : null,
          h('i', { style: `height:${Math.round(v / max * 160)}px` })))),
      h('div', { class: 'axis', 'aria-hidden': 'true' }, labels.map((l, i) =>
        h('span', {}, showValues && values.length > 14 && i % 5 !== 0 && i !== values.length - 1 ? '' : l)))];
  }
  function operators() {
    const total = data.operators.reduce((s, o) => s + o.count, 0) || 1;
    return data.operators.map(o => h('div', { class: 'hbar' },
      h('div', {}, h('b', {}, o.name), h('span', {}, `${nf.format(o.count)} · ${Math.round(100 * o.count / total)} %`)),
      h('div', { class: 'track' }, h('i', { style: `width:${100 * o.count / total}%;background:${o.color}` }))));
  }
  function topStops() {
    if (!data.topStops.length) return h('p', { class: 'hint' }, 'Noch keine Abfragen im Zeitraum.');
    return h('div', { class: 'toplist' }, data.topStops.map((s, i) => h('div', { class: 'toprow' },
      h('span', { class: 'rank' }, i + 1), h('span', { class: 'nm' }, h('b', {}, s.name), h('span', {}, s.op)), h('b', {}, nf.format(s.count)))));
  }
  /** Fehlergrund in Klartext. */
  function reasonText(r) {
    if (r === 'timeout') return 'Zeitüberschreitung';
    if (r === 'net') return 'Keine Verbindung';
    if (r === 'limit') return 'Zu viele Anfragen (HTTP 429)';
    if (r === 'http401' || r === 'http403') return `Zugang abgelehnt (HTTP ${r.slice(4)}): Schlüssel oder Abo prüfen`;
    if (r === 'bad') return 'Unerwartete Antwort';
    const m = /^http(\d+)$/.exec(r || '');
    if (m) return +m[1] >= 500 ? `Serverfehler (HTTP ${m[1]})` : `Fehler (HTTP ${m[1]})`;
    return 'Grund nicht erfasst';
  }
  function errorLine(p) {
    if (!p.lastError) return null;
    const d = new Date(p.lastError.ts * 1000);
    const today = d.toDateString() === new Date().toDateString();
    const when = (today ? 'heute ' : 'gestern ') + d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    const parts = Object.entries(p.reasons || {});
    const summary = p.errors > 1 && parts.length > 1 ? ` · ${p.errors} Fehler: ` + parts.map(([r, n]) => `${n}× ${reasonText(r)}`).join(', ') : '';
    return h('span', { class: 'errline' }, `Letzter Fehler: ${reasonText(p.lastError.reason)} · ${when}${summary}`);
  }
  function source(p) {
    const label = { ok: ['läuft', 'var(--ok)'], flaky: ['mit Aussetzern', 'var(--warn)'], down: ['zuletzt fehlgeschlagen', 'var(--bad)'], idle: ['keine Abfragen', 'var(--muted)'], off: ['nicht eingerichtet', 'var(--muted)'] }[p.state];
    const details = p.state === 'off' ? '' : p.state === 'idle' ? '' : ` · ${nf.format(p.ok)} ok, ${nf.format(p.errors)} Fehler${p.avgMs ? ` · Ø ${nf.format(p.avgMs)} ms` : ''}`;
    // Verbindungstest für die DB-Echtzeit: genau eine Abfrage
    const result = h('span', { class: 'errline', role: 'status' });
    const testBtn = p.id === 'dbopenboards' && p.state !== 'off' ? h('button', { class: 'btn ghost small', onclick: async () => {
      testBtn.disabled = true; result.textContent = 'Teste …';
      try {
        const r = await api('admin.dbtest', { body: {} });
        result.textContent = r.ok ? `Test ok: DB antwortet in ${nf.format(r.ms)} ms (${r.entries} Abfahrten in Neubrandenburg)`
          : r.reason === 'nokeys' ? 'Keine Schlüssel in config.php' : `Test fehlgeschlagen: ${reasonText(r.reason)}`;
        result.style.color = r.ok ? 'var(--ok)' : 'var(--bad)';
      } catch (e) { result.textContent = e.message; result.style.color = 'var(--bad)'; }
      testBtn.disabled = false;
    } }, 'Verbindung testen') : null;
    return h('div', { class: 'src' },
      h('span', { class: 'dot', style: `background:${label[1]}` }),
      h('span', { class: 'nm' }, h('b', {}, p.name), h('span', {}, p.used + details), p.state === 'off' ? null : errorLine(p), testBtn ? result : null),
      h('span', { class: 'state', style: 'display:flex;flex-direction:column;align-items:flex-end;gap:6px;color:' + label[1] }, label[0], testBtn));
  }

  // Sortierung der Codes: gemerkt im Browser; Admins stehen immer oben
  const SORTS = {
    name: { label: 'NAME', text: true, val: c => c.name.toLocaleLowerCase('de') },
    created: { label: 'ERSTELLT', val: c => c.createdAt },
    last: { label: 'ZULETZT AKTIV', val: c => c.lastUsedAt },
    requests: { label: null, val: c => c.requests, right: true },
    limited: { label: 'LIMIT', val: c => c.limited || 0, right: true },
    status: { label: 'STATUS', val: c => (c.active ? 1 : 0) },
  };
  let codeSort = (() => { try { return JSON.parse(localStorage.getItem('mobility.admin.codesort')) || null; } catch { return null; } })() || { key: 'name', dir: 1 };
  function sortedCodes() {
    const s = SORTS[codeSort.key] || SORTS.name;
    return data.codes.slice().sort((a, b) => {
      if (a.isAdmin !== b.isAdmin) return a.isAdmin ? -1 : 1;
      const x = s.val(a), y = s.val(b);
      if (x === null || x === undefined) return y === null || y === undefined ? a.name.localeCompare(b.name, 'de') : 1; // „nie“ immer unten
      if (y === null || y === undefined) return -1;
      const r = s.text ? String(x).localeCompare(String(y), 'de') : x - y;
      return r !== 0 ? r * codeSort.dir : a.name.localeCompare(b.name, 'de');
    });
  }
  function codesBox() {
    const rows = sortedCodes().map(c => h('tr', {},
      h('th', { scope: 'row', style: 'font-weight:700' }, c.name, c.isAdmin ? h('span', { class: 'tag adm' }, 'Admin') : null),
      h('td', {}, dfmt.format(new Date(c.createdAt * 1000))),
      h('td', {}, ago(c.lastUsedAt)),
      h('td', { class: 'num' + (c.unusual ? ' warn' : '') }, nf.format(c.requests), c.unusual ? ' (auffällig)' : ''),
      h('td', { class: 'num' }, c.limited ? nf.format(c.limited) : '–'),
      h('td', {}, h('span', { class: 'tag ' + (c.active ? 'on' : 'off') }, c.active ? 'Aktiv' : 'Gesperrt')),
      h('td', {}, h('div', { class: 'acts' },
        h('button', { class: 'mini', onclick: () => renameCode(c) }, 'Umbenennen'),
        h('button', { class: 'mini', onclick: () => setActive(c, !c.active) }, c.active ? 'Sperren' : 'Entsperren'),
        h('button', { class: 'mini danger', onclick: () => remove(c), 'aria-label': `Code ${c.name} löschen` }, 'Löschen')))));
    // Erster Klick: Namen A–Z, Zahlen und Daten groß/neu zuerst; zweiter Klick dreht um
    const head = (key, width, label) => {
      const s = SORTS[key], on = codeSort.key === key;
      const arrow = on ? (codeSort.dir === 1 ? '▲' : '▼') : '';
      return h('th', { scope: 'col', style: `width:${width}${s.right ? ';text-align:right' : ''}`, 'aria-sort': on ? (codeSort.dir === 1 ? 'ascending' : 'descending') : 'none' },
        h('button', { class: 'sorth' + (on ? ' on' : ''), onclick: () => {
          codeSort = on ? { key, dir: -codeSort.dir } : { key, dir: s.text ? 1 : -1 };
          try { localStorage.setItem('mobility.admin.codesort', JSON.stringify(codeSort)); } catch { /* egal */ }
          box.replaceWith(codesBox());
        } }, label || s.label, h('span', { class: 'arrow', 'aria-hidden': 'true' }, arrow)));
    };
    const box = h('section', { class: 'box' },
      h('div', { class: 'boxhead' },
        h('div', {}, h('h2', {}, 'Zugangscodes'), h('span', {}, 'Codes werden nur als Hash gespeichert und beim Anlegen einmalig angezeigt. Zum Sortieren auf eine Spalte tippen, Admins stehen immer oben.')),
        h('button', { class: 'btn', style: 'height:44px;font-size:15px', onclick: createDialog }, '+ Neuen Code anlegen')),
      h('div', { class: 'tablebox' }, h('table', { class: 'codes' },
        h('thead', {}, h('tr', {},
          head('name', '22%'), head('created', '12%'), head('last', '14%'),
          head('requests', '14%', `ANFRAGEN (${days === 1 ? 'HEUTE' : days + ' T.'})`),
          head('limited', '10%'), head('status', '10%'),
          h('th', { scope: 'col', style: 'width:24%;text-align:right' }, 'AKTION'))),
        h('tbody', {}, rows))));
    return box;
  }
  async function renameCode(c) {
    const name = prompt('Neuer Name für diesen Zugang (z. B. der Name der Person):', c.name);
    if (name === null || !name.trim() || name.trim() === c.name) return;
    try { await api('admin.code.update', { body: { id: c.id, name: name.trim() } }); toast(`Umbenannt in „${name.trim()}“`); load(); }
    catch (e) { toast(e.message); }
  }
  async function setActive(c, active) {
    try { await api('admin.code.update', { body: { id: c.id, active } }); toast(active ? `${c.name} entsperrt` : `${c.name} gesperrt, alle Geräte abgemeldet`); load(); }
    catch (e) { toast(e.message); }
  }
  async function remove(c) {
    if (!confirm(`Code „${c.name}“ endgültig löschen? Geräte mit diesem Code werden abgemeldet. Die Statistik bleibt erhalten.`)) return;
    try {
      const r = await api('admin.code.delete', { body: { id: c.id } });
      if (r.loggedOut) { location.href = './'; return; }
      toast(`„${c.name}“ gelöscht`); load();
    } catch (e) { toast(e.message); }
  }

  // ---------- Haltestellen-Namen ----------
  let names = [];
  let ops = [];
  async function loadNames() {
    try {
      const [n, me, pl] = await Promise.all([api('admin.names.list'), ops.length ? null : api('me'), api('admin.platforms.list')]);
      names = n.names;
      platforms = pl.platforms;
      if (me) ops = me.operators;
      const box = document.getElementById('names-box');
      if (box) box.replaceWith(namesBox());
      const pb = document.getElementById('platforms-box');
      if (pb) pb.replaceWith(platformsBox());
      const lb = document.getElementById('logos-box');
      if (lb) lb.replaceWith(logosBox());
    } catch (e) { toast(e.message); }
  }
  let platforms = [];
  /** Eigene Bussteige je Haltestelle (z. B. Neubrandenburg Bahnhof: A–E). */
  function platformsBox() {
    const rows = platforms.map(p => h('tr', {},
      h('td', {}, opName(p.op)),
      h('th', { scope: 'row', style: 'font-weight:700' }, p.stop),
      h('td', { style: 'white-space:pre-line' }, p.text),
      h('td', {}, h('div', { class: 'acts' },
        h('button', { class: 'mini', onclick: () => platformDialog(p) }, 'Ändern'),
        h('button', { class: 'mini danger', 'aria-label': `Bussteige von ${p.stop} entfernen`, onclick: async () => {
          if (!confirm(`Bussteige von „${p.stop}“ entfernen?`)) return;
          await api('admin.platforms.delete', { body: { op: p.op, stop: p.stop } }); toast('Entfernt'); loadNames();
        } }, 'Entfernen')))));
    return h('section', { class: 'box', id: 'platforms-box' },
      h('div', { class: 'boxhead' },
        h('div', {}, h('h2', {}, 'Bussteige'), h('span', {}, 'Welche Linie an einer Haltestelle von welchem Bussteig fährt. Gilt für Abfahrten und Verbindungen. Bei neu.sw werden die Nummern aus den Fahrplandaten ausgeblendet, weil es sie vor Ort nicht gibt.')),
        h('button', { class: 'btn', style: 'height:44px;font-size:15px', onclick: () => platformDialog(null) }, '+ Bussteige eintragen')),
      platforms.length
        ? h('div', { class: 'tablebox' }, h('table', { class: 'codes', style: 'min-width:560px' },
            h('thead', {}, h('tr', {},
              h('th', { scope: 'col', style: 'width:14%' }, 'BETRIEB'), h('th', { scope: 'col', style: 'width:30%' }, 'HALTESTELLE'),
              h('th', { scope: 'col', style: 'width:30%' }, 'BUSSTEIGE'), h('th', { scope: 'col', style: 'width:26%;text-align:right' }, 'AKTION'))),
            h('tbody', {}, rows)))
        : h('p', { class: 'hint' }, 'Noch keine Bussteige eingetragen.'));
  }
  function platformDialog(preset) {
    let chosen = preset ? preset.stop : null;
    const opSel = h('select', { id: 'pl-op' }, ops.map(o => h('option', { value: o.id }, `${o.name} (${o.city})`)));
    opSel.value = preset ? preset.op : 'neusw';
    const q = h('input', { type: 'text', id: 'pl-q', placeholder: 'Haltestelle suchen, z. B. Bahnhof', autocomplete: 'off' });
    const results = h('div', { class: 'picklist', style: 'margin:0' });
    const stopLbl = h('p', { style: 'margin:0;font-weight:700' });
    const text = h('textarea', { id: 'pl-text', rows: '6', style: 'width:100%;font:inherit;font-size:16px;padding:12px;border-radius:14px;border:1px solid var(--line2);background:var(--field);color:var(--text)' });
    text.placeholder = 'A: 1, 9\nB: 5, 6\nC: 4, 8\nD: 2, 22\nE: 10, 11';
    if (preset) text.value = preset.text;
    const form = h('div', { class: preset ? '' : 'hidden', style: 'display:flex;flex-direction:column;gap:12px' },
      stopLbl,
      h('label', { for: 'pl-text', style: 'font-weight:700' }, 'Bussteige, eine Zeile je Bussteig'),
      text,
      h('p', { class: 'hint', style: 'margin:0' }, 'Schreibweise: Bussteig, Doppelpunkt, Linien mit Komma. Ein leeres Feld entfernt alle Bussteige dieser Haltestelle.'),
      h('button', { class: 'btn', onclick: async () => {
        if (!chosen) return;
        try {
          const r = await api('admin.platforms.save', { body: { op: opSel.value, stop: chosen, text: text.value } });
          toast(r.count ? `${r.count} Linien gespeichert` : 'Bussteige entfernt'); dlg.remove(); loadNames();
        } catch (e) { toast(e.message); }
      } }, 'Speichern'));
    const choose = name => {
      chosen = name;
      stopLbl.textContent = `Haltestelle: ${name}`;
      form.classList.remove('hidden'); results.replaceChildren();
      text.focus();
    };
    if (preset) choose(preset.stop);
    let timer = null;
    q.addEventListener('input', () => {
      clearTimeout(timer);
      if (q.value.trim().length < 2) { results.replaceChildren(); return; }
      timer = setTimeout(async () => {
        try {
          const r = await api('stops', { query: { op: opSel.value, q: q.value.trim() } });
          results.replaceChildren(...r.stops.map(s => h('button', { class: 'pickitem', onclick: () => choose(s.origName || s.name) },
            h('span', {}, h('b', {}, s.name), h('span', {}, s.origName ? `Original: ${s.origName}` : (s.place || ''))))));
          if (!r.stops.length) results.replaceChildren(h('p', { class: 'hint' }, 'Nichts gefunden.'));
        } catch (e) { toast(e.message); }
      }, 300);
    });
    opSel.onchange = () => { q.dispatchEvent(new Event('input')); };
    const dlg = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Bussteige eintragen' },
      h('div', { class: 'inner' },
        h('div', { class: 'sheethead' }, h('button', { class: 'iconbtn', 'aria-label': 'Schließen', onclick: () => dlg.remove() }, '←'), h('h2', {}, 'Bussteige eintragen')),
        h('div', { class: 'pane' },
          h('div', { class: 'formrow' }, h('label', { for: 'pl-op', style: 'font-weight:700' }, 'Verkehrsbetrieb'), opSel),
          h('div', { class: 'formrow' }, h('label', { for: 'pl-q', style: 'font-weight:700' }, 'Haltestelle'), q),
          results, form)));
    document.body.append(dlg);
    (preset ? text : q).focus();
  }
  function opName(id) { const o = ops.find(x => x.id === id); return o ? o.name : id; }
  function namesBox() {
    const rows = names.map(n => h('tr', {},
      h('td', {}, opName(n.op)),
      h('td', { style: 'color:var(--muted)' }, n.original),
      h('th', { scope: 'row', style: 'font-weight:700' }, n.display),
      h('td', {}, h('div', { class: 'acts' },
        h('button', { class: 'mini', onclick: () => renameDialog({ op: n.op, original: n.original, display: n.display, id: n.stopId }) }, 'Ändern'),
        h('button', { class: 'mini danger', 'aria-label': `Umbenennung ${n.display} entfernen`, onclick: async () => {
          if (!confirm(`„${n.display}“ wieder „${n.original}“ nennen?`)) return;
          await api('admin.names.delete', { body: { id: n.id } }); toast('Entfernt'); loadNames();
        } }, 'Entfernen')))));
    return h('section', { class: 'box', id: 'names-box' },
      h('div', { class: 'boxhead' },
        h('div', {}, h('h2', {}, 'Haltestellen-Namen'), h('span', {}, 'Eigene Namen gelten für alle Nutzer, überall in der App, und sind auch suchbar.')),
        h('button', { class: 'btn', style: 'height:44px;font-size:15px', onclick: () => renameDialog(null) }, '+ Haltestelle umbenennen')),
      names.length
        ? h('div', { class: 'tablebox' }, h('table', { class: 'codes', style: 'min-width:560px' },
            h('thead', {}, h('tr', {},
              h('th', { scope: 'col', style: 'width:14%' }, 'BETRIEB'), h('th', { scope: 'col', style: 'width:30%' }, 'IN DEN FAHRPLANDATEN'),
              h('th', { scope: 'col', style: 'width:30%' }, 'IN DER APP'), h('th', { scope: 'col', style: 'width:26%;text-align:right' }, 'AKTION'))),
            h('tbody', {}, rows)))
        : h('p', { class: 'hint' }, 'Noch keine eigenen Namen. Beispiel: „U.-Bräsig-Str.“ → „Unkel-Bräsig-Str.“'));
  }
  // ---------- Logos ----------
  function logosBox() {
    const rows = ops.map(o => {
      const file = h('input', { type: 'file', accept: 'image/png,image/webp,image/jpeg', class: 'sr', id: `logo-${o.id}` });
      file.onchange = async () => {
        const f = file.files[0];
        if (!f) return;
        const fd = new FormData(); fd.append('op', o.id); fd.append('logo', f);
        try {
          const res = await fetch('api.php?a=admin.logo.upload', { method: 'POST', body: fd, headers: { 'X-Mobility': '1' }, credentials: 'same-origin' });
          const d = await res.json().catch(() => ({}));
          if (!res.ok) throw new Error(d.error || 'Upload fehlgeschlagen');
          toast(`Logo für ${o.name} gespeichert`); ops = []; loadNames();
        } catch (e) { toast(e.message); }
      };
      const tile = o.logo
        ? h('span', { class: 'logo-tile img', style: 'width:52px;height:52px' }, h('img', { src: o.logo, alt: `Logo ${o.name}` }))
        : h('span', { class: 'logo-tile', style: `width:52px;height:52px;background:${o.color};color:${o.ink};font-weight:800;font-size:13px` }, o.abbr);
      return h('div', { class: 'src', style: 'gap:14px' }, tile,
        h('span', { class: 'nm' }, h('b', {}, o.name), h('span', {}, o.logo ? 'Eigenes Logo' : 'Kürzel (kein Logo hochgeladen)')),
        h('div', { class: 'acts' }, file,
          h('label', { for: `logo-${o.id}`, class: 'mini', style: 'display:inline-flex;align-items:center;cursor:pointer' }, o.logo ? 'Ersetzen' : 'Hochladen'),
          o.logo ? h('button', { class: 'mini danger', onclick: async () => {
            if (!confirm(`Logo von ${o.name} entfernen?`)) return;
            await api('admin.logo.delete', { body: { op: o.id } }); toast('Entfernt'); ops = []; loadNames();
          } }, 'Entfernen') : null));
    });
    return h('section', { class: 'box', id: 'logos-box' },
      h('div', {}, h('h2', {}, 'Logos der Verkehrsbetriebe'),
        h('p', { class: 'hint', style: 'margin-top:4px' }, 'PNG, WebP oder JPEG, höchstens 500 KB, am besten quadratisch oder quer mit wenig Rand. Die Logos bleiben nur auf deinem Server und kommen nicht ins öffentliche Code-Archiv.')),
      rows.length ? rows : h('p', { class: 'hint' }, 'Lädt …'));
  }

  function renameDialog(preset) {
    let chosen = preset;
    const opSel = h('select', { id: 'rn-op' }, ops.map(o => h('option', { value: o.id }, `${o.name} (${o.city})`)));
    if (preset) opSel.value = preset.op;
    const q = h('input', { type: 'text', id: 'rn-q', placeholder: 'Haltestelle suchen, z. B. Bräsig', autocomplete: 'off' });
    const results = h('div', { class: 'picklist', style: 'margin:0' });
    const display = h('input', { type: 'text', id: 'rn-new', maxlength: '120' });
    const orig = h('p', { class: 'hint' });
    const form = h('div', { class: preset ? '' : 'hidden', style: 'display:flex;flex-direction:column;gap:12px' },
      orig, h('div', { class: 'formrow' }, h('label', { for: 'rn-new', style: 'font-weight:700' }, 'Neuer Name in der App'), display),
      h('button', { class: 'btn', onclick: async () => {
        if (!chosen || !display.value.trim()) return;
        try {
          await api('admin.names.save', { body: { op: opSel.value, original: chosen.original, display: display.value, stopId: chosen.id, lat: chosen.lat, lon: chosen.lon } });
          toast('Gespeichert'); dlg.remove(); loadNames();
        } catch (e) { toast(e.message); }
      } }, 'Speichern'));
    const choose = c => {
      chosen = c;
      orig.textContent = `In den Fahrplandaten: „${c.original}“`;
      display.value = c.display || c.original;
      form.classList.remove('hidden'); results.replaceChildren();
      display.focus(); display.select();
    };
    if (preset) choose(preset);
    let timer = null;
    q.addEventListener('input', () => {
      clearTimeout(timer);
      if (q.value.trim().length < 2) { results.replaceChildren(); return; }
      timer = setTimeout(async () => {
        try {
          const r = await api('stops', { query: { op: opSel.value, q: q.value.trim() } });
          results.replaceChildren(...r.stops.map(s => h('button', { class: 'pickitem', onclick: () => choose({ op: opSel.value, id: s.id, lat: s.lat, lon: s.lon, original: s.origName || s.name, display: s.name }) },
            h('span', {}, h('b', {}, s.name), h('span', {}, s.origName ? `Original: ${s.origName}` : (s.place || ''))))));
          if (!r.stops.length) results.replaceChildren(h('p', { class: 'hint' }, 'Nichts gefunden.'));
        } catch (e) { toast(e.message); }
      }, 300);
    });
    opSel.onchange = () => { q.dispatchEvent(new Event('input')); };
    const dlg = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Haltestelle umbenennen' },
      h('div', { class: 'inner' },
        h('div', { class: 'sheethead' }, h('button', { class: 'iconbtn', 'aria-label': 'Schließen', onclick: () => dlg.remove() }, '←'), h('h2', {}, 'Haltestelle umbenennen')),
        h('div', { class: 'pane' },
          h('div', { class: 'formrow' }, h('label', { for: 'rn-op', style: 'font-weight:700' }, 'Verkehrsbetrieb'), opSel),
          preset ? null : h('div', { class: 'formrow' }, h('label', { for: 'rn-q', style: 'font-weight:700' }, 'Haltestelle'), q),
          results, form)));
    dlg.addEventListener('keydown', e => { if (e.key === 'Escape') dlg.remove(); });
    document.body.append(dlg);
    (preset ? display : q).focus();
  }

  function createDialog() {
    const name = h('input', { type: 'text', id: 'nc-name', maxlength: '60', placeholder: 'z. B. Max' });
    const nameHint = h('p', { class: 'hint' }, 'Erscheint in der App als „Angemeldet als …“ und in der Statistik.');
    const admin = h('input', { type: 'checkbox', id: 'nc-admin' });
    const out = h('div');
    const btn = h('button', { class: 'btn', onclick: async () => {
      if (!name.value.trim()) { name.focus(); return; }
      btn.disabled = true;
      try {
        const r = await api('admin.code.create', { body: { name: name.value, isAdmin: admin.checked } });
        out.replaceChildren(
          h('p', {}, h('b', {}, `Code für „${r.name}“:`)),
          h('div', { class: 'newcode' }, r.code),
          h('p', { class: 'hint' }, 'Gib diesen Code jetzt weiter. Er wird nur dieses eine Mal angezeigt.'),
          navigator.clipboard ? h('button', { class: 'btn ghost', onclick: async () => { await navigator.clipboard.writeText(r.code); toast('Kopiert'); } }, 'Kopieren') : null);
        btn.remove(); name.disabled = true; admin.disabled = true;
        load();
      } catch (e) { toast(e.message); btn.disabled = false; }
    } }, 'Code erzeugen');
    const dlg = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Neuen Code anlegen' },
      h('div', { class: 'inner' },
        h('div', { class: 'sheethead' }, h('button', { class: 'iconbtn', 'aria-label': 'Schließen', onclick: () => dlg.remove() }, '←'), h('h2', {}, 'Neuen Code anlegen')),
        h('div', { class: 'pane' },
          h('div', { class: 'formrow' }, h('label', { for: 'nc-name', style: 'font-weight:700' }, 'Name der Person'), name, nameHint),
          h('label', { class: 'check', for: 'nc-admin' }, admin, 'Admin-Rechte (darf dieses Panel sehen)'),
          btn, out)));
    dlg.addEventListener('keydown', e => { if (e.key === 'Escape') dlg.remove(); });
    document.body.append(dlg);
    name.focus();
  }

  load().then(loadNames);
})();
