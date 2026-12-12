'use strict';
// Editing on the maps (0.6.4, moved out of app.js): edit mode of the trip map, moving stations, placing stations
// without a position and changing routes right on the Apple map (trip, day, station and world map).
// Uses helpers from app.js (canEditTrip, mayEditTrip, dayStationCoordinates, stopDay, tripRouteColor, render, apiFetch).
// 0.6.2: edit mode on the trip map ("Reisekarte"). A short note (closable with ×) says what can be done here; then
// a tapped station is moved (Apple map: tap it, tap its new place, save; web map: drag it) and a tapped connection
// opens the route editor. "Bearbeiten" in the menu ends edit mode. Title, texts and sharing stay in the trip overview.
const tripMapNoteClosed = new Set();
function mountTripMapEditBar(mapNode, tripId, stops, appleMap) {
  const panel = mapNode.parentElement;
  panel?.querySelectorAll('.trip-map-editinfo,.trip-map-editbar').forEach(node => node.remove());
  if (!panel) return;
  if (!canEditTrip(tripId)) { tripMapNoteClosed.delete(String(tripId)); return; }
  const located = stops.filter(dayStationCoordinates);
  const button = (text, className = 'edit-link') => { const b = document.createElement('button'); b.type = 'button'; b.className = className; b.textContent = text; return b; };
  if (!tripMapNoteClosed.has(String(tripId))) {
    const note = document.createElement('section'); note.className = 'trip-map-editinfo'; note.setAttribute('aria-label', 'So bearbeitest du die Karte');
    const list = document.createElement('ul');
    const lines = [appleMap ? 'Station antippen, dann ihre neue Stelle antippen und speichern.' : 'Station an ihre neue Stelle ziehen.'];
    if (located.length > 1) lines.push(appleMap ? 'Strecke antippen, dann auf der Karte antippen, wo sie entlangführen soll.' : 'Strecke anklicken, um ihren Verlauf zu ändern.');
    lines.push('„Bearbeiten“ im Menü beendet die Bearbeitung. Titel und Texte änderst du in der Reiseübersicht.');
    list.append(...lines.map(text => Object.assign(document.createElement('li'), { textContent: text })));
    const close = button('×', 'trip-map-editinfo-close'); close.setAttribute('aria-label', 'Hinweis schließen');
    close.onclick = () => { tripMapNoteClosed.add(String(tripId)); note.remove(); };
    note.append(list, close); panel.append(note);
  }
  // 0.6.4: stations without a position are listed in the note; tapping one places it like moving a station.
  const unplaced = stops.filter(stop => !dayStationCoordinates(stop) && !String(stop.id).startsWith('main-location-'));
  const note = panel.querySelector('.trip-map-editinfo');
  if (unplaced.length && note && appleMap) {
    const details = document.createElement('details'); details.className = 'trip-map-unplaced';
    const summary = document.createElement('summary');
    summary.textContent = unplaced.length === 1 ? '1 Station ohne Position – antippen und auf der Karte platzieren' : `${unplaced.length} Stationen ohne Position – antippen und auf der Karte platzieren`;
    const list = document.createElement('div'); list.className = 'trip-map-unplaced-list';
    for (const stop of unplaced.slice(0, 60)) {
      const day = stopDay(stop.starts_at), item = button(`${stop.name || 'Station'}${day ? ' · ' + new Date(day + 'T12:00').toLocaleDateString(window.ReiseI18n?.locale || 'de-AT', { day: 'numeric', month: 'short' }) : ''}`);
      item.onclick = () => void moveAppleStation({ panel, appleMap, tripId, stop });
      list.append(item);
    }
    details.append(summary, list); note.querySelector('ul').after(details);
  }
  if (!appleMap) return;
  // Apple map: in edit mode a tapped station is moved instead of opened, a tapped connection is changed right here.
  const original = { onSelect: appleMap.onSelect };
  appleMap.onRoute = key => { if (canEditTrip(tripId)) void editAppleRoute({ panel, appleMap, tripId, stops, key }); };
  appleMap.onSelect = id => {
    const stop = located.find(entry => String(entry.id) === String(id));
    if (!canEditTrip(tripId)) return original.onSelect?.(id);
    if (stop) void moveAppleStation({ panel, appleMap, tripId, stop });
  };
}
// 0.6.4: one way to change things on every Apple map (trip, day, station and world map). A bar at the bottom of the
// map; only one at a time per map. Before 0.6.4 the day, station and world maps opened a separate window for routes.
function endAppleMapEdit(appleMap) {
  const edit = appleMap.mapEdit; if (!edit) return Promise.resolve();
  appleMap.mapEdit = null; edit.bar.remove(); appleMap.onPick = edit.previousPick;
  return (async () => { try { await appleMap.setPicking(false); await appleMap.setSelection(null); if (edit.route) await appleMap.setWaypoints([]); } catch {} })();
}
async function startAppleMapEdit(appleMap, panel, label, route = false) {
  await endAppleMapEdit(appleMap);
  const bar = document.createElement('section'); bar.className = 'trip-map-editbar'; bar.setAttribute('aria-label', label);
  const status = document.createElement('p'); status.className = 'trip-map-editbar-status'; status.setAttribute('role', 'status');
  const actions = document.createElement('div'); actions.className = 'trip-map-editbar-actions';
  bar.append(status, actions); panel.append(bar);
  const edit = appleMap.mapEdit = { bar, route, previousPick: appleMap.onPick };
  const button = (text, className = 'edit-link') => { const b = document.createElement('button'); b.type = 'button'; b.className = className; b.textContent = text; actions.append(b); return b; };
  return { edit, bar, status, actions, button, active: () => appleMap.mapEdit === edit };
}
// A tapped connection: each tap on the map adds a numbered point to the nearest part of the line; the two stations
// stay fixed. onSaved: what to redraw afterwards (maps that listen to 'atlas-route-changed' need nothing).
async function editAppleRoute({ panel, appleMap, tripId, stops, key, onSaved = render }) {
  const connection = appleMap.connections?.get(key), located = stops.filter(dayStationCoordinates);
  const a = located.find(stop => String(stop.id) === connection?.fromId), b = located.find(stop => String(stop.id) === connection?.toId);
  if (!a || !b || !globalThis.AtlasManualRoutes || !panel) return;
  if (window.ReiseNativeUI?.isReadOnlyTrip?.(tripId)) return;
  const from = [Number(a.latitude), Number(a.longitude)], to = [Number(b.latitude), Number(b.longitude)];
  const label = `${a.name || 'Station'} → ${b.name || 'Station'}`;
  const ui = await startAppleMapEdit(appleMap, panel, 'Strecke ändern', true), { status } = ui;
  const save = ui.button('Strecke speichern', 'primary'), removeLast = ui.button('Letzten Punkt entfernen'), automatic = ui.button('Automatische Strecke'), cancel = ui.button('Abbrechen');
  let points;
  status.textContent = 'Strecke wird geladen …';
  try { points = await AtlasManualRoutes.draft(tripId, from, to); }
  catch (error) { status.textContent = error.message || 'Die Strecke konnte nicht geladen werden.'; ui.actions.replaceChildren(cancel); cancel.onclick = () => void endAppleMapEdit(appleMap); return; }
  if (!ui.active()) return;
  if (!Array.isArray(points) || points.length < 2) points = [from, to];
  if (points.length > 200) points = points.filter((_, i) => i === 0 || i === points.length - 1 || i % Math.ceil(points.length / 198) === 0);
  points = points.map(p => [...p]); points[0] = [...from]; points[points.length - 1] = [...to];
  const edit = { points, added: [], changed: false };
  let busy = false;
  const update = () => {
    const n = edit.points.length - 2;
    status.textContent = n ? `Strecke ${label}: ${n} ${n === 1 ? 'Zwischenpunkt' : 'Zwischenpunkte'}. Weiteres Antippen fügt Punkte hinzu.` : `Strecke ${label}: Tippe auf die Karte, wo die Strecke entlangführen soll.`;
    save.disabled = busy || !edit.changed; removeLast.disabled = busy || n === 0; automatic.disabled = busy; cancel.disabled = busy;
    void appleMap.route(key, edit.points, tripRouteColor(tripId));
    void appleMap.setWaypoints(edit.points.slice(1, -1));
  };
  appleMap.onPick = p => {
    if (busy || !ui.active() || edit.points.length >= 200) return;
    const point = [p.lat, Math.abs(p.lng) <= 180 ? p.lng : ((p.lng + 180) % 360 + 360) % 360 - 180], scale = Math.cos(point[0] * Math.PI / 180);
    let nearest = Infinity, after = 0;
    for (let n = 0; n < edit.points.length - 1; n++) {
      const start = edit.points[n], end = edit.points[n + 1], dx = (end[1] - start[1]) * scale, dy = end[0] - start[0];
      const t = Math.max(0, Math.min(1, ((point[1] - start[1]) * scale * dx + (point[0] - start[0]) * dy) / (dx * dx + dy * dy || 1)));
      const distance = Math.hypot((point[1] - start[1]) * scale - t * dx, point[0] - start[0] - t * dy);
      if (distance < nearest) { nearest = distance; after = n; }
    }
    edit.points.splice(after + 1, 0, point); edit.added.push(point); edit.changed = true; update();
  };
  removeLast.onclick = () => {
    if (busy || edit.points.length <= 2) return;
    const last = edit.added.pop(), index = last ? edit.points.indexOf(last) : edit.points.length - 2;
    edit.points.splice(index > 0 && index < edit.points.length - 1 ? index : edit.points.length - 2, 1); edit.changed = true; update();
  };
  const commit = async stored => {
    if (busy) return; busy = true; update(); status.textContent = 'Strecke wird gespeichert …';
    try { await AtlasManualRoutes.save(tripId, from, to, stored); await endAppleMapEdit(appleMap); onSaved(); }
    catch (error) { busy = false; update(); status.textContent = error.message || 'Die Strecke konnte nicht gespeichert werden.'; }
  };
  save.onclick = () => commit(edit.points); automatic.onclick = () => commit(null);
  cancel.onclick = async () => { if (busy) return; const changed = edit.changed; await endAppleMapEdit(appleMap); if (changed) onSaved(); };
  await appleMap.setPicking(true);
  update();
}
// A tapped station (or one without a position from the list): tap its new place, save.
async function moveAppleStation({ panel, appleMap, tripId, stop, onSaved = render }) {
  let selected = null, saving = false;
  const ui = await startAppleMapEdit(appleMap, panel, 'Station verschieben'), { status } = ui;
  status.textContent = `Tippe auf die neue Stelle für „${stop.name || 'Station'}“.`;
  const save = ui.button('Position speichern', 'primary'), cancel = ui.button('Abbrechen'); save.disabled = true;
  cancel.onclick = () => { if (!saving) void endAppleMapEdit(appleMap); };
  appleMap.onPick = latlng => {
    if (saving || !ui.active()) return;
    selected = { latitude: latlng.lat, longitude: ((latlng.lng + 180) % 360 + 360) % 360 - 180 };
    appleMap.setSelection([selected.latitude, selected.longitude]);
    status.textContent = `Neue Stelle für „${stop.name || 'Station'}“ gewählt.`;
    save.disabled = false;
  };
  await appleMap.setPicking(true);
  save.onclick = async () => {
    if (!selected || saving) return;
    saving = true; save.disabled = true; cancel.disabled = true; status.textContent = 'Position wird gespeichert …';
    try {
      const response = await apiFetch('./api/api.php?action=stop-location', { method: 'PATCH', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: stop.id, trip: tripId, name: stop.name || 'Station', ...selected, confirmed: true }) });
      const data = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error(data.error || 'Die Position konnte nicht gespeichert werden.');
      globalThis.AtlasManualRoutes?.forget?.(tripId); // its routes moved along: load them again
      await endAppleMapEdit(appleMap); onSaved(); // map, connections and station list are drawn again
    } catch (error) { status.textContent = error.message || 'Die Position konnte nicht gespeichert werden.'; saving = false; save.disabled = false; cancel.disabled = false; }
  };
}
// Trip map only (user decision 28.11.2026: the small day and station maps are too small on a phone; routes and
// station positions are changed in the trip map view).
function installAppleRouteEditor(host, map, stops, tripId) {
  if(map.routeEditorInstalled||!mayEditTrip(tripId)||stops.filter(dayStationCoordinates).length<2||!globalThis.AtlasManualRoutes)return;
  map.routeEditorInstalled=true;
  const panel=host.parentElement||host;
  map.onRoute=key=>{if(map.connections?.get(key)&&canEditTrip(tripId))return editAppleRoute({panel,appleMap:map,tripId,stops,key,onSaved:()=>{}}).catch(error=>ReiseNotify.error(error.message));};
}
