<?php

require_once __DIR__ . '/../controllers/CodespaceUploadController.php';

$router->post('/v2/codespaces/upload-url', [CodespaceUploadController::class, 'createUrl'], [AuthMiddleware::class]);
$router->put('/v2/codespace-upload/{token}', [CodespaceUploadController::class, 'receive']);
