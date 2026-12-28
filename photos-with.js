'use strict';
// 1.1 "Fotos mit …": the nicest photos with one or more persons across all trips (api.php?action=photos-with).
// Route #fotos or #fotos/?n=Anna,Ben&von=2010&bis=2015&reise=<id>&q=Meer. Photos open in their trip; Diashow plays them.
(() => {
  const el = (tag, className, text) => { const n = document.createElement(tag); if (className) n.className = className; if (text != null) n.textContent = text; return n; };
  const preview = p => `./api/api.php?action=preview&trip=${encodeURIComponent(p.trip)}&media=${encodeURIComponent(p.id)}&size=large`;
  const dateText = at => at ? new Date(at.replace(' ', 'T')).toLocaleDateString('de-AT', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '';
  const readState = hash => { const p = new URLSearchParams(hash.replace(/^#fotos\/?\??/, '')); return { names: (p.get('n') || '').split(',').filter(Boolean), from: p.get('von') || '', to: p.get('bis') || '', trip: p.get('reise') || '', q: p.get('q') || '' }; };
  const writeState = s => { const p = new URLSearchParams(); if (s.names.length) p.set('n', s.names.join(',')); if (s.from) p.set('von', s.from); if (s.to) p.set('bis', s.to); if (s.trip) p.set('reise', s.trip); if (s.q) p.set('q', s.q); const h = '#fotos' + (p.size ? '/?' + p : ''); if (location.hash !== h) location.hash = h; };
  const title = names => !names.length ? 'Die schönsten Fotos mit …' : 'Die schönsten Fotos mit ' + (names.length === 1 ? names[0] : names.slice(0, -1).join(', ') + ' und ' + names.at(-1));

  function slideshow(photos, start = 0) {
    if (!photos.length) return;
    const dialog = el('dialog', 'pw-show'); dialog.setAttribute('aria-label', 'Diashow');
    const img = el('img'); img.alt = ''; const caption = el('p', 'pw-show-caption');
    const bar = el('div', 'pw-show-bar');
    const btn = (label, text, fn) => { const b = el('button', 'pw-show-button', text); b.type = 'button'; b.setAttribute('aria-label', label); b.onclick = fn; bar.append(b); return b; };
    let i = start, timer = 0, playing = true;
    const show = () => { const p = photos[i]; img.src = preview(p); caption.textContent = `${p.title} · ${dateText(p.taken_at)} · ${i + 1}/${photos.length}`; };
    const step = d => { i = (i + d + photos.length) % photos.length; show(); restart(); };
    const restart = () => { clearInterval(timer); if (playing) timer = setInterval(() => { i = (i + 1) % photos.length; show(); }, 4500); };
    btn('Vorheriges Foto', '‹', () => step(-1));
    const pause = btn('Diashow anhalten', '❚❚', () => { playing = !playing; pause.textContent = playing ? '❚❚' : '▶'; pause.setAttribute('aria-label', playing ? 'Diashow anhalten' : 'Diashow fortsetzen'); restart(); });
    btn('Nächstes Foto', '›', () => step(1));
    btn('Diashow schließen', '×', () => dialog.close());
    dialog.addEventListener('keydown', e => { if (e.key === 'ArrowLeft') step(-1); if (e.key === 'ArrowRight') step(1); });
    dialog.addEventListener('close', () => { clearInterval(timer); dialog.remove(); });
    dialog.append(img, caption, bar); document.body.append(dialog); dialog.showModal(); show(); restart();
  }

  async function render(app) {
    const state = readState(location.hash);
    app.replaceChildren();
    const page = el('section', 'pw-page'); app.append(page);
    const h1 = el('h1', 'pw-title', title(state.names)); const lead = el('p', 'pw-lead', 'Wird geladen …'); lead.setAttribute('role', 'status');
    page.append(h1, lead);
    const params = new URLSearchParams({ action: 'photos-with', names: state.names.join(',') });
    if (state.from) params.set('from', state.from); if (state.to) params.set('to', state.to); if (state.trip) params.set('trip', state.trip); if (state.q) params.set('q', state.q);
    let data;
    try { const r = await window.AtlasApi.fetch('./api/api.php?' + params, { credentials: 'same-origin' }); if (!r.ok) throw Error(); data = await r.json(); }
    catch { lead.textContent = 'Die Fotos konnten nicht geladen werden.'; return; }
    if (!page.isConnected) return;

    // Filters
    const filters = el('div', 'pw-filters');
    const group = (label, control) => { const g = el('div', 'pw-group'); const l = el('span', 'pw-label', label); g.append(l, control); filters.append(g); return g; };
    const chips = el('div', 'pw-chips'); chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Personen');
    for (const person of data.names || []) {
      const on = state.names.includes(person.name);
      const chip = el('button', 'pw-chip' + (on ? ' on' : ''), person.name); chip.type = 'button'; chip.setAttribute('aria-pressed', String(on));
      chip.title = person.photos + ' Fotos';
      chip.onclick = () => writeState({ ...state, names: on ? state.names.filter(n => n !== person.name) : [...state.names, person.name] });
      chips.append(chip);
    }
    group('Personen', chips);
    const [first, last] = data.years || [];
    const yearSelect = (value, empty, key, label) => { const s = el('select', 'pw-field'); s.setAttribute('aria-label', label); s.append(new Option(empty, '')); if (first && last) for (let y = last; y >= first; y--) s.append(new Option(String(y), String(y))); s.value = value; s.onchange = () => writeState({ ...state, [key]: s.value }); return s; };
    const span = el('div', 'pw-span'); span.append(yearSelect(state.from, 'von', 'from', 'Zeitraum von'), el('span', null, '–'), yearSelect(state.to, 'bis', 'to', 'Zeitraum bis'));
    group('Zeitraum', span);
    const tripSelect = el('select', 'pw-field'); tripSelect.setAttribute('aria-label', 'Reise'); tripSelect.append(new Option('Alle Reisen', ''));
    for (const t of (data.trips || []).slice().sort((a, b) => a.title.localeCompare(b.title, 'de'))) tripSelect.append(new Option(t.title, t.id));
    tripSelect.value = state.trip; tripSelect.onchange = () => writeState({ ...state, trip: tripSelect.value });
    group('Reise', tripSelect);
    const query = el('input', 'pw-field'); query.type = 'search'; query.placeholder = 'z. B. Meer, Schnee …'; query.value = state.q; query.setAttribute('aria-label', 'Inhalt');
    query.onchange = () => writeState({ ...state, q: query.value.trim() });
    group('Inhalt', query);
    const play = el('button', 'pw-play', '▶ Diashow'); play.type = 'button'; play.disabled = !(data.photos || []).length;
    play.onclick = () => slideshow(data.photos); filters.append(play);
    page.insertBefore(filters, lead.nextSibling);

    const photos = data.photos || [];
    if (!state.names.length) { lead.textContent = 'Wähle eine oder mehrere Personen. Gezeigt werden Fotos aus allen Reisen, auf denen alle Gewählten zu sehen sind.'; return; }
    const who = state.names.length === 1 ? state.names[0] : state.names.length === 2 ? 'beide' : 'alle ' + state.names.length;
    lead.textContent = photos.length
      ? `${photos.length} Fotos – ausgewählt aus ${data.candidates} Fotos, auf denen ${who} erkannt ${state.names.length === 1 ? 'wurde' : 'wurden'}.${state.trip ? '' : ' Höchstens 3 je Reise,'} ähnliche Serienbilder nur einmal.`
      : 'Keine Fotos gefunden. Versuche weniger Personen oder einen größeren Zeitraum.';

    const byYear = new Map();
    for (const p of photos) { const y = (p.taken_at || p.day || '').slice(0, 4) || 'ohne Datum'; if (!byYear.has(y)) byYear.set(y, []); byYear.get(y).push(p); }
    for (const [year, list] of byYear) {
      const head = el('div', 'pw-year'); head.append(el('h2', null, year), el('span', null, list.length + (list.length === 1 ? ' Foto' : ' Fotos')));
      const grid = el('div', 'pw-grid');
      for (const p of list) {
        const fig = el('figure', 'pw-photo');
        const link = el('a'); link.href = '#trip/' + encodeURIComponent(p.trip) + (p.stop ? '/station/' + encodeURIComponent(p.stop) : '');
        link.setAttribute('aria-label', `${p.title}, ${dateText(p.taken_at)} – in der Reise öffnen`);
        const img = el('img'); img.loading = 'lazy'; img.alt = ''; img.src = preview(p);
        const cap = el('figcaption'); cap.append(el('b', null, p.title), el('span', null, dateText(p.taken_at)));
        link.append(img); fig.append(link, cap); grid.append(fig);
      }
      page.append(head, grid);
    }
  }
  window.ReisePhotosWith = { render };
})();
