<?php

declare(strict_types=1);

// Evita que warnings o notices de PHP contaminen las salidas application/json
ini_set('display_errors', '0');

// Envia una respuesta JSON limpia con codigo HTTP real y detiene la ejecucion
function sendJson(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// Estandariza las respuestas de error para los endpoints de la API REST
function sendError(string $message, int $statusCode = 400, array $details = []): never
{
    $payload = [
        'ok' => false,
        'error' => $message,
    ];

    if ($details !== []) {
        $payload['detalles'] = $details;
    }

    sendJson($payload, $statusCode);
}

// Lee y valida el cuerpo JSON de peticiones POST, PUT y PATCH
function getJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        sendError('El cuerpo de la peticion debe ser un JSON valido.', 400);
    }

    return $decoded;
}

// Restringe el endpoint a los verbos HTTP permitidos por la rubrica REST
function requireMethod(array|string $allowedMethods): void
{
    $allowed = is_array($allowedMethods) ? $allowedMethods : [$allowedMethods];
    $current = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if (!in_array($current, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendError('Metodo HTTP no permitido.', 405);
    }
}

// Inicia la sesion PHP con cookie HttpOnly si aun no esta activa
function initSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

// Exige sesion autenticada y devuelve el perfil del usuario actual o 401
function requireAuth(): array
{
    initSession();

    if (empty($_SESSION['usuario']) || !is_array($_SESSION['usuario'])) {
        sendError('No autenticado. Inicie sesion para continuar.', 401);
    }

    return $_SESSION['usuario'];
}

// Valida que el usuario autenticado posea uno de los roles autorizados
function requireRole(array|string $allowedRoles): array
{
    $user = requireAuth();
    $allowed = is_array($allowedRoles) ? $allowedRoles : [$allowedRoles];

    if (!in_array($user['rol'] ?? '', $allowed, true)) {
        sendError('No tiene permisos suficientes para esta operacion.', 403);
    }

    return $user;
}
