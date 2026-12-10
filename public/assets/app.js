// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 Florian Rott, Universität Wien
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
  let latestId = 0, loadedId = 0, dirty = false, signature = '', latest = 0, shown = 0, gameError = '', busy = false, timer, working = false, lastWork = 0;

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
    select.replaceChildren(...state.versions.map(v => new Option('Version ' + v.version + (v.source === 'manual' ? ' (von Hand)' : ''), v.id)));
    latestId = state.versions.length ? Number(state.versions.at(-1).id) : 0;
    codeHint();
    const newest = state.versions.length ? Number(state.versions.at(-1).id) : 0;
    if (newest && newest !== latest) { latest = newest; show(newest); }
    else if (shown) select.value = shown;
  };


  // --- HTML-Editor (Alternative zum Chat) ---
  const code = $('code');
  const note = $('code-note');
  const STARTER = '<!doctype html>\n<html lang="de">\n<head>\n<meta charset="utf-8">\n<meta name="viewport" content="width=device-width, initial-scale=1">\n<title>Mein Spiel</title>\n<style>\n  body { font-family: sans-serif; max-width: 40rem; margin: 2rem auto; padding: 0 1rem; }\n  button { font-size: 1.1rem; margin: .3rem; padding: .5rem 1rem; }\n</style>\n</head>\n<body>\n<h1>Mein Story-Game</h1>\n<p id="text"></p>\n<div id="choices"></div>\n<script>\n  const scenes = {\n    start: { text: "Du stehst vor einer geheimnisvollen Tür.", choices: [["Öffnen", "innen"], ["Weggehen", "ende"]] },\n    innen: { text: "Drinnen wartet eine Überraschung!", choices: [["Neu starten", "start"]] },\n    ende: { text: "Du gehst nach Hause. Ende.", choices: [["Neu starten", "start"]] },\n  };\n  function show(name) {\n    document.getElementById("text").textContent = scenes[name].text;\n    const box = document.getElementById("choices");\n    box.replaceChildren(...scenes[name].choices.map(([label, next]) => {\n      const b = document.createElement("button");\n      b.textContent = label;\n      b.onclick = () => show(next);\n      return b;\n    }));\n  }\n  show("start");\n<\/script>\n</body>\n</html>\n';
  const setNote = (text, error) => { if (note) { note.textContent = text; note.className = error ? 'error' : ''; } };
  function codeHint() {
    if (!code || code.closest('[hidden]')) return;
    if (latestId && latestId !== loadedId && !dirty) setNote('Es gibt eine neuere Version. Mit „Neu laden“ übernehmen.', false);
    $('save').disabled = busy;
    if (busy) setNote('Die KI arbeitet gerade. Speichern geht danach wieder.', false);
  }
  async function loadCode(id) {
    if (!id) { code.value = STARTER; loadedId = 0; dirty = false; setNote('Startvorlage geladen. Ändert den Code und speichert.', false); return; }
    const res = await fetch('index.php?r=source&id=' + id);
    if (!res.ok) { setNote('Version konnte nicht geladen werden.', true); return; }
    code.value = (await res.json()).html;
    loadedId = id; dirty = false;
    setNote('Version geladen.', false);
  }
  async function saveCode() {
    $('save').disabled = true;
    try {
      const res = await fetch('index.php?r=save', { method: 'POST', headers: { 'X-CSRF': app.dataset.csrf }, body: new URLSearchParams({ html: code.value, base: String(latestId) }) });
      const data = await res.json();
      if (!res.ok) { if (data.conflict) { signature = ''; await poll(); } throw new Error(data.error || 'Speichern fehlgeschlagen.'); }
      loadedId = data.id; dirty = false; signature = '';
      setNote('Gespeichert, das Spiel startet neu.', false);
      await poll();
    } catch (err) {
      setNote(err.message, true);
    }
    $('save').disabled = busy;
  }
  if (code) {
    code.addEventListener('input', () => { dirty = true; });
    code.addEventListener('keydown', ev => {
      if (ev.key === 'Tab') { ev.preventDefault(); code.setRangeText('  ', code.selectionStart, code.selectionEnd, 'end'); dirty = true; }
      if ((ev.ctrlKey || ev.metaKey) && ev.key === 's') { ev.preventDefault(); if (!$('save').disabled) saveCode(); }
    });
    $('save').addEventListener('click', saveCode);
    $('reload').addEventListener('click', () => {
      if (dirty && !confirm('Eure Änderungen im Editor gehen verloren. Trotzdem neu laden?')) return;
      loadCode(shown || latestId);
    });
    const setMode = mode => {
      $('chat-pane').hidden = mode !== 'chat';
      $('code-pane').hidden = mode !== 'code';
      document.querySelectorAll('[data-mode]').forEach(x => x.classList.toggle('active', x.dataset.mode === mode));
      if (mode === 'code' && !loadedId && !dirty) loadCode(latestId);
      codeHint();
    };
    document.querySelectorAll('[data-mode]').forEach(b => b.addEventListener('click', () => setMode(b.dataset.mode)));
    if (app.dataset.edit === 'editor') {
      const first = setInterval(() => { if (signature) { clearInterval(first); loadCode(latestId); } }, 300);
    }
  }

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
    $('broken').hidden = app.dataset.edit === 'editor'; // ohne KI gibt es niemanden, der den Fehler repariert
    if (code && !code.closest('[hidden]')) setNote('Fehler im Spiel: ' + gameError, true);
  });
  document.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click', () => {
    document.querySelector('.split').dataset.view = b.dataset.tab;
    document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === b));
  }));
  poll();
}
