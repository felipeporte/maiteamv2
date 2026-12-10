'use strict';

// ------------------------------------------------------------------ utilidades
const $app = document.getElementById('app');
const S = { usuario: null, csrf: '', evento: null, tab: null, timers: [] };
const ROLES = { admin: 'Administración', validador: 'Puerta', cajero: 'Casino' };
const JSQR_URL = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js';

const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const clp = n => '$' + Math.round(Number(n) || 0).toLocaleString('es-CL');
const hora = s => s ? new Date(s.replace(' ', 'T')).toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' }) : '';
const fecha = s => s ? new Date(s.replace(' ', 'T')).toLocaleString('es-CL', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
const h = (html) => { const t = document.createElement('template'); t.innerHTML = html.trim(); return t.content.firstElementChild; };

let toastTimer;
function toast(msg, bad = false) {
  const t = document.getElementById('toast');
  t.textContent = msg; t.className = 'toast' + (bad ? ' bad' : ''); t.hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => { t.hidden = true; }, 2800);
}

async function api(action, { body, query } = {}) {
  const qs = new URLSearchParams({ action, ...(query || {}) });
  const opts = { credentials: 'same-origin', headers: {} };
  if (body !== undefined) {
    opts.method = 'POST';
    opts.headers['Content-Type'] = 'application/json';
    opts.headers['X-CSRF'] = S.csrf;
    opts.body = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch('api.php?' + qs, opts);
  } catch {
    throw Object.assign(new Error('Sin conexión. Revisa la señal e intenta de nuevo.'), { offline: true });
  }
  const data = await res.json().catch(() => ({ ok: false, error: 'Respuesta inválida del servidor.' }));
  if (res.status === 401 && action !== 'login') {
    S.usuario = null; renderLogin(data.error);
    throw new Error(data.error || 'Sesión terminada');
  }
  if (!data.ok) throw Object.assign(new Error(data.error || 'Error'), { data, status: res.status });
  return data;
}

function modal(html, onMount) {
  const bg = h(`<div class="modal-bg"><div class="modal">${html}</div></div>`);
  const close = () => bg.remove();
  bg.addEventListener('click', e => { if (e.target === bg || e.target.closest('[data-close]')) close(); });
  document.body.appendChild(bg);
  onMount?.(bg.querySelector('.modal'), close);
  return close;
}

function clearTimers() { S.timers.forEach(clearInterval); S.timers = []; stopScanner(); }

// ------------------------------------------------------------------ login
function renderLogin(error = '') {
  clearTimers();
  let pin = '';
  $app.innerHTML = `
    <div class="login">
      <img src="icon-192.png" alt="">
      <h1>Gestión de la gala</h1>
      <small>Ingresa tu PIN de 6 dígitos</small>
      <div class="dots">${'<span></span>'.repeat(6)}</div>
      <p class="login-error">${esc(error)}</p>
      <div class="pad">
        ${[1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => `<button data-n="${n}">${n}</button>`).join('')}
        <button class="ghost" data-clear>Borrar</button><button data-n="0">0</button><button class="ghost" data-back>⌫</button>
      </div>
    </div>`;
  const dots = $app.querySelector('.dots'), err = $app.querySelector('.login-error');
  const paint = () => dots.querySelectorAll('span').forEach((d, i) => d.classList.toggle('on', i < pin.length));
  const submit = async () => {
    try {
      const data = await api('login', { body: { pin } });
      Object.assign(S, { usuario: data.usuario, csrf: data.csrf, evento: data.evento });
      renderShell();
    } catch (e) {
      pin = ''; paint(); err.textContent = e.message;
      dots.classList.remove('shake'); void dots.offsetWidth; dots.classList.add('shake');
      navigator.vibrate?.(200);
    }
  };
  const press = n => {
    if (pin.length >= 6) return;
    pin += n; err.textContent = ''; paint();
    if (pin.length === 6) submit();
  };
  $app.querySelector('.pad').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    if (b.dataset.n !== undefined) press(b.dataset.n);
    else if ('clear' in b.dataset) { pin = ''; paint(); }
    else if ('back' in b.dataset) { pin = pin.slice(0, -1); paint(); }
  });
  document.onkeydown = e => {
    if (S.usuario) return;
    if (/^\d$/.test(e.key)) press(e.key);
    else if (e.key === 'Backspace') { pin = pin.slice(0, -1); paint(); }
  };
}

// ------------------------------------------------------------------ estructura
function tabsFor(rol) {
  const all = {
    resumen: { ico: '📊', label: 'Resumen', render: renderResumen },
    puerta: { ico: '🎟️', label: 'Puerta', render: renderPuerta },
    casino: { ico: '🧁', label: 'Casino', render: renderCasino },
    ventas: { ico: '🧾', label: 'Mis ventas', render: renderMisVentas },
    ordenes: { ico: '📇', label: 'Órdenes', render: renderOrdenes },
    ajustes: { ico: '⚙️', label: 'Ajustes', render: renderAjustes },
  };
  const keys = { admin: ['resumen', 'puerta', 'casino', 'ordenes', 'ajustes'], validador: ['puerta'], cajero: ['casino', 'ventas'] }[rol] || [];
  return keys.map(k => ({ key: k, ...all[k] }));
}

