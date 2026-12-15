<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;

// Carga las variables de entorno una sola vez desde la raiz del proyecto
function loadEnv(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }

    $dotenv = Dotenv::createImmutable(dirname(__DIR__));
    $dotenv->safeLoad();
    $loaded = true;
}

// Reutiliza una unica instancia de conexion a MongoDB Atlas por peticion HTTP
function getDatabase(): Database
{
    static $database = null;
    if ($database !== null) {
        return $database;
    }

    loadEnv();

    $uri = $_ENV['MONGO_URI'] ?? getenv('MONGO_URI') ?: '';
    $dbName = $_ENV['MONGO_DB'] ?? getenv('MONGO_DB') ?: '';

    if ($uri === '' || $dbName === '') {
        throw new RuntimeException('Faltan MONGO_URI o MONGO_DB en el archivo .env.');
    }

    $client = new Client($uri);
    $database = $client->selectDatabase($dbName);

    return $database;
}

// Atajo tipado para obtener cualquier coleccion sin repetir la seleccion de base
function getCollection(string $collectionName): Collection
{
    return getDatabase()->selectCollection($collectionName);
}
