<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/response.php';

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

requireMethod('GET');
requireAuth();

$codigo = strtoupper(trim((string) ($_GET['codigo'] ?? '')));

if ($codigo === '') {
    sendError('Debe proporcionar el parametro ?codigo= para generar el QR.', 400);
}

try {
    $activosCol = getCollection('activos');
    $activo = $activosCol->findOne(['codigo' => $codigo]);

    if (!$activo) {
        sendError("No existe ningun activo registrado con el codigo {$codigo}.", 404);
    }

    // Por defecto codifica el codigo plano (HID); con ?modo=url genera enlace directo para camara movil
    $modo = strtolower(trim((string) ($_GET['modo'] ?? 'codigo')));
    $contenidoQr = $codigo;

    if ($modo === 'url') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim((string) ($_GET['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost')));
        $basePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
        $contenidoQr = $scheme . '://' . $host . $basePath . '/public/mobile-qr.html?codigo=' . rawurlencode($codigo);
    }

    $options = new QROptions([
        'outputType' => QROutputInterface::GDIMAGE_PNG,
        'outputBase64' => false,
        'scale' => 6,
        'imageTransparent' => false,
    ]);

    $pngBinario = (new QRCode($options))->render($contenidoQr);

    if (ob_get_length()) {
        ob_end_clean();
    }

    http_response_code(200);
    header('Content-Type: image/png');
    header('Cache-Control: no-cache, must-revalidate');
    echo $pngBinario;
    exit;
} catch (Throwable $e) {
    sendError('Error al generar el codigo QR.', 500, ['mensaje' => $e->getMessage()]);
}
