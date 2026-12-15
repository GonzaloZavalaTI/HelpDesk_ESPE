<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/response.php';

use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\BulkWriteException;

requireMethod(['GET', 'POST', 'PUT', 'DELETE']);

// Convierte un documento BSON de activo a un array JSON limpio
function formatActivo(array|object $doc): array
{
    $arr = (array) $doc;
    $fecha = $arr['fecha_registro'] ?? null;

    return [
        'id' => isset($arr['_id']) ? (string) $arr['_id'] : null,
        'codigo' => (string) ($arr['codigo'] ?? ''),
        'nombre' => (string) ($arr['nombre'] ?? ''),
        'tipo' => (string) ($arr['tipo'] ?? ''),
        'marca' => (string) ($arr['marca'] ?? ''),
        'modelo' => (string) ($arr['modelo'] ?? ''),
        'serie' => (string) ($arr['serie'] ?? ''),
        'ubicacion' => (string) ($arr['ubicacion'] ?? ''),
        'estado' => (string) ($arr['estado'] ?? 'Operativo'),
        'fecha_registro' => $fecha instanceof UTCDateTime
            ? $fecha->toDateTime()->format(DateTimeInterface::ATOM)
            : null,
        'qr_url' => 'api/qr.php?codigo=' . rawurlencode((string) ($arr['codigo'] ?? '')),
    ];
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$estadosValidos = ['Operativo', 'En Mantenimiento', 'Dado de Baja'];

try {
    $activosCol = getCollection('activos');

    // =========================================================
    // GET: Listar todos o consultar uno por ?codigo=ACT-...
    // =========================================================
    if ($method === 'GET') {
        requireAuth();

        $codigo = strtoupper(trim((string) ($_GET['codigo'] ?? '')));

        if ($codigo !== '') {
            $activo = $activosCol->findOne(['codigo' => $codigo]);
            if (!$activo) {
                sendError("No se encontro ningun activo con el codigo {$codigo}.", 404);
            }

            // Historial de fallas (tickets) del equipo para precarga del escaner QR
            $ticketsCol = getCollection('tickets');
            $cursorTickets = $ticketsCol->find(
                ['activo_codigo' => $codigo],
                ['sort' => ['fecha_creacion' => -1], 'limit' => 20]
            );

            $historial = [];
            foreach ($cursorTickets as $t) {
                $historial[] = [
                    'codigo_ticket' => (string) ($t['codigo_ticket'] ?? ''),
                    'titulo' => (string) ($t['titulo'] ?? ''),
                    'prioridad' => (string) ($t['prioridad'] ?? ''),
                    'estado' => (string) ($t['estado'] ?? ''),
                    'fecha_creacion' => ($t['fecha_creacion'] ?? null) instanceof UTCDateTime
                        ? $t['fecha_creacion']->toDateTime()->format(DateTimeInterface::ATOM)
                        : null,
                ];
            }

            sendJson([
                'ok' => true,
                'activo' => formatActivo($activo),
                'historial_tickets' => $historial,
            ], 200);
        }

        // Filtro opcional por tipo o estado
        $filtro = [];
        if (!empty($_GET['tipo'])) {
            $filtro['tipo'] = trim((string) $_GET['tipo']);
        }
        if (!empty($_GET['estado'])) {
            $filtro['estado'] = trim((string) $_GET['estado']);
        }

        $cursor = $activosCol->find($filtro, ['sort' => ['fecha_registro' => -1]]);
        $lista = [];
        foreach ($cursor as $doc) {
            $lista[] = formatActivo($doc);
        }

        sendJson([
            'ok' => true,
            'total' => count($lista),
            'activos' => $lista,
        ], 200);
    }

    // =========================================================
    // POST: Registrar nuevo activo (Solo admin_tecnico) -> 201
    // =========================================================
    if ($method === 'POST') {
        requireRole('admin_tecnico');

        $input = getJsonInput();
        $codigo = strtoupper(trim((string) ($input['codigo'] ?? '')));
        $nombre = trim((string) ($input['nombre'] ?? ''));
        $tipo = trim((string) ($input['tipo'] ?? ''));
        $marca = trim((string) ($input['marca'] ?? ''));
        $modelo = trim((string) ($input['modelo'] ?? ''));
        $serie = trim((string) ($input['serie'] ?? ''));
        $ubicacion = trim((string) ($input['ubicacion'] ?? ''));
        $estado = trim((string) ($input['estado'] ?? 'Operativo'));

        $errores = [];
        if ($codigo === '') {
            $errores[] = 'El campo codigo es obligatorio (ej. ACT-LAB01-050).';
        }
        if ($nombre === '') {
            $errores[] = 'El campo nombre es obligatorio.';
        }
        if ($tipo === '') {
            $errores[] = 'El campo tipo es obligatorio.';
        }
        if ($ubicacion === '') {
            $errores[] = 'El campo ubicacion es obligatorio.';
        }
        if (!in_array($estado, $estadosValidos, true)) {
            $errores[] = 'Estado invalido. Valores permitidos: ' . implode(', ', $estadosValidos) . '.';
        }

        if ($errores !== []) {
            sendError('Datos de activo invalidos.', 400, $errores);
        }

        $nuevoDoc = [
            'codigo' => $codigo,
            'nombre' => $nombre,
            'tipo' => $tipo,
            'marca' => $marca,
            'modelo' => $modelo,
            'serie' => $serie,
            'ubicacion' => $ubicacion,
            'estado' => $estado,
            'fecha_registro' => new UTCDateTime(),
        ];

        try {
            $res = $activosCol->insertOne($nuevoDoc);
            $nuevoDoc['_id'] = $res->getInsertedId();

            sendJson([
                'ok' => true,
                'mensaje' => 'Activo registrado correctamente.',
                'activo' => formatActivo($nuevoDoc),
            ], 201);
        } catch (BulkWriteException $e) {
            if ($e->getCode() === 11000) {
                sendError("Ya existe un activo registrado con el codigo {$codigo}.", 409);
            }
            throw $e;
        }
    }

    // =========================================================
    // PUT: Actualizar activo por codigo (Solo admin_tecnico)
    // =========================================================
    if ($method === 'PUT') {
        requireRole('admin_tecnico');

        $input = getJsonInput();
        $codigo = strtoupper(trim((string) ($input['codigo'] ?? ($_GET['codigo'] ?? ''))));

        if ($codigo === '') {
            sendError('Debe especificar el codigo del activo a actualizar.', 400);
        }

        $camposPermitidos = ['nombre', 'tipo', 'marca', 'modelo', 'serie', 'ubicacion', 'estado'];
        $actualizacion = [];

        foreach ($camposPermitidos as $campo) {
            if (array_key_exists($campo, $input)) {
                $valor = trim((string) $input[$campo]);
                if ($campo === 'estado' && !in_array($valor, $estadosValidos, true)) {
                    sendError('Estado invalido. Valores permitidos: ' . implode(', ', $estadosValidos) . '.', 400);
                }
                $actualizacion[$campo] = $valor;
            }
        }

        if ($actualizacion === []) {
            sendError('No se enviaron campos validos para actualizar.', 400);
        }

        $res = $activosCol->updateOne(
            ['codigo' => $codigo],
            ['$set' => $actualizacion]
        );

        if ($res->getMatchedCount() === 0) {
            sendError("No se encontro el activo {$codigo}.", 404);
        }

        $actualizado = $activosCol->findOne(['codigo' => $codigo]);

        sendJson([
            'ok' => true,
            'mensaje' => 'Activo actualizado correctamente.',
            'activo' => formatActivo($actualizado),
        ], 200);
    }

    // =========================================================
    // DELETE: Eliminar activo por codigo (Solo admin_tecnico)
    // =========================================================
    if ($method === 'DELETE') {
        requireRole('admin_tecnico');

        $input = getJsonInput();
        $codigo = strtoupper(trim((string) ($_GET['codigo'] ?? ($input['codigo'] ?? ''))));

        if ($codigo === '') {
            sendError('Debe especificar el codigo del activo a eliminar.', 400);
        }

        $res = $activosCol->deleteOne(['codigo' => $codigo]);

        if ($res->getDeletedCount() === 0) {
            sendError("No se encontro el activo {$codigo}.", 404);
        }

        sendJson([
            'ok' => true,
            'mensaje' => "Activo {$codigo} eliminado correctamente.",
        ], 200);
    }
} catch (Throwable $e) {
    sendError('Error interno en el modulo de activos.', 500, ['mensaje' => $e->getMessage()]);
}