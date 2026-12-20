// DoseBuddy: offline queue + bounded browser reminders (max 3 per dose).
(function () {
  const QUEUE = 'dosebuddy_queue', REMINDED = 'dosebuddy_reminded';
  const offlineBadge = document.getElementById('offlineBadge');
  const syncBadge = document.getElementById('syncBadge');
  const getQueue = () => JSON.parse(localStorage.getItem(QUEUE) || '[]');
  const setQueue = q => localStorage.setItem(QUEUE, JSON.stringify(q));

  function showStatus() {
    offlineBadge.hidden = navigator.onLine;
    const n = getQueue().length;
    syncBadge.hidden = n === 0;
    if (n) syncBadge.textContent = n + ' action(s) waiting to sync';
  }

  // Queue Taken / Missed / Undo while offline instead of losing the tap.
  document.querySelectorAll('form[data-offline-dose]').forEach(form => {
    form.addEventListener('submit', e => {
      if (navigator.onLine) return; // normal POST
      e.preventDefault();
      const q = getQueue();
      q.push({
        dose_id: Number(form.dataset.offlineDose),
        status: form.dataset.status,
        client_uuid: (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random())
      });
      setQueue(q); showStatus();
      alert('You are offline. This was saved on this device and will sync when the connection returns. ' +
            'Note: no reminder can be delivered while offline.');
    });
  });

  async function sync() {
    const q = getQueue();
    if (!navigator.onLine || !q.length) { showStatus(); return; }
    syncBadge.hidden = false; syncBadge.textContent = 'Syncing…';
    try {
      const res = await fetch('index.php?action=sync', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.DOSEBUDDY.csrf },
        body: JSON.stringify({ actions: q })
      });
      const data = await res.json();
      const done = new Set((data.results || []).filter(r => r.ok).map(r => r.client_uuid));
      setQueue(getQueue().filter(a => !done.has(a.client_uuid)));
      syncBadge.textContent = 'Synced ✓';
      setTimeout(() => { showStatus(); location.reload(); }, 800);
    } catch (err) { showStatus(); } // keep queue, retry on next online event
  }
  window.addEventListener('online', () => { showStatus(); sync(); });
  window.addEventListener('offline', showStatus);
  showStatus(); sync();

  // Browser notifications (only after the user taps the enable button).
  const enableBtn = document.getElementById('enableNotifications');
  if (enableBtn) enableBtn.addEventListener('click', async () => {
    if (!('Notification' in window)) return alert('This browser does not support notifications.');
    alert('Notification permission: ' + await Notification.requestPermission());
  });

  function beep() {
    if (!window.DOSEBUDDY.sound) return;
    try {
      const ctx = new (window.AudioContext || window.webkitAudioContext)();
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.frequency.value = 880; o.connect(g); g.connect(ctx.destination);
      g.gain.setValueAtTime(0.15, ctx.currentTime); o.start(); o.stop(ctx.currentTime + 0.4);
    } catch (e) {}
  }

  // Poll today's pending doses each minute; remind at due time, then twice
  // more (30 min apart). Bounded: never more than 3 reminders per dose.
  async function checkReminders() {
    if (!navigator.onLine || !document.querySelector('nav')) return;
    try {
      const data = await (await fetch('index.php?action=api_today')).json();
      const now = Date.parse(data.now_utc.replace(' ', 'T') + 'Z');
      const reminded = JSON.parse(localStorage.getItem(REMINDED) || '{}');
      for (const d of data.pending) {
        const due = Date.parse(d.scheduled_at.replace(' ', 'T') + 'Z');
        const count = reminded[d.id] || 0;
        if (now >= due + count * 30 * 60000 && count < 3) {
          reminded[d.id] = count + 1;
          beep();
          const text = 'Time for ' + d.name + ' (reminder ' + (count + 1) + ' of 3)';
          if ('Notification' in window && Notification.permission === 'granted') new Notification('DoseBuddy', { body: text });
          else console.info(text);
        }
      }
      localStorage.setItem(REMINDED, JSON.stringify(reminded));
    } catch (e) {}
  }
  checkReminders(); setInterval(checkReminders, 60000);
})();

// --- Animation helpers: staggered entrance, progress + count-up ---
(function () {
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const items = document.querySelectorAll('.card, .stat, h1, h2');
  items.forEach((el, i) => {
    el.classList.add('anim-in');
    if (!reduce) el.style.animationDelay = Math.min(i * 70, 560) + 'ms';
  });
  // Animate adherence progress bar from 0 to its real width.
  document.querySelectorAll('.progress div').forEach(bar => {
    const target = bar.style.width;
    if (!target || reduce) return;
    bar.style.width = '0%';
    requestAnimationFrame(() => requestAnimationFrame(() => { bar.style.width = target; }));
  });
  // Count up stat numbers (e.g. 50%, 1/2 stays as-is).
  document.querySelectorAll('.stat strong').forEach(el => {
    const m = el.textContent.trim().match(/^(\d+)(%?)$/);
    if (!m || reduce) return;
    const end = Number(m[1]), suffix = m[2], t0 = performance.now();
    (function tick(t) {
      const p = Math.min((t - t0) / 800, 1);
      el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3))) + suffix;
      if (p < 1) requestAnimationFrame(tick);
    })(t0);
  });
})();


