<?php

require_once __DIR__ . '/../controllers/McpOAuthController.php';

$router->group('/v2/mcp-oauth', function ($router) {

    $router->get('/authorize', [McpOAuthController::class, 'showLogin']);
    $router->post('/authorize', [McpOAuthController::class, 'login']);

    $router->post('/server/register', [McpOAuthController::class, 'register']);
    $router->post('/server/token', [McpOAuthController::class, 'token']);
    $router->post('/server/introspect', [McpOAuthController::class, 'introspect']);
    $router->post('/server/revoke', [McpOAuthController::class, 'revoke']);

});
