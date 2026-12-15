<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/response.php';

use MongoDB\BSON\UTCDateTime;
use MongoDB\Operation\FindOneAndUpdate;

requireMethod(['GET', 'POST', 'PATCH']);

// Horas maximas de SLA por prioridad definidas en las reglas del negocio
const SLA_HORAS = [
    'Critica' => 2,
    'Alta' => 4,
    'Media' => 12,
    'Baja' => 24,
];

const ESTADOS_TICKET = ['Abierto', 'En Proceso', 'Resuelto', 'Cerrado'];

// Convierte un UTCDateTime de MongoDB a cadena ISO-8601 o null
function formatUtc(?object $date): ?string
{
    return $date instanceof UTCDateTime
        ? $date->toDateTime()->format(DateTimeInterface::ATOM)
        : null;
}

// Calcula el semaforo SLA (verde, amarillo, rojo) y minutos restantes para el frontend
function calcularSemaforoSla(array $ticket): array
{
    $estado = (string) ($ticket['estado'] ?? 'Abierto');
    $creacion = $ticket['fecha_creacion'] ?? null;
    $limite = $ticket['fecha_limite_sla'] ?? null;
    $cierre = $ticket['fecha_cierre'] ?? null;

    if (!($creacion instanceof UTCDateTime) || !($limite instanceof UTCDateTime)) {
        return ['semaforo' => 'verde', 'etiqueta' => 'Sin SLA', 'minutos_restantes' => 0];
    }

    $creacionTs = $creacion->toDateTime()->getTimestamp();
    $limiteTs = $limite->toDateTime()->getTimestamp();

    // Para tickets finalizados evalua si el cierre ocurrio dentro del limite
    if (in_array($estado, ['Resuelto', 'Cerrado'], true)) {
        $cumplido = isset($ticket['sla_cumplido'])
            ? (bool) $ticket['sla_cumplido']
            : ($cierre instanceof UTCDateTime && $cierre->toDateTime()->getTimestamp() <= $limiteTs);

        return [
            'semaforo' => $cumplido ? 'verde' : 'rojo',
            'etiqueta' => $cumplido ? 'Cumplido' : 'Incumplido',
            'minutos_restantes' => 0,
        ];
    }

    $ahoraTs = time();
    $totalSegundos = max(1, $limiteTs - $creacionTs);
    $restantesSegundos = $limiteTs - $ahoraTs;
    $minutosRestantes = (int) round($restantesSegundos / 60);

    if ($restantesSegundos <= 0) {
        return [
            'semaforo' => 'rojo',
            'etiqueta' => 'Vencido',
            'minutos_restantes' => $minutosRestantes,
        ];
    }

    // Marca amarillo cuando queda el 25% o menos del tiempo total de SLA
    if ($restantesSegundos <= ($totalSegundos * 0.25)) {
        return [
            'semaforo' => 'amarillo',
            'etiqueta' => 'Proximo a vencer',
            'minutos_restantes' => $minutosRestantes,
        ];
    }

    return [
        'semaforo' => 'verde',
        'etiqueta' => 'En tiempo',
        'minutos_restantes' => $minutosRestantes,
    ];
}

