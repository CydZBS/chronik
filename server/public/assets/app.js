// Tooltip for the chart marks: they are too small and too many to hold their numbers.
const tip = document.getElementById('tip');

if (tip) {
  const place = (event) => {
    const x = Math.min(event.clientX + 14, window.innerWidth - tip.offsetWidth - 8);
    const y = event.clientY - tip.offsetHeight - 12;
    tip.style.left = `${Math.max(8, x)}px`;
    tip.style.top = `${y < 8 ? event.clientY + 18 : y}px`;
  };

  document.addEventListener('pointerover', (event) => {
    const mark = event.target.closest('[data-tip]');
    tip.hidden = !mark;
    if (mark) {
      tip.textContent = mark.dataset.tip;
      place(event);
    }
  });
  document.addEventListener('pointermove', (event) => {
    if (!tip.hidden) {
      place(event);
    }
  });
}

// The latest week follows the day live: its content is fetched again every two minutes
// while the tab is visible, and as soon as it comes back after a longer absence.
const board = document.querySelector('main[data-refresh]');

if (board) {
  const every = Number(board.dataset.refresh) * 1000;
  let last = Date.now();
  let busy = false;

  const refresh = async () => {
    // A past week (the URL names its last day) stops refreshing once the day has turned.
    if (busy || document.visibilityState !== 'visible' || Date.now() - last < every
      || !document.querySelector('main[data-refresh]')) {
      return;
    }
    busy = true;
    try {
      const response = await fetch(window.location.href, { cache: 'no-store', credentials: 'same-origin' });
      if (response.redirected) {
        window.location.reload(); // Session gone: let the server send the login page.
        return;
      }
      if (!response.ok) {
        return;
      }
      const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
      for (const selector of ['header.band', 'main.board']) {
        const current = document.querySelector(selector);
        const next = fresh.querySelector(selector);
        if (current && next) {
          current.replaceWith(document.adoptNode(next));
        }
      }
      document.title = fresh.title || document.title;
      if (tip) {
        tip.hidden = true;
      }
    } catch {
      // Offline or server down: the next tick tries again.
    } finally {
      last = Date.now();
      busy = false;
    }
  };

  setInterval(refresh, 15000);
  document.addEventListener('visibilitychange', refresh);
}

// Deleting an event asks first: there is no way back.
document.addEventListener('submit', (event) => {
  const message = event.target.dataset?.confirm;
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
});
