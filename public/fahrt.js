/* Geteilte Fahrt: liest die Fahrt über die Zufallskennung aus dem Link und zeigt sie an. Keine Anmeldung nötig. */
(() => {
  'use strict';
  const root = document.getElementById('root');
  const m = location.pathname.match(/fahrt\/([a-z]{2,8}-[A-Za-z0-9]{16})\/?$/) || location.search.match(/[?&]id=([a-z]{2,8}-[A-Za-z0-9]{16})/);
  const id = m ? m[1] : null;
  const dark = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  const fmt = new Intl.DateTimeFormat('de-DE', { hour: '2-digit', minute: '2-digit' });
  const time = s => (s ? fmt.format(new Date(s)) : '–');
  const ms = s => (s ? new Date(s).getTime() : NaN);
  let data = null, lastLoad = 0, failed = false;

  function h(tag, props, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(props || {})) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') el.className = v; else el.setAttribute(k, v);
    }
    for (const k of kids.flat(Infinity)) if (k !== null && k !== undefined && k !== false) el.append(k instanceof Node ? k : String(k));
    return el;
  }
  function theme(t) {
    if (!t) return;
    const st = document.documentElement.style;
    st.setProperty('--accent', t.color); st.setProperty('--accent-ink', t.ink);
    st.setProperty('--accent-text', dark ? t.textDark : t.text); st.setProperty('--accent-soft', dark ? t.softDark : t.soft);
    const meta = document.querySelector('meta[name=theme-color]'); if (meta) meta.setAttribute('content', t.color);
  }
  const delayOf = p => (p && p.time && p.planned ? Math.round((ms(p.time) - ms(p.planned)) / 60000) : 0);
  function timeCell(p) {
    const d = delayOf(p);
    return h('span', { class: 't' }, time(p && (p.planned || p.time)),
      d > 0 ? h('small', { class: 'late' }, `+${d}`) : null);
  }
  const platform = (p, l) => (p && p.platform ? `${['rail', 'suburban', 'subway'].includes(l.mode) ? 'Gleis' : 'Steig'} ${p.platform}` : null);

  function status(d) {
    const j = d.j, now = Date.now();
    const rides = j.legs.filter(l => !l.walk);
    const dep = ms(j.dep || j.plannedDep), arr = ms(j.arr || j.plannedArr);
    const gone = rides.find(l => l.cancelled) || (j.cancelled ? rides[0] : null);
    if (gone) return { cls: 'bad', big: `${gone.line || 'Die Fahrt'} fällt aus`, sub: `${d.name} sucht vielleicht schon eine andere Verbindung. Diese Seite zeigt sie dann automatisch.` };
    if (now < dep) {
      const mins = Math.round((dep - now) / 60000), f = rides[0];
      return { big: mins < 60 ? `Abfahrt in ${mins} min` : `Abfahrt um ${time(j.dep)}`,
        sub: [`${f ? f.line + ' ' : ''}ab ${f ? f.from.name : d.from}`, f && platform(f.from, f), `Ankunft ${time(j.arr)}`].filter(Boolean).join(' · ') };
    }
    if (now < arr) {
      const cur = j.legs.find(l => ms(l.from.time) <= now && now < ms(l.to.time));
      const mins = Math.round((arr - now) / 60000);
      const where = cur ? (cur.walk ? `zu Fuß zu ${cur.to.name}` : `im ${cur.line} Richtung ${cur.direction || cur.to.name}`)
        : 'beim Umsteigen';
      return { big: `Ankunft in ${mins} min`, sub: `Gerade ${where} · an ${time(j.arr)} in ${d.to}` };
    }
    return { big: 'Angekommen', sub: `um ${time(j.arr)} in ${d.to}` };
  }

  function nowLine(l, now) {
    const s = (l.stops || []).filter(x => !x.cancelled);
    const next = s.find(x => ms(x.time) > now);
    return h('span', { class: 'sh-now' }, `Jetzt etwa hier · nächster Halt ${next ? next.name : l.to.name}`);
  }

  function render() {
    if (!id) { mount(h('div', { class: 'sh-wrap' }, h('div', { class: 'sh-card' }, 'Dieser Link ist unvollständig.'))); return; }
    if (!data) return;
    theme(data.theme);
    if (data.ended) {
      document.title = 'Geteilte Fahrt beendet · Mobility';
      mount(h('header', { class: 'head' }, h('h1', {}, 'Fahrt beendet')),
        h('div', { class: 'sh-wrap' }, h('div', { class: 'sh-card sh-status' },
          h('span', { class: 'big' }, `${data.name} teilt diese Fahrt nicht mehr.`),
          h('span', { class: 'sub' }, 'Der Link gilt nur bis kurz nach der Ankunft oder bis er beendet wird.'))));
      return;
    }
    const j = data.j, now = Date.now(), st = status(data);
    const arrived = now >= ms(j.arr || j.plannedArr);
    const started = now >= ms(j.dep || j.plannedDep);
    document.title = `${data.name} ist unterwegs · Mobility`;
    const legs = j.legs.map(l => {
      const past = ms(l.to.time) <= now, cur = !past && ms(l.from.time) <= now;
      if (l.walk) return h('div', { class: 'sh-leg walk' + (past ? ' past' : '') }, h('span', {}), h('span', { class: 'what' }, `${l.durationMin || ''} min zu Fuß`.trim()));
      return h('div', { class: 'sh-leg' + (past ? ' past' : '') + (cur ? ' now' : '') + (l.cancelled ? ' gone' : '') },
        timeCell(l.from),
        h('span', { class: 'what' },
          h('span', { class: 'stop' }, l.from.name),
          h('span', { class: 'sh-chip' }, l.line || 'Fahrt'),
          h('span', { class: 'meta' }, [l.direction ? `Richtung ${l.direction}` : null, platform(l.from, l), (l.stops || []).length ? `${l.stops.length} Zwischenhalte` : null].filter(Boolean).join(' · ')),
          cur ? nowLine(l, now) : null),
        timeCell(l.to),
        h('span', { class: 'what' }, h('span', { class: 'stop' }, l.to.name), platform(l.to, l) ? h('span', { class: 'meta' }, platform(l.to, l)) : null));
    });
    mount(
      h('header', { class: 'head' },
        h('h1', {}, arrived ? `${data.name} ist angekommen` : started ? `${data.name} ist unterwegs` : `${data.name} ist bald unterwegs`),
        h('span', { class: 'route' }, `${data.from} → ${data.to}`)),
      h('div', { class: 'sh-wrap' },
        h('div', { class: 'sh-card sh-status' + (st.cls ? ' ' + st.cls : '') }, h('span', { class: 'big' }, st.big), h('span', { class: 'sub' }, st.sub)),
        h('div', { class: 'sh-card sh-legs' }, legs),
        h('p', { class: 'sh-foot' },
          failed ? 'Gerade keine Verbindung. Angezeigt wird der letzte Stand. ' : '',
          `Stand ${fmt.format(new Date(data.updatedAt * 1000))} Uhr · Link gilt bis ${fmt.format(new Date(data.expiresAt * 1000))} Uhr`,
          h('br'), 'Geteilt mit ', h('a', { href: './' }, 'Mobility'))));
  }
  function mount(...nodes) { root.replaceChildren(...nodes); }

  async function load() {
    if (!id) return render();
    try {
      const r = await fetch(`api.php?a=share.get&id=${encodeURIComponent(id)}`, { credentials: 'omit', cache: 'no-store' });
      const body = await r.json().catch(() => ({}));
      if (r.status === 404) { data = null; mount(h('header', { class: 'head' }, h('h1', {}, 'Link nicht gefunden')), h('div', { class: 'sh-wrap' }, h('div', { class: 'sh-card' }, body.error || 'Diesen Link gibt es nicht (mehr).'))); return; }
      if (!r.ok) throw new Error(body.error || 'Fehler');
      data = body; failed = false; lastLoad = Date.now();
    } catch { failed = true; }
    render();
  }
  load();
  // Alle 30 Sekunden neu zeichnen, jede Minute neu laden (solange die Seite sichtbar ist)
  setInterval(() => {
    if (document.hidden || (data && data.ended)) return;
    if (Date.now() - lastLoad >= 60000) load(); else render();
  }, 30000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden && Date.now() - lastLoad > 30000) load(); });
})();