// Serializa un documento BSON de ticket junto con sus comentarios anidados y estado SLA
function formatTicket(array|object $doc): array
{
    $arr = (array) $doc;
    $comentarios = [];

    if (!empty($arr['comentarios']) && is_iterable($arr['comentarios'])) {
        foreach ($arr['comentarios'] as $c) {
            $cArr = (array) $c;
            $comentarios[] = [
                'autor_email' => (string) ($cArr['autor_email'] ?? ''),
                'autor_nombre' => (string) ($cArr['autor_nombre'] ?? ''),
                'rol' => (string) ($cArr['rol'] ?? ''),
                'mensaje' => (string) ($cArr['mensaje'] ?? ''),
                'fecha' => formatUtc($cArr['fecha'] ?? null),
            ];
        }
    }

    $reportado = isset($arr['reportado_por']) ? (array) $arr['reportado_por'] : null;
    $tecnico = isset($arr['tecnico_asignado']) ? (array) $arr['tecnico_asignado'] : null;

    return [
        'id' => isset($arr['_id']) ? (string) $arr['_id'] : null,
        'codigo_ticket' => (string) ($arr['codigo_ticket'] ?? ''),
        'activo_codigo' => (string) ($arr['activo_codigo'] ?? ''),
        'activo_nombre' => (string) ($arr['activo_nombre'] ?? ''),
        'titulo' => (string) ($arr['titulo'] ?? ''),
        'descripcion' => (string) ($arr['descripcion'] ?? ''),
        'prioridad' => (string) ($arr['prioridad'] ?? 'Media'),
        'sla_horas' => (int) ($arr['sla_horas'] ?? 12),
        'estado' => (string) ($arr['estado'] ?? 'Abierto'),
        'reportado_por' => $reportado,
        'tecnico_asignado' => $tecnico,
        'fecha_creacion' => formatUtc($arr['fecha_creacion'] ?? null),
        'fecha_limite_sla' => formatUtc($arr['fecha_limite_sla'] ?? null),
        'fecha_cierre' => formatUtc($arr['fecha_cierre'] ?? null),
        'sla_cumplido' => $arr['sla_cumplido'] ?? null,
        'sla_detalle' => calcularSemaforoSla($arr),
        'comentarios' => $comentarios,
    ];
}

