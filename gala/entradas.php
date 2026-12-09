<?php

declare(strict_types=1);

require __DIR__ . '/src/gala.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');

$token = (string) ($_GET['t'] ?? '');
$orden = gala_orden_por_token($token);

// Al volver de Mercado Pago confirmamos el pago de inmediato, sin esperar el webhook.
$paymentId = (string) ($_GET['payment_id'] ?? $_GET['collection_id'] ?? '');
if ($orden && $orden['estado'] !== 'paid' && $paymentId !== '' && $paymentId !== 'null') {
    try {
        if (gala_mp_sincronizar($paymentId) === (int) $orden['id']) {
            $orden = gala_orden_por_token($token);
        }
    } catch (Throwable $e) {
        error_log('Gala entradas sync: ' . $e->getMessage());
    }
}

$entradas = $orden && $orden['estado'] === 'paid' ? gala_entradas_de_orden((int) $orden['id']) : [];
$pendiente = $orden && $orden['estado'] === 'pending';
$mpStatus = (string) ($_GET['status'] ?? $_GET['collection_status'] ?? '');
if (!$orden) {
    http_response_code(404);
}
?><!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <?php if ($pendiente && $mpStatus !== 'rejected' && $mpStatus !== 'null'): ?><meta http-equiv="refresh" content="8"><?php endif; ?>
  <title>Mis entradas · Gala MaiTeam</title>
  <link rel="icon" href="/interno/assets/img/Logo%20principal.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=IM+Fell+English:ital@0;1&family=IM+Fell+English+SC&family=Manrope:wght@400;500;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/gala.css?v=1">
</head>
<body class="page-entradas">
  <header class="ent-head">
    <a class="brand" href="./" style="justify-content:center"><img src="/interno/assets/img/Logo%20principal.png" alt="" width="40" height="40"><span>Club MaiTeam</span></a>
    <h1><?= $orden ? e($orden['evento_nombre']) : 'Entradas' ?></h1>
    <?php if ($orden): ?><p><?= e(gala_fecha_larga($orden['fecha_hora'])) ?><?= $orden['lugar'] ? ' · ' . e($orden['lugar']) : '' ?></p><?php endif; ?>
  </header>

  <main class="wrap">
    <?php if (!$orden): ?>
      <section class="ent-status">
        <h2>No encontramos estas entradas</h2>
        <p>Revisa que el enlace esté completo o escríbenos para ayudarte.</p>
        <a class="btn btn-gold" href="./">Volver a la gala</a>
      </section>

    <?php elseif ($orden['estado'] === 'paid'): ?>
      <section class="ent-status no-print">
        <h2>¡Nos vemos en la madriguera, <?= e(explode(' ', $orden['nombre'])[0]) ?>!</h2>
        <p>Estas son tus <?= count($entradas) ?> entrada<?= count($entradas) === 1 ? '' : 's' ?>. <strong>Guarda este enlace</strong> o toma una captura: cada QR permite ingresar a una persona, una sola vez.</p>
      </section>
      <div class="ent-actions">
        <button class="btn btn-ghost" type="button" onclick="window.print()">Imprimir o guardar PDF</button>
        <button class="btn btn-ghost" type="button" data-copy>Copiar enlace</button>
      </div>
      <div class="ent-list">
        <?php foreach ($entradas as $ent): ?>
          <article class="ent <?= $ent['estado'] === 'usada' ? 'usada' : '' ?>">
            <div class="ent-top">Entrada <?= (int) $ent['numero'] ?> de <?= count($entradas) ?><small><?= e($orden['nombre']) ?></small></div>
            <div class="ent-qr" data-qr="<?= e($ent['codigo']) ?>"></div>
            <div class="ent-code"><?= e($ent['codigo']) ?></div>
            <div class="ent-foot">
              <?php if ($ent['estado'] === 'usada'): ?><span class="ent-tag">Usada</span>
              <?php elseif ($ent['estado'] === 'anulada'): ?><span class="ent-tag">Anulada</span>
              <?php else: ?>Muestra este código en la puerta<?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>

    <?php elseif ($pendiente && in_array($mpStatus, ['rejected', 'null'], true)): ?>
      <section class="ent-status">
        <h2>El pago no se completó</h2>
        <p>No recibimos la confirmación del pago. Puedes intentarlo de nuevo, si quieres con otro medio de pago.</p>
        <a class="btn btn-gold" href="./#entradas">Volver a comprar</a>
      </section>

    <?php elseif ($pendiente): ?>
      <section class="ent-status">
        <h2>Estamos confirmando tu pago…</h2>
        <p>Esto suele tardar unos segundos. La página se actualiza sola. Si pagaste con un medio que tarda más, puedes volver a este enlace más tarde.</p>
      </section>

    <?php else: ?>
      <section class="ent-status">
        <h2>Esta reserva ya no está vigente</h2>
        <p>El tiempo para pagar terminó o la compra fue cancelada. Si ya pagaste, escríbenos con tu comprobante.</p>
        <a class="btn btn-gold" href="./#entradas">Comprar entradas</a>
      </section>
    <?php endif; ?>
  </main>

  <?php if ($entradas): ?>
  <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
  <script>
    document.querySelectorAll('[data-qr]').forEach(el => {
      const qr = qrcode(0, 'M');
      qr.addData(el.dataset.qr);
      qr.make();
      el.innerHTML = qr.createImgTag(7, 8, 'QR ' + el.dataset.qr);
    });
    document.querySelector('[data-copy]')?.addEventListener('click', async e => {
      try { await navigator.clipboard.writeText(location.href.split('&')[0]); e.target.textContent = '¡Enlace copiado!'; }
      catch { prompt('Copia este enlace:', location.href.split('&')[0]); }
    });
  </script>
  <?php endif; ?>
</body>
</html>
