(() => {
  'use strict';

  const Y_MIN = 49.5;
  const Y_MAX = 50.5;
  const LIMIT_LOW = 49.8;
  const LIMIT_HIGH = 50.2;
  const RANGES = [300, 900, 3600, 21600, 86400];
  const STORAGE_KEY = 'frekvens.range';

  const $ = (id) => document.getElementById(id);
  const canvas = $('chart');
  const ctx = canvas.getContext('2d');
  const wrap = $('chart-wrap');
  const tooltip = $('tooltip');

  const nf3 = new Intl.NumberFormat('sv-SE', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
  const nf1 = new Intl.NumberFormat('sv-SE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  const nfInt = new Intl.NumberFormat('sv-SE');
  const fmtTime = (ms, seconds) => new Date(ms).toLocaleTimeString('sv-SE',
    seconds ? { hour: '2-digit', minute: '2-digit', second: '2-digit' } : { hour: '2-digit', minute: '2-digit' });

  // --- Tillstånd ----------------------------------------------------------
  let range = 3600;
  try {
    const saved = Number(localStorage.getItem(STORAGE_KEY));
    if (RANGES.includes(saved)) range = saved;
  } catch (_) { /* privat läge m.m. */ }

  let data = { t: [], avg: [], lo: [], hi: [] };
  let bucketed = false;
  let clockOffset = 0;            // serverns klocka minus webbläsarens
  let lastPoint = null;           // { t, v }
  const recent = [];              // senaste värden till tabellen
  let hover = null;               // { x } i CSS-pixlar
  let loadSeq = 0;
  let drawQueued = false;

  const now = () => Date.now() + clockOffset;

  // --- Data ---------------------------------------------------------------
  async function load() {
    const seq = ++loadSeq;
    const points = Math.max(200, Math.min(4000, Math.round(plotWidth())));
    try {
      const res = await fetch(`api/data?range=${range}&points=${points}`, { cache: 'no-store' });
      if (!res.ok) throw new Error(res.status);
      const json = await res.json();
      if (seq !== loadSeq) return;
      clockOffset = json.now - Date.now();
      data = { t: json.t, avg: json.avg, lo: json.lo, hi: json.hi };
      bucketed = !json.raw;
      if (json.t.length && !lastPoint) {
        const i = json.t.length - 1;
        lastPoint = { t: json.t[i], v: json.avg[i] };
      }
      setConn(json.mqtt);
      updateAll();
    } catch (e) {
      console.warn('Kunde inte hämta data', e);
    }
  }

  function addPoint(p) {
    lastPoint = p;
    data.t.push(p.t);
    data.avg.push(p.v);
    data.lo.push(p.v);
    data.hi.push(p.v);
    recent.unshift(p);
    if (recent.length > 25) recent.length = 25;
    prune();
    updateAll();
  }

  function prune() {
    const from = now() - range * 1000;
    let k = 0;
    while (k < data.t.length && data.t[k] < from) k++;
    if (k > 0) {
      data.t.splice(0, k); data.avg.splice(0, k); data.lo.splice(0, k); data.hi.splice(0, k);
    }
  }

  // --- Live-ström (Server-Sent Events) ------------------------------------
  function connectStream() {
    const es = new EventSource('api/stream');
    let wasOpen = false;
    es.addEventListener('open', () => {
      if (wasOpen) load(); // återanslutning: fyll i luckan
      wasOpen = true;
    });
    es.addEventListener('point', (e) => addPoint(JSON.parse(e.data)));
    es.addEventListener('status', (e) => setConn(JSON.parse(e.data).mqtt));
    es.addEventListener('error', () => setConn(null));
  }

  function setConn(mqtt) {
    const el = $('conn');
    if (mqtt === null) {
      el.dataset.state = 'bad'; $('conn-text').textContent = 'Tappade kontakt med servern';
    } else if (mqtt) {
      el.dataset.state = 'ok'; $('conn-text').textContent = 'MQTT ansluten';
    } else {
      el.dataset.state = 'bad'; $('conn-text').textContent = 'MQTT ej ansluten';
    }
  }

  // --- Panel med siffror --------------------------------------------------
  function updateAll() {
    updateHero();
    updateStats();
    updateTable();
    queueDraw();
  }

  function updateHero() {
    const status = $('status');
    if (!lastPoint) return;
    const v = lastPoint.v;
    $('current').textContent = nf3.format(v);
    if (v > LIMIT_HIGH) {
      status.dataset.state = 'high';
      $('status-icon').textContent = '▲';
      $('status-text').textContent = 'Över 50,2 Hz';
    } else if (v < LIMIT_LOW) {
      status.dataset.state = 'low';
      $('status-icon').textContent = '▼';
      $('status-text').textContent = 'Under 49,8 Hz';
    } else {
      status.dataset.state = 'ok';
      $('status-icon').textContent = '●';
      $('status-text').textContent = 'Inom normalband';
    }
    updateAge();
  }

  function updateAge() {
    if (!lastPoint) return;
    const s = Math.max(0, Math.round((now() - lastPoint.t) / 1000));
    let txt;
    if (s < 2) txt = 'Uppdaterad just nu';
    else if (s < 120) txt = `Uppdaterad för ${s} s sedan`;
    else if (s < 7200) txt = `Uppdaterad för ${Math.round(s / 60)} min sedan`;
    else txt = `Uppdaterad för ${Math.round(s / 3600)} h sedan`;
    $('age').textContent = txt;
  }

  function updateStats() {
    const n = data.t.length;
    if (!n) {
      ['s-min', 's-max', 's-mean', 's-count'].forEach((id) => { $(id).textContent = '–'; });
      return;
    }
    let min = Infinity, max = -Infinity, sum = 0;
    for (let i = 0; i < n; i++) {
      if (data.lo[i] < min) min = data.lo[i];
      if (data.hi[i] > max) max = data.hi[i];
      sum += data.avg[i];
    }
    $('s-min').textContent = nf3.format(min);
    $('s-max').textContent = nf3.format(max);
    $('s-mean').textContent = nf3.format(sum / n);
    $('s-count').textContent = bucketed ? `${nfInt.format(n)} intervall` : nfInt.format(n);
  }

  function updateTable() {
    const rows = (recent.length ? recent : lastN(25)).map((p) =>
      `<tr><td>${fmtTime(p.t, true)}</td><td class="num">${nf3.format(p.v)}</td></tr>`);
    $('recent').innerHTML = rows.join('') || '<tr><td colspan="2">Ingen data ännu</td></tr>';
  }

  function lastN(k) {
    const out = [];
    for (let i = data.t.length - 1; i >= 0 && out.length < k; i--) out.push({ t: data.t[i], v: data.avg[i] });
    return out;
  }

  // --- Diagram ------------------------------------------------------------
  const pad = { top: 12, right: 16, bottom: 28, left: 52 };
  let cssW = 0, cssH = 0;
  let colors = {};

  function readColors() {
    const s = getComputedStyle(document.documentElement);
    const v = (n) => s.getPropertyValue(n).trim();
    colors = {
      ink2: v('--ink-2'), grid: v('--grid'), axis: v('--axis'),
      series: v('--series'), limit: v('--limit'), surface: v('--surface'),
    };
  }

  function plotWidth() { return Math.max(10, (cssW || wrap.clientWidth) - pad.left - pad.right); }

  function resize() {
    const dpr = window.devicePixelRatio || 1;
    cssW = wrap.clientWidth;
    cssH = wrap.clientHeight;
    canvas.width = Math.round(cssW * dpr);
    canvas.height = Math.round(cssH * dpr);
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    queueDraw();
  }

  function queueDraw() {
    if (drawQueued) return;
    drawQueued = true;
    requestAnimationFrame(() => { drawQueued = false; draw(); });
  }

  const X_STEPS = [10, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600].map((s) => s * 1000);

  function draw() {
    const w = plotWidth();
    const h = Math.max(10, cssH - pad.top - pad.bottom);
    const t1 = now();
    const t0 = t1 - range * 1000;
    const xOf = (t) => pad.left + ((t - t0) / (t1 - t0)) * w;
    const yOf = (v) => pad.top + ((Y_MAX - v) / (Y_MAX - Y_MIN)) * h;

    ctx.clearRect(0, 0, cssW, cssH);
    ctx.font = '12px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';

    // Horisontella stödlinjer + y-axel
    const yStep = h < 260 ? 0.2 : 0.1;
    ctx.lineWidth = 1;
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';
    for (let v = Y_MIN; v <= Y_MAX + 1e-9; v += yStep) {
      const y = Math.round(yOf(v)) + 0.5;
      ctx.strokeStyle = Math.abs(v - 50) < 1e-6 ? colors.axis : colors.grid;
      ctx.beginPath(); ctx.moveTo(pad.left, y); ctx.lineTo(pad.left + w, y); ctx.stroke();
      ctx.fillStyle = colors.ink2;
      ctx.fillText(nf1.format(v), pad.left - 8, y);
    }

    // Tidsaxel
    const minLabelPx = 72;
    const step = X_STEPS.find((s) => (s / (t1 - t0)) * w >= minLabelPx) || 21600000;
    const tz = new Date().getTimezoneOffset() * 60000;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    for (let t = Math.ceil((t0 - tz) / step) * step + tz; t <= t1; t += step) {
      const x = Math.round(xOf(t)) + 0.5;
      ctx.strokeStyle = colors.grid;
      ctx.beginPath(); ctx.moveTo(x, pad.top); ctx.lineTo(x, pad.top + h); ctx.stroke();
      const label = fmtTime(t, step < 60000);
      const half = ctx.measureText(label).width / 2;
      if (x + half <= cssW - 2 && x - half >= 2) {
        ctx.fillStyle = colors.ink2;
        ctx.fillText(label, x, pad.top + h + 8);
      }
    }
    ctx.strokeStyle = colors.axis;
    ctx.beginPath(); ctx.moveTo(pad.left, pad.top + h + 0.5); ctx.lineTo(pad.left + w, pad.top + h + 0.5); ctx.stroke();

    // Röda gränslinjer
    ctx.strokeStyle = colors.limit;
    ctx.lineWidth = 1.5;
    for (const v of [LIMIT_LOW, LIMIT_HIGH]) {
      const y = Math.round(yOf(v));
      ctx.beginPath(); ctx.moveTo(pad.left, y); ctx.lineTo(pad.left + w, y); ctx.stroke();
    }

    const n = data.t.length;
    $('empty').hidden = n > 0;
    $('band-key').hidden = !bucketed;

    if (n) {
      ctx.save();
      ctx.beginPath();
      ctx.rect(pad.left, pad.top, w, h);
      ctx.clip();

      // Slå ihop punkter per pixelkolumn så att diagrammet är snabbt även med
      // tiotusentals punkter, men behåll min/max så att toppar syns.
      const cols = [];
      let cur = null;
      for (let i = 0; i < n; i++) {
        const x = xOf(data.t[i]);
        const c = Math.floor(x);
        if (!cur || cur.c !== c) {
          cur = { c, x, t: data.t[i], lo: data.lo[i], hi: data.hi[i], sum: data.avg[i], k: 1 };
          cols.push(cur);
        } else {
          cur.lo = Math.min(cur.lo, data.lo[i]);
          cur.hi = Math.max(cur.hi, data.hi[i]);
          cur.sum += data.avg[i];
          cur.k++;
          cur.x = x; cur.t = data.t[i];
        }
      }

      // Luckor (t.ex. avbrott i MQTT) ritas inte som en rak linje
      const spacing = n > 1 ? (data.t[n - 1] - data.t[0]) / (n - 1) : 1000;
      const gap = Math.max(15000, spacing * 5);

      // Min–max-band
      ctx.strokeStyle = colors.series;
      ctx.globalAlpha = 0.22;
      ctx.lineWidth = 1;
      ctx.beginPath();
      for (const col of cols) {
        if (col.hi - col.lo > 0.0005) {
          const x = col.c + 0.5;
          ctx.moveTo(x, yOf(col.hi) - 0.5);
          ctx.lineTo(x, yOf(col.lo) + 0.5);
        }
      }
      ctx.stroke();
      ctx.globalAlpha = 1;

      // Linjen
      ctx.lineWidth = 2;
      ctx.lineJoin = 'round';
      ctx.lineCap = 'round';
      ctx.beginPath();
      let prevT = null;
      for (const col of cols) {
        const y = yOf(col.sum / col.k);
        if (prevT === null || col.t - prevT > gap) ctx.moveTo(col.x, y);
        else ctx.lineTo(col.x, y);
        prevT = col.t;
      }
      ctx.stroke();

      // Ändpunkt
      const last = cols[cols.length - 1];
      if (now() - data.t[n - 1] < gap) {
        dot(last.x, yOf(data.avg[n - 1]));
      }
      ctx.restore();
    }

    drawHover(xOf, yOf, w, h);
  }

  function dot(x, y) {
    ctx.beginPath();
    ctx.arc(x, y, 6, 0, Math.PI * 2);
    ctx.fillStyle = colors.surface;
    ctx.fill();
    ctx.beginPath();
    ctx.arc(x, y, 4, 0, Math.PI * 2);
    ctx.fillStyle = colors.series;
    ctx.fill();
  }

  function drawHover(xOf, yOf, w, h) {
    const n = data.t.length;
    if (!hover || !n || hover.x < pad.left || hover.x > pad.left + w) {
      tooltip.hidden = true;
      return;
    }
    // Närmaste punkt via binärsökning på tid
    const t1 = now();
    const tAt = t1 - range * 1000 + ((hover.x - pad.left) / w) * range * 1000;
    let lo = 0, hi = n - 1;
    while (lo < hi) {
      const mid = (lo + hi) >> 1;
      if (data.t[mid] < tAt) lo = mid + 1; else hi = mid;
    }
    if (lo > 0 && Math.abs(data.t[lo - 1] - tAt) < Math.abs(data.t[lo] - tAt)) lo--;
    const i = lo;
    const x = xOf(data.t[i]);
    if (Math.abs(x - hover.x) > 40) { tooltip.hidden = true; return; }
    const y = yOf(Math.max(Y_MIN, Math.min(Y_MAX, data.avg[i])));

    ctx.strokeStyle = colors.axis;
    ctx.lineWidth = 1;
    ctx.beginPath(); ctx.moveTo(Math.round(x) + 0.5, pad.top); ctx.lineTo(Math.round(x) + 0.5, pad.top + h); ctx.stroke();
    dot(x, y);

    const span = data.hi[i] - data.lo[i] > 0.0005
      ? `<div class="tt-time">min ${nf3.format(data.lo[i])} · max ${nf3.format(data.hi[i])}</div>` : '';
    tooltip.innerHTML = `<div class="tt-time">${fmtTime(data.t[i], true)}</div>` +
      `<div class="tt-value">${nf3.format(data.avg[i])} Hz${data.hi[i] - data.lo[i] > 0.0005 ? ' (medel)' : ''}</div>${span}`;
    tooltip.hidden = false;
    const tw = tooltip.offsetWidth;
    const left = x + 14 + tw > cssW ? x - 14 - tw : x + 14;
    tooltip.style.left = `${Math.max(0, left)}px`;
    tooltip.style.top = `${Math.max(0, Math.min(cssH - tooltip.offsetHeight, y - tooltip.offsetHeight / 2))}px`;
  }

  // --- Interaktion --------------------------------------------------------
  function setRange(r) {
    range = r;
    try { localStorage.setItem(STORAGE_KEY, String(r)); } catch (_) { /* ignorera */ }
    document.querySelectorAll('.ranges button').forEach((b) => {
      b.setAttribute('aria-pressed', String(Number(b.dataset.range) === r));
    });
    data = { t: [], avg: [], lo: [], hi: [] };
    queueDraw();
    load();
  }

  document.querySelectorAll('.ranges button').forEach((b) => {
    b.addEventListener('click', () => setRange(Number(b.dataset.range)));
  });

  canvas.addEventListener('pointermove', (e) => {
    const r = canvas.getBoundingClientRect();
    hover = { x: e.clientX - r.left };
    queueDraw();
  });
  canvas.addEventListener('pointerleave', () => { hover = null; queueDraw(); });

  new ResizeObserver(resize).observe(wrap);
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { readColors(); queueDraw(); });

  // Låt diagrammet glida fram även när inga nya värden kommer
  setInterval(() => { prune(); updateAge(); queueDraw(); }, 1000);
  // Hämta om regelbundet så att långa perioder hålls komprimerade
  setInterval(load, 60000);

  readColors();
  resize();
  setRange(range);
  connectStream();
})();