// Genera el siguiente codigo correlativo anual con formato TCK-YYYY-NNN
function generarCodigoTicket(): string
{
    $anio = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y');
    $prefijo = "TCK-{$anio}-";
    $ticketsCol = getCollection('tickets');

    $ultimo = $ticketsCol->findOne(
        ['codigo_ticket' => ['$regex' => '^' . preg_quote($prefijo, '/')]],
        ['sort' => ['codigo_ticket' => -1], 'projection' => ['codigo_ticket' => 1]]
    );

    $siguiente = 1;
    if ($ultimo !== null && isset($ultimo['codigo_ticket'])) {
        $parteNum = (int) substr((string) $ultimo['codigo_ticket'], strlen($prefijo));
        $siguiente = $parteNum + 1;
    }

    return $prefijo . str_pad((string) $siguiente, 3, '0', STR_PAD_LEFT);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $ticketsCol = getCollection('tickets');
    $activosCol = getCollection('activos');
    $usuariosCol = getCollection('usuarios');

    if ($method === 'GET') {
        $usuario = requireAuth();

        // Consulta puntual de un ticket por su codigo unico
        $codigoTicket = strtoupper(trim((string) ($_GET['codigo_ticket'] ?? '')));
        if ($codigoTicket !== '') {
            $ticket = $ticketsCol->findOne(['codigo_ticket' => $codigoTicket]);
            if ($ticket === null) {
                sendError("No se encontro el ticket {$codigoTicket}.", 404);
            }

            // Un usuario final solo puede consultar sus propios tickets
            $autorEmail = (string) ($ticket['reportado_por']['email'] ?? '');
            if ($usuario['rol'] !== 'admin_tecnico' && $autorEmail !== $usuario['email']) {
                sendError('No tiene permisos para consultar este ticket.', 403);
            }

            sendJson([
                'ok' => true,
                'ticket' => formatTicket($ticket),
            ], 200);
        }

        // Construye filtros segun rol y parametros de consulta
        $filtro = [];
        if ($usuario['rol'] !== 'admin_tecnico') {
            $filtro['reportado_por.email'] = $usuario['email'];
        }
        if (!empty($_GET['estado'])) {
            $filtro['estado'] = trim((string) $_GET['estado']);
        }
        if (!empty($_GET['prioridad'])) {
            $filtro['prioridad'] = trim((string) $_GET['prioridad']);
        }
        if (!empty($_GET['activo_codigo'])) {
            $filtro['activo_codigo'] = strtoupper(trim((string) $_GET['activo_codigo']));
        }
        if (!empty($_GET['tecnico']) && $usuario['rol'] === 'admin_tecnico') {
            $filtro['tecnico_asignado.email'] = strtolower(trim((string) $_GET['tecnico']));
        }

        $cursor = $ticketsCol->find($filtro, ['sort' => ['fecha_creacion' => -1]]);
        $lista = [];
        foreach ($cursor as $doc) {
            $lista[] = formatTicket($doc);
        }

        sendJson([
            'ok' => true,
            'total' => count($lista),
            'tickets' => $lista,
        ], 200);
    }

    if ($method === 'POST') {
        $usuario = requireAuth();
        $input = getJsonInput();

        $activoCodigo = strtoupper(trim((string) ($input['activo_codigo'] ?? '')));
        $titulo = trim((string) ($input['titulo'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $prioridad = trim((string) ($input['prioridad'] ?? 'Media'));

        $errores = [];
        if ($activoCodigo === '') {
            $errores[] = 'El campo activo_codigo es obligatorio.';
        }
        if ($titulo === '') {
            $errores[] = 'El campo titulo es obligatorio.';
        }
        if ($descripcion === '') {
            $errores[] = 'El campo descripcion es obligatorio.';
        }
        if (!array_key_exists($prioridad, SLA_HORAS)) {
            $errores[] = 'Prioridad invalida. Valores permitidos: ' . implode(', ', array_keys(SLA_HORAS)) . '.';
        }

        if ($errores !== []) {
            sendError('Datos de ticket invalidos.', 400, $errores);
        }

        $activo = $activosCol->findOne(['codigo' => $activoCodigo]);
        if ($activo === null) {
            sendError("No existe ningun activo con el codigo {$activoCodigo}.", 404);
        }

        // Permite asignar tecnico desde la creacion solo si el rol es admin_tecnico
        $tecnicoAsignado = null;
        $tecnicoEmail = strtolower(trim((string) ($input['tecnico_email'] ?? '')));
        if ($tecnicoEmail !== '' && $usuario['rol'] === 'admin_tecnico') {
            $tecnicoDoc = $usuariosCol->findOne([
                'email' => $tecnicoEmail,
                'rol' => 'admin_tecnico',
                'activo' => true,
            ]);
            if ($tecnicoDoc === null) {
                sendError("No se encontro un tecnico activo con el correo {$tecnicoEmail}.", 400);
            }
            $tecnicoAsignado = [
                'email' => (string) $tecnicoDoc['email'],
                'nombre' => (string) $tecnicoDoc['nombre'],
            ];
        }

        $slaHoras = SLA_HORAS[$prioridad];
        $ahoraMs = (int) round(microtime(true) * 1000);
        $fechaCreacion = new UTCDateTime($ahoraMs);
        $fechaLimite = new UTCDateTime($ahoraMs + ($slaHoras * 3600 * 1000));

        $nuevoTicket = [
            'codigo_ticket' => generarCodigoTicket(),
            'activo_codigo' => (string) $activo['codigo'],
            'activo_nombre' => (string) $activo['nombre'],
            'titulo' => $titulo,
            'descripcion' => $descripcion,
            'prioridad' => $prioridad,
            'sla_horas' => $slaHoras,
            'estado' => 'Abierto',
            'reportado_por' => [
                'email' => $usuario['email'],
                'nombre' => $usuario['nombre'],
            ],
            'tecnico_asignado' => $tecnicoAsignado,
            'fecha_creacion' => $fechaCreacion,
            'fecha_limite_sla' => $fechaLimite,
            'fecha_cierre' => null,
            'sla_cumplido' => null,
            'comentarios' => [
                [
                    'autor_email' => $usuario['email'],
                    'autor_nombre' => $usuario['nombre'],
                    'rol' => $usuario['rol'],
                    'mensaje' => 'Ticket registrado: ' . $descripcion,
                    'fecha' => $fechaCreacion,
                ],
            ],
        ];

        $res = $ticketsCol->insertOne($nuevoTicket);
        $nuevoTicket['_id'] = $res->getInsertedId();

        sendJson([
            'ok' => true,
            'mensaje' => 'Ticket creado correctamente.',
            'ticket' => formatTicket($nuevoTicket),
        ], 201);
    }

    if ($method === 'PATCH') {
        $usuario = requireAuth();
        $input = getJsonInput();

        $codigoTicket = strtoupper(trim((string) ($input['codigo_ticket'] ?? ($_GET['codigo_ticket'] ?? ''))));
        if ($codigoTicket === '') {
            sendError('Debe indicar codigo_ticket para actualizar.', 400);
        }

        $ticketActual = $ticketsCol->findOne(['codigo_ticket' => $codigoTicket]);
        if ($ticketActual === null) {
            sendError("No se encontro el ticket {$codigoTicket}.", 404);
        }

        $esAdmin = ($usuario['rol'] === 'admin_tecnico');
        $autorEmail = (string) ($ticketActual['reportado_por']['email'] ?? '');

        if (!$esAdmin && $autorEmail !== $usuario['email']) {
            sendError('No tiene permisos para modificar este ticket.', 403);
        }

        $setFields = [];
        $pushFields = [];

        // Cambio de estado y evaluacion automatica de cumplimiento de SLA (solo admin_tecnico)
        if (array_key_exists('estado', $input)) {
            if (!$esAdmin) {
                sendError('Solo un tecnico o administrador puede cambiar el estado del ticket.', 403);
            }
            $nuevoEstado = trim((string) $input['estado']);
            if (!in_array($nuevoEstado, ESTADOS_TICKET, true)) {
                sendError('Estado invalido. Permitidos: ' . implode(', ', ESTADOS_TICKET) . '.', 400);
            }

            $setFields['estado'] = $nuevoEstado;

            if (in_array($nuevoEstado, ['Resuelto', 'Cerrado'], true)) {
                $fechaCierre = $ticketActual['fecha_cierre'] instanceof UTCDateTime
                    ? $ticketActual['fecha_cierre']
                    : new UTCDateTime();
                $fechaLimite = $ticketActual['fecha_limite_sla'] ?? null;
                $slaCumplido = $fechaLimite instanceof UTCDateTime
                    ? ($fechaCierre->toDateTime() <= $fechaLimite->toDateTime())
                    : true;

                $setFields['fecha_cierre'] = $fechaCierre;
                $setFields['sla_cumplido'] = $slaCumplido;
            } else {
                // Si se reabre el ticket se limpia la marca de cierre para reanudar el SLA
                $setFields['fecha_cierre'] = null;
                $setFields['sla_cumplido'] = null;
            }
        }

        // Asignacion o reasignacion de tecnico (solo admin_tecnico)
        if (array_key_exists('tecnico_email', $input)) {
            if (!$esAdmin) {
                sendError('Solo un tecnico o administrador puede asignar tickets.', 403);
            }
            $tecnicoEmail = strtolower(trim((string) $input['tecnico_email']));
            if ($tecnicoEmail === '') {
                $setFields['tecnico_asignado'] = null;
            } else {
                $tecnicoDoc = $usuariosCol->findOne([
                    'email' => $tecnicoEmail,
                    'rol' => 'admin_tecnico',
                    'activo' => true,
                ]);
                if ($tecnicoDoc === null) {
                    sendError("No se encontro un tecnico activo con el correo {$tecnicoEmail}.", 400);
                }
                $setFields['tecnico_asignado'] = [
                    'email' => (string) $tecnicoDoc['email'],
                    'nombre' => (string) $tecnicoDoc['nombre'],
                ];
            }
        }

        // Insercion de comentario anidado dentro del arreglo comentarios del documento
        if (array_key_exists('comentario', $input)) {
            $mensaje = trim((string) $input['comentario']);
            if ($mensaje === '') {
                sendError('El comentario no puede estar vacio.', 400);
            }
            $pushFields['comentarios'] = [
                'autor_email' => $usuario['email'],
                'autor_nombre' => $usuario['nombre'],
                'rol' => $usuario['rol'],
                'mensaje' => $mensaje,
                'fecha' => new UTCDateTime(),
            ];
        }

        if ($setFields === [] && $pushFields === []) {
            sendError('Debe enviar al menos un campo valido: estado, tecnico_email o comentario.', 400);
        }

        $operacion = [];
        if ($setFields !== []) {
            $operacion['$set'] = $setFields;
        }
        if ($pushFields !== []) {
            $operacion['$push'] = $pushFields;
        }

        $actualizado = $ticketsCol->findOneAndUpdate(
            ['codigo_ticket' => $codigoTicket],
            $operacion,
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER]
        );

        sendJson([
            'ok' => true,
            'mensaje' => 'Ticket actualizado correctamente.',
            'ticket' => formatTicket($actualizado),
        ], 200);
    }
} catch (Throwable $e) {
    sendError('Error interno en el modulo de tickets.', 500, ['mensaje' => $e->getMessage()]);
}
