<?php

require_once __DIR__ . '/../controllers/AppAuthController.php';

$router->group('/v2/app-auth', function ($router) {

    $router->get('/', [AppAuthController::class, 'list']);
    $router->post('/role', [AppAuthController::class, 'setRole']);
    $router->delete('/', [AppAuthController::class, 'delete']);

}, [AuthMiddleware::class]);

$router->group('/v2/app-auth/public', function ($router) {

    $router->post('/signup', [AppAuthController::class, 'signUp']);
    $router->post('/signin', [AppAuthController::class, 'signIn']);
    $router->post('/verify', [AppAuthController::class, 'verify']);

});
