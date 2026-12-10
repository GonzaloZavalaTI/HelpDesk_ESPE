<?php
require_once __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;
use MongoDB\Client;

header('Content-Type: application/json; charset=utf-8');

try {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    $client = new Client($_ENV['MONGO_URI']);
    $db = $client->selectDatabase($_ENV['MONGO_DB']);

    // Envía un ping real al clúster en Atlas
    $db->command(['ping' => 1]);

    echo json_encode([
        'ok' => true,
        'mensaje' => 'Conexión exitosa a MongoDB Atlas',
        'base_de_datos' => $_ENV['MONGO_DB']
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage()
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
