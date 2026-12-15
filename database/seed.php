<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

use MongoDB\BSON\UTCDateTime;

// Convierte un desplazamiento relativo en horas o dias a UTCDateTime de MongoDB
function makeUtcDate(string $modifier): UTCDateTime
{
    $dt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $shifted = $dt->modify($modifier);
    return new UTCDateTime($shifted->getTimestamp() * 1000);
}

// Calcula la fecha limite de SLA sumando las horas segun prioridad
function makeSlaLimit(UTCDateTime $createdAt, int $slaHours): UTCDateTime
{
    $ms = (int) $createdAt->toDateTime()->getTimestamp() * 1000;
    return new UTCDateTime($ms + ($slaHours * 3600 * 1000));
}

// Genera un documento de comentario anidado con marca de tiempo consistente
function makeComment(string $email, string $nombre, string $rol, string $mensaje, string $modifier): array
{
    return [
        'autor_email' => $email,
        'autor_nombre' => $nombre,
        'rol' => $rol,
        'mensaje' => $mensaje,
        'fecha' => makeUtcDate($modifier),
    ];
}

// Mapa oficial de horas de SLA por prioridad segun los requisitos del proyecto
$slaHorasPorPrioridad = [
    'Critica' => 2,
    'Alta' => 4,
    'Media' => 12,
    'Baja' => 24,
];

