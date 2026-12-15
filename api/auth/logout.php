<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/response.php';

requireMethod('POST');
initSession();

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

sendJson([
    'ok' => true,
    'mensaje' => 'Sesion cerrada correctamente.',
], 200);