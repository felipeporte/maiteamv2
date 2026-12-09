<?php

declare(strict_types=1);

// Notificaciones de Mercado Pago. No confiamos en el cuerpo: consultamos el pago a la API.
require __DIR__ . '/src/gala.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$tipo = (string) ($body['type'] ?? $_GET['type'] ?? $_GET['topic'] ?? '');
// PHP convierte "data.id" del query string en "data_id".
$paymentId = (string) ($body['data']['id'] ?? $_GET['data_id'] ?? $_GET['id'] ?? '');

if ($tipo !== 'payment' || $paymentId === '') {
    http_response_code(200);
    exit;
}

try {
    gala_mp_sincronizar($paymentId);
    http_response_code(200);
} catch (Throwable $e) {
    error_log('Gala webhook: ' . $e->getMessage());
    // 500 hace que Mercado Pago reintente más tarde.
    http_response_code(500);
}
