'use strict';
// 0.6.4: one way to tell and ask, on the website and in the apps, instead of the browser's alert() and confirm().
//   ReiseNotify(message, {tone:'error'|'info', duration})  a bar at the bottom, closable with ×, disappears by itself
//   await ReiseConfirm(message, {accept:'Löschen'})        a small dialog with Abbrechen / the accept button → true/false
//   await ReiseConfirmChoice(message, options)             the same with check boxes → {accepted, checked, checks}
// Texts are translated by i18n.js like every other text on the page.
(() => {
  const el = (tag, text, className) => { const node = document.createElement(tag); if (text !== undefined) node.textContent = text; if (className) node.className = className; return node; };
  const button = (text, className, click) => { const node = el('button', text, className); node.type = 'button'; node.onclick = click; return node; };
  let bar = null, timer = 0;
  function notify(message, { tone = 'info', duration } = {}) {
    const text = String(message ?? '').trim(); if (!text) return;
    clearTimeout(timer); bar?.remove();
    bar = el('div', undefined, 'reise-notice' + (tone === 'error' ? ' reise-notice-error' : ''));
    bar.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    const close = button('×', 'reise-notice-close', () => { clearTimeout(timer); node.remove(); if (bar === node) bar = null; });
    close.setAttribute('aria-label', 'Meldung schließen');
    const node = bar; node.append(el('p', text), close);
    // Inside an open modal dialog the bar must be part of it, or it would sit under the dialog's backdrop.
    (document.querySelector('dialog[open]') || document.body).append(node);
    timer = setTimeout(() => { node.remove(); if (bar === node) bar = null; }, duration ?? Math.min(12000, 4000 + text.length * 50));
    return node;
  }
  function dialog(message, accept, extra = []) {
    return new Promise(resolve => {
      const box = el('dialog', undefined, 'reise-confirm' + (window.ReiseNative ? ' native-swipe-guide' : '') + (extra.length ? ' native-confirm-choice' : ''));
      box.setAttribute('aria-label', accept ? accept + ' bestätigen' : 'Bitte bestätigen');
      let accepted = false;
      const no = button('Abbrechen', 'edit-link', () => box.close());
      const yes = button(accept || 'Bestätigen', 'primary', () => { accepted = true; box.close(); });
      const actions = el('div', undefined, 'reise-confirm-actions'); actions.append(no, yes);
      box.append(el('h2', 'Bitte bestätigen'), el('p', String(message ?? '')), ...extra, actions);
      box.addEventListener('close', () => { box.remove(); resolve(accepted); }, { once: true });
      document.body.append(box); box.showModal(); no.focus();
    });
  }
  const confirmAsync = (message, { accept } = {}) => dialog(message, typeof accept === 'string' ? accept : '');
  async function confirmChoice(message, choice) {
    const options = [].concat(choice).map(o => typeof o === 'string' ? { text: o } : o), boxes = [];
    const labels = options.map(o => { const label = el('label', undefined, 'native-confirm-option'), box = el('input'); box.type = 'checkbox'; label.append(box, el('span', o.text)); boxes.push(box); return label; });
    options.forEach((o, i) => { if (o.requires === undefined) return; const sync = () => { const on = boxes[o.requires].checked; boxes[i].disabled = !on; if (!on) boxes[i].checked = false; }; boxes[o.requires].addEventListener('change', sync); sync(); });
    const accepted = await dialog(message, '', labels);
    return { accepted, checked: !!boxes[0]?.checked, checks: boxes.map(b => b.checked) };
  }
  notify.error = message => notify(message, { tone: 'error' });
  window.ReiseNotify = notify;
  window.ReiseConfirm = confirmAsync;
  window.ReiseConfirmChoice = confirmChoice;
})();
