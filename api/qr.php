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

    $options = new QROptions([
        'outputType' => QROutputInterface::GDIMAGE_PNG,
        'outputBase64' => false,
        'scale' => 6,
        'imageTransparent' => false,
    ]);

    $pngBinario = (new QRCode($options))->render($codigo);

    http_response_code(200);
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=3600');
    echo $pngBinario;
    exit;
} catch (Throwable $e) {
    sendError('Error al generar el codigo QR.', 500, ['mensaje' => $e->getMessage()]);
}