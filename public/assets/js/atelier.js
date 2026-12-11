// A3 R4: keep the Atelier tab up to date (every 15 seconds while it is open).
// staff.js blocks double taps and closes the message toast.
(function () {
  'use strict';

  const REFRESH_MS = 15000;

  async function refresh() {
    const board = document.getElementById('atelier-board');
    if (!board || document.hidden || document.querySelector('form[data-staff-action] button[disabled]')) return;
    try {
      const response = await fetch('/staff/atelier_board.php', { cache: 'no-store', headers: { Accept: 'text/html' } });
      if (response.status === 401) {
        window.location.reload();
        return;
      }
      if (!response.ok) return;
      const holder = document.createElement('template');
      holder.innerHTML = (await response.text()).trim(); // markup from our own server, already escaped
      const fresh = holder.content.getElementById('atelier-board');
      if (fresh && fresh.dataset.version !== board.dataset.version) {
        board.replaceWith(fresh);
      } else if (fresh) {
        const line = board.querySelector('.quiet-line');
        const freshLine = fresh.querySelector('.quiet-line');
        if (line && freshLine) line.textContent = freshLine.textContent; // "Last updated ..."
      }
    } catch (err) {
      // Network hiccup: try again at the next refresh.
    }
  }

  setInterval(refresh, REFRESH_MS);
})();
