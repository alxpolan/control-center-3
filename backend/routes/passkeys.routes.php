<?php

require_once __DIR__ . '/../controllers/PasskeyController.php';

$router->group('/v2/auth/passkey', function ($router) {
    $router->post('/options', [PasskeyController::class, 'loginOptions']);
    $router->post('/login', [PasskeyController::class, 'login']);
});

$router->group('/v2/passkeys', function ($router) {
    $router->get('/', [PasskeyController::class, 'list']);
    $router->post('/options', [PasskeyController::class, 'registerOptions']);
    $router->post('/', [PasskeyController::class, 'register']);
    $router->delete('/{id}', [PasskeyController::class, 'delete']);
}, [AuthMiddleware::class]);
