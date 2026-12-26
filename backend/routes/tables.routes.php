<?php

require_once __DIR__ . '/../controllers/TablesController.php';

$router->group('/v2/tables', function ($router) {
    $router->get('/single', [TablesController::class, 'get']);

    $router->get('/data', [TablesController::class, 'getData']);

    $router->get('/list', [TablesController::class, 'list']);

    $router->get('/exists', [TablesController::class, 'exists']);

    $router->get('/schema', [TablesController::class, 'getSchema']);

    $router->get('/entry/{id}', [TablesController::class, 'getEntry']);

    $router->get('/tables', [TablesController::class, 'getTables']);

    $router->get('/all', [TablesController::class, 'getAllTables']);

    $router->get('/tables-from-project', [TablesController::class, 'getTablesFromProject']);

    $router->get('/relation-options', [TablesController::class, 'getRelationOptions']);

    $router->post('/', [TablesController::class, 'create']);

    $router->post('/submit', [TablesController::class, 'submit']);

    $router->post('/rename', [TablesController::class, 'rename']);

    $router->post('/import', [TablesController::class, 'importTable']);

    $router->put('/entry/{id}', [TablesController::class, 'updateEntry']);

    $router->put('/structure', [TablesController::class, 'updateStructure']);

    $router->delete('/entry/{id}', [TablesController::class, 'deleteEntry']);

    $router->delete('/table', [TablesController::class, 'dropTable']);

    $router->get('/info', [TablesController::class, 'getInfo']);

    $router->get('/export/csv', [TablesController::class, 'exportCSV']);

    $router->get('/export/excel', [TablesController::class, 'exportExcel']);

}, [AuthMiddleware::class]);
