<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

use MongoDB\BSON\Document;

$exportDir = __DIR__ . '/exports';
if (!is_dir($exportDir)) {
    mkdir($exportDir, 0775, true);
}

$colecciones = ['usuarios', 'activos', 'tickets'];$resumen = [];

try {
    foreach ($colecciones as $nombre) {$col = getCollection($nombre);$cursor = $col->find([]);$documentosJson = [];

        // Serializa cada documento BSON a Extended JSON compatible con Compass y mongoimport
        foreach ($cursor as$doc) {
            $jsonDoc = Document::fromPHP($doc)->toRelaxedExtendedJSON();
            $documentosJson[] = json_decode($jsonDoc, true, 512, JSON_THROW_ON_ERROR);
        }

        $rutaArchivo = $exportDir . DIRECTORY_SEPARATOR . $nombre . '.json';
        $contenido = json_encode($documentosJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        file_put_contents($rutaArchivo,$contenido . PHP_EOL);

        $resumen[$nombre] = count($documentosJson);
    }

    $salida = [
        'ok' => true,
        'mensaje' => 'Colecciones exportadas correctamente en database/exports/.',
        'totales_exportados' => $resumen,
    ];

    if (PHP_SAPI !== 'cli') {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($salida, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $e) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}