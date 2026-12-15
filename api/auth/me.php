<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/response.php';

requireMethod('GET');
$usuario = requireAuth();

sendJson([
    'ok' => true,
    'usuario' => $usuario,
], 200);