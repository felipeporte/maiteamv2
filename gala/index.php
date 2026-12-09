<?php

declare(strict_types=1);

require __DIR__ . '/src/gala.php';

$error = null;
$form = ['nombre' => '', 'email' => '', 'telefono' => '', 'cantidad' => 1];

try {
    gala_expirar_pendientes();
    $evento = gala_evento();
} catch (Throwable $e) {
    error_log('Gala home: ' . $e->getMessage());
    $evento = null;
}

if ($evento && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'comprar') {
    $form = [
        'nombre' => trim((string) ($_POST['nombre'] ?? '')),
        'email' => trim((string) ($_POST['email'] ?? '')),
        'telefono' => trim((string) ($_POST['telefono'] ?? '')),
        'cantidad' => (int) ($_POST['cantidad'] ?? 1),
    ];
    try {
        $orden = gala_crear_orden($form['nombre'], $form['email'], $form['telefono'], $form['cantidad']);
        $checkout = gala_mp_preferencia($orden);
        header('Location: ' . $checkout, true, 303);
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Gala compra: ' . $e->getMessage());
        $error = 'No pudimos iniciar el pago. Intenta nuevamente en unos minutos.';
    }
}

$ventaActiva = $evento && gala_venta_activa($evento);
$disponibles = $evento ? gala_disponibles($evento) : 0;
$precio = $evento ? (int) $evento['precio'] : 0;
$maxCompra = $evento ? max(1, min((int) $evento['max_por_compra'], $disponibles)) : 1;
$fechaIso = $evento && $evento['fecha_hora'] ? date('c', strtotime($evento['fecha_hora'])) : '';
$nombreEvento = $evento['nombre'] ?? 'Alicia en el País de las Maravillas';
?><!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Gala <?= e($nombreEvento) ?> · Club MaiTeam</title>
  <meta name="description" content="Gala de fin de año del Club MaiTeam: <?= e($nombreEvento) ?>. Compra tus entradas online.">
  <meta property="og:title" content="Gala <?= e($nombreEvento) ?> · Club MaiTeam">
  <meta property="og:description" content="<?= e(gala_fecha_larga($evento['fecha_hora'] ?? null)) ?><?= !empty($evento['lugar']) ? ' · ' . e($evento['lugar']) : '' ?>">
  <meta name="theme-color" content="#151a3a">
  <link rel="icon" href="/interno/assets/img/Logo%20principal.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=IM+Fell+English:ital@0;1&family=IM+Fell+English+SC&family=Manrope:wght@400;500;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/gala.css?v=3">