// --- Enhancement pack: theme, big text, countdown, search ---
(function () {
  const root = document.documentElement;
  const themeBtn = document.getElementById('themeBtn');
  const bigBtn = document.getElementById('bigTextBtn');
  const paint = () => {
    if (themeBtn) themeBtn.textContent = root.classList.contains('dark') ? '☀️' : '🌙';
    if (bigBtn) bigBtn.textContent = root.classList.contains('bigtext') ? 'A−' : 'A+';
  };
  if (themeBtn) themeBtn.addEventListener('click', () => {
    root.classList.toggle('dark');
    try { localStorage.dosebuddy_theme = root.classList.contains('dark') ? 'dark' : 'light'; } catch (e) {}
    paint();
  });
  if (bigBtn) bigBtn.addEventListener('click', () => {
    root.classList.toggle('bigtext');
    try { localStorage.dosebuddy_bigtext = root.classList.contains('bigtext') ? '1' : '0'; } catch (e) {}
    paint();
  });
  paint();
  // Live countdown to next dose.
  document.querySelectorAll('[data-countdown]').forEach(el => {
    const target = Date.parse(el.dataset.countdown);
    const tick = () => {
      const mins = Math.round((target - Date.now()) / 60000);
      el.textContent = mins <= 0 ? 'due now' : mins < 60 ? 'in ' + mins + ' min'
        : 'in ' + Math.floor(mins / 60) + 'h ' + (mins % 60) + 'm';
    };
    tick(); setInterval(tick, 30000);
  });
  // Medicine search filter.
  const search = document.getElementById('medSearch');
  if (search) search.addEventListener('input', () => {
    const q = search.value.trim().toLowerCase();
    document.querySelectorAll('.med-card').forEach(card => {
      card.style.display = card.dataset.name.includes(q) ? '' : 'none';
    });
  });
})();


// --- Premium: button ripple, chart grow, 100% confetti ---
(function () {
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  document.querySelectorAll('.btn').forEach(btn => {
    btn.addEventListener('click', e => {
      if (reduce) return;
      const r = btn.getBoundingClientRect(), d = Math.max(r.width, r.height);
      const s = document.createElement('span');
      s.className = 'ripple';
      s.style.width = s.style.height = d + 'px';
      s.style.left = (e.clientX - r.left - d / 2) + 'px';
      s.style.top = (e.clientY - r.top - d / 2) + 'px';
      btn.appendChild(s); setTimeout(() => s.remove(), 700);
    });
  });
  document.querySelectorAll('.wbar div').forEach((bar, i) => {
    const target = bar.style.height;
    if (reduce || !target) return;
    bar.style.height = '0%';
    setTimeout(() => { bar.style.height = target; }, 120 + i * 110);
  });
  const prog = document.querySelector('[data-adherence="100"]');
  if (prog && !reduce && !sessionStorage.dosebuddy_confetti) {
    sessionStorage.dosebuddy_confetti = '1';
    const cv = document.createElement('canvas'); cv.className = 'confetti';
    cv.width = innerWidth; cv.height = innerHeight; document.body.appendChild(cv);
    const ctx = cv.getContext('2d'), colors = ['#2a9d8f', '#ffd166', '#57cc99', '#006d77', '#ef476f'];
    const parts = Array.from({ length: 130 }, () => ({
      x: Math.random() * cv.width, y: -20 - Math.random() * cv.height * .4,
      w: 6 + Math.random() * 7, h: 8 + Math.random() * 10,
      vy: 2 + Math.random() * 3.2, vx: -1.4 + Math.random() * 2.8,
      rot: Math.random() * Math.PI, vr: -.08 + Math.random() * .16,
      c: colors[Math.floor(Math.random() * colors.length)]
    }));
    const t0 = performance.now();
    (function frame(t) {
      ctx.clearRect(0, 0, cv.width, cv.height);
      parts.forEach(p => {
        p.y += p.vy; p.x += p.vx; p.rot += p.vr;
        ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.rot);
        ctx.fillStyle = p.c; ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h); ctx.restore();
      });
      if (t - t0 < 3400) requestAnimationFrame(frame); else cv.remove();
    })(t0);
  }
})();