function renderShell() {
  const tabs = tabsFor(S.usuario.rol);
  $app.innerHTML = `
    <header class="top">
      <img src="icon-192.png" alt="">
      <div class="who"><strong>${esc(S.evento?.nombre || 'Gala')}</strong><small>${esc(S.usuario.nombre)} · ${esc(ROLES[S.usuario.rol])}</small></div>
      <button class="btn small" data-logout>Salir</button>
    </header>
    <main class="main" id="view"></main>
    ${tabs.length > 1 ? `<nav class="tabs">${tabs.map(t => `<button data-tab="${t.key}"><span class="ico">${t.ico}</span>${t.label}</button>`).join('')}</nav>` : ''}`;
  $app.querySelector('[data-logout]').onclick = async () => {
    if (!confirm('¿Cerrar sesión en este dispositivo?')) return;
    try { await api('logout', { body: {} }); } catch { /* igual salimos */ }
    S.usuario = null; renderLogin();
  };
  $app.querySelector('.tabs')?.addEventListener('click', e => {
    const b = e.target.closest('[data-tab]'); if (b) go(b.dataset.tab);
  });
  const saved = sessionStorage.getItem('gala-tab');
  go(tabs.some(t => t.key === saved) ? saved : tabs[0].key);
}

function go(key) {
  clearTimers();
  S.tab = key;
  sessionStorage.setItem('gala-tab', key);
  document.querySelectorAll('.tabs button').forEach(b => b.classList.toggle('on', b.dataset.tab === key));
  const tab = tabsFor(S.usuario.rol).find(t => t.key === key);
  // Contenedor nuevo en cada pestaña para no arrastrar listeners de la anterior.
  const old = document.getElementById('view');
  const view = old.cloneNode(false);
  old.replaceWith(view);
  window.scrollTo(0, 0);
  if (!S.evento) { view.innerHTML = '<div class="empty">No hay una gala activa.</div>'; return; }
  tab.render(view);
}

// ------------------------------------------------------------------ puerta
let scanner = null;

function stopScanner(olvidar = true) {
  if (olvidar) S.camActiva = false;
  if (!scanner) return;
  scanner.stopped = true;
  scanner.stream?.getTracks().forEach(t => t.stop());
  scanner = null;
}

function loadScript(src) {
  return new Promise((ok, fail) => {
    if ([...document.scripts].some(s => s.src === src)) return ok();
    const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = fail; document.head.appendChild(s);
  });
}

async function startScanner(box, onCode) {
  stopScanner();
  const video = box.querySelector('video');
  const state = { stopped: false, paused: false, last: '', lastAt: 0 };
  scanner = state;
  if (!navigator.mediaDevices?.getUserMedia) {
    toast('Este navegador no permite usar la cámara aquí. Usa el código manual.', true);
    scanner = null;
    return false;
  }
  try {
    state.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
  } catch {
    toast('No se pudo usar la cámara. Revisa los permisos del navegador.', true);
    if (scanner === state) scanner = null;
    return false;
  }
  if (state.stopped) { state.stream.getTracks().forEach(t => t.stop()); return false; }
  video.muted = true;
  video.setAttribute('muted', '');
  video.setAttribute('playsinline', '');
  video.srcObject = state.stream;
  try { await video.play(); } catch { /* algunos navegadores reproducen solos al tener srcObject */ }
  S.camActiva = true;

  let detect;
  if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats?.() || []).includes('qr_code')) {
    const det = new BarcodeDetector({ formats: ['qr_code'] });
    detect = async () => (await det.detect(video))[0]?.rawValue;
  } else {
    try { await loadScript(JSQR_URL); } catch { stopScanner(); toast('No se pudo cargar el lector QR. Usa el código manual.', true); return false; }
    const canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', { willReadFrequently: true });
    detect = async () => {
      const w = video.videoWidth, hh = video.videoHeight; if (!w) return null;
      const scale = Math.min(1, 640 / Math.max(w, hh));
      canvas.width = w * scale; canvas.height = hh * scale;
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      const img = ctx.getImageData(0, 0, canvas.width, canvas.height);
      return window.jsQR(img.data, img.width, img.height, { inversionAttempts: 'dontInvert' })?.data;
    };
  }

  const loop = async () => {
    if (state.stopped) return;
    if (!state.paused && video.readyState >= 2) {
      try {
        const code = await detect();
        const now = Date.now();
        if (code && !(code === state.last && now - state.lastAt < 4000)) {
          state.last = code; state.lastAt = now; state.paused = true;
          await onCode(code);
          state.paused = false;
        }
      } catch { /* cuadro ilegible: seguir */ }
    }
    setTimeout(loop, 180);
  };
  loop();
  return true;
}

function showResult(r) {
  const icons = { valida: '✓', usada: '!', anulada: '✕', no_existe: '✕', error: '✕' };
  const titles = { valida: 'Bienvenidos', usada: 'Ya ingresó', anulada: 'Entrada anulada', no_existe: 'No válida', error: 'Error' };
  navigator.vibrate?.(r.resultado === 'valida' ? 120 : [200, 100, 200]);
  return new Promise(resolve => {
    const el = h(`<div class="result ${esc(r.resultado)}">
      <div class="big">${icons[r.resultado] || '?'}</div>
      <h2>${titles[r.resultado] || ''}</h2>
      ${r.nombre ? `<p><strong>${esc(r.nombre)}</strong></p>` : ''}
      <p>${esc(r.mensaje || '')}</p>
      <small style="color:#fff;opacity:.8">${esc(r.codigo || '')} · toca para continuar</small>
    </div>`);
    const done = () => { el.remove(); resolve(); };
    el.onclick = done;
    document.body.appendChild(el);
    setTimeout(done, r.resultado === 'valida' ? 1600 : 3500);
  });
}