</head>
<body>
  <svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <defs>
      <symbol id="s-heart" viewBox="0 0 32 32"><path d="M16 29S3 20.6 3 11.6C3 7 6.4 4 10.2 4c2.6 0 4.6 1.4 5.8 3.4C17.2 5.4 19.2 4 21.8 4 25.6 4 29 7 29 11.6 29 20.6 16 29 16 29z"/></symbol>
      <symbol id="s-spade" viewBox="0 0 32 32"><path d="M16 2S4 11.4 4 18.2c0 3.8 2.9 6.4 6.2 6.4 1.9 0 3.5-.8 4.6-2.1-.4 2.9-1.6 5.2-3.6 6.5h9.6c-2-1.3-3.2-3.6-3.6-6.5 1.1 1.3 2.7 2.1 4.6 2.1 3.3 0 6.2-2.6 6.2-6.4C28 11.4 16 2 16 2z"/></symbol>
      <symbol id="s-club" viewBox="0 0 32 32"><circle cx="16" cy="9" r="6"/><circle cx="9" cy="18" r="6"/><circle cx="23" cy="18" r="6"/><path d="M14.6 17h2.8c.3 5 1.6 8.6 4.6 11H10c3-2.4 4.3-6 4.6-11z"/></symbol>
      <symbol id="s-diamond" viewBox="0 0 32 32"><path d="M16 2l11 14-11 14L5 16z"/></symbol>
      <symbol id="s-watch" viewBox="0 0 64 64"><circle cx="32" cy="36" r="22" fill="none" stroke="currentColor" stroke-width="3"/><circle cx="32" cy="36" r="17" fill="none" stroke="currentColor" stroke-width="1.2" stroke-dasharray="1.5 6.4"/><path d="M32 36V23M32 36l9 5" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" fill="none"/><circle cx="32" cy="36" r="2.4"/><path d="M27 14h10M32 14V9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><circle cx="32" cy="6" r="3" fill="none" stroke="currentColor" stroke-width="2.4"/></symbol>
      <symbol id="s-cup" viewBox="0 0 64 64"><path d="M10 24h36v8c0 11-8 19-18 19S10 43 10 32z" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/><path d="M46 28h4a7 7 0 010 14h-6" fill="none" stroke="currentColor" stroke-width="3"/><path d="M6 56h44" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><path d="M22 17c-2-3 2-5 0-8M30 17c-2-3 2-5 0-8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></symbol>
      <symbol id="s-key" viewBox="0 0 64 64"><circle cx="16" cy="32" r="10" fill="none" stroke="currentColor" stroke-width="3.2"/><circle cx="16" cy="32" r="3.5"/><path d="M26 32h32M48 32v9M56 32v6" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" fill="none"/></symbol>
    </defs>
  </svg>

  <header class="hero">
    <div class="hero-sky" aria-hidden="true">
      <svg class="float f1"><use href="#s-heart"/></svg>
      <svg class="float f2"><use href="#s-spade"/></svg>
      <svg class="float f3"><use href="#s-diamond"/></svg>
      <svg class="float f4"><use href="#s-club"/></svg>
      <svg class="float f5"><use href="#s-watch"/></svg>
      <svg class="float f6"><use href="#s-cup"/></svg>
      <svg class="float f7"><use href="#s-key"/></svg>
      <svg class="float f8"><use href="#s-heart"/></svg>
    </div>
    <nav class="topbar">
      <a class="brand" href="/"><img src="/interno/assets/img/Logo%20principal.png" alt="" width="44" height="44"><span>Club MaiTeam</span></a>
      <?php if ($ventaActiva): ?><a class="topbar-cta" href="#entradas">Entradas</a><?php endif; ?>
    </nav>
    <div class="hero-content">
      <p class="eyebrow">Gala de fin de año · Patinaje artístico</p>
      <h1><span class="h1-small">Alicia en el</span> País de las Maravillas</h1>
      <p class="hero-sub"><?= e($evento['subtitulo'] ?? 'Gala de fin de año · Club MaiTeam') ?></p>
      <div class="hero-meta">
        <span class="chip"><svg><use href="#s-watch"/></svg><?= e(gala_fecha_larga($evento['fecha_hora'] ?? null)) ?></span>
        <?php if (!empty($evento['lugar'])): ?><span class="chip"><svg><use href="#s-key"/></svg><?= e($evento['lugar']) ?></span><?php endif; ?>
      </div>
      <?php if ($fechaIso): ?>
      <div class="countdown" data-countdown="<?= e($fechaIso) ?>" aria-live="off">
        <div><strong data-cd="d">–</strong><span>días</span></div>
        <div><strong data-cd="h">–</strong><span>horas</span></div>
        <div><strong data-cd="m">–</strong><span>min</span></div>
        <div><strong data-cd="s">–</strong><span>seg</span></div>
      </div>
      <?php endif; ?>
      <a class="btn btn-gold" href="#entradas"><?= $ventaActiva ? 'Comprar entradas' : 'Ver detalles' ?></a>
    </div>
    <p class="quote">«Aquí todos estamos locos.» <span>— Lewis Carroll</span></p>
    <div class="checker" aria-hidden="true"></div>
  </header>

  <main>
    <section class="intro">
      <div class="wrap intro-grid">
        <button class="mei" type="button" data-mei aria-label="Mei, la osita del club vestida de Alicia. Toca para que salte.">
          <?php readfile(__DIR__ . '/assets/mei-alicia.svg'); ?>
          <span class="mei-bubble" aria-hidden="true">¡Te espero en la gala!</span>
        </button>
        <div class="intro-copy">
          <h2>Sigue al conejo blanco</h2>
          <p>Nuestras patinadoras te invitan a caer por la madriguera: una tarde de coreografías, tazas de té, naipes que bailan y una Reina de Corazones muy impaciente. La gala de fin de año reúne a todo el club en un solo cuento.</p>
          <p class="intro-mei">Mei, la osita del club, ya tiene su vestido de Alicia y su reloj listo para no llegar tarde.</p>
        </div>
      </div>
    </section>

    <section class="details">
      <div class="wrap cards3">
        <article class="pcard">
          <span class="pc-corner tl">A<svg><use href="#s-heart"/></svg></span>
          <svg class="pc-icon"><use href="#s-watch"/></svg>
          <h3>¿Cuándo?</h3>
          <p><?= e(gala_fecha_larga($evento['fecha_hora'] ?? null)) ?></p>
          <span class="pc-corner br">A<svg><use href="#s-heart"/></svg></span>
        </article>
        <article class="pcard dark">
          <span class="pc-corner tl">K<svg><use href="#s-spade"/></svg></span>
          <svg class="pc-icon"><use href="#s-key"/></svg>
          <h3>¿Dónde?</h3>
          <p><?= e($evento['lugar'] ?? 'Lugar por confirmar') ?><?php if (!empty($evento['direccion'])): ?><br><small><?= e($evento['direccion']) ?></small><?php endif; ?></p>
          <span class="pc-corner br">K<svg><use href="#s-spade"/></svg></span>
        </article>
        <article class="pcard">
          <span class="pc-corner tl">Q<svg><use href="#s-diamond"/></svg></span>
          <svg class="pc-icon"><use href="#s-cup"/></svg>
          <h3>Entrada</h3>
          <p><?= $precio > 0 ? e(gala_clp($precio)) . ' <small>por persona</small>' : 'Valor por confirmar' ?></p>
          <span class="pc-corner br">Q<svg><use href="#s-diamond"/></svg></span>
        </article>
      </div>
    </section>

    <section class="tickets" id="entradas">
      <div class="wrap tickets-grid">
        <div class="tickets-copy">
          <h2>Entradas</h2>
          <ol class="steps">
            <li><strong>Compra online</strong> y paga con Mercado Pago (tarjeta, débito o transferencia).</li>
            <li><strong>Recibe tus entradas</strong> con un código QR por persona. Guarda el enlace o toma una captura.</li>
            <li><strong>Muestra el QR</strong> en la puerta el día de la gala. Cada código se puede usar una sola vez.</li>
          </ol>
        </div>

        <div class="ticket-form">
          <div class="tf-head">
            <span>Invitación</span>
            <strong><?= $precio > 0 ? e(gala_clp($precio)) : '—' ?></strong>
          </div>
          <?php if (!$evento): ?>
            <p class="notice">Muy pronto publicaremos la información de la gala.</p>
          <?php elseif (!$ventaActiva): ?>
            <p class="notice">La venta de entradas abrirá pronto. ¡Vuelve a visitarnos!</p>
          <?php elseif ($disponibles <= 0): ?>
            <p class="notice">¡Entradas agotadas! Gracias por acompañarnos.</p>
          <?php else: ?>
            <?php if ($error): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form method="post" action="#entradas" data-precio="<?= $precio ?>">
              <input type="hidden" name="action" value="comprar">
              <label>Nombre y apellido
                <input name="nombre" required maxlength="120" autocomplete="name" value="<?= e($form['nombre']) ?>">
              </label>
              <label>Correo
                <input name="email" type="email" required maxlength="160" autocomplete="email" value="<?= e($form['email']) ?>">
              </label>
              <label>Teléfono <small>(opcional)</small>
                <input name="telefono" type="tel" maxlength="40" autocomplete="tel" value="<?= e($form['telefono']) ?>">
              </label>
              <label>Cantidad de entradas
                <div class="qty">
                  <button type="button" data-qty="-1" aria-label="Quitar una">−</button>
                  <input name="cantidad" type="number" min="1" max="<?= $maxCompra ?>" value="<?= max(1, min($maxCompra, (int) $form['cantidad'])) ?>" inputmode="numeric">
                  <button type="button" data-qty="1" aria-label="Agregar una">+</button>
                </div>
              </label>
              <p class="total">Total <strong data-total><?= e(gala_clp($precio * max(1, min($maxCompra, (int) $form['cantidad'])))) ?></strong></p>
              <button class="btn btn-red" type="submit">Pagar con Mercado Pago</button>
              <p class="fine">Tus entradas quedan reservadas por <?= GALA_RESERVA_MINUTOS ?> minutos mientras completas el pago.<?php if ($disponibles <= 50): ?> Quedan <?= $disponibles ?>.<?php endif; ?></p>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <section class="faq">
      <div class="wrap">
        <h2>Preguntas frecuentes</h2>
        <details><summary>¿Cómo recibo mis entradas?</summary><p>Al terminar el pago vuelves a esta página y ves tus entradas con su código QR. Guarda ese enlace: es tu acceso. Si lo pierdes, escríbenos y te lo reenviamos.</p></details>
        <details><summary>¿Puedo mostrar el QR desde el celular?</summary><p>Sí. Puedes mostrarlo en pantalla o impreso. Cada QR sirve para una persona y una sola vez.</p></details>
        <details><summary>¿Habrá casino?</summary><p>Sí, habrá casino con comida y bebidas. Se puede pagar con efectivo o tarjeta.</p></details>
      </div>
    </section>
  </main>

  <footer class="footer">
    <div class="checker small" aria-hidden="true"></div>
    <div class="wrap footer-inner">
      <img src="/interno/assets/img/Logo%20principal.png" alt="Club MaiTeam" width="64" height="64">
      <p>Club MaiTeam · Patinaje artístico<br><small>Gala inspirada en la obra de Lewis Carroll.</small></p>
    </div>
  </footer>

  <script>
  (() => {
    const fmt = n => '$' + n.toLocaleString('es-CL');
    const form = document.querySelector('form[data-precio]');
    if (form) {
      const precio = Number(form.dataset.precio);
      const input = form.querySelector('input[name=cantidad]');
      const total = form.querySelector('[data-total]');
      const update = () => {
        const max = Number(input.max), n = Math.min(max, Math.max(1, parseInt(input.value, 10) || 1));
        total.textContent = fmt(precio * n);
      };
      form.querySelectorAll('[data-qty]').forEach(b => b.addEventListener('click', () => {
        input.value = Math.min(Number(input.max), Math.max(1, (parseInt(input.value, 10) || 1) + Number(b.dataset.qty)));
        update();
      }));
      input.addEventListener('input', update);
      form.addEventListener('submit', () => { form.querySelector('button[type=submit]').disabled = true; });
    }
    const mei = document.querySelector('[data-mei]');
    if (mei) {
      const svg = mei.querySelector('svg');
      mei.addEventListener('click', () => {
        svg.classList.remove('mei-salta'); void svg.getBoundingClientRect(); svg.classList.add('mei-salta');
        mei.classList.add('talk'); clearTimeout(mei._t);
        mei._t = setTimeout(() => { svg.classList.remove('mei-salta'); mei.classList.remove('talk'); }, 2600);
      });
    }
    const cd = document.querySelector('[data-countdown]');
    if (cd) {
      const target = new Date(cd.dataset.countdown).getTime();
      const set = (k, v) => { cd.querySelector(`[data-cd=${k}]`).textContent = String(v).padStart(2, '0'); };
      const tick = () => {
        let s = Math.max(0, Math.floor((target - Date.now()) / 1000));
        if (s === 0) { cd.classList.add('done'); }
        set('d', Math.floor(s / 86400)); s %= 86400;
        set('h', Math.floor(s / 3600)); s %= 3600;
        set('m', Math.floor(s / 60)); set('s', s % 60);
      };
      tick(); setInterval(tick, 1000);
    }
  })();
  </script>
</body>
</html>
