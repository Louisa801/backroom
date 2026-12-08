// A3 R3: the Send to atelier page.
// - While the atelier wakes up: ask every 5 s, up to 90 s, then reload the page (the form).
// - The estimate and the new margin follow the chosen tasks; at most 3 tasks.
// The server checks everything again; this only saves a round trip.
(function () {
  'use strict';

  const WAKE_EVERY_MS = 5000;
  const WAKE_FOR_MS = 90000;
  const MAX_TASKS = 3;

  const wake = document.querySelector('[data-wake]');
  if (wake) {
    const text = wake.querySelector('[data-wake-text]');
    const retry = wake.querySelector('[data-wake-retry]');
    const started = Date.now();
    retry.hidden = true;
    const ask = async () => {
      try {
        const response = await fetch(wake.dataset.wakeUrl, { cache: 'no-store', headers: { Accept: 'application/json' } });
        if (response.status === 401) {
          window.location.reload();
          return;
        }
        if (response.ok && (await response.json()).awake === true) {
          window.location.reload();
          return;
        }
      } catch (err) {
        // still asleep or a network hiccup: ask again
      }
      if (Date.now() - started >= WAKE_FOR_MS) {
        text.textContent = 'The atelier did not wake up. Nothing was sent. Please try again later.';
        retry.hidden = false;
        return;
      }
      setTimeout(ask, WAKE_EVERY_MS);
    };
    setTimeout(ask, WAKE_EVERY_MS);
  }

  const form = document.querySelector('form.atelier-send');
  if (!form) return;
  const boxes = Array.from(form.querySelectorAll('input[name="task_ids[]"]'));
  const estimate = form.querySelector('[data-estimate]');
  const sale = Number(form.dataset.saleCents);
  const cost = Number(form.dataset.costCents);
  const euros = (cents) => '€' + (cents / 100).toFixed(2);
  const percent = (share) => Math.round(share * 100) + '%';

  const update = () => {
    const chosen = boxes.filter((box) => box.checked);
    boxes.forEach((box) => { box.disabled = !box.checked && chosen.length >= MAX_TASKS; });
    const cents = chosen.reduce((sum, box) => sum + Number(box.dataset.cents), 0);
    if (cents === 0) {
      estimate.textContent = 'Assessment + quote to follow.';
      return;
    }
    estimate.textContent = 'Estimate ' + euros(cents) + ' excl. VAT · margin '
      + percent((sale - cost) / sale) + ' → ' + percent((sale - cost - cents) / sale);
  };
  boxes.forEach((box) => box.addEventListener('change', update));

  let sending = false;
  form.addEventListener('submit', (event) => {
    if (sending) {
      event.preventDefault();
      return;
    }
    sending = true;
    setTimeout(() => form.querySelector('button[type="submit"]').setAttribute('aria-busy', 'true'), 0);
  });
})();
