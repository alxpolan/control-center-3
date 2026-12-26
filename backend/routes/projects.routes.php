<?php

require_once __DIR__ . '/../controllers/ProjectsController.php';

$router->group('/v2/projects', function ($router) {
    $router->get('/', [ProjectsController::class, 'getUserProjects']);

    $router->get('/all', [ProjectsController::class, 'getAll']);

    $router->get('/import', [ProjectsController::class, 'getForImport']);

    $router->post('/', [ProjectsController::class, 'create']);

    $router->put('/{id}', [ProjectsController::class, 'update']);

    $router->delete('/{id}', [ProjectsController::class, 'delete']);

    $router->put('/{id}/visibility', [ProjectsController::class, 'toggleVisibility']);

    $router->get('/{link}/info', [ProjectsController::class, 'getInfo']);

    $router->get('/{link}/users', [ProjectsController::class, 'getUsers']);

    $router->get('/{link}/views', [ProjectsController::class, 'getViews']);

    $router->get('/{link}/permissions', [ProjectsController::class, 'checkPermissions']);

    $router->post('/{link}/duplicate', [ProjectsController::class, 'duplicate']);

    $router->post('/{link}/users', [ProjectsController::class, 'addUser']);

    $router->delete('/{link}/users/{userId}', [ProjectsController::class, 'removeUser']);

    $router->get('/{link}', [ProjectsController::class, 'getByLink']);

}, [AuthMiddleware::class]);