try {
    $usuariosCol = getCollection('usuarios');
    $activosCol = getCollection('activos');
    $ticketsCol = getCollection('tickets');

    // Indices unicos para garantizar idempotencia y acelerar busquedas por codigo QR
    $usuariosCol->createIndex(['email' => 1], ['unique' => true]);
    $activosCol->createIndex(['codigo' => 1], ['unique' => true]);
    $ticketsCol->createIndex(['codigo_ticket' => 1], ['unique' => true]);

    // Usuarios semilla cubriendo los 2 roles (admin_tecnico y usuario_final)
    $usuarios = [
        [
            'nombre' => 'Carlos Mendoza',
            'email' => 'admin@espe.edu.ec',
            'password' => password_hash('Admin123*', PASSWORD_DEFAULT),
            'rol' => 'admin_tecnico',
            'departamento' => 'Soporte TI',
            'activo' => true,
            'fecha_creacion' => makeUtcDate('-30 days'),
        ],
        [
            'nombre' => 'Andrea Morales',
            'email' => 'tecnico1@espe.edu.ec',
            'password' => password_hash('Tecnico123*', PASSWORD_DEFAULT),
            'rol' => 'admin_tecnico',
            'departamento' => 'Soporte TI',
            'activo' => true,
            'fecha_creacion' => makeUtcDate('-28 days'),
        ],
        [
            'nombre' => 'Luis Paredes',
            'email' => 'tecnico2@espe.edu.ec',
            'password' => password_hash('Tecnico123*', PASSWORD_DEFAULT),
            'rol' => 'admin_tecnico',
            'departamento' => 'Redes y Hardware',
            'activo' => true,
            'fecha_creacion' => makeUtcDate('-25 days'),
        ],
        [
            'nombre' => 'Maria Fernanda Ruiz',
            'email' => 'docente@espe.edu.ec',
            'password' => password_hash('Usuario123*', PASSWORD_DEFAULT),
            'rol' => 'usuario_final',
            'departamento' => 'Ciencias de la Computacion',
            'activo' => true,
            'fecha_creacion' => makeUtcDate('-20 days'),
        ],
        [
            'nombre' => 'Diego Salazar',
            'email' => 'estudiante@espe.edu.ec',
            'password' => password_hash('Usuario123*', PASSWORD_DEFAULT),
            'rol' => 'usuario_final',
            'departamento' => 'Laboratorio Redes',
            'activo' => true,
            'fecha_creacion' => makeUtcDate('-18 days'),
        ],
    ];

    $usuariosInsertados = 0;
    foreach ($usuarios as $u) {
        $res = $usuariosCol->updateOne(
            ['email' => $u['email']],
            ['$setOnInsert' => $u],
            ['upsert' => true]
        );
        $usuariosInsertados += $res->getUpsertedCount();
    }

    // 10 activos TI variados para pruebas de CRUD y generacion/lectura de QR
    $activos = [
        [
            'codigo' => 'ACT-LAB01-045',
            'nombre' => 'Proyector Epson PowerLite X49',
            'tipo' => 'Proyector',
            'marca' => 'Epson',
            'modelo' => 'PowerLite X49',
            'serie' => 'EPS-X49-0045',
            'ubicacion' => 'Edificio A - Laboratorio 01',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-60 days'),
        ],
        [
            'codigo' => 'ACT-LAB01-012',
            'nombre' => 'Laptop Dell Latitude 5430',
            'tipo' => 'Laptop',
            'marca' => 'Dell',
            'modelo' => 'Latitude 5430',
            'serie' => 'DLL-5430-0012',
            'ubicacion' => 'Edificio A - Laboratorio 01',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-58 days'),
        ],
        [
            'codigo' => 'ACT-LAB02-008',
            'nombre' => 'Switch Cisco Catalyst 2960-X',
            'tipo' => 'Switch',
            'marca' => 'Cisco',
            'modelo' => 'Catalyst 2960-X',
            'serie' => 'CSC-2960-0008',
            'ubicacion' => 'Edificio B - Rack Laboratorio 02',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-55 days'),
        ],
        [
            'codigo' => 'ACT-ADM01-003',
            'nombre' => 'Impresora HP LaserJet Pro M404dn',
            'tipo' => 'Impresora',
            'marca' => 'HP',
            'modelo' => 'LaserJet Pro M404dn',
            'serie' => 'HPL-404-0003',
            'ubicacion' => 'Bloque Administrativo - Secretaria',
            'estado' => 'En Mantenimiento',
            'fecha_registro' => makeUtcDate('-50 days'),
        ],
        [
            'codigo' => 'ACT-LAB02-019',
            'nombre' => 'Laptop Lenovo ThinkPad E14 Gen 4',
            'tipo' => 'Laptop',
            'marca' => 'Lenovo',
            'modelo' => 'ThinkPad E14 Gen 4',
            'serie' => 'LNV-E14-0019',
            'ubicacion' => 'Edificio B - Laboratorio 02',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-48 days'),
        ],
        [
            'codigo' => 'ACT-AUL03-021',
            'nombre' => 'Proyector BenQ MX560',
            'tipo' => 'Proyector',
            'marca' => 'BenQ',
            'modelo' => 'MX560',
            'serie' => 'BNQ-560-0021',
            'ubicacion' => 'Edificio C - Aula 302',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-45 days'),
        ],
        [
            'codigo' => 'ACT-RED01-004',
            'nombre' => 'Switch Aruba 2530-24G',
            'tipo' => 'Switch',
            'marca' => 'Aruba',
            'modelo' => '2530-24G',
            'serie' => 'ARB-2530-0004',
            'ubicacion' => 'Centro de Datos - Piso 1',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-42 days'),
        ],
        [
            'codigo' => 'ACT-BIB01-011',
            'nombre' => 'Impresora Epson EcoTank L6270',
            'tipo' => 'Impresora',
            'marca' => 'Epson',
            'modelo' => 'EcoTank L6270',
            'serie' => 'EPS-6270-0011',
            'ubicacion' => 'Biblioteca General - Planta Baja',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-40 days'),
        ],
        [
            'codigo' => 'ACT-LAB03-030',
            'nombre' => 'Laptop HP ProBook 450 G9',
            'tipo' => 'Laptop',
            'marca' => 'HP',
            'modelo' => 'ProBook 450 G9',
            'serie' => 'HPP-450-0030',
            'ubicacion' => 'Edificio C - Laboratorio 03',
            'estado' => 'En Mantenimiento',
            'fecha_registro' => makeUtcDate('-35 days'),
        ],
        [
            'codigo' => 'ACT-AUD01-002',
            'nombre' => 'Proyector Optoma X371',
            'tipo' => 'Proyector',
            'marca' => 'Optoma',
            'modelo' => 'X371',
            'serie' => 'OPT-371-0002',
            'ubicacion' => 'Auditorio Principal',
            'estado' => 'Operativo',
            'fecha_registro' => makeUtcDate('-32 days'),
        ],
    ];

    $activosInsertados = 0;
    foreach ($activos as $a) {
        $res = $activosCol->updateOne(
            ['codigo' => $a['codigo']],
            ['$setOnInsert' => $a],
            ['upsert' => true]
        );
        $activosInsertados += $res->getUpsertedCount();
    }

    // Referencias rapidas de usuarios para construir los 15 tickets
    $tecCarlos = ['email' => 'admin@espe.edu.ec', 'nombre' => 'Carlos Mendoza'];
    $tecAndrea = ['email' => 'tecnico1@espe.edu.ec', 'nombre' => 'Andrea Morales'];
    $tecLuis = ['email' => 'tecnico2@espe.edu.ec', 'nombre' => 'Luis Paredes'];
    $usrDocente = ['email' => 'docente@espe.edu.ec', 'nombre' => 'Maria Fernanda Ruiz'];
    $usrEstudiante = ['email' => 'estudiante@espe.edu.ec', 'nombre' => 'Diego Salazar'];

    // Definicion de 15 tickets: activos con SLA verde/amarillo/rojo y cerrados en 3 semanas
    $ticketsRaw = [
        // --- Tickets activos: SLA VERDE (tiempo restante amplio) ---
        [
            'codigo_ticket' => 'TCK-2026-001',
            'activo_codigo' => 'ACT-LAB01-012',
            'activo_nombre' => 'Laptop Dell Latitude 5430',
            'titulo' => 'Actualizacion pendiente de drivers de red',
            'descripcion' => 'La tarjeta Wi-Fi pierde senal de forma intermitente al cambiar de aula.',
            'prioridad' => 'Baja',
            'estado' => 'Abierto',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecAndrea,
            'creado_mod' => '-1 hour',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Se reporta caida intermitente en red institucional.', '-1 hour'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-002',
            'activo_codigo' => 'ACT-BIB01-011',
            'activo_nombre' => 'Impresora Epson EcoTank L6270',
            'titulo' => 'Alineacion de cabezales por impresion borrosa',
            'descripcion' => 'Los documentos salen con lineas blancas horizontales en texto negro.',
            'prioridad' => 'Media',
            'estado' => 'En Proceso',
            'reportado_por' => $usrEstudiante,
            'tecnico_asignado' => $tecCarlos,
            'creado_mod' => '-2 hours',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrEstudiante['email'], $usrEstudiante['nombre'], 'usuario_final', 'Las hojas de prueba salen cortadas en la parte superior.', '-2 hours'),
                makeComment($tecCarlos['email'], $tecCarlos['nombre'], 'admin_tecnico', 'Se inicia limpieza profunda de inyectores en sitio.', '-1 hour'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-003',
            'activo_codigo' => 'ACT-AUL03-021',
            'activo_nombre' => 'Proyector BenQ MX560',
            'titulo' => 'Cable HDMI flojo en soporte de techo',
            'descripcion' => 'La imagen parpadea cuando se mueve la mesa del docente.',
            'prioridad' => 'Alta',
            'estado' => 'Abierto',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecLuis,
            'creado_mod' => '-30 minutes',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Se requiere revision antes de la clase de la tarde.', '-30 minutes'),
            ],
        ],

        // --- Tickets activos: SLA AMARILLO (proximo a vencer) ---
        [
            'codigo_ticket' => 'TCK-2026-004',
            'activo_codigo' => 'ACT-LAB01-045',
            'activo_nombre' => 'Proyector Epson PowerLite X49',
            'titulo' => 'Sobrecalentamiento de lampara en proyector',
            'descripcion' => 'El equipo se apaga despues de 15 minutos con LED naranja encendido.',
            'prioridad' => 'Alta',
            'estado' => 'En Proceso',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecAndrea,
            'creado_mod' => '-3 hours -15 minutes',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'El proyector se apago en medio de la practica de laboratorio.', '-3 hours -15 minutes'),
                makeComment($tecAndrea['email'], $tecAndrea['nombre'], 'admin_tecnico', 'Filtro de aire obstruido; se realiza limpieza y prueba termica.', '-1 hour -30 minutes'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-005',
            'activo_codigo' => 'ACT-LAB02-008',
            'activo_nombre' => 'Switch Cisco Catalyst 2960-X',
            'titulo' => 'Caida parcial de puertos en fila derecha del Lab 02',
            'descripcion' => 'Ocho estaciones quedaron sin enlace Ethernet al iniciar la jornada.',
            'prioridad' => 'Critica',
            'estado' => 'En Proceso',
            'reportado_por' => $usrEstudiante,
            'tecnico_asignado' => $tecLuis,
            'creado_mod' => '-1 hour -35 minutes',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrEstudiante['email'], $usrEstudiante['nombre'], 'usuario_final', 'Los equipos 10 al 17 no reciben direccion IP.', '-1 hour -35 minutes'),
                makeComment($tecLuis['email'], $tecLuis['nombre'], 'admin_tecnico', 'Detectado bucle en puerto Fa0/14; aplicando port-security.', '-40 minutes'),
            ],
        ],

        // --- Tickets activos: SLA ROJO (vencido) ---
        [
            'codigo_ticket' => 'TCK-2026-006',
            'activo_codigo' => 'ACT-RED01-004',
            'activo_nombre' => 'Switch Aruba 2530-24G',
            'titulo' => 'Perdida total de enlace en VLAN administrativa',
            'descripcion' => 'El modulo SFP uplink no negocia velocidad con el switch core.',
            'prioridad' => 'Critica',
            'estado' => 'Abierto',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecCarlos,
            'creado_mod' => '-5 hours',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Sin acceso al sistema academico desde el piso 1.', '-5 hours'),
                makeComment($tecCarlos['email'], $tecCarlos['nombre'], 'admin_tecnico', 'A la espera de transceiver SFP de repuesto en bodega.', '-2 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-007',
            'activo_codigo' => 'ACT-ADM01-003',
            'activo_nombre' => 'Impresora HP LaserJet Pro M404dn',
            'titulo' => 'Atasco recurrente en unidad fusora',
            'descripcion' => 'La impresora detiene cada trabajo de mas de cinco paginas con codigo 13.B9.',
            'prioridad' => 'Alta',
            'estado' => 'En Proceso',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecAndrea,
            'creado_mod' => '-7 hours',
            'cierre_mod' => null,
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'No se pueden imprimir actas de secretaria.', '-7 hours'),
                makeComment($tecAndrea['email'], $tecAndrea['nombre'], 'admin_tecnico', 'Rodillo de presion desgastado; desmontando fusor para reemplazo.', '-3 hours'),
            ],
        ],

        // --- Tickets resueltos/cerrados: Semana actual (cumplidos e incumplidos) ---
        [
            'codigo_ticket' => 'TCK-2026-008',
            'activo_codigo' => 'ACT-LAB02-019',
            'activo_nombre' => 'Laptop Lenovo ThinkPad E14 Gen 4',
            'titulo' => 'Teclado bloqueado tras actualizacion del sistema',
            'descripcion' => 'El teclado interno no responde en pantalla de inicio de sesion.',
            'prioridad' => 'Media',
            'estado' => 'Cerrado',
            'reportado_por' => $usrEstudiante,
            'tecnico_asignado' => $tecCarlos,
            'creado_mod' => '-2 days -6 hours',
            'cierre_mod' => '-2 days -2 hours',
            'comentarios' => [
                makeComment($usrEstudiante['email'], $usrEstudiante['nombre'], 'usuario_final', 'Solo funciona conectando un teclado USB externo.', '-2 days -6 hours'),
                makeComment($tecCarlos['email'], $tecCarlos['nombre'], 'admin_tecnico', 'Se reinstalo el controlador PS/2 y se valido reinicio limpio.', '-2 days -2 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-009',
            'activo_codigo' => 'ACT-AUD01-002',
            'activo_nombre' => 'Proyector Optoma X371',
            'titulo' => 'Sin senal VGA/HDMI en ceremonia de auditorio',
            'descripcion' => 'El conmutador de video no proyecta la laptop principal.',
            'prioridad' => 'Critica',
            'estado' => 'Resuelto',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecLuis,
            'creado_mod' => '-3 days -5 hours',
            'cierre_mod' => '-3 days -2 hours',
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Evento programado requiere proyeccion inmediata.', '-3 days -5 hours'),
                makeComment($tecLuis['email'], $tecLuis['nombre'], 'admin_tecnico', 'Se reemplazo cable HDMI de 15m; tomo 3 horas por cableado en ducto.', '-3 days -2 hours'),
            ],
        ],

        // --- Tickets resueltos/cerrados: Hace 1 semana ---
        [
            'codigo_ticket' => 'TCK-2026-010',
            'activo_codigo' => 'ACT-LAB03-030',
            'activo_nombre' => 'Laptop HP ProBook 450 G9',
            'titulo' => 'Bateria no carga por encima del 10 por ciento',
            'descripcion' => 'El cargador indica conexion pero el porcentaje no sube.',
            'prioridad' => 'Baja',
            'estado' => 'Cerrado',
            'reportado_por' => $usrEstudiante,
            'tecnico_asignado' => $tecAndrea,
            'creado_mod' => '-8 days -10 hours',
            'cierre_mod' => '-8 days -2 hours',
            'comentarios' => [
                makeComment($usrEstudiante['email'], $usrEstudiante['nombre'], 'usuario_final', 'El equipo se apaga al desconectar el adaptador.', '-8 days -10 hours'),
                makeComment($tecAndrea['email'], $tecAndrea['nombre'], 'admin_tecnico', 'Se calibro BIOS y se cambio adaptador AC de 65W defectuoso.', '-8 days -2 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-011',
            'activo_codigo' => 'ACT-LAB01-045',
            'activo_nombre' => 'Proyector Epson PowerLite X49',
            'titulo' => 'Imagen invertida en pantalla de proyeccion',
            'descripcion' => 'Al reiniciar el equipo se perdio la configuracion de montaje en techo.',
            'prioridad' => 'Media',
            'estado' => 'Cerrado',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecCarlos,
            'creado_mod' => '-9 days -6 hours',
            'cierre_mod' => '-9 days -4 hours',
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'La presentacion se muestra de cabeza.', '-9 days -6 hours'),
                makeComment($tecCarlos['email'], $tecCarlos['nombre'], 'admin_tecnico', 'Ajustado modo Frontal/Techo en menu de proyeccion.', '-9 days -4 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-012',
            'activo_codigo' => 'ACT-ADM01-003',
            'activo_nombre' => 'Impresora HP LaserJet Pro M404dn',
            'titulo' => 'Cola de impresion bloqueada en red de secretaria',
            'descripcion' => 'Los trabajos enviados desde cuatro equipos quedan en estado pendiente.',
            'prioridad' => 'Alta',
            'estado' => 'Resuelto',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecLuis,
            'creado_mod' => '-10 days -8 hours',
            'cierre_mod' => '-10 days -2 hours',
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Ninguna PC logra imprimir desde las 08:00.', '-10 days -8 hours'),
                makeComment($tecLuis['email'], $tecLuis['nombre'], 'admin_tecnico', 'Conflicto de IP estatica resuelto en servidor DHCP.', '-10 days -2 hours'),
            ],
        ],

        // --- Tickets resueltos/cerrados: Hace 2 a 3 semanas ---
        [
            'codigo_ticket' => 'TCK-2026-013',
            'activo_codigo' => 'ACT-LAB02-008',
            'activo_nombre' => 'Switch Cisco Catalyst 2960-X',
            'titulo' => 'Configuracion de VLAN para practica de redes',
            'descripcion' => 'Se requiere aislar los puertos 1 al 8 en VLAN 30 para laboratorio.',
            'prioridad' => 'Media',
            'estado' => 'Cerrado',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecLuis,
            'creado_mod' => '-16 days -8 hours',
            'cierre_mod' => '-16 days -3 hours',
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Requerido para evaluacion practica de la semana.', '-16 days -8 hours'),
                makeComment($tecLuis['email'], $tecLuis['nombre'], 'admin_tecnico', 'VLAN 30 aplicada y guardada en startup-config.', '-16 days -3 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-014',
            'activo_codigo' => 'ACT-BIB01-011',
            'activo_nombre' => 'Impresora Epson EcoTank L6270',
            'titulo' => 'Recarga de tinta y reseteo de contador de almohadilla',
            'descripcion' => 'El panel solicita mantenimiento preventivo de tinta negra.',
            'prioridad' => 'Baja',
            'estado' => 'Cerrado',
            'reportado_por' => $usrEstudiante,
            'tecnico_asignado' => $tecAndrea,
            'creado_mod' => '-18 days -14 hours',
            'cierre_mod' => '-18 days -4 hours',
            'comentarios' => [
                makeComment($usrEstudiante['email'], $usrEstudiante['nombre'], 'usuario_final', 'Nivel de tinta negra por debajo del minimo.', '-18 days -14 hours'),
                makeComment($tecAndrea['email'], $tecAndrea['nombre'], 'admin_tecnico', 'Tanques recargados y prueba de impresion completada.', '-18 days -4 hours'),
            ],
        ],
        [
            'codigo_ticket' => 'TCK-2026-015',
            'activo_codigo' => 'ACT-LAB01-012',
            'activo_nombre' => 'Laptop Dell Latitude 5430',
            'titulo' => 'Pantalla azul al abrir entorno de virtualizacion',
            'descripcion' => 'El equipo se reinicia con error de hipervisor al iniciar maquinas virtuales.',
            'prioridad' => 'Alta',
            'estado' => 'Cerrado',
            'reportado_por' => $usrDocente,
            'tecnico_asignado' => $tecCarlos,
            'creado_mod' => '-22 days -9 hours',
            'cierre_mod' => '-22 days -3 hours',
            'comentarios' => [
                makeComment($usrDocente['email'], $usrDocente['nombre'], 'usuario_final', 'Falla al iniciar contenedores y maquinas virtuales en clase.', '-22 days -9 hours'),
                makeComment($tecCarlos['email'], $tecCarlos['nombre'], 'admin_tecnico', 'Se habilito VT-x en BIOS y se actualizo el hipervisor; demoro 6 horas por respaldo previo.', '-22 days -3 hours'),
            ],
        ],
    ];

    $ticketsInsertados = 0;
    foreach ($ticketsRaw as $item) {
        $slaHoras = $slaHorasPorPrioridad[$item['prioridad']];
        $fechaCreacion = makeUtcDate($item['creado_mod']);
        $fechaLimite = makeSlaLimit($fechaCreacion, $slaHoras);
        $fechaCierre = $item['cierre_mod'] !== null ? makeUtcDate($item['cierre_mod']) : null;

        // Evalua cumplimiento historico para tickets cerrados o resueltos
        $slaCumplido = null;
        if ($fechaCierre !== null) {
            $slaCumplido = $fechaCierre->toDateTime() <= $fechaLimite->toDateTime();
        }

        $doc = [
            'codigo_ticket' => $item['codigo_ticket'],
            'activo_codigo' => $item['activo_codigo'],
            'activo_nombre' => $item['activo_nombre'],
            'titulo' => $item['titulo'],
            'descripcion' => $item['descripcion'],
            'prioridad' => $item['prioridad'],
            'sla_horas' => $slaHoras,
            'estado' => $item['estado'],
            'reportado_por' => $item['reportado_por'],
            'tecnico_asignado' => $item['tecnico_asignado'],
            'fecha_creacion' => $fechaCreacion,
            'fecha_limite_sla' => $fechaLimite,
            'fecha_cierre' => $fechaCierre,
            'sla_cumplido' => $slaCumplido,
            'comentarios' => $item['comentarios'],
        ];

        $res = $ticketsCol->updateOne(
            ['codigo_ticket' => $doc['codigo_ticket']],
            ['$setOnInsert' => $doc],
            ['upsert' => true]
        );
        $ticketsInsertados += $res->getUpsertedCount();
    }

    $resumen = [
        'ok' => true,
        'mensaje' => 'Seed ejecutado correctamente (idempotente).',
        'insertados_en_esta_ejecucion' => [
            'usuarios' => $usuariosInsertados,
            'activos' => $activosInsertados,
            'tickets' => $ticketsInsertados,
        ],
        'totales_en_base' => [
            'usuarios' => $usuariosCol->countDocuments(),
            'activos' => $activosCol->countDocuments(),
            'tickets' => $ticketsCol->countDocuments(),
        ],
        'credenciales_prueba' => [
            'admin_tecnico' => 'admin@espe.edu.ec / Admin123*',
            'tecnico_1' => 'tecnico1@espe.edu.ec / Tecnico123*',
            'tecnico_2' => 'tecnico2@espe.edu.ec / Tecnico123*',
            'usuario_final' => 'docente@espe.edu.ec / Usuario123*',
        ],
    ];

    if (PHP_SAPI !== 'cli') {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($resumen, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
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
