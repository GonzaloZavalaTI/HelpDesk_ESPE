<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/response.php';

use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;
use MongoDB\BSON\UTCDateTime;

requireMethod('GET');
$usuario = requireAuth();

$codigoTicket = strtoupper(trim((string) ($_GET['codigo_ticket'] ?? '')));
if ($codigoTicket === '') {
    sendError('Debe indicar el parametro codigo_ticket para generar el acta PDF.', 400);
}

// Escapa cadenas para insercion segura dentro de la plantilla HTML de Dompdf
function esc(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
}

// Convierte UTCDateTime de MongoDB a hora local de Ecuador legible en el acta
function formatearFechaLocal(?object $fecha): string
{
    if (!($fecha instanceof UTCDateTime)) {
        return 'Pendiente';
    }

    $dt = $fecha->toDateTime()->setTimezone(new DateTimeZone('America/Guayaquil'));
    return $dt->format('d/m/Y H:i');
}

// Determina etiqueta y color de estado SLA para el encabezado del reporte
function obtenerEstadoSlaPdf(array $ticket): array
{
    $estado = (string) ($ticket['estado'] ?? 'Abierto');
    $limite = $ticket['fecha_limite_sla'] ?? null;
    $cierre = $ticket['fecha_cierre'] ?? null;

    if (in_array($estado, ['Resuelto', 'Cerrado'], true)) {
        $cumplido = isset($ticket['sla_cumplido'])
            ? (bool) $ticket['sla_cumplido']
            : ($cierre instanceof UTCDateTime && $limite instanceof UTCDateTime
                && $cierre->toDateTime() <= $limite->toDateTime());

        return $cumplido
            ? ['texto' => 'SLA CUMPLIDO', 'color' => '#0f5132', 'fondo' => '#d1e7dd']
            : ['texto' => 'SLA INCUMPLIDO', 'color' => '#842029', 'fondo' => '#f8d7da'];
    }

    if ($limite instanceof UTCDateTime && $limite->toDateTime()->getTimestamp() < time()) {
        return ['texto' => 'SLA VENCIDO (EN CURSO)', 'color' => '#842029', 'fondo' => '#f8d7da'];
    }

    return ['texto' => 'EN TIEMPO (EN CURSO)', 'color' => '#664d03', 'fondo' => '#fff3cd'];
}

