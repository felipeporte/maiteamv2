<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Envío de correo por SMTP. En producción, Amazon SES (u otro proveedor SMTP).
 * Variables: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS, SMTP_SECURE (tls|ssl|none),
 * MAIL_FROM, MAIL_FROM_NAME y opcionalmente MAIL_REPLY_TO.
 */
function correo_configurado(): bool
{
    return (string) env('SMTP_HOST', '') !== '' && (string) env('MAIL_FROM', '') !== '';
}

function correo_enviar(string $para, string $nombre, string $asunto, string $html, string $texto): void
{
    if (!correo_configurado()) {
        throw new RuntimeException('El correo no está configurado (SMTP_HOST y MAIL_FROM).');
    }
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = (string) env('SMTP_HOST');
    $mail->Port = (int) env('SMTP_PORT', 587);
    $secure = strtolower((string) env('SMTP_SECURE', 'tls'));
    if ($secure === 'ssl') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    } elseif ($secure === 'tls') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure = '';
        $mail->SMTPAutoTLS = false;
    }
    $user = (string) env('SMTP_USER', '');
    if ($user !== '') {
        $mail->SMTPAuth = true;
        $mail->Username = $user;
        $mail->Password = (string) env('SMTP_PASS', '');
    }
    $mail->Timeout = 15;
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->setFrom((string) env('MAIL_FROM'), (string) env('MAIL_FROM_NAME', 'Club MaiTeam'));
    $replyTo = (string) env('MAIL_REPLY_TO', '');
    if ($replyTo !== '') {
        $mail->addReplyTo($replyTo);
    }
    $mail->addAddress($para, $nombre);
    $mail->isHTML(true);
    $mail->Subject = $asunto;
    $mail->Body = $html;
    $mail->AltBody = $texto;
    $mail->send();
}

/**
 * Envía al comprador el enlace a sus entradas.
 * Sin $forzar envía solo una vez por orden (marca email_enviado_at antes de enviar).
 * Devuelve true si se envió; los errores quedan en el log y no interrumpen la compra.
 */