function renderPuerta(view) {
  view.innerHTML = `
    <div class="card counter"><div><small>Ingresadas</small><br><strong data-in>–</strong></div><div style="text-align:right"><small>Entradas emitidas</small><br><strong data-em>–</strong></div></div>
    <button class="btn gold block" data-vender style="margin-bottom:14px">🎟️ Vender entradas</button>
    <div class="scanner"><video muted></video><div class="frame" hidden></div><div class="start"><button class="btn gold big" data-cam>📷 Activar cámara</button></div></div>
    <div class="card stack">
      <form class="row" data-manual><input class="field grow" name="codigo" placeholder="Código (ej. MT7K3P9QAZ)" autocapitalize="characters" autocomplete="off"><button class="btn gold">Validar</button></form>
      <input class="field" data-buscar placeholder="Buscar por nombre o correo">
      <div data-res></div>
    </div>
    <div class="card" data-ventas></div>`;
  const setResumen = r => { if (!r) return; view.querySelector('[data-in]').textContent = r.ingresadas; view.querySelector('[data-em]').textContent = r.emitidas; };
  const validar = async codigo => {
    try {
      const r = await api('validar', { body: { codigo } });
      setResumen(r.resumen);
      await showResult(r);
    } catch (e) {
      await showResult({ resultado: 'error', mensaje: e.message, codigo });
    }
  };
  api('resumen_puerta').then(r => setResumen(r.resumen)).catch(() => {});
  S.timers.push(setInterval(() => api('resumen_puerta').then(r => setResumen(r.resumen)).catch(() => {}), 20000));

  let precio = 0;
  const ventasBox = view.querySelector('[data-ventas]');
  const cargarVentas = async () => {
    try {
      const d = await api('mis_ventas_puerta');
      precio = d.precio;
      const t = d.totales;
      const reciente = o => Date.now() - new Date(String(o.paid_at).replace(' ', 'T')).getTime() < 15 * 60 * 1000;
      ventasBox.innerHTML = `<h2>${S.usuario.rol === 'admin' ? 'Ventas en puerta' : 'Mis ventas en puerta'}</h2>
        <div class="stats" style="margin-bottom:8px">
          <div class="stat"><small>Efectivo (${t.efectivo.entradas} entradas)</small><strong>${clp(t.efectivo.total)}</strong></div>
          <div class="stat"><small>Tarjeta (${t.tarjeta.entradas} entradas)</small><strong>${clp(t.tarjeta.total)}</strong></div>
        </div>
        ${d.items.length ? d.items.slice(0, 30).map(o => `<div class="list-item row">
          <div class="grow"><strong>#${o.id} · ${o.cantidad} entrada${o.cantidad == 1 ? '' : 's'} · ${clp(o.monto)}</strong> <span class="tag">${o.metodo_pago}</span>${o.estado !== 'paid' ? ' <span class="tag bad">anulada</span>' : ''}<br>
            <small>${hora(o.paid_at)}${o.nombre !== 'Venta en puerta' ? ' · ' + esc(o.nombre) : ''}${S.usuario.rol === 'admin' && o.vendedor ? ' · ' + esc(o.vendedor) : ''}</small></div>
          ${o.estado === 'paid' && (reciente(o) || S.usuario.rol === 'admin') ? `<button class="btn small red" data-anular-venta="${o.id}">Anular</button>` : ''}
        </div>`).join('') : '<div class="empty">Aún no hay ventas en la puerta</div>'}`;
    } catch (e) { ventasBox.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  ventasBox.onclick = async e => {
    const b = e.target.closest('[data-anular-venta]'); if (!b) return;
    if (!confirm('¿Anular esta venta? Sus entradas quedarán anuladas y debes devolver el dinero.')) return;
    try { const r = await api('anular_venta_puerta', { body: { id: Number(b.dataset.anularVenta) } }); setResumen(r.resumen); toast('Venta anulada'); cargarVentas(); }
    catch (err) { toast(err.message, true); }
  };
  cargarVentas();

  view.querySelector('[data-vender]').onclick = () => {
    if (precio <= 0) { toast('Falta definir el precio de la entrada en Ajustes.', true); return; }
    let n = 1;
    modal(`<h2>Venta en puerta</h2>
      <p class="muted" style="margin-top:0">Entrada general · ${clp(precio)} c/u. Al confirmar el pago, las entradas quedan ingresadas: no hay que escanear.</p>
      <div class="cart-line"><div class="grow"><strong>Entradas</strong></div><button type="button" data-menos>−</button><strong data-n style="min-width:32px;text-align:center;font-size:1.3rem">1</strong><button type="button" data-mas>+</button></div>
      <label class="field" style="margin-top:12px">Nombre (opcional) <input data-nombre maxlength="120" placeholder="Venta en puerta"></label>
      <div class="total-bar"><span>Total</span><strong data-total>${clp(precio)}</strong></div>
      <div class="grid2"><button class="btn green big" data-metodo="efectivo">💵 Efectivo</button><button class="btn gold big" data-metodo="tarjeta">💳 Tarjeta</button></div>
      <button class="btn block" data-close style="margin-top:10px">Cancelar</button>`, (m, close) => {
      const pintar = () => { m.querySelector('[data-n]').textContent = n; m.querySelector('[data-total]').textContent = clp(n * precio); };
      m.querySelector('[data-menos]').onclick = () => { n = Math.max(1, n - 1); pintar(); };
      m.querySelector('[data-mas]').onclick = () => { n = Math.min(50, n + 1); pintar(); };
      m.querySelectorAll('[data-metodo]').forEach(b => b.onclick = () => {
        const metodo = b.dataset.metodo, cantidad = n, nombre = m.querySelector('[data-nombre]').value.trim();
        close();
        const enviar = async (recibido, sobreCupo = false) => {
          try {
            const r = await api('venta_puerta', { body: { cantidad, metodo, recibido, nombre, sobre_cupo: sobreCupo } });
            setResumen(r.resumen); cargarVentas();
            showResult({ resultado: 'valida', nombre: nombre || null, codigo: 'Venta #' + r.venta.id,
              mensaje: `${cantidad} entrada${cantidad === 1 ? '' : 's'} · ${clp(r.venta.monto)} · ingreso registrado${r.venta.vuelto ? ' · vuelto ' + clp(r.venta.vuelto) : ''}` });
          } catch (err) {
            if (err.data?.confirmar_sobre_cupo) {
              if (confirm(err.message + ' ¿Vender igual?')) return enviar(recibido, true);
              throw new Error('');
            }
            throw err;
          }
        };
        cobrar(metodo, cantidad * precio, enviar);
      });
    });
  };

  const box = view.querySelector('.scanner');
  const encender = async () => {
    const btn = box.querySelector('[data-cam]');
    btn.disabled = true; btn.textContent = 'Abriendo cámara…';
    const ok = await startScanner(box, validar);
    box.querySelector('.start').hidden = ok;
    box.querySelector('.frame').hidden = !ok;
    btn.disabled = false; btn.textContent = '📷 Activar cámara';
  };
  box.querySelector('[data-cam]').onclick = encender;
  S.reanudarCamara = () => { if (S.camActiva && document.body.contains(box)) encender(); };
  if (S.camActiva) encender();
  view.querySelector('[data-manual]').onsubmit = async e => {
    e.preventDefault();
    const input = e.target.codigo; const c = input.value.trim();
    if (!c) return;
    input.blur(); await validar(c); input.value = '';
  };
  let t;
  const res = view.querySelector('[data-res]');
  view.querySelector('[data-buscar]').oninput = e => {
    clearTimeout(t);
    const q = e.target.value.trim();
    if (q.length < 2) { res.innerHTML = ''; return; }
    t = setTimeout(async () => {
      try {
        const { items } = await api('buscar_entradas', { query: { q } });
        res.innerHTML = items.length ? items.map(i => `
          <div class="list-item row">
            <div class="grow"><strong>${esc(i.nombre)}</strong><br><small>${esc(i.codigo)} · entrada ${i.numero} de ${i.cantidad}</small></div>
            ${i.estado === 'valida' ? `<button class="btn small green" data-codigo="${esc(i.codigo)}">Ingresar</button>`
              : `<span class="tag ${i.estado === 'usada' ? 'warn' : 'bad'}">${i.estado === 'usada' ? 'Ingresó ' + hora(i.usada_at) : 'Anulada'}</span>`}
          </div>`).join('') : '<div class="empty">Sin resultados</div>';
      } catch (err) { res.innerHTML = `<div class="empty">${esc(err.message)}</div>`; }
    }, 300);
  };
  res.onclick = async e => {
    const b = e.target.closest('[data-codigo]'); if (!b) return;
    await validar(b.dataset.codigo);
    view.querySelector('[data-buscar]').dispatchEvent(new Event('input'));
  };
}

// ------------------------------------------------------------------ casino
const cart = new Map();

function renderCasino(view) {
  view.innerHTML = `<div class="products" data-prod><div class="empty">Cargando productos…</div></div>
    <div class="card"><h2>Venta actual</h2><div data-cart></div>
      <div class="total-bar"><span>Total</span><strong data-total>$0</strong></div>
      <div class="grid2"><button class="btn green big" data-pay="efectivo">💵 Efectivo</button><button class="btn gold big" data-pay="tarjeta">💳 Tarjeta</button></div>
    </div>`;
  let productos = [];
  const total = () => [...cart.values()].reduce((s, l) => s + l.precio * l.cantidad, 0);
  const paint = () => {
    view.querySelector('[data-prod]').innerHTML = productos.length ? productos.map(p => {
      const n = cart.get(p.id)?.cantidad;
      return `<button class="product" data-add="${p.id}">${n ? `<span class="badge">${n}</span>` : ''}<strong>${esc(p.nombre)}</strong><span>${clp(p.precio)}</span></button>`;
    }).join('') : `<div class="empty">No hay productos activos.${S.usuario.rol === 'admin' ? ' Agrégalos en Ajustes.' : ''}</div>`;
    view.querySelector('[data-cart]').innerHTML = cart.size ? [...cart.values()].map(l => `
      <div class="cart-line"><div class="grow"><strong>${esc(l.nombre)}</strong><br><small>${clp(l.precio)} c/u</small></div>
        <button data-dec="${l.id}">−</button><strong style="min-width:24px;text-align:center">${l.cantidad}</strong><button data-inc="${l.id}">+</button></div>`).join('')
      : '<div class="empty">Toca los productos para agregarlos</div>';
    view.querySelector('[data-total]').textContent = clp(total());
    view.querySelectorAll('[data-pay]').forEach(b => { b.disabled = !cart.size; });
  };
  const load = async () => {
    try {
      productos = (await api('productos')).items.map(p => ({ ...p, id: Number(p.id), precio: Number(p.precio) }));
      // Quitar del carro lo que ya no existe o cambió de precio.
      for (const [id, l] of cart) { const p = productos.find(x => x.id === id); if (!p) cart.delete(id); else l.precio = p.precio; }
      paint();
    } catch (e) { view.querySelector('[data-prod]').innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  view.addEventListener('click', e => {
    const add = e.target.closest('[data-add]'), inc = e.target.closest('[data-inc]'), dec = e.target.closest('[data-dec]'), pay = e.target.closest('[data-pay]');
    if (add || inc) {
      const id = Number((add || inc).dataset.add || (add || inc).dataset.inc);
      const p = productos.find(x => x.id === id); if (!p) return;
      const l = cart.get(id) || { id, nombre: p.nombre, precio: p.precio, cantidad: 0 };
      l.cantidad++; cart.set(id, l); paint();
    } else if (dec) {
      const id = Number(dec.dataset.dec), l = cart.get(id); if (!l) return;
      if (--l.cantidad <= 0) cart.delete(id); paint();
    } else if (pay) {
      const metodo = pay.dataset.pay;
      const items = [...cart.values()].map(l => ({ id: l.id, cantidad: l.cantidad }));
      cobrar(metodo, total(), async recibido => {
        const r = await api('venta', { body: { metodo, items, recibido } });
        cart.clear(); paint();
        toast(`Venta #${r.venta.id} registrada${r.venta.vuelto ? ' · vuelto ' + clp(r.venta.vuelto) : ''}`);
      });
    }
  });
  load();
}

// enviar(recibido) registra el cobro; si lanza un error, el modal sigue abierto.
function cobrar(metodo, total, enviar) {
  const efectivo = metodo === 'efectivo';
  const sugeridos = [...new Set([total, Math.ceil(total / 1000) * 1000, Math.ceil(total / 5000) * 5000, Math.ceil(total / 10000) * 10000, 20000].filter(v => v >= total))].slice(0, 6);
  modal(efectivo ? `
      <h2>Cobro en efectivo · ${clp(total)}</h2>
      <label class="field">Recibido <input type="number" inputmode="numeric" min="${total}" step="1" data-recibido placeholder="${total}"></label>
      <div class="quick" style="margin:10px 0">${sugeridos.map(v => `<button class="btn" data-q="${v}">${clp(v)}</button>`).join('')}</div>
      <div class="change"><small>Vuelto</small><strong data-vuelto>$0</strong></div>
      <div class="grid2" style="margin-top:14px"><button class="btn" data-close>Cancelar</button><button class="btn green" data-ok>Confirmar venta</button></div>`
    : `
      <h2>Cobro con tarjeta · ${clp(total)}</h2>
      <ol class="muted" style="padding-left:20px;line-height:1.7">
        <li>Abre la app <strong style="color:var(--text)">SumUp</strong> y cobra <strong style="color:var(--gold)">${clp(total)}</strong>.</li>
        <li>Espera el mensaje de pago aprobado.</li>
        <li>Recién entonces confirma aquí.</li>
      </ol>
      <div class="grid2" style="margin-top:14px"><button class="btn" data-close>Cancelar</button><button class="btn gold" data-ok>Pago aprobado</button></div>`,
  (m, close) => {
    const rec = m.querySelector('[data-recibido]'), vuelto = m.querySelector('[data-vuelto]');
    const upd = () => { if (vuelto) vuelto.textContent = clp(Math.max(0, (Number(rec.value) || total) - total)); };
    rec?.addEventListener('input', upd);
    m.querySelectorAll('[data-q]').forEach(b => b.onclick = () => { rec.value = b.dataset.q; upd(); });
    m.querySelector('[data-ok]').onclick = async e => {
      const recibido = efectivo && rec.value !== '' ? Number(rec.value) : null;
      if (recibido !== null && recibido < total) { toast('El monto recibido es menor que el total.', true); return; }
      e.target.disabled = true;
      try {
        await enviar(recibido);
        close();
      } catch (err) { e.target.disabled = false; if (err.message) toast(err.message, true); }
    };
  });
}

function renderMisVentas(view) {
  view.innerHTML = '<div class="empty">Cargando…</div>';
  const load = async () => {
    try {
      const { items, totales } = await api('mis_ventas');
      const t = m => totales.find(x => x.metodo === m) || { n: 0, total: 0 };
      view.innerHTML = `
        <div class="stats">
          <div class="stat"><small>Efectivo (${t('efectivo').n})</small><strong>${clp(t('efectivo').total)}</strong></div>
          <div class="stat"><small>Tarjeta (${t('tarjeta').n})</small><strong>${clp(t('tarjeta').total)}</strong></div>
        </div>
        <div class="card">${items.length ? items.map(v => {
          const reciente = Date.now() - new Date(v.created_at.replace(' ', 'T')).getTime() < 15 * 60 * 1000;
          return `<div class="list-item row">
            <div class="grow"><strong>#${v.id} · ${clp(v.total)}</strong> <span class="tag">${v.metodo}</span>${Number(v.anulada) ? ' <span class="tag bad">anulada</span>' : ''}<br><small>${hora(v.created_at)} · ${esc(v.detalle)}</small></div>
            ${!Number(v.anulada) && (reciente || S.usuario.rol === 'admin') ? `<button class="btn small red" data-anular="${v.id}">Anular</button>` : ''}
          </div>`;
        }).join('') : '<div class="empty">Aún no registras ventas</div>'}</div>`;
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  view.onclick = async e => {
    const b = e.target.closest('[data-anular]'); if (!b) return;
    if (!confirm(`¿Anular la venta #${b.dataset.anular}? Si fue con tarjeta, también anúlala en SumUp.`)) return;
    try { await api('anular_venta', { body: { id: Number(b.dataset.anular) } }); toast('Venta anulada'); load(); } catch (err) { toast(err.message, true); }
  };
  load();
}

// ------------------------------------------------------------------ admin: resumen
function renderResumen(view) {
  const load = async () => {
    try {
      const d = await api('dashboard');
      const ent = o => d.entradas.find(x => x.origen === o) || { entradas: 0, monto: 0, ordenes: 0 };
      const cas = m => d.casino.find(x => x.metodo === m) || { n: 0, total: 0 };
      const pp = m => (d.puerta_pago || []).find(x => x.metodo === m) || { n: 0, total: 0 };
      const casTotal = Number(cas('efectivo').total) + Number(cas('tarjeta').total);
      view.innerHTML = `
        <div class="stats">
          <div class="stat"><small>Entradas vendidas</small><strong>${ent('online').entradas}</strong><small>online · ${ent('online').ordenes} compras · ${clp(ent('online').monto)}</small></div>
          <div class="stat"><small>Cortesías</small><strong>${ent('cortesia').entradas}</strong><small>${ent('cortesia').ordenes} órdenes</small></div>
          <div class="stat"><small>Vendidas en puerta</small><strong>${ent('puerta').entradas}</strong><small>${clp(ent('puerta').monto)} · efectivo ${clp(pp('efectivo').total)} · tarjeta ${clp(pp('tarjeta').total)}</small></div>
          <div class="stat"><small>Disponibles</small><strong>${d.disponibles}</strong><small>de ${d.evento.cupo} · venta ${Number(d.evento.venta_abierta) ? 'abierta' : 'cerrada'}</small></div>
          <div class="stat"><small>Ingresadas</small><strong>${d.puerta.ingresadas}</strong><small>de ${d.puerta.emitidas} emitidas</small></div>
          <div class="stat"><small>Casino efectivo</small><strong>${clp(cas('efectivo').total)}</strong><small>${cas('efectivo').n} ventas</small></div>
          <div class="stat"><small>Casino tarjeta</small><strong>${clp(cas('tarjeta').total)}</strong><small>${cas('tarjeta').n} ventas</small></div>
        </div>
        <div class="card"><h2>Casino por cajero · total ${clp(casTotal)}</h2>
          ${d.por_cajero.length ? `<table><tr><th>Cajero</th><th>Medio</th><th class="num">Ventas</th><th class="num">Total</th></tr>
          ${d.por_cajero.map(r => `<tr><td>${esc(r.nombre)}</td><td>${r.metodo}</td><td class="num">${r.n}</td><td class="num">${clp(r.total)}</td></tr>`).join('')}</table>` : '<div class="empty">Sin ventas</div>'}
        </div>
        <div class="card"><h2>Productos vendidos</h2>
          ${d.por_producto.length ? `<table><tr><th>Producto</th><th class="num">Cant.</th><th class="num">Total</th></tr>
          ${d.por_producto.map(r => `<tr><td>${esc(r.nombre)}</td><td class="num">${r.cantidad}</td><td class="num">${clp(r.total)}</td></tr>`).join('')}</table>` : '<div class="empty">Sin ventas</div>'}
        </div>
        <p class="muted" style="text-align:center"><small>Se actualiza cada 30 segundos · ${new Date().toLocaleTimeString('es-CL')}</small></p>`;
    } catch (e) { view.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  view.innerHTML = '<div class="empty">Cargando…</div>';
  load();
  S.timers.push(setInterval(load, 30000));
}

// ------------------------------------------------------------------ admin: órdenes
function renderOrdenes(view) {
  let estado = 'paid', q = '', urlBase = '';
  view.innerHTML = `
    <button class="btn gold block" data-cortesia style="margin-bottom:14px">＋ Emitir entradas de cortesía</button>
    <div class="segmented">${[['paid', 'Pagadas'], ['pending', 'Pendientes'], ['expired', 'Vencidas'], ['cancelled', 'Anuladas']].map(([k, l]) => `<button data-estado="${k}" class="${k === estado ? 'on' : ''}">${l}</button>`).join('')}</div>
    <input class="field" data-q placeholder="Buscar por nombre, correo o teléfono" style="margin-bottom:14px">
    <div class="card" data-list><div class="empty">Cargando…</div></div>`;
  const list = view.querySelector('[data-list]');
  const load = async () => {
    try {
      const d = await api('ordenes', { query: { estado, q } });
      urlBase = d.url_entradas;
      list.innerHTML = d.items.length ? d.items.map(o => `
        <div class="list-item">
          <div class="row"><div class="grow"><strong>${esc(o.nombre)}</strong> ${o.origen === 'cortesia' ? '<span class="tag warn">cortesía</span>' : ''}${o.origen === 'puerta' ? `<span class="tag">puerta · ${esc(o.metodo_pago || '')}</span>` : ''}<br>
            <small>${esc(o.email || '')}${o.telefono ? ' · ' + esc(o.telefono) : ''}</small><br>
            <small>${o.cantidad} entrada${o.cantidad == 1 ? '' : 's'} · ${clp(o.monto)} · ${fecha(o.paid_at || o.created_at)}${Number(o.usadas) ? ` · <span class="tag ok">${o.usadas} ingresó</span>` : ''}${o.email && o.estado === 'paid' ? (o.email_enviado_at ? ' · <span class="tag ok">correo enviado</span>' : ' · <span class="tag warn">correo pendiente</span>') : ''}</small></div></div>
          ${o.estado === 'paid' ? `<div class="row" style="margin-top:8px;flex-wrap:wrap">
            <button class="btn small" data-copy="${o.token}">Copiar enlace</button>
            ${o.email ? `<button class="btn small" data-mail="${o.id}">${o.email_enviado_at ? 'Reenviar correo' : 'Enviar correo'}</button>` : ''}
            ${o.telefono ? `<a class="btn small green" target="_blank" rel="noopener" href="${waLink(o, urlBase)}">WhatsApp</a>` : ''}
            <button class="btn small red" data-anular="${o.id}" data-online="${o.origen === 'online' ? 1 : 0}">Anular</button></div>` : ''}
        </div>`).join('') : '<div class="empty">Sin órdenes</div>';
    } catch (e) { list.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  view.querySelector('.segmented').onclick = e => {
    const b = e.target.closest('[data-estado]'); if (!b) return;
    estado = b.dataset.estado; view.querySelectorAll('[data-estado]').forEach(x => x.classList.toggle('on', x === b)); load();
  };
  let t; view.querySelector('[data-q]').oninput = e => { clearTimeout(t); q = e.target.value.trim(); t = setTimeout(load, 300); };
  list.onclick = async e => {
    const c = e.target.closest('[data-copy]'), a = e.target.closest('[data-anular]'), m = e.target.closest('[data-mail]');
    if (m) {
      m.disabled = true;
      try { await api('reenviar_correo', { body: { id: Number(m.dataset.mail) } }); toast('Correo enviado'); load(); } catch (err) { m.disabled = false; toast(err.message, true); }
    } else if (c) {
      const url = urlBase + c.dataset.copy;
      try { await navigator.clipboard.writeText(url); toast('Enlace copiado'); } catch { prompt('Copia el enlace:', url); }
    } else if (a) {
      const extra = a.dataset.online === '1' ? '\n\nEsto no devuelve el dinero: hazlo desde Mercado Pago si corresponde.' : '';
      if (!confirm('¿Anular la orden y sus entradas no usadas?' + extra)) return;
      try { const r = await api('anular_orden', { body: { id: Number(a.dataset.anular) } }); toast(r.aviso || 'Orden anulada'); load(); } catch (err) { toast(err.message, true); }
    }
  };
  view.querySelector('[data-cortesia]').onclick = () => modal(`
    <h2>Entradas de cortesía</h2>
    <form class="stack" data-f>
      <label class="field">Nombre <input name="nombre" required maxlength="120"></label>
      <div class="grid2"><label class="field">Teléfono <input name="telefono" type="tel" maxlength="40"></label><label class="field">Cantidad <input name="cantidad" type="number" min="1" max="50" value="1" required></label></div>
      <label class="field">Correo (opcional) <input name="email" type="email" maxlength="160"></label>
      <div class="grid2"><button type="button" class="btn" data-close>Cancelar</button><button class="btn gold">Emitir</button></div>
    </form>`, (m, close) => {
    const f = m.querySelector('[data-f]');
    const send = async sobreCupo => {
      const body = Object.fromEntries(new FormData(f)); body.cantidad = Number(body.cantidad); body.sobre_cupo = sobreCupo;
      try {
        const r = await api('cortesia', { body });
        close(); load();
        modal(`<h2>Entradas emitidas</h2>${r.correo_enviado ? `<p>✉️ Enviamos el enlace a ${esc(body.email)}.</p>` : ''}<p class="muted">Comparte este enlace con ${esc(body.nombre)}:</p>
          <input class="field" readonly value="${esc(r.url)}" onclick="this.select()">
          <div class="grid2" style="margin-top:14px"><button class="btn" data-close>Cerrar</button>
          ${body.telefono ? `<a class="btn green" target="_blank" rel="noopener" href="${waLink({ telefono: body.telefono, nombre: body.nombre }, '', r.url)}">WhatsApp</a>` : `<button class="btn gold" onclick="navigator.clipboard.writeText('${esc(r.url)}')">Copiar</button>`}</div>`);
      } catch (err) {
        if (err.data?.confirmar_sobre_cupo && confirm('Supera el cupo disponible. ¿Emitir igual?')) return send(true);
        toast(err.message, true);
      }
    };
    f.onsubmit = e => { e.preventDefault(); send(false); };
  });
  load();
}

function waLink(o, base, full) {
  const url = full || base + o.token;
  let tel = String(o.telefono || '').replace(/\D/g, '');
  if (tel.length === 9 && tel.startsWith('9')) tel = '56' + tel;
  const nombre = String(o.nombre || '').split(' ')[0];
  const txt = `Hola ${nombre}, aquí están tus entradas para la gala de MaiTeam: ${url}`;
  return `https://wa.me/${tel}?text=${encodeURIComponent(txt)}`;
}

// ------------------------------------------------------------------ admin: ajustes
function renderAjustes(view) {
  view.innerHTML = `
    <div class="segmented"><button data-sec="evento" class="on">Evento</button><button data-sec="usuarios">Usuarios</button><button data-sec="productos">Casino</button></div>
    <div data-sec-body></div>`;
  const body = view.querySelector('[data-sec-body]');
  const secs = { evento: ajustesEvento, usuarios: ajustesUsuarios, productos: ajustesProductos };
  view.querySelector('.segmented').onclick = e => {
    const b = e.target.closest('[data-sec]'); if (!b) return;
    view.querySelectorAll('[data-sec]').forEach(x => x.classList.toggle('on', x === b));
    secs[b.dataset.sec](body);
  };
  ajustesEvento(body);
}

async function ajustesEvento(body) {
  body.innerHTML = '<div class="empty">Cargando…</div>';
  let ev;
  try { ev = (await api('dashboard')).evento; } catch (e) { body.innerHTML = `<div class="empty">${esc(e.message)}</div>`; return; }
  body.innerHTML = `
    <form class="card stack" data-f>
      <label class="field">Nombre <input name="nombre" required maxlength="160" value="${esc(ev.nombre)}"></label>
      <label class="field">Subtítulo <input name="subtitulo" maxlength="200" value="${esc(ev.subtitulo)}"></label>
      <label class="field">Fecha y hora <input name="fecha_hora" type="datetime-local" value="${esc((ev.fecha_hora || '').slice(0, 16).replace(' ', 'T'))}"></label>
      <label class="field">Lugar <input name="lugar" maxlength="160" value="${esc(ev.lugar)}"></label>
      <label class="field">Dirección <input name="direccion" maxlength="200" value="${esc(ev.direccion)}"></label>
      <div class="grid2">
        <label class="field">Precio entrada (CLP) <input name="precio" type="number" inputmode="numeric" min="0" step="1" value="${esc(ev.precio)}"></label>
        <label class="field">Cupo total <input name="cupo" type="number" min="0" value="${esc(ev.cupo)}"></label>
      </div>
      <label class="field">Máximo de entradas por compra <input name="max_por_compra" type="number" min="1" max="50" value="${esc(ev.max_por_compra)}"></label>
      <label class="check"><input type="checkbox" name="venta_abierta" ${Number(ev.venta_abierta) ? 'checked' : ''}> Venta online abierta</label>
      <button class="btn gold block">Guardar</button>
    </form>`;
  body.querySelector('[data-f]').onsubmit = async e => {
    e.preventDefault();
    const d = Object.fromEntries(new FormData(e.target));
    d.venta_abierta = e.target.venta_abierta.checked;
    try { await api('guardar_evento', { body: d }); toast('Evento guardado'); S.evento.nombre = d.nombre; document.querySelector('.who strong').textContent = d.nombre; } catch (err) { toast(err.message, true); }
  };
}

async function ajustesUsuarios(body) {
  const load = async () => {
    try {
      const { items } = await api('usuarios');
      body.innerHTML = `<button class="btn gold block" data-new style="margin-bottom:14px">＋ Nuevo usuario</button>
        <div class="card">${items.map(u => `<div class="list-item row">
          <div class="grow"><strong>${esc(u.nombre)}</strong> ${Number(u.activo) ? '' : '<span class="tag bad">inactivo</span>'}<br><small>${ROLES[u.rol]}</small></div>
          <button class="btn small" data-edit='${esc(JSON.stringify(u))}'>Editar</button></div>`).join('')}</div>
        <p class="muted"><small>Cada persona tiene su propio PIN de 6 dígitos. Para entregar el PIN, díselo en persona; no queda visible después.</small></p>`;
    } catch (e) { body.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  body.onclick = e => {
    const n = e.target.closest('[data-new]'), ed = e.target.closest('[data-edit]');
    if (!n && !ed) return;
    const u = ed ? JSON.parse(ed.dataset.edit) : { id: 0, nombre: '', rol: 'validador', activo: 1 };
    const sugerido = String(Math.floor(100000 + Math.random() * 900000));
    modal(`<h2>${u.id ? 'Editar usuario' : 'Nuevo usuario'}</h2>
      <form class="stack" data-f>
        <label class="field">Nombre <input name="nombre" required maxlength="120" value="${esc(u.nombre)}"></label>
        <label class="field">Rol <select name="rol">${Object.entries(ROLES).map(([k, l]) => `<option value="${k}" ${u.rol === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
        <label class="field">${u.id ? 'Nuevo PIN (deja vacío para mantener)' : 'PIN de 6 dígitos'} <input name="pin" inputmode="numeric" pattern="\\d{6}" maxlength="6" ${u.id ? '' : `required value="${sugerido}"`}></label>
        <label class="check"><input type="checkbox" name="activo" ${Number(u.activo) ? 'checked' : ''}> Activo</label>
        <div class="grid2"><button type="button" class="btn" data-close>Cancelar</button><button class="btn gold">Guardar</button></div>
      </form>`, (m, close) => {
      m.querySelector('[data-f]').onsubmit = async ev => {
        ev.preventDefault();
        const d = Object.fromEntries(new FormData(ev.target));
        d.id = u.id; d.activo = ev.target.activo.checked;
        try {
          await api('guardar_usuario', { body: d });
          close(); load();
          toast(d.pin ? `Guardado. PIN de ${d.nombre}: ${d.pin}` : 'Usuario guardado');
        } catch (err) { toast(err.message, true); }
      };
    });
  };
  body.innerHTML = '<div class="empty">Cargando…</div>';
  load();
}

async function ajustesProductos(body) {
  const load = async () => {
    try {
      const { items } = await api('productos_admin');
      body.innerHTML = `<button class="btn gold block" data-new style="margin-bottom:14px">＋ Nuevo producto</button>
        <div class="card">${items.length ? items.map(p => `<div class="list-item row">
          <div class="grow"><strong>${esc(p.nombre)}</strong> ${Number(p.activo) ? '' : '<span class="tag bad">oculto</span>'}<br><small>${clp(p.precio)}</small></div>
          <button class="btn small" data-edit='${esc(JSON.stringify(p))}'>Editar</button></div>`).join('') : '<div class="empty">Sin productos</div>'}</div>`;
    } catch (e) { body.innerHTML = `<div class="empty">${esc(e.message)}</div>`; }
  };
  body.onclick = e => {
    const n = e.target.closest('[data-new]'), ed = e.target.closest('[data-edit]');
    if (!n && !ed) return;
    const p = ed ? JSON.parse(ed.dataset.edit) : { id: 0, nombre: '', precio: '', activo: 1, orden: 0 };
    modal(`<h2>${p.id ? 'Editar producto' : 'Nuevo producto'}</h2>
      <form class="stack" data-f>
        <label class="field">Nombre <input name="nombre" required maxlength="80" value="${esc(p.nombre)}"></label>
        <div class="grid2"><label class="field">Precio (CLP) <input name="precio" type="number" inputmode="numeric" min="1" step="1" required value="${esc(p.precio)}"></label>
        <label class="field">Orden <input name="orden" type="number" value="${esc(p.orden)}"></label></div>
        <label class="check"><input type="checkbox" name="activo" ${Number(p.activo) ? 'checked' : ''}> Visible en el casino</label>
        <div class="grid2"><button type="button" class="btn" data-close>Cancelar</button><button class="btn gold">Guardar</button></div>
      </form>`, (m, close) => {
      m.querySelector('[data-f]').onsubmit = async ev => {
        ev.preventDefault();
        const d = Object.fromEntries(new FormData(ev.target));
        d.id = p.id; d.activo = ev.target.activo.checked;
        try { await api('guardar_producto', { body: d }); close(); load(); toast('Producto guardado'); } catch (err) { toast(err.message, true); }
      };
    });
  };
  body.innerHTML = '<div class="empty">Cargando…</div>';
  load();
}

// ------------------------------------------------------------------ arranque
const setOnline = () => { document.getElementById('offline').hidden = navigator.onLine; };
addEventListener('online', setOnline); addEventListener('offline', setOnline); setOnline();
document.addEventListener('visibilitychange', () => {
  if (document.hidden) { if (scanner?.stream) stopScanner(false); }
  else if (S.tab === 'puerta' && S.usuario && !scanner) S.reanudarCamara?.();
});

if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});

(async () => {
  try {
    const d = await api('me');
    if (d.usuario) { Object.assign(S, { usuario: d.usuario, csrf: d.csrf, evento: d.evento }); renderShell(); }
    else renderLogin();
  } catch (e) { renderLogin(e.message); }
})();
