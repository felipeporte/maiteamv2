<?php

declare(strict_types=1);

require_once __DIR__ . '/../../interno/src/bootstrap.php';
require_once __DIR__ . '/correo.php';

date_default_timezone_set('America/Santiago');

const GALA_RESERVA_MINUTOS = 30;
const GALA_CODIGO_ALFABETO = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

function gala_ahora(): string
{
    return date('Y-m-d H:i:s');
}

function gala_evento(): ?array
{
    $row = db()->query('SELECT * FROM gala_eventos WHERE activo = 1 ORDER BY id DESC LIMIT 1')->fetch();

    return $row ?: null;
}

/** URL pública absoluta de /gala, para Mercado Pago. Usa GALA_PUBLIC_URL si existe. */
function gala_public_url(string $path = ''): string
{
    $base = (string) env('GALA_PUBLIC_URL', '');
    if ($base === '') {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $base = ($https ? 'https' : 'http') . '://' . $host . '/gala';
    }

    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

function gala_clp(int $monto): string
{
    return '$' . number_format($monto, 0, ',', '.');
}

function gala_fecha_larga(?string $fechaHora): string
{
    if (!$fechaHora) {
        return 'Fecha por confirmar';
    }
    $ts = strtotime($fechaHora);
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    return ucfirst($dias[(int) date('w', $ts)]) . ' ' . date('j', $ts) . ' de ' . $meses[(int) date('n', $ts)] . ' · ' . date('H:i', $ts) . ' h';
}

function gala_expirar_pendientes(): void
{
    db()->prepare("UPDATE gala_ordenes SET estado = 'expired' WHERE estado = 'pending' AND expira_at < :ahora")
        ->execute(['ahora' => gala_ahora()]);
}

/** Entradas ocupadas: órdenes pagadas más reservas pendientes vigentes. */
function gala_ocupadas(int $eventoId): int
{
    $s = db()->prepare("SELECT COALESCE(SUM(cantidad), 0) FROM gala_ordenes
        WHERE evento_id = :e AND (estado = 'paid' OR (estado = 'pending' AND expira_at >= :ahora))");
    $s->execute(['e' => $eventoId, 'ahora' => gala_ahora()]);

    return (int) $s->fetchColumn();
}

function gala_disponibles(array $evento): int
{
    return max(0, (int) $evento['cupo'] - gala_ocupadas((int) $evento['id']));
}

function gala_venta_activa(array $evento): bool
{
    return (int) $evento['venta_abierta'] === 1 && (int) $evento['precio'] > 0 && (int) $evento['cupo'] > 0;
}

/** Crea una orden pendiente reservando cupo. Lanza InvalidArgumentException con mensajes para el comprador. */
function gala_crear_orden(string $nombre, string $email, string $telefono, int $cantidad): array
{
    $nombre = trim($nombre);
    $email = trim($email);
    $telefono = trim($telefono);

    if ($nombre === '' || mb_strlen($nombre) > 120) {
        throw new InvalidArgumentException('Ingresa tu nombre.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 160) {
        throw new InvalidArgumentException('Ingresa un correo válido.');
    }
    if (mb_strlen($telefono) > 40) {
        throw new InvalidArgumentException('El teléfono es demasiado largo.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Bloquear el evento serializa las compras y evita vender sobre el cupo.
        $evento = $pdo->query('SELECT * FROM gala_eventos WHERE activo = 1 ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetch();
        if (!$evento || !gala_venta_activa($evento)) {
            throw new InvalidArgumentException('La venta de entradas no está abierta.');
        }
        $max = max(1, (int) $evento['max_por_compra']);
        if ($cantidad < 1 || $cantidad > $max) {
            throw new InvalidArgumentException("Puedes comprar entre 1 y $max entradas por compra.");
        }
        $disponibles = gala_disponibles($evento);
        if ($cantidad > $disponibles) {
            throw new InvalidArgumentException($disponibles > 0
                ? "Solo quedan $disponibles entradas disponibles."
                : 'Las entradas están agotadas.');
        }

        $orden = [
            'evento_id' => (int) $evento['id'],
            'nombre' => $nombre,
            'email' => $email,
            'telefono' => $telefono !== '' ? $telefono : null,
            'cantidad' => $cantidad,
            'monto' => $cantidad * (int) $evento['precio'],
            'token' => bin2hex(random_bytes(16)),
            'expira_at' => date('Y-m-d H:i:s', time() + GALA_RESERVA_MINUTOS * 60),
        ];
        $pdo->prepare('INSERT INTO gala_ordenes (evento_id, nombre, email, telefono, cantidad, monto, token, expira_at)
            VALUES (:evento_id, :nombre, :email, :telefono, :cantidad, :monto, :token, :expira_at)')->execute($orden);
        $orden['id'] = (int) $pdo->lastInsertId();
        $orden['evento'] = $evento;
        $pdo->commit();

        return $orden;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function gala_nuevo_codigo(): string
{
    $codigo = '';
    $max = strlen(GALA_CODIGO_ALFABETO) - 1;
    for ($i = 0; $i < 8; $i++) {
        $codigo .= GALA_CODIGO_ALFABETO[random_int(0, $max)];
    }

    return 'MT' . $codigo;
}

/** Emite las entradas de una orden. Debe llamarse dentro de una transacción con la orden bloqueada. */
function gala_emitir_entradas(PDO $pdo, array $orden): void
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM gala_entradas WHERE orden_id = :o');
    $s->execute(['o' => $orden['id']]);
    if ((int) $s->fetchColumn() > 0) {
        return;
    }

    $insert = $pdo->prepare('INSERT INTO gala_entradas (orden_id, evento_id, numero, codigo) VALUES (:o, :e, :n, :c)');
    for ($n = 1; $n <= (int) $orden['cantidad']; $n++) {
        for ($intento = 0; ; $intento++) {
            try {
                $insert->execute(['o' => $orden['id'], 'e' => $orden['evento_id'], 'n' => $n, 'c' => gala_nuevo_codigo()]);
                break;
            } catch (PDOException $e) {
                if ($intento >= 5 || ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }
        }
    }
}

function gala_mp_request(string $method, string $url, ?array $payload = null): array
{
    $token = env('MERCADOPAGO_ACCESS_TOKEN');
    if (!$token) {
        throw new RuntimeException('Falta MERCADOPAGO_ACCESS_TOKEN');
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ];
    if ($payload !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    $data = json_decode((string) $raw, true);
    if ($code < 200 || $code >= 300 || !is_array($data)) {
        error_log('Gala Mercado Pago error: http=' . $code . ' curl=' . ($curlError ?: 'none') . ' response=' . substr((string) $raw, 0, 500));
        throw new RuntimeException('No pudimos comunicarnos con Mercado Pago.');
    }

    return $data;
}

/** Crea la preferencia de pago y devuelve la URL de checkout. */
function gala_mp_preferencia(array $orden): string
{
    $evento = $orden['evento'];
    $vuelta = gala_public_url('entradas.php?t=' . $orden['token']);
    $expira = new DateTime($orden['expira_at']);

    $payload = [
        'items' => [[
            'title' => 'Entrada Gala ' . $evento['nombre'],
            'quantity' => (int) $orden['cantidad'],
            'currency_id' => 'CLP',
            'unit_price' => (float) $evento['precio'],
        ]],
        'payer' => ['name' => $orden['nombre'], 'email' => $orden['email']],
        'external_reference' => 'gala_orden_' . $orden['id'],
        'back_urls' => ['success' => $vuelta, 'failure' => $vuelta, 'pending' => $vuelta],
        'notification_url' => gala_public_url('webhook.php'),
        'expires' => true,
        'expiration_date_to' => $expira->format('Y-m-d\TH:i:s.vP'),
        'statement_descriptor' => 'MAITEAM GALA',
    ];
    $host = (string) parse_url($vuelta, PHP_URL_HOST);
    if (!in_array($host, ['localhost', '127.0.0.1'], true)) {
        $payload['auto_return'] = 'approved';
    }

    $data = gala_mp_request('POST', 'https://api.mercadopago.com/checkout/preferences', $payload);
    if (empty($data['init_point'])) {
        throw new RuntimeException('Mercado Pago no devolvió el enlace de pago.');
    }
    db()->prepare('UPDATE gala_ordenes SET mp_preference_id = :p WHERE id = :id')
        ->execute(['p' => $data['id'] ?? null, 'id' => $orden['id']]);

    return (string) $data['init_point'];
}

/**
 * Consulta un pago en Mercado Pago y, si está aprobado y cubre el monto, marca la orden pagada y emite entradas.
 * Devuelve el id de la orden o null si el pago no es de la gala.
 */
function gala_mp_sincronizar(string $paymentId): ?int
{
    if (!preg_match('/^\d{1,30}$/', $paymentId)) {
        return null;
    }
    $pago = gala_mp_request('GET', 'https://api.mercadopago.com/v1/payments/' . $paymentId);
    if (!preg_match('/^gala_orden_(\d+)$/', (string) ($pago['external_reference'] ?? ''), $m)) {
        return null;
    }
    $ordenId = (int) $m[1];

    $pdo = db();
    $recienPagada = false;
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT * FROM gala_ordenes WHERE id = :id FOR UPDATE');
        $s->execute(['id' => $ordenId]);
        $orden = $s->fetch();
        if (!$orden) {
            $pdo->rollBack();
            return null;
        }

        $aprobado = ($pago['status'] ?? '') === 'approved'
            && ($pago['currency_id'] ?? '') === 'CLP'
            && (float) ($pago['transaction_amount'] ?? 0) >= (float) $orden['monto'];

        if ($aprobado && in_array($orden['estado'], ['pending', 'expired', 'rejected'], true)) {
            // Un pago aprobado tras vencer la reserva se respeta: el dinero ya se recibió.
            $pdo->prepare("UPDATE gala_ordenes SET estado = 'paid', paid_at = :ahora, mp_payment_id = :p WHERE id = :id")
                ->execute(['ahora' => gala_ahora(), 'p' => $paymentId, 'id' => $ordenId]);
            $orden['estado'] = 'paid';
            gala_emitir_entradas($pdo, $orden);
            $recienPagada = true;
        } elseif (($pago['status'] ?? '') === 'approved' && !$aprobado) {
            error_log("Gala: pago $paymentId aprobado no cubre la orden $ordenId (monto o moneda distintos)");
        } elseif ($orden['estado'] !== 'paid') {
            $pdo->prepare('UPDATE gala_ordenes SET mp_payment_id = :p WHERE id = :id')
                ->execute(['p' => $paymentId, 'id' => $ordenId]);
        }
        $pdo->commit();
        if ($recienPagada) {
            gala_enviar_correo_entradas($ordenId);
        }

        return $ordenId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function gala_orden_por_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $s = db()->prepare('SELECT o.*, e.nombre AS evento_nombre, e.subtitulo AS evento_subtitulo, e.fecha_hora, e.lugar, e.direccion
        FROM gala_ordenes o JOIN gala_eventos e ON e.id = o.evento_id WHERE o.token = :t');
    $s->execute(['t' => $token]);

    return $s->fetch() ?: null;
}

function gala_entradas_de_orden(int $ordenId): array
{
    $s = db()->prepare('SELECT * FROM gala_entradas WHERE orden_id = :o ORDER BY numero');
    $s->execute(['o' => $ordenId]);

    return $s->fetchAll();
}

function gala_pin_hash(string $pin): string
{
    $secret = (string) env('GALA_PIN_SECRET', '');
    if (strlen($secret) < 16) {
        throw new RuntimeException('Configura GALA_PIN_SECRET (mínimo 16 caracteres) en .env');
    }

    return hash_hmac('sha256', $pin, $secret);
}

function gala_pin_valido(string $pin): bool
{
    return (bool) preg_match('/^\d{6}$/', $pin);
}
