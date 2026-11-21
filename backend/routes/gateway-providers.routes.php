<?php

require_once __DIR__ . '/../controllers/GatewayProviderController.php';

$router->group('/v2/gateway-providers', function ($router) {

    $router->get('/', [GatewayProviderController::class, 'list']);
    $router->post('/register', [GatewayProviderController::class, 'register']);

}, [AuthMiddleware::class]);
