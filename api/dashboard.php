<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/response.php';

use MongoDB\BSON\UTCDateTime;

requireMethod('GET');
requireRole('admin_tecnico');

try {
    $ticketsCol = getCollection('tickets');
    $activosCol = getCollection('activos');
    $usuariosCol = getCollection('usuarios');
    $ahoraUtc = new UTCDateTime();

    // Pipeline 1 (Grafico Dona): distribucion de tickets por estado
    $pipelineEstados = [
        [
            '$group' => [
                '_id' => '$estado',
                'total' => ['$sum' => 1],
            ],
        ],
        [
            '$project' => [
                '_id' => 0,
                'estado' => '$_id',
                'total' => 1,
            ],
        ],
        ['$sort' => ['total' => -1]],
    ];
    $ticketsPorEstado = iterator_to_array($ticketsCol->aggregate($pipelineEstados), false);

    // Pipeline 2 (Grafico Barras): carga de tickets atendidos por tecnico
    $pipelineTecnicos = [
        [
            '$group' => [
                '_id' => [
                    'nombre' => ['$ifNull' => ['$tecnico_asignado.nombre', 'Sin asignar']],
                    'email' => ['$ifNull' => ['$tecnico_asignado.email', '']],
                ],
                'total' => ['$sum' => 1],
                'activos' => [
                    '$sum' => [
                        '$cond' => [
                            ['$in' => ['$estado', ['Abierto', 'En Proceso']]],
                            1,
                            0,
                        ],
                    ],
                ],
                'resueltos_cerrados' => [
                    '$sum' => [
                        '$cond' => [
                            ['$in' => ['$estado', ['Resuelto', 'Cerrado']]],
                            1,
                            0,
                        ],
                    ],
                ],
            ],
        ],
        [
            '$project' => [
                '_id' => 0,
                'tecnico' => '$_id.nombre',
                'email' => '$_id.email',
                'total' => 1,
                'activos' => 1,
                'resueltos_cerrados' => 1,
            ],
        ],
        ['$sort' => ['total' => -1]],
    ];
    $cargaPorTecnico = iterator_to_array($ticketsCol->aggregate($pipelineTecnicos), false);

    // Pipeline 3 (Grafico Lineas/Barras): cumplimiento vs incumplimiento de SLA por semana ISO
    $pipelineSlaSemanal = [
        [
            '$project' => [
                'semana' => [
                    '$dateToString' => [
                        'format' => '%G-W%V',
                        'date' => '$fecha_creacion',
                    ],
                ],
                'cumplido' => [
                    '$cond' => [
                        ['$in' => ['$estado', ['Resuelto', 'Cerrado']]],
                        [
                            '$cond' => [
                                ['$eq' => ['$sla_cumplido', true]],
                                true,
                                false,
                            ],
                        ],
                        ['$gte' => ['$fecha_limite_sla', $ahoraUtc]],
                    ],
                ],
            ],
        ],
        [
            '$group' => [
                '_id' => '$semana',
                'cumplidos' => ['$sum' => ['$cond' => ['$cumplido', 1, 0]]],
                'incumplidos' => ['$sum' => ['$cond' => ['$cumplido', 0, 1]]],
                'total' => ['$sum' => 1],
            ],
        ],
        [
            '$project' => [
                '_id' => 0,
                'semana' => '$_id',
                'cumplidos' => 1,
                'incumplidos' => 1,
                'total' => 1,
            ],
        ],
        ['$sort' => ['semana' => 1]],
    ];
    $slaSemanal = iterator_to_array($ticketsCol->aggregate($pipelineSlaSemanal), false);

    // Pipeline 4 (Tarjetas KPI): resumen global de SLA y tickets activos calculado en MongoDB
    $pipelineKpis = [
        [
            '$project' => [
                'es_activo' => ['$in' => ['$estado', ['Abierto', 'En Proceso']]],
                'es_vencido_activo' => [
                    '$and' => [
                        ['$in' => ['$estado', ['Abierto', 'En Proceso']]],
                        ['$lt' => ['$fecha_limite_sla', $ahoraUtc]],
                    ],
                ],
                'es_cerrado' => ['$in' => ['$estado', ['Resuelto', 'Cerrado']]],
                'es_sla_cumplido' => ['$eq' => ['$sla_cumplido', true]],
            ],
        ],
        [
            '$group' => [
                '_id' => null,
                'total_tickets' => ['$sum' => 1],
                'tickets_activos' => ['$sum' => ['$cond' => ['$es_activo', 1, 0]]],
                'activos_vencidos' => ['$sum' => ['$cond' => ['$es_vencido_activo', 1, 0]]],
                'tickets_cerrados' => ['$sum' => ['$cond' => ['$es_cerrado', 1, 0]]],
                'cerrados_en_sla' => [
                    '$sum' => [
                        '$cond' => [
                            ['$and' => ['$es_cerrado', '$es_sla_cumplido']],
                            1,
                            0,
                        ],
                    ],
                ],
            ],
        ],
        [
            '$project' => [
                '_id' => 0,
                'total_tickets' => 1,
                'tickets_activos' => 1,
                'activos_vencidos' => 1,
                'tickets_cerrados' => 1,
                'porcentaje_cumplimiento_sla' => [
                    '$cond' => [
                        ['$gt' => ['$tickets_cerrados', 0]],
                        [
                            '$round' => [
                                [
                                    '$multiply' => [
                                        ['$divide' => ['$cerrados_en_sla', '$tickets_cerrados']],
                                        100,
                                    ],
                                ],
                                1,
                            ],
                        ],
                        0,
                    ],
                ],
            ],
        ],
    ];
    $kpisCursor = iterator_to_array($ticketsCol->aggregate($pipelineKpis), false);
    $kpis = $kpisCursor[0] ?? [
        'total_tickets' => 0,
        'tickets_activos' => 0,
        'activos_vencidos' => 0,
        'tickets_cerrados' => 0,
        'porcentaje_cumplimiento_sla' => 0,
    ];

    // Lista de tecnicos activos para los selectores de asignacion del frontend
    $cursorTec = $usuariosCol->find(
        ['rol' => 'admin_tecnico', 'activo' => true],
        ['projection' => ['nombre' => 1, 'email' => 1, 'departamento' => 1], 'sort' => ['nombre' => 1]]
    );
    $tecnicosDisponibles = [];
    foreach ($cursorTec as $t) {
        $tecnicosDisponibles[] = [
            'nombre' => (string) $t['nombre'],
            'email' => (string) $t['email'],
            'departamento' => (string) ($t['departamento'] ?? ''),
        ];
    }

    sendJson([
        'ok' => true,
        'resumen' => [
            'total_activos' => $activosCol->countDocuments(),
            'kpis' => $kpis,
        ],
        'graficos' => [
            'tickets_por_estado' => $ticketsPorEstado,
            'carga_por_tecnico' => $cargaPorTecnico,
            'sla_semanal' => $slaSemanal,
        ],
        'tecnicos' => $tecnicosDisponibles,
    ], 200);
} catch (Throwable $e) {
    sendError('Error interno al calcular las metricas del dashboard.', 500, ['mensaje' => $e->getMessage()]);
}