function gala_enviar_correo_entradas(int $ordenId, bool $forzar = false): bool
{
    if (!correo_configurado()) {
        error_log("Gala correo: no configurado, orden $ordenId sin correo");
        return false;
    }
    $pdo = db();
    if (!$forzar) {
        $s = $pdo->prepare("UPDATE gala_ordenes SET email_enviado_at = :a
            WHERE id = :id AND estado = 'paid' AND email IS NOT NULL AND email_enviado_at IS NULL");
        $s->execute(['a' => gala_ahora(), 'id' => $ordenId]);
        if ($s->rowCount() === 0) {
            return false;
        }
    }

    $s = $pdo->prepare('SELECT o.*, e.nombre AS evento_nombre, e.fecha_hora, e.lugar, e.direccion
        FROM gala_ordenes o JOIN gala_eventos e ON e.id = o.evento_id WHERE o.id = :id');
    $s->execute(['id' => $ordenId]);
    $orden = $s->fetch();

    try {
        if (!$orden || $orden['estado'] !== 'paid' || !$orden['email']) {
            throw new RuntimeException('La orden no está pagada o no tiene correo.');
        }
        $entradas = gala_entradas_de_orden($ordenId);
        $url = gala_public_url('entradas.php?t=' . $orden['token']);
        [$html, $texto] = gala_correo_entradas_contenido($orden, $entradas, $url);
        $n = count($entradas);
        correo_enviar(
            (string) $orden['email'],
            (string) $orden['nombre'],
            "Tus entradas para la gala {$orden['evento_nombre']} ($n)",
            $html,
            $texto
        );
        if ($forzar) {
            $pdo->prepare('UPDATE gala_ordenes SET email_enviado_at = :a WHERE id = :id')->execute(['a' => gala_ahora(), 'id' => $ordenId]);
        }

        return true;
    } catch (Throwable $e) {
        error_log("Gala correo orden $ordenId: " . $e->getMessage());
        if (!$forzar) {
            // Liberar la marca para poder reintentar desde la gestión.
            $pdo->prepare('UPDATE gala_ordenes SET email_enviado_at = NULL WHERE id = :id')->execute(['id' => $ordenId]);
        }
        if ($forzar) {
            throw $e;
        }

        return false;
    }
}

function gala_correo_entradas_contenido(array $orden, array $entradas, string $url): array
{
    $nombre = explode(' ', trim((string) $orden['nombre']))[0];
    $fecha = gala_fecha_larga($orden['fecha_hora']);
    $lugar = trim(($orden['lugar'] ?? '') . ($orden['direccion'] ? ', ' . $orden['direccion'] : ''), ', ');
    $n = count($entradas);
    $codigos = array_map(static fn(array $e): string => $e['codigo'], $entradas);

    $filas = '';
    foreach ($entradas as $e) {
        $filas .= '<tr><td style="padding:6px 0;border-bottom:1px dashed #d8cbb0;color:#6b6178">Entrada ' . (int) $e['numero'] . '</td>'
            . '<td style="padding:6px 0;border-bottom:1px dashed #d8cbb0;text-align:right;font-family:Menlo,Consolas,monospace;font-weight:700;letter-spacing:2px">' . e($e['codigo']) . '</td></tr>';
    }

    $html = '<!doctype html><html lang="es"><body style="margin:0;padding:0;background:#efe2c6;font-family:Arial,Helvetica,sans-serif;color:#221d2e">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#efe2c6;padding:24px 12px"><tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fffdf7;border:2px solid #221d2e;border-radius:18px;overflow:hidden">
  <tr><td style="background:#151a3a;color:#f8f1e2;padding:28px 28px 22px;text-align:center">
    <div style="font-size:12px;letter-spacing:4px;text-transform:uppercase;color:#f2d283">Club MaiTeam · Gala</div>
    <div style="font-family:Georgia,serif;font-size:28px;line-height:1.2;margin-top:8px">' . e($orden['evento_nombre']) . '</div>
  </td></tr>
  <tr><td style="padding:26px 28px 8px">
    <p style="font-size:17px;margin:0 0 12px">¡Hola ' . e($nombre) . '!</p>
    <p style="font-size:15px;line-height:1.6;margin:0 0 18px">Tus <strong>' . $n . ' entrada' . ($n === 1 ? '' : 's') . '</strong> para la gala están listas. Cada una tiene un código QR que se muestra en la puerta; cada código permite ingresar a una persona, una sola vez.</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f1e2;border-radius:12px;padding:14px 16px;margin-bottom:22px">
      <tr><td style="font-size:14px;line-height:1.7"><strong>Cuándo:</strong> ' . e($fecha) . '<br><strong>Dónde:</strong> ' . e($lugar !== '' ? $lugar : 'Por confirmar') . '</td></tr>
    </table>
    <p style="text-align:center;margin:0 0 24px"><a href="' . e($url) . '" style="display:inline-block;background:#b8232f;color:#ffffff;text-decoration:none;font-weight:700;font-size:16px;padding:14px 30px;border-radius:999px">Ver mis entradas con QR</a></p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;margin-bottom:18px">' . $filas . '</table>
    <p style="font-size:13px;color:#6b6178;line-height:1.6;margin:0 0 24px">Guarda este correo. Si el botón no funciona, copia este enlace en tu navegador:<br><a href="' . e($url) . '" style="color:#262d63;word-break:break-all">' . e($url) . '</a></p>
  </td></tr>
  <tr><td style="background:#221d2e;color:#f8f1e2;text-align:center;font-size:12px;padding:14px">Club MaiTeam · Patinaje artístico</td></tr>
</table></td></tr></table></body></html>';

    $texto = "¡Hola $nombre!\n\nTus $n entrada(s) para la gala {$orden['evento_nombre']} están listas.\n"
        . "Cuándo: $fecha\nDónde: " . ($lugar !== '' ? $lugar : 'Por confirmar') . "\n\n"
        . "Ver tus entradas con QR: $url\n\nCódigos: " . implode(', ', $codigos) . "\n\n"
        . "Cada código permite ingresar a una persona, una sola vez.\n\nClub MaiTeam";

    return [$html, $texto];
}