try {
    $ticketsCol = getCollection('tickets');
    $activosCol = getCollection('activos');

    $ticketDoc = $ticketsCol->findOne(['codigo_ticket' => $codigoTicket]);
    if ($ticketDoc === null) {
        sendError("No se encontro el ticket {$codigoTicket}.", 404);
    }

    $ticket = (array) $ticketDoc;
    $reportadoPor = isset($ticket['reportado_por']) ? (array) $ticket['reportado_por'] : [];
    $tecnico = isset($ticket['tecnico_asignado']) ? (array) $ticket['tecnico_asignado'] : [];

    // Restringe la descarga al propietario cuando el rol es usuario_final
    $autorEmail = (string) ($reportadoPor['email'] ?? '');
    if ($usuario['rol'] !== 'admin_tecnico' && $autorEmail !== $usuario['email']) {
        sendError('No tiene permisos para descargar el acta de este ticket.', 403);
    }

    // Recupera metadatos tecnicos del equipo desde la coleccion activos
    $activoCodigo = (string) ($ticket['activo_codigo'] ?? '');
    $activoDoc = $activoCodigo !== '' ? $activosCol->findOne(['codigo' => $activoCodigo]) : null;
    $activo = $activoDoc !== null ? (array) $activoDoc : [];

    // Genera el QR como Data URI Base64 para incrustarlo sin peticiones HTTP externas
    $qrOptions = new QROptions([
        'outputType' => QROutputInterface::GDIMAGE_PNG,
        'outputBase64' => true,
        'scale' => 5,
        'imageTransparent' => false,
    ]);
    $qrDataUri = (new QRCode($qrOptions))->render($activoCodigo !== '' ? $activoCodigo : $codigoTicket);

    $slaInfo = obtenerEstadoSlaPdf($ticket);
    $fechaEmision = (new DateTimeImmutable('now', new DateTimeZone('America/Guayaquil')))->format('d/m/Y H:i');

    $nombreActivo = (string) ($activo['nombre'] ?? ($ticket['activo_nombre'] ?? 'No especificado'));
    $tipoActivo = (string) ($activo['tipo'] ?? 'N/A');
    $marcaModelo = trim((string) ($activo['marca'] ?? '') . ' ' . (string) ($activo['modelo'] ?? '')) ?: 'N/A';
    $serieActivo = (string) ($activo['serie'] ?? 'N/A');
    $ubicacionActivo = (string) ($activo['ubicacion'] ?? 'N/A');
    $estadoActivo = (string) ($activo['estado'] ?? 'N/A');

    $nombreReporta = (string) ($reportadoPor['nombre'] ?? 'No registrado');
    $emailReporta = (string) ($reportadoPor['email'] ?? '');
    $nombreTecnico = (string) ($tecnico['nombre'] ?? 'Sin asignar');
    $emailTecnico = (string) ($tecnico['email'] ?? '');

    // Construye las filas del historial de comentarios anidados del documento
    $filasComentarios = '';
    $comentarios = (!empty($ticket['comentarios']) && is_iterable($ticket['comentarios']))
        ? $ticket['comentarios']
        : [];

    $contadorComentarios = 0;
    foreach ($comentarios as $c) {
        $cArr = (array) $c;
        $contadorComentarios++;
        $rolEtiqueta = (($cArr['rol'] ?? '') === 'admin_tecnico') ? 'Soporte TI' : 'Usuario';
        $filasComentarios .= '
            <tr>
                <td class="col-fecha">' . esc(formatearFechaLocal($cArr['fecha'] ?? null)) . '</td>
                <td class="col-autor"><strong>' . esc((string) ($cArr['autor_nombre'] ?? '')) . '</strong><br><span class="muted">' . esc($rolEtiqueta) . '</span></td>
                <td>' . nl2br(esc((string) ($cArr['mensaje'] ?? ''))) . '</td>
            </tr>';
    }

    if ($contadorComentarios === 0) {
        $filasComentarios = '<tr><td colspan="3" class="text-center muted">No se registraron comentarios en este ticket.</td></tr>';
    }

    // Plantilla HTML/CSS basada en tablas para maxima compatibilidad con Dompdf
    $html = '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 22px 26px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #222; line-height: 1.4; }
        .header-table { width: 100%; border-bottom: 2.5px solid #198754; padding-bottom: 10px; margin-bottom: 14px; }
        .brand { font-size: 17px; font-weight: bold; color: #198754; }
        .subtitle { font-size: 9.5px; color: #555; }
        .doc-title { font-size: 13px; font-weight: bold; color: #111; text-align: right; }
        .doc-meta { font-size: 9.5px; color: #555; text-align: right; }
        .sla-pill { display: inline-block; padding: 3px 8px; font-size: 9px; font-weight: bold; border-radius: 4px; color: ' . $slaInfo['color'] . '; background-color: ' . $slaInfo['fondo'] . '; }
        .section-title { background-color: #198754; color: #ffffff; font-size: 10px; font-weight: bold; padding: 5px 8px; margin: 12px 0 6px 0; text-transform: uppercase; }
        .grid-table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .grid-table td { border: 1px solid #d5dbe1; padding: 5px 7px; vertical-align: top; }
        .label { background-color: #f4f6f9; font-weight: bold; width: 18%; color: #333; }
        .qr-cell { width: 125px; text-align: center; vertical-align: middle; background-color: #ffffff; }
        .qr-img { width: 105px; height: 105px; }
        .qr-caption { font-size: 8.5px; font-weight: bold; margin-top: 3px; color: #333; }
        .desc-box { border: 1px solid #d5dbe1; background-color: #fafbfc; padding: 8px; margin-bottom: 8px; }
        .comments-table { width: 100%; border-collapse: collapse; }
        .comments-table th { background-color: #e9ecef; color: #222; border: 1px solid #cfd6dc; padding: 5px 6px; text-align: left; font-size: 9.5px; }
        .comments-table td { border: 1px solid #d5dbe1; padding: 5px 6px; vertical-align: top; }
        .col-fecha { width: 18%; white-space: nowrap; }
        .col-autor { width: 24%; }
        .muted { color: #666; font-size: 9px; }
        .text-center { text-align: center; }
        .signatures-table { width: 100%; margin-top: 28px; border-collapse: collapse; }
        .signatures-table td { width: 50%; text-align: center; padding: 0 18px; vertical-align: bottom; }
        .sig-line { border-top: 1px solid #333; margin-top: 42px; padding-top: 5px; font-weight: bold; font-size: 10px; }
        .sig-role { font-size: 9px; color: #555; }
        .footer { margin-top: 18px; padding-top: 6px; border-top: 1px solid #d5dbe1; text-align: center; font-size: 8.5px; color: #666; }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td>
                <div class="brand">HelpDesk ESPE</div>
                <div class="subtitle">Mesa de Ayuda TI | Gestion de Incidencias, Activos y SLA</div>
            </td>
            <td>
                <div class="doc-title">ACTA DE CIERRE DE TICKET</div>
                <div class="doc-meta">Codigo: <strong>' . esc($codigoTicket) . '</strong> | Emitido: ' . esc($fechaEmision) . '</div>
                <div class="doc-meta" style="margin-top:4px;"><span class="sla-pill">' . esc($slaInfo['texto']) . '</span></div>
            </td>
        </tr>
    </table>

    <div class="section-title">1. Informacion General del Ticket y SLA</div>
    <table class="grid-table">
        <tr>
            <td class="label">Ticket</td>
            <td><strong>' . esc($codigoTicket) . '</strong></td>
            <td class="label">Estado Actual</td>
            <td>' . esc((string) ($ticket['estado'] ?? '')) . '</td>
        </tr>
        <tr>
            <td class="label">Prioridad / SLA</td>
            <td>' . esc((string) ($ticket['prioridad'] ?? '')) . ' (' . (int) ($ticket['sla_horas'] ?? 0) . ' horas)</td>
            <td class="label">Fecha Creacion</td>
            <td>' . esc(formatearFechaLocal($ticket['fecha_creacion'] ?? null)) . '</td>
        </tr>
        <tr>
            <td class="label">Limite SLA</td>
            <td>' . esc(formatearFechaLocal($ticket['fecha_limite_sla'] ?? null)) . '</td>
            <td class="label">Fecha Cierre</td>
            <td>' . esc(formatearFechaLocal($ticket['fecha_cierre'] ?? null)) . '</td>
        </tr>
        <tr>
            <td class="label">Reportado Por</td>
            <td>' . esc($nombreReporta) . ($emailReporta !== '' ? '<br><span class="muted">' . esc($emailReporta) . '</span>' : '') . '</td>
            <td class="label">Tecnico Asignado</td>
            <td>' . esc($nombreTecnico) . ($emailTecnico !== '' ? '<br><span class="muted">' . esc($emailTecnico) . '</span>' : '') . '</td>
        </tr>
    </table>

    <div class="desc-box">
        <strong>Asunto:</strong> ' . esc((string) ($ticket['titulo'] ?? '')) . '<br>
        <strong>Descripcion de la incidencia:</strong> ' . nl2br(esc((string) ($ticket['descripcion'] ?? ''))) . '
    </div>

    <div class="section-title">2. Datos del Activo TI e Identificacion QR</div>
    <table class="grid-table">
        <tr>
            <td class="label">Codigo Activo</td>
            <td><strong>' . esc($activoCodigo) . '</strong></td>
            <td class="qr-cell" rowspan="4">
                <img class="qr-img" src="' . $qrDataUri . '" alt="QR Activo">
                <div class="qr-caption">' . esc($activoCodigo) . '</div>
            </td>
        </tr>
        <tr>
            <td class="label">Equipo / Tipo</td>
            <td>' . esc($nombreActivo) . ' (' . esc($tipoActivo) . ')</td>
        </tr>
        <tr>
            <td class="label">Marca / Modelo</td>
            <td>' . esc($marcaModelo) . ' | Serie: ' . esc($serieActivo) . '</td>
        </tr>
        <tr>
            <td class="label">Ubicacion / Estado</td>
            <td>' . esc($ubicacionActivo) . ' | ' . esc($estadoActivo) . '</td>
        </tr>
    </table>

    <div class="section-title">3. Bitacora de Seguimiento y Comentarios (' . $contadorComentarios . ')</div>
    <table class="comments-table">
        <thead>
            <tr>
                <th>Fecha y Hora</th>
                <th>Autor</th>
                <th>Detalle de Atencion / Comentario</th>
            </tr>
        </thead>
        <tbody>' . $filasComentarios . '</tbody>
    </table>

    <div class="section-title">4. Conformidad y Cierre del Servicio</div>
    <p style="margin: 4px 0 0 0; font-size: 9.5px;">
        Las partes declaran que el equipo identificado con codigo <strong>' . esc($activoCodigo) . '</strong> fue atendido segun la bitacora descrita en esta acta y que el servicio de soporte tecnico se registra conforme a los acuerdos de nivel de servicio (SLA) vigentes.
    </p>

    <table class="signatures-table">
        <tr>
            <td>
                <div class="sig-line">' . esc($nombreTecnico) . '</div>
                <div class="sig-role">Tecnico Responsable - Soporte TI</div>
            </td>
            <td>
                <div class="sig-line">' . esc($nombreReporta) . '</div>
                <div class="sig-role">Usuario Final - Recibi Conforme</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Documento generado automaticamente por HelpDesk ESPE (PHP 8 + MongoDB Atlas + Dompdf) | ' . esc($codigoTicket) . '
    </div>
</body>
</html>';

    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');

    $dompdf = new Dompdf($options);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    // Limpia cualquier salida previa para no corromper el flujo binario del PDF
    if (ob_get_length()) {
        ob_end_clean();
    }

    $dompdf->stream("acta_cierre_{$codigoTicket}.pdf", ['Attachment' => false]);
    exit;
} catch (Throwable $e) {
    sendError('Error interno al generar el acta de cierre en PDF.', 500, ['mensaje' => $e->getMessage()]);
}