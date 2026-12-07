'use strict';

document.querySelectorAll('[data-qr]').forEach(el => {
  const qr = qrcode(0, 'M');
  qr.addData(el.dataset.qr);
  qr.make();
  const img = new Image();
  img.src = qr.createDataURL(6, 12);
  img.alt = 'QR-Code';
  img.className = 'qr';
  el.append(img);
});
document.querySelectorAll('[data-open]').forEach(b => b.addEventListener('click', () => document.getElementById(b.dataset.open).showModal()));
document.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => b.closest('dialog').close()));

// Balkenbreite per Skript setzen: die Content-Security-Policy erlaubt keine Inline-Styles.
document.querySelectorAll('[data-w]').forEach(el => { el.style.width = el.dataset.w + '%'; });

const app = document.getElementById('app');
if (app) {
  const $ = id => document.getElementById(id);
  const log = $('log'), notice = $('notice'), frame = $('frame'), select = $('version'), input = $('text');
  let signature = '', latest = 0, shown = 0, gameError = '', busy = false, timer, working = false, lastWork = 0;

  const show = id => {
    shown = id;
    gameError = '';
    $('broken').hidden = true;
    frame.hidden = false;
    $('empty').hidden = true;
    frame.src = 'index.php?r=artifact&id=' + id;
    $('download').href = 'index.php?r=artifact&download=1&id=' + id;
    select.value = id;
  };

  const render = state => {
    const next = JSON.stringify(state);
    if (next === signature) return;
    signature = next;
    log.replaceChildren(...state.messages.map(m => {
      const div = document.createElement('div');
      const waiting = m.status === 'pending' || m.status === 'running';
      div.className = 'msg ' + m.role + (waiting ? ' waiting' : '') + (m.status === 'error' ? ' failed' : '');
      div.textContent = waiting ? 'Die KI baut gerade … das kann ein paar Minuten dauern.' : m.content;
      return div;
    }));
    log.scrollTop = log.scrollHeight;
    busy = state.messages.some(m => m.status === 'pending' || m.status === 'running');
    const u = state.usage, fmt = n => n.toLocaleString('de-AT');
    const left = u.max - u.used;
    const open = state.status === 'open';
    $('usage').hidden = false;
    $('bar').style.width = Math.min(100, Math.round(u.used / u.max * 100)) + '%';
    $('usage').className = 'usage' + (left <= 0 ? ' full' : left <= Math.max(2, u.max * 0.2) ? ' low' : '');
    $('usage-text').textContent = 'Anfragen: ' + u.used + ' von ' + u.max + ' · Verbrauch: ' + fmt(u.tokens_in + u.tokens_out) + ' Tokens (Eingabe ' + fmt(u.tokens_in) + ', Ausgabe ' + fmt(u.tokens_out) + ')';
    $('send').disabled = busy || !open || left <= 0;
    notice.textContent = !open ? 'Der Chat ist gerade pausiert oder beendet.' : left <= 0 ? 'Euer Anfragenlimit ist erreicht. Fragt eure Workshop-Leitung.' : '';
    select.replaceChildren(...state.versions.map(v => new Option('Version ' + v.version, v.id)));
    const newest = state.versions.length ? Number(state.versions.at(-1).id) : 0;
    if (newest && newest !== latest) { latest = newest; show(newest); }
    else if (shown) select.value = shown;
  };

  // Stößt die Warteschlange auf dem Server an (ersetzt einen Dauerprozess).
  const work = () => {
    if (working || Date.now() - lastWork < 8000) return;
    working = true;
    lastWork = Date.now();
    fetch('index.php?r=work', { method: 'POST', headers: { 'X-CSRF': app.dataset.csrf } })
      .catch(() => {})
      .finally(() => { working = false; });
  };

  const poll = async () => {
    clearTimeout(timer);
    try {
      const res = await fetch('index.php?r=state');
      if (res.ok) {
        const state = await res.json();
        render(state);
        if (busy && state.status === 'open') work();
      }
    } catch { /* nächster Versuch folgt */ }
    // Zufälliger Anteil, damit nicht alle Geräte gleichzeitig anfragen.
    timer = setTimeout(poll, (busy ? 2000 : 6000) + Math.random() * 1000);
  };

  const send = async text => {
    $('send').disabled = true;
    notice.textContent = '';
    try {
      const res = await fetch('index.php?r=send', {
        method: 'POST',
        headers: { 'X-CSRF': app.dataset.csrf },
        body: new URLSearchParams({ text }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error);
      input.value = '';
      busy = true;
      signature = '';
      lastWork = 0;
      await poll();
    } catch (err) {
      notice.textContent = err.message || 'Senden fehlgeschlagen.';
      $('send').disabled = false;
    }
  };

  $('form').addEventListener('submit', ev => { ev.preventDefault(); if (input.value.trim()) send(input.value.trim()); });
  input.addEventListener('keydown', ev => {
    if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); if (!$('send').disabled) $('form').requestSubmit(); }
  });
  select.addEventListener('change', () => show(Number(select.value)));
  $('restart').addEventListener('click', () => { if (shown) show(shown); });
  $('full').addEventListener('click', () => frame.requestFullscreen?.());
  $('broken').addEventListener('click', () => send('Das Spiel hat einen Fehler: ' + gameError + '. Bitte repariert ihn.'));
  addEventListener('message', ev => {
    if (ev.source !== frame.contentWindow || typeof ev.data?.gameError !== 'string') return;
    gameError = ev.data.gameError.slice(0, 300);
    $('broken').hidden = false;
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click', () => {
    document.querySelector('.split').dataset.view = b.dataset.tab;
    document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === b));
  }));
  poll();
}
