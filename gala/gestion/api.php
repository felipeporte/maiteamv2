<?php

declare(strict_types=1);

require __DIR__ . '/../src/gala.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const GALA_SESION_HORAS = 14;
const GALA_LOGIN_MAX_FALLOS = 10;
const GALA_LOGIN_BLOQUEO_MIN = 5;

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $error, int $status = 400): never
{
    respond(['ok' => false, 'error' => $error], $status);
}

function input(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);

    return is_array($data) ? $data : [];
}

function iniciar_sesion(): void
{
    $dir = sys_get_temp_dir() . '/gala-sesiones';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string) (GALA_SESION_HORAS * 3600));
    ini_set('session.use_strict_mode', '1');
    session_name('gala_gestion');
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_set_cookie_params([
        'lifetime' => GALA_SESION_HORAS * 3600,
        'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function usuario_actual(): ?array
{
    $id = (int) ($_SESSION['uid'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $s = db()->prepare('SELECT id, nombre, rol FROM gala_usuarios WHERE id = :id AND activo = 1');
    $s->execute(['id' => $id]);
    $u = $s->fetch();
    if (!$u) {
        $_SESSION = [];
        return null;
    }

    return $u;
}

/** Exige sesión con alguno de los roles. El admin puede hacer todo. */
function exigir(array $roles): array
{
    $u = usuario_actual();
    if (!$u) {
        fail('Tu sesión terminó. Ingresa tu PIN nuevamente.', 401);
    }
    if ($u['rol'] !== 'admin' && !in_array($u['rol'], $roles, true)) {
        fail('No tienes permiso para esta acción.', 403);
    }

    return $u;
}

function ip_cliente(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'desconocida'), 0, 45);
}

function evento_o_falla(): array
{
    $evento = gala_evento();
    if (!$evento) {
        fail('No hay una gala activa.', 409);
    }

    return $evento;
}

function texto(array $in, string $key, int $max, bool $requerido = true): ?string
{
    $v = trim((string) ($in[$key] ?? ''));
    if ($v === '') {
        if ($requerido) {
            fail("Falta el campo $key.");
        }
        return null;
    }
    if (mb_strlen($v) > $max) {
        fail("El campo $key es demasiado largo.");
    }

    return $v;
}

function sesion_payload(array $u): array
{
    $evento = gala_evento();

    return [
        'ok' => true,
        'usuario' => $u,
        'csrf' => $_SESSION['csrf'],
        'evento' => $evento ? ['id' => (int) $evento['id'], 'nombre' => $evento['nombre'], 'fecha_hora' => $evento['fecha_hora']] : null,
    ];
}

function resumen_puerta(int $eventoId): array
{
    $s = db()->prepare("SELECT
        SUM(estado <> 'anulada') AS emitidas,
        SUM(estado = 'usada') AS ingresadas
        FROM gala_entradas WHERE evento_id = :e");
    $s->execute(['e' => $eventoId]);
    $r = $s->fetch() ?: [];

    return ['emitidas' => (int) ($r['emitidas'] ?? 0), 'ingresadas' => (int) ($r['ingresadas'] ?? 0)];
}

try {
    iniciar_sesion();
    $action = (string) ($_GET['action'] ?? '');
    $metodo = $_SERVER['REQUEST_METHOD'];

    if ($metodo === 'POST' && $action !== 'login') {
        $csrf = (string) ($_SERVER['HTTP_X_CSRF'] ?? '');
        if (empty($_SESSION['csrf']) || !hash_equals((string) $_SESSION['csrf'], $csrf)) {
            fail('Tu sesión terminó. Ingresa tu PIN nuevamente.', 401);
        }
    }

    switch ($action) {
        // ---------------------------------------------------------------- sesión
        case 'login': {
            if ($metodo !== 'POST') {
                fail('Método no permitido', 405);
            }
            $pdo = db();
            $ip = ip_cliente();
            $s = $pdo->prepare('SELECT fallos, bloqueado_hasta FROM gala_login_intentos WHERE ip = :ip');
            $s->execute(['ip' => $ip]);
            $intento = $s->fetch();
            if ($intento && $intento['bloqueado_hasta'] && $intento['bloqueado_hasta'] > gala_ahora()) {
                fail('Demasiados intentos. Espera unos minutos.', 429);
            }

            $pin = (string) (input()['pin'] ?? '');
            $u = null;
            if (gala_pin_valido($pin)) {
                $s = $pdo->prepare('SELECT id, nombre, rol FROM gala_usuarios WHERE pin_hash = :h AND activo = 1');
                $s->execute(['h' => gala_pin_hash($pin)]);
                $u = $s->fetch() ?: null;

                // Primer ingreso: si no hay administradores, GALA_ADMIN_PIN crea el primero.
                $adminPin = (string) env('GALA_ADMIN_PIN', '');
                if (!$u && gala_pin_valido($adminPin) && hash_equals($adminPin, $pin)
                    && (int) $pdo->query("SELECT COUNT(*) FROM gala_usuarios WHERE rol = 'admin' AND activo = 1")->fetchColumn() === 0) {
                    $pdo->prepare("INSERT INTO gala_usuarios (nombre, rol, pin_hash) VALUES ('Administrador', 'admin', :h)")
                        ->execute(['h' => gala_pin_hash($pin)]);
                    $u = ['id' => (int) $pdo->lastInsertId(), 'nombre' => 'Administrador', 'rol' => 'admin'];
                }
            }

            if (!$u) {
                $fallos = (int) ($intento['fallos'] ?? 0) + 1;
                $bloqueo = $fallos >= GALA_LOGIN_MAX_FALLOS ? date('Y-m-d H:i:s', time() + GALA_LOGIN_BLOQUEO_MIN * 60) : null;
                $pdo->prepare('INSERT INTO gala_login_intentos (ip, fallos, bloqueado_hasta) VALUES (:ip, :f, :b)
                    ON DUPLICATE KEY UPDATE fallos = :f2, bloqueado_hasta = :b2')
                    ->execute(['ip' => $ip, 'f' => $bloqueo ? 0 : $fallos, 'b' => $bloqueo, 'f2' => $bloqueo ? 0 : $fallos, 'b2' => $bloqueo]);
                fail('PIN incorrecto.', 401);
            }

            $pdo->prepare('DELETE FROM gala_login_intentos WHERE ip = :ip')->execute(['ip' => $ip]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $u['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            respond(sesion_payload($u));
        }

        case 'logout': {
            $_SESSION = [];
            session_destroy();
            respond(['ok' => true]);
        }

        case 'me': {
            $u = usuario_actual();
            if (!$u) {
                respond(['ok' => true, 'usuario' => null]);
            }
            respond(sesion_payload($u));
        }

        // ---------------------------------------------------------------- puerta
        case 'validar': {
            $u = exigir(['validador']);
            $evento = evento_o_falla();
            $codigo = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) (input()['codigo'] ?? '')));
            if ($codigo === '' || strlen($codigo) > 20) {
                fail('Código inválido.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            $s = $pdo->prepare('SELECT en.*, o.nombre, o.cantidad, u.nombre AS validador
                FROM gala_entradas en JOIN gala_ordenes o ON o.id = en.orden_id
                LEFT JOIN gala_usuarios u ON u.id = en.usada_por
                WHERE en.codigo = :c AND en.evento_id = :e FOR UPDATE');
            $s->execute(['c' => $codigo, 'e' => $evento['id']]);
            $ent = $s->fetch();
            $resultado = ['ok' => true, 'codigo' => $codigo];
            if (!$ent) {
                $resultado += ['resultado' => 'no_existe', 'mensaje' => 'Esta entrada no existe para esta gala.'];
            } elseif ($ent['estado'] === 'anulada') {
                $resultado += ['resultado' => 'anulada', 'mensaje' => 'Entrada anulada.', 'nombre' => $ent['nombre']];
            } elseif ($ent['estado'] === 'usada') {
                $resultado += ['resultado' => 'usada', 'mensaje' => 'Ya ingresó ' . date('H:i', strtotime($ent['usada_at'])) . ($ent['validador'] ? ' · ' . $ent['validador'] : ''), 'nombre' => $ent['nombre']];
            } else {
                $pdo->prepare("UPDATE gala_entradas SET estado = 'usada', usada_at = :a, usada_por = :u WHERE id = :id")
                    ->execute(['a' => gala_ahora(), 'u' => $u['id'], 'id' => $ent['id']]);
                $resultado += ['resultado' => 'valida', 'mensaje' => 'Entrada ' . $ent['numero'] . ' de ' . $ent['cantidad'], 'nombre' => $ent['nombre']];
            }
            $pdo->commit();
            $resultado['resumen'] = resumen_puerta((int) $evento['id']);
            respond($resultado);
        }

        case 'buscar_entradas': {
            exigir(['validador']);
            $evento = evento_o_falla();
            $q = trim((string) ($_GET['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                respond(['ok' => true, 'items' => []]);
            }
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $s = db()->prepare('SELECT en.codigo, en.numero, en.estado, en.usada_at, o.nombre, o.cantidad
                FROM gala_entradas en JOIN gala_ordenes o ON o.id = en.orden_id
                WHERE en.evento_id = :e AND (o.nombre LIKE :q OR o.email LIKE :q2 OR en.codigo LIKE :q3)
                ORDER BY o.nombre, en.numero LIMIT 40');
            $s->execute(['e' => $evento['id'], 'q' => $like, 'q2' => $like, 'q3' => strtoupper($like)]);
            respond(['ok' => true, 'items' => $s->fetchAll()]);
        }

        case 'resumen_puerta': {
            exigir(['validador']);
            respond(['ok' => true, 'resumen' => resumen_puerta((int) evento_o_falla()['id'])]);
        }

        case 'venta_puerta': {
            $u = exigir(['validador']);
            $evento = evento_o_falla();
            $in = input();
            $precio = (int) $evento['precio'];
            if ($precio <= 0) {
                fail('Define el precio de la entrada en Ajustes antes de vender en la puerta.');
            }
            $cantidad = (int) ($in['cantidad'] ?? 0);
            if ($cantidad < 1 || $cantidad > 50) {
                fail('Cantidad entre 1 y 50.');
            }
            $metodoPago = (string) ($in['metodo'] ?? '');
            if (!in_array($metodoPago, ['efectivo', 'tarjeta'], true)) {
                fail('Elige efectivo o tarjeta.');
            }
            $monto = $precio * $cantidad;
            $recibido = null;
            if ($metodoPago === 'efectivo' && isset($in['recibido']) && $in['recibido'] !== '' && $in['recibido'] !== null) {
                $recibido = (int) $in['recibido'];
                if ($recibido < $monto) {
                    fail('El monto recibido es menor que el total.');
                }
            }
            $nombre = texto($in, 'nombre', 120, false) ?? 'Venta en puerta';
            $pdo = db();
            $pdo->beginTransaction();
            $ev = $pdo->prepare('SELECT * FROM gala_eventos WHERE id = :id FOR UPDATE');
            $ev->execute(['id' => $evento['id']]);
            $evento = $ev->fetch();
            if ((int) $evento['cupo'] > 0 && $cantidad > gala_disponibles($evento) && empty($in['sobre_cupo'])) {
                $pdo->rollBack();
                respond(['ok' => false, 'error' => 'Supera el cupo disponible (' . gala_disponibles($evento) . ' libres).', 'confirmar_sobre_cupo' => true], 409);
            }
            $ahora = gala_ahora();
            $orden = [
                'evento_id' => $evento['id'],
                'nombre' => $nombre,
                'cantidad' => $cantidad,
                'monto' => $monto,
                'metodo_pago' => $metodoPago,
                'recibido' => $recibido,
                'token' => bin2hex(random_bytes(16)),
                'creada_por' => $u['id'],
                'paid_at' => $ahora,
            ];
            $pdo->prepare("INSERT INTO gala_ordenes (evento_id, nombre, cantidad, monto, estado, origen, metodo_pago, recibido, token, creada_por, paid_at)
                VALUES (:evento_id, :nombre, :cantidad, :monto, 'paid', 'puerta', :metodo_pago, :recibido, :token, :creada_por, :paid_at)")->execute($orden);
            $orden['id'] = (int) $pdo->lastInsertId();
            gala_emitir_entradas($pdo, $orden);
            // Ingreso directo: quien vende en la puerta deja pasar de inmediato.
            $pdo->prepare("UPDATE gala_entradas SET estado = 'usada', usada_at = :a, usada_por = :u WHERE orden_id = :o")
                ->execute(['a' => $ahora, 'u' => $u['id'], 'o' => $orden['id']]);
            $pdo->commit();
            respond([
                'ok' => true,
                'venta' => ['id' => $orden['id'], 'cantidad' => $cantidad, 'monto' => $monto, 'vuelto' => $recibido !== null ? $recibido - $monto : null],
                'resumen' => resumen_puerta((int) $evento['id']),
            ]);
        }

        case 'mis_ventas_puerta': {
            $u = exigir(['validador']);
            $evento = evento_o_falla();
            $sql = "SELECT o.id, o.nombre, o.cantidad, o.monto, o.metodo_pago, o.recibido, o.estado, o.paid_at, u.nombre AS vendedor
                FROM gala_ordenes o LEFT JOIN gala_usuarios u ON u.id = o.creada_por
                WHERE o.evento_id = :e AND o.origen = 'puerta'";
            $params = ['e' => $evento['id']];
            if ($u['rol'] !== 'admin') {
                $sql .= ' AND o.creada_por = :u';
                $params['u'] = $u['id'];
            }
            $s = db()->prepare($sql . ' ORDER BY o.id DESC LIMIT 100');
            $s->execute($params);
            $items = $s->fetchAll();
            $totales = ['efectivo' => ['n' => 0, 'entradas' => 0, 'total' => 0], 'tarjeta' => ['n' => 0, 'entradas' => 0, 'total' => 0]];
            foreach ($items as $o) {
                if ($o['estado'] === 'paid' && isset($totales[$o['metodo_pago']])) {
                    $totales[$o['metodo_pago']]['n']++;
                    $totales[$o['metodo_pago']]['entradas'] += (int) $o['cantidad'];
                    $totales[$o['metodo_pago']]['total'] += (int) $o['monto'];
                }
            }
            respond(['ok' => true, 'items' => $items, 'totales' => $totales, 'precio' => (int) $evento['precio']]);
        }

        case 'anular_venta_puerta': {
            $u = exigir(['validador']);
            $id = (int) (input()['id'] ?? 0);
            $pdo = db();
            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT * FROM gala_ordenes WHERE id = :id AND origen = 'puerta' FOR UPDATE");
            $s->execute(['id' => $id]);
            $o = $s->fetch();
            if (!$o || $o['estado'] !== 'paid') {
                $pdo->rollBack();
                fail('La venta no existe o ya está anulada.');
            }
            // Quien vende solo anula sus ventas de los últimos 15 minutos; el admin, cualquiera.
            if ($u['rol'] !== 'admin' && ((int) $o['creada_por'] !== (int) $u['id'] || strtotime((string) $o['paid_at']) < time() - 900)) {
                $pdo->rollBack();
                fail('Solo puedes anular tus ventas de los últimos 15 minutos. Pide ayuda a un administrador.', 403);
            }
            $pdo->prepare("UPDATE gala_ordenes SET estado = 'cancelled' WHERE id = :id")->execute(['id' => $id]);
            $pdo->prepare("UPDATE gala_entradas SET estado = 'anulada' WHERE orden_id = :id")->execute(['id' => $id]);
            $pdo->commit();
            respond(['ok' => true, 'resumen' => resumen_puerta((int) $o['evento_id'])]);
        }

        // ---------------------------------------------------------------- casino
        case 'productos': {
            exigir(['cajero']);
            $evento = evento_o_falla();
            $s = db()->prepare('SELECT id, nombre, precio FROM gala_productos WHERE evento_id = :e AND activo = 1 ORDER BY orden, nombre');
            $s->execute(['e' => $evento['id']]);
            respond(['ok' => true, 'items' => $s->fetchAll()]);
        }

        case 'venta': {
            $u = exigir(['cajero']);
            $evento = evento_o_falla();
            $in = input();
            $metodoPago = (string) ($in['metodo'] ?? '');
            if (!in_array($metodoPago, ['efectivo', 'tarjeta'], true)) {
                fail('Elige efectivo o tarjeta.');
            }
            $cantidades = [];
            foreach ((array) ($in['items'] ?? []) as $item) {
                $pid = (int) ($item['id'] ?? 0);
                $cant = (int) ($item['cantidad'] ?? 0);
                if ($pid > 0 && $cant > 0 && $cant <= 200) {
                    $cantidades[$pid] = ($cantidades[$pid] ?? 0) + $cant;
                }
            }
            if (!$cantidades) {
                fail('La venta no tiene productos.');
            }
            $pdo = db();
            $marcas = implode(',', array_fill(0, count($cantidades), '?'));
            $s = $pdo->prepare("SELECT id, nombre, precio FROM gala_productos WHERE evento_id = ? AND activo = 1 AND id IN ($marcas)");
            $s->execute(array_merge([$evento['id']], array_keys($cantidades)));
            $productos = $s->fetchAll();
            if (count($productos) !== count($cantidades)) {
                fail('Un producto ya no está disponible. Recarga la lista.', 409);
            }
            $total = 0;
            foreach ($productos as $p) {
                $total += (int) $p['precio'] * $cantidades[(int) $p['id']];
            }
            $recibido = null;
            if ($metodoPago === 'efectivo' && isset($in['recibido']) && $in['recibido'] !== '' && $in['recibido'] !== null) {
                $recibido = (int) $in['recibido'];
                if ($recibido < $total) {
                    fail('El monto recibido es menor que el total.');
                }
            }

            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO gala_ventas (evento_id, usuario_id, total, metodo, recibido, created_at) VALUES (:e, :u, :t, :m, :r, :c)')
                ->execute(['e' => $evento['id'], 'u' => $u['id'], 't' => $total, 'm' => $metodoPago, 'r' => $recibido, 'c' => gala_ahora()]);
            $ventaId = (int) $pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO gala_venta_items (venta_id, producto_id, nombre, precio_unit, cantidad, subtotal) VALUES (:v, :p, :n, :pu, :c, :s)');
            foreach ($productos as $p) {
                $c = $cantidades[(int) $p['id']];
                $ins->execute(['v' => $ventaId, 'p' => $p['id'], 'n' => $p['nombre'], 'pu' => $p['precio'], 'c' => $c, 's' => (int) $p['precio'] * $c]);
            }
            $pdo->commit();
            respond(['ok' => true, 'venta' => ['id' => $ventaId, 'total' => $total, 'vuelto' => $recibido !== null ? $recibido - $total : null]]);
        }

        case 'mis_ventas': {
            $u = exigir(['cajero']);
            $evento = evento_o_falla();
            $s = db()->prepare("SELECT v.id, v.total, v.metodo, v.anulada, v.created_at,
                GROUP_CONCAT(CONCAT(i.cantidad, '× ', i.nombre) ORDER BY i.id SEPARATOR ', ') AS detalle
                FROM gala_ventas v JOIN gala_venta_items i ON i.venta_id = v.id
                WHERE v.evento_id = :e AND v.usuario_id = :u GROUP BY v.id ORDER BY v.id DESC LIMIT 30");
            $s->execute(['e' => $evento['id'], 'u' => $u['id']]);
            $t = db()->prepare("SELECT metodo, COUNT(*) n, SUM(total) total FROM gala_ventas WHERE evento_id = :e AND usuario_id = :u AND anulada = 0 GROUP BY metodo");
            $t->execute(['e' => $evento['id'], 'u' => $u['id']]);
            respond(['ok' => true, 'items' => $s->fetchAll(), 'totales' => $t->fetchAll()]);
        }

        case 'anular_venta': {
            $u = exigir(['cajero']);
            $id = (int) (input()['id'] ?? 0);
            $s = db()->prepare('SELECT * FROM gala_ventas WHERE id = :id');
            $s->execute(['id' => $id]);
            $v = $s->fetch();
            if (!$v || (int) $v['anulada'] === 1) {
                fail('La venta no existe o ya está anulada.');
            }
            // El cajero solo anula sus ventas de los últimos 15 minutos; el admin, cualquiera.
            if ($u['rol'] !== 'admin' && ((int) $v['usuario_id'] !== (int) $u['id'] || strtotime($v['created_at']) < time() - 900)) {
                fail('Solo puedes anular tus ventas de los últimos 15 minutos. Pide ayuda a un administrador.', 403);
            }
            db()->prepare('UPDATE gala_ventas SET anulada = 1, anulada_por = :u, anulada_at = :a WHERE id = :id')
                ->execute(['u' => $u['id'], 'a' => gala_ahora(), 'id' => $id]);
            respond(['ok' => true]);
        }

        // ---------------------------------------------------------------- admin
        case 'dashboard': {
            exigir(['admin']);
            gala_expirar_pendientes();
            $evento = evento_o_falla();
            $e = (int) $evento['id'];
            $pdo = db();
            $s = $pdo->prepare("SELECT origen, COUNT(*) ordenes, SUM(cantidad) entradas, SUM(monto) monto FROM gala_ordenes WHERE evento_id = :e AND estado = 'paid' GROUP BY origen");
            $s->execute(['e' => $e]);
            $ventasEntradas = $s->fetchAll();
            $s = $pdo->prepare("SELECT metodo_pago AS metodo, COUNT(*) n, SUM(cantidad) entradas, SUM(monto) total FROM gala_ordenes
                WHERE evento_id = :e AND estado = 'paid' AND origen = 'puerta' GROUP BY metodo_pago");
            $s->execute(['e' => $e]);
            $puertaPago = $s->fetchAll();
            $s = $pdo->prepare("SELECT metodo, COUNT(*) n, SUM(total) total FROM gala_ventas WHERE evento_id = :e AND anulada = 0 GROUP BY metodo");
            $s->execute(['e' => $e]);
            $casino = $s->fetchAll();
            $s = $pdo->prepare("SELECT u.nombre, v.metodo, COUNT(*) n, SUM(v.total) total FROM gala_ventas v JOIN gala_usuarios u ON u.id = v.usuario_id
                WHERE v.evento_id = :e AND v.anulada = 0 GROUP BY u.id, v.metodo ORDER BY u.nombre");
            $s->execute(['e' => $e]);
            $porCajero = $s->fetchAll();
            $s = $pdo->prepare("SELECT i.nombre, SUM(i.cantidad) cantidad, SUM(i.subtotal) total FROM gala_venta_items i JOIN gala_ventas v ON v.id = i.venta_id
                WHERE v.evento_id = :e AND v.anulada = 0 GROUP BY i.nombre ORDER BY cantidad DESC");
            $s->execute(['e' => $e]);
            $porProducto = $s->fetchAll();
            respond([
                'ok' => true,
                'evento' => $evento,
                'disponibles' => gala_disponibles($evento),
                'puerta' => resumen_puerta($e),
                'puerta_pago' => $puertaPago,
                'entradas' => $ventasEntradas,
                'casino' => $casino,
                'por_cajero' => $porCajero,
                'por_producto' => $porProducto,
            ]);
        }

        case 'guardar_evento': {
            exigir(['admin']);
            $evento = evento_o_falla();
            $in = input();
            $fecha = trim((string) ($in['fecha_hora'] ?? ''));
            if ($fecha !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $fecha)) {
                fail('Fecha inválida.');
            }
            $datos = [
                'nombre' => texto($in, 'nombre', 160),
                'subtitulo' => texto($in, 'subtitulo', 200, false),
                'fecha_hora' => $fecha !== '' ? str_replace('T', ' ', $fecha) . ':00' : null,
                'lugar' => texto($in, 'lugar', 160, false),
                'direccion' => texto($in, 'direccion', 200, false),
                'precio' => max(0, (int) ($in['precio'] ?? 0)),
                'cupo' => max(0, (int) ($in['cupo'] ?? 0)),
                'max_por_compra' => min(50, max(1, (int) ($in['max_por_compra'] ?? 10))),
                'venta_abierta' => !empty($in['venta_abierta']) ? 1 : 0,
                'id' => $evento['id'],
            ];
            if ($datos['venta_abierta'] && ($datos['precio'] <= 0 || $datos['cupo'] <= 0)) {
                fail('Para abrir la venta define precio y cupo.');
            }
            db()->prepare('UPDATE gala_eventos SET nombre = :nombre, subtitulo = :subtitulo, fecha_hora = :fecha_hora, lugar = :lugar,
                direccion = :direccion, precio = :precio, cupo = :cupo, max_por_compra = :max_por_compra, venta_abierta = :venta_abierta WHERE id = :id')
                ->execute($datos);
            respond(['ok' => true]);
        }

        case 'ordenes': {
            exigir(['admin']);
            gala_expirar_pendientes();
            $evento = evento_o_falla();
            $q = trim((string) ($_GET['q'] ?? ''));
            $estado = (string) ($_GET['estado'] ?? 'paid');
            $sql = 'SELECT o.id, o.nombre, o.email, o.telefono, o.cantidad, o.monto, o.estado, o.origen, o.metodo_pago, o.token, o.created_at, o.paid_at, o.email_enviado_at,
                (SELECT COUNT(*) FROM gala_entradas en WHERE en.orden_id = o.id AND en.estado = \'usada\') AS usadas
                FROM gala_ordenes o WHERE o.evento_id = :e';
            $params = ['e' => $evento['id']];
            if (in_array($estado, ['paid', 'pending', 'expired', 'cancelled', 'rejected'], true)) {
                $sql .= ' AND o.estado = :estado';
                $params['estado'] = $estado;
            }
            if ($q !== '') {
                $sql .= ' AND (o.nombre LIKE :q OR o.email LIKE :q2 OR o.telefono LIKE :q3)';
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
            }
            $sql .= ' ORDER BY o.id DESC LIMIT 200';
            $s = db()->prepare($sql);
            $s->execute($params);
            respond(['ok' => true, 'items' => $s->fetchAll(), 'url_entradas' => gala_public_url('entradas.php?t=')]);
        }

        case 'cortesia': {
            $u = exigir(['admin']);
            $evento = evento_o_falla();
            $in = input();
            $cantidad = (int) ($in['cantidad'] ?? 0);
            if ($cantidad < 1 || $cantidad > 50) {
                fail('Cantidad entre 1 y 50.');
            }
            $email = texto($in, 'email', 160, false);
            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                fail('Correo inválido.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            $ev = $pdo->prepare('SELECT * FROM gala_eventos WHERE id = :id FOR UPDATE');
            $ev->execute(['id' => $evento['id']]);
            $evento = $ev->fetch();
            if ((int) $evento['cupo'] > 0 && $cantidad > gala_disponibles($evento) && empty($in['sobre_cupo'])) {
                $pdo->rollBack();
                respond(['ok' => false, 'error' => 'Supera el cupo disponible.', 'confirmar_sobre_cupo' => true], 409);
            }
            $orden = [
                'evento_id' => $evento['id'],
                'nombre' => texto($in, 'nombre', 120),
                'email' => $email,
                'telefono' => texto($in, 'telefono', 40, false),
                'cantidad' => $cantidad,
                'token' => bin2hex(random_bytes(16)),
                'creada_por' => $u['id'],
                'paid_at' => gala_ahora(),
            ];
            $pdo->prepare("INSERT INTO gala_ordenes (evento_id, nombre, email, telefono, cantidad, monto, estado, origen, token, creada_por, paid_at)
                VALUES (:evento_id, :nombre, :email, :telefono, :cantidad, 0, 'paid', 'cortesia', :token, :creada_por, :paid_at)")->execute($orden);
            $orden['id'] = (int) $pdo->lastInsertId();
            gala_emitir_entradas($pdo, $orden);
            $pdo->commit();
            $enviado = $email !== null && gala_enviar_correo_entradas($orden['id']);
            respond(['ok' => true, 'url' => gala_public_url('entradas.php?t=' . $orden['token']), 'correo_enviado' => $enviado]);
        }

        case 'anular_orden': {
            exigir(['admin']);
            $id = (int) (input()['id'] ?? 0);
            $pdo = db();
            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT * FROM gala_ordenes WHERE id = :id FOR UPDATE");
            $s->execute(['id' => $id]);
            $o = $s->fetch();
            if (!$o || $o['estado'] === 'cancelled') {
                $pdo->rollBack();
                fail('La orden no existe o ya está anulada.');
            }
            $pdo->prepare("UPDATE gala_ordenes SET estado = 'cancelled' WHERE id = :id")->execute(['id' => $id]);
            $pdo->prepare("UPDATE gala_entradas SET estado = 'anulada' WHERE orden_id = :id AND estado = 'valida'")->execute(['id' => $id]);
            $pdo->commit();
            respond(['ok' => true, 'aviso' => $o['origen'] === 'online' && $o['estado'] === 'paid' ? 'Recuerda devolver el dinero desde Mercado Pago si corresponde.' : null]);
        }

        case 'reenviar_correo': {
            exigir(['admin']);
            $id = (int) (input()['id'] ?? 0);
            if (!correo_configurado()) {
                fail('El envío de correo no está configurado en el servidor.', 409);
            }
            try {
                gala_enviar_correo_entradas($id, true);
            } catch (Throwable $e) {
                fail('No se pudo enviar el correo. Revisa la dirección o intenta más tarde.', 502);
            }
            respond(['ok' => true]);
        }

        case 'usuarios': {
            exigir(['admin']);
            respond(['ok' => true, 'items' => db()->query('SELECT id, nombre, rol, activo FROM gala_usuarios ORDER BY activo DESC, rol, nombre')->fetchAll()]);
        }

        case 'guardar_usuario': {
            $yo = exigir(['admin']);
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            $nombre = texto($in, 'nombre', 120);
            $rol = (string) ($in['rol'] ?? '');
            if (!in_array($rol, ['admin', 'validador', 'cajero'], true)) {
                fail('Rol inválido.');
            }
            $activo = !empty($in['activo']) ? 1 : 0;
            $pin = (string) ($in['pin'] ?? '');
            if ($pin !== '' && !gala_pin_valido($pin)) {
                fail('El PIN debe tener 6 dígitos.');
            }
            if ($id === (int) $yo['id'] && (!$activo || $rol !== 'admin')) {
                fail('No puedes quitarte el rol de administrador ni desactivarte.');
            }
            try {
                if ($id > 0) {
                    db()->prepare('UPDATE gala_usuarios SET nombre = :n, rol = :r, activo = :a WHERE id = :id')
                        ->execute(['n' => $nombre, 'r' => $rol, 'a' => $activo, 'id' => $id]);
                    if ($pin !== '') {
                        db()->prepare('UPDATE gala_usuarios SET pin_hash = :h WHERE id = :id')->execute(['h' => gala_pin_hash($pin), 'id' => $id]);
                    }
                } else {
                    if ($pin === '') {
                        fail('Define un PIN de 6 dígitos.');
                    }
                    db()->prepare('INSERT INTO gala_usuarios (nombre, rol, pin_hash, activo) VALUES (:n, :r, :h, :a)')
                        ->execute(['n' => $nombre, 'r' => $rol, 'h' => gala_pin_hash($pin), 'a' => $activo]);
                }
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1062) {
                    fail('Ese PIN ya lo usa otra persona. Elige otro.');
                }
                throw $e;
            }
            respond(['ok' => true]);
        }

        case 'productos_admin': {
            exigir(['admin']);
            $evento = evento_o_falla();
            $s = db()->prepare('SELECT id, nombre, precio, activo, orden FROM gala_productos WHERE evento_id = :e ORDER BY activo DESC, orden, nombre');
            $s->execute(['e' => $evento['id']]);
            respond(['ok' => true, 'items' => $s->fetchAll()]);
        }

        case 'guardar_producto': {
            exigir(['admin']);
            $evento = evento_o_falla();
            $in = input();
            $id = (int) ($in['id'] ?? 0);
            $datos = [
                'n' => texto($in, 'nombre', 80),
                'p' => max(0, (int) ($in['precio'] ?? 0)),
                'a' => !empty($in['activo']) ? 1 : 0,
                'o' => (int) ($in['orden'] ?? 0),
            ];
            if ($datos['p'] <= 0) {
                fail('Define un precio mayor que cero.');
            }
            if ($id > 0) {
                db()->prepare('UPDATE gala_productos SET nombre = :n, precio = :p, activo = :a, orden = :o WHERE id = :id AND evento_id = :e')
                    ->execute($datos + ['id' => $id, 'e' => $evento['id']]);
            } else {
                db()->prepare('INSERT INTO gala_productos (evento_id, nombre, precio, activo, orden) VALUES (:e, :n, :p, :a, :o)')
                    ->execute($datos + ['e' => $evento['id']]);
            }
            respond(['ok' => true]);
        }

        default:
            fail('Acción desconocida', 404);
    }
} catch (Throwable $e) {
    error_log('Gala gestión: ' . $e->getMessage());
    fail('Error interno. Intenta nuevamente.', 500);
}
