<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/config/response.php';

requireMethod('POST');

$input = getJsonInput();
$email = strtolower(trim((string) ($input['email'] ?? '')));
$password = (string) ($input['password'] ?? '');

if ($email === '' || $password === '') {
    sendError('Debe ingresar correo electronico y contrasena.', 400);
}

try {
    $usuariosCol = getCollection('usuarios');
    $usuario = $usuariosCol->findOne(['email' => $email]);

    if (!$usuario || !password_verify($password, (string) ($usuario['password'] ?? ''))) {
        sendError('Credenciales incorrectas.', 401);
    }

    if (empty($usuario['activo'])) {
        sendError('La cuenta se encuentra desactivada.', 403);
    }

    initSession();
    session_regenerate_id(true);

    $perfil = [
        'id' => (string) $usuario['_id'],
        'nombre' => (string) $usuario['nombre'],
        'email' => (string) $usuario['email'],
        'rol' => (string) $usuario['rol'],
        'departamento' => (string) ($usuario['departamento'] ?? ''),
    ];

    $_SESSION['usuario'] = $perfil;

    sendJson([
        'ok' => true,
        'mensaje' => 'Inicio de sesion exitoso.',
        'usuario' => $perfil,
    ], 200);
} catch (Throwable $e) {
    sendError('Error interno al iniciar sesion.', 500, ['mensaje' => $e->getMessage()]);
}