<?php

require_once __DIR__ . '/../triggers.php';

class TablesController
{
    private static function sanitizeName(string $name): string
    {
        return str_replace(
            ["-", "ä", "Ä", "ü", "Ü", "ö", "Ö", "(", ")", " ", ".", ",", "!", "?", "@", "#", "$", "%", "^", "&", "*", "+", "=", "[", "]", "{", "}", "|", "\\", ":", ";", "\"", "'", "<", ">", "/"],
            ["_", "a", "a", "u", "u", "o", "o", "", "", "_", "_", "_", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", ""],
            strtolower($name)
        );
    }

    private static function buildTableName(string $project, string $tableName): string
    {
        return self::sanitizeName($project) . '_' . self::sanitizeName($tableName);
    }

    private static function exportSelect(string $tableName, Request $request): string
    {
        $columns = [];
        $fields = query("SHOW COLUMNS FROM `$tableName`");
        if ($fields) {
            while ($field = mysqli_fetch_assoc($fields)) {
                $columns[] = $field['Field'];
            }
        }

        $searchSql = '';
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $term = escape_string(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search));
            $likes = [];
            foreach ($columns as $col) {
                $likes[] = "`" . escape_string($col) . "` LIKE '%$term%'";
            }
            if ($likes) {
                $searchSql = ' WHERE (' . implode(' OR ', $likes) . ')';
            }
        }

        $orderSql = '';
        $sortColumn = (string) $request->input('sort_column', '');
        if ($sortColumn !== '' && in_array($sortColumn, $columns, true)) {
            $dir = strtolower((string) $request->input('sort_direction', 'asc')) === 'desc' ? 'DESC' : 'ASC';
            $orderSql = ' ORDER BY `' . escape_string($sortColumn) . "` $dir";
        }

        return "SELECT * FROM `$tableName`$searchSql$orderSql";
    }

    private static function mapFieldType(string $type): string
    {
        switch ($type) {
            case 'text':
            case 'email':
            case 'select':
            case 'select2':
            case 'time':
            case 'date':
                return 'VARCHAR(255)';
            case 'textarea':
                return 'LONGTEXT';
            case 'number':
            case 'operation':
                return 'DECIMAL(15,2)';
            case 'checkbox':
                return 'BOOLEAN';
            case 'image':
                return 'LONGTEXT';
            case 'relation':
                return 'INT NULL';
            default:
                return 'VARCHAR(255)';
        }
    }

    private static function relationConstraintName(string $tableName, string $column): string
    {
        return 'fk_' . substr($tableName . '_' . $column, 0, 55);
    }

    /**
     * Relation fields configured for a project's table, keyed by sanitized column name.
     * @return array<string, array{relatedTable: string, relatedDisplayField: string}>
     */
    private static function getRelationMap(string $project, string $shortTableName): array
    {
        $map = [];
        $row = query("SELECT table_json FROM table_settings WHERE table_name='$shortTableName' AND project='$project'");
        if (!$row || mysqli_num_rows($row) === 0) {
            return $map;
        }

        $settings = fetch_assoc($row);
        $data = json_decode($settings['table_json'], true);
        if (!$data || !isset($data['inputs'])) {
            return $map;
        }

        foreach ($data['inputs'] as $input) {
            if (($input['type'] ?? '') === 'relation' && !empty($input['relatedTable']) && !empty($input['relatedDisplayField'])) {
                $map[self::sanitizeName($input['name'])] = [
                    'relatedTable' => self::buildTableName($project, $input['relatedTable']),
                    'relatedDisplayField' => self::sanitizeName($input['relatedDisplayField']),
                ];
            }
        }

        return $map;
    }

    private static function resolveRelationLabel(array $related, $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $relatedTable = $related['relatedTable'];
        $displayField = $related['relatedDisplayField'];
        $escapedValue = escape_string((string) $value);

        $labelRow = query("SELECT `$displayField` AS label FROM `$relatedTable` WHERE id='$escapedValue' LIMIT 1");
        if ($labelRow && mysqli_num_rows($labelRow) > 0) {
            return fetch_assoc($labelRow)['label'];
        }

        return null;
    }

    /**
     * POST /v2/tables
     * Create a new form
     */
    public function create(Request $request, Response $response): void
    {
        $tableJSON = $request->input('table');
        $tableName = escape_string($request->input('name'));
        $project = escape_string($request->input('project'));

        if (!$tableJSON || !$tableName || !$project) {
            $response->error('form, name and project are required', 400);
            return;
        }

        $projectID = getProjectID($project);
        $tablesSectionId = null;
        if ($projectID) {
            $tablesSection = query("SELECT id FROM project_sidebar_sections WHERE projectID='$projectID' AND slug='tables' LIMIT 1");
            if (mysqli_num_rows($tablesSection) > 0) {
                $tablesSectionId = fetch_assoc($tablesSection)['id'];
            }
        }

        if (!query("INSERT INTO table_settings (table_name, table_json, project, section_id, icon) VALUES ('$tableName', '$tableJSON', '$project', " . ($tablesSectionId ? "'$tablesSectionId'" : "NULL") . ", 'list-outline')")) {
            $response->error('Failed to create form', 500);
            return;
        }

        $data = json_decode($tableJSON, true);

        if ($data && isset($data['title'], $data['inputs'])) {
            $title = self::sanitizeName($data['title']);
            $tableName = str_replace(["-", " ", "ä", "Ä", "ü", "Ü", "ö", "Ö"], ["_", "_", "a", "a", "u", "u", "o", "o"], strtolower($project . "_" . $title));
            $fields = $data['inputs'];
            $sql = "CREATE TABLE $tableName (
        id INT AUTO_INCREMENT PRIMARY KEY";

            $relationFields = [];
            foreach ($fields as $field) {
                $name = self::sanitizeName($field['name']);
                $type = self::mapFieldType($field['type']);
                $sql .= ", $name $type";
                if (($field['type'] ?? '') === 'relation' && !empty($field['relatedTable'])) {
                    $relationFields[] = ['column' => $name, 'relatedTable' => self::buildTableName($project, $field['relatedTable'])];
                }
            }
            $sql .= ", created_at DATETIME DEFAULT CURRENT_TIMESTAMP";
            $sql .= ");";

            if (query($sql)) {
                $relationWarnings = [];
                foreach ($relationFields as $rel) {
                    $constraint = self::relationConstraintName($tableName, $rel['column']);
                    if (!query("ALTER TABLE `$tableName` ADD CONSTRAINT `$constraint` FOREIGN KEY (`{$rel['column']}`) REFERENCES `{$rel['relatedTable']}`(id) ON DELETE SET NULL")) {
                        $relationWarnings[] = "Could not link field '{$rel['column']}' to '{$rel['relatedTable']}' — the related table may not exist.";
                    }
                }
                $result = ['success' => true, 'message' => $tableName . ' Created Successfully'];
                if ($relationWarnings) {
                    $result['relation_warnings'] = $relationWarnings;
                }
                $response->json($result);
                return;
            }
        }

        $response->json(['success' => true, 'message' => 'Form settings saved']);
    }

    /**
     * GET /v2/tables/single
     * Get a single form definition
     */
    public function get(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('form and project are required', 400);
            return;
        }

        $query = query("SELECT * FROM table_settings WHERE table_name='$tableName' AND project='$project'");
        if (mysqli_num_rows($query) > 0) {
            $form = fetch_assoc($query);
            $response->json([
                'id' => $form['table_id'],
                'form' => json_decode($form['table_json'], true),
                'createdOn' => $form['created_at'],
            ]);
        } else {
            $response->json([]);
        }
    }

    /**
     * GET /v2/tables/data
     * Get form table data
     */
    public function getData(Request $request, Response $response): void
    {
        $shortTableName = self::sanitizeName(escape_string($request->input('table')));
        $projectName = self::sanitizeName(escape_string($request->input('project')));
        $tableName = $projectName . '_' . $shortTableName;

        $relationMap = self::getRelationMap($projectName, $shortTableName);

        $data = query("SELECT * FROM `$tableName` LIMIT 100");
        $json = [];

        if (mysqli_num_rows($data) > 0) {
            $fieldNamesResult = query("SHOW COLUMNS FROM `$tableName`");
            $fieldNames = [];
            while ($row = mysqli_fetch_assoc($fieldNamesResult)) {
                $fieldNames[] = $row['Field'];
            }

            while ($row = mysqli_fetch_assoc($data)) {
                $formattedRow = [];
                foreach ($fieldNames as $field) {
                    $formattedRow[$field] = $row[$field];
                    if (isset($relationMap[$field])) {
                        $formattedRow[$field . '_label'] = self::resolveRelationLabel($relationMap[$field], $row[$field]);
                    }
                }
                $json[] = $formattedRow;
            }
        }

        $response->json($json);
    }

    /**
     * GET /v2/tables/list
     * Get all forms for a project
     */
    public function list(Request $request, Response $response): void
    {
        $project = escape_string($request->input('project'));

        if (!$project) {
            $response->error('project is required', 400);
            return;
        }

        $forms = query("SELECT * FROM table_settings WHERE project='$project'");
        $json = [];
        $i = 0;
        foreach ($forms as $form) {
            $json[$i]['id'] = $form['table_id'];
            $json[$i]['table'] = json_decode($form['table_json'], true);
            $json[$i]['createdOn'] = $form['created_at'];
            $i++;
        }

        $response->json($json);
    }

    /**
     * POST /v2/tables/submit
     * Submit form data
     */
    public function submit(Request $request, Response $response): void
    {
        $form = json_decode($request->input('table'), true);
        $shortTableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$form || !$shortTableName || !$project) {
            $response->error('form, table_name and project are required', 400);
            return;
        }

        $relationMap = self::getRelationMap($project, $shortTableName);
        $tableName = self::buildTableName($project, $shortTableName);

        $columns = [];
        $values = [];

        foreach ($form as $fieldName => $fieldValue) {
            $fieldName = self::sanitizeName(escape_string($fieldName));
            $fieldValue = escape_string($fieldValue);

            if (isset($relationMap[$fieldName]) && $fieldValue !== '') {
                $exists = query("SELECT 1 FROM `{$relationMap[$fieldName]['relatedTable']}` WHERE id='$fieldValue' LIMIT 1");
                if (!$exists || mysqli_num_rows($exists) === 0) {
                    $response->error("Invalid relation value for field '$fieldName'", 400);
                    return;
                }
            }

            $columns[] = $fieldName;
            $values[] = "'$fieldValue'";
        }

        $columnsStr = implode(', ', $columns);
        $valuesStr = implode(', ', $values);

        $sql = "INSERT INTO $tableName ($columnsStr) VALUES ($valuesStr)";
        if (query($sql)) {
            $newId = mysqli_insert_id($GLOBALS['con']);

            $triggerSystem = new TableTriggers();
            $triggerData = $form;
            $triggerData['id'] = $newId;
            $triggerData['table'] = $tableName;
            $triggerSystem->executeTriggers($project, $tableName, 'insert', $triggerData);

            $response->json(['success' => true, 'message' => 'Form data submitted successfully']);
        } else {
            $response->error('Error submitting form data', 500);
        }
    }

    /**
     * DELETE /v2/tables/entry/{id}
     * Delete a form entry
     */
    public function deleteEntry(Request $request, Response $response): void
    {
        $id = escape_string($request->params['id']);
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$id || !$tableName || !$project) {
            $response->error('id, table_name and project are required', 400);
            return;
        }

        $tableName = self::buildTableName($project, $tableName);

        $sql = "DELETE FROM $tableName WHERE id='$id'";
        if (query($sql)) {
            $triggerSystem = new TableTriggers();
            $triggerData = ['id' => $id, 'table' => $tableName];
            $triggerSystem->executeTriggers($project, $tableName, 'delete', $triggerData);

            $response->json(['success' => true, 'message' => 'Entry deleted successfully']);
        } else {
            $response->error('Error deleting entry', 500);
        }
    }

    /**
     * PUT /v2/tables/entry/{id}
     * Update a form entry
     */
    public function updateEntry(Request $request, Response $response): void
    {
        $id = escape_string($request->params['id']);
        $form = json_decode($request->input('table'), true);
        $shortTableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$id || !$form || !$shortTableName || !$project) {
            $response->error('id, form, table_name and project are required', 400);
            return;
        }

        $relationMap = self::getRelationMap($project, $shortTableName);
        $tableName = self::buildTableName($project, $shortTableName);
        $updates = [];

        foreach ($form as $fieldName => $fieldValue) {
            $fieldName = self::sanitizeName(escape_string($fieldName));
            $fieldValue = escape_string($fieldValue);

            if (isset($relationMap[$fieldName]) && $fieldValue !== '') {
                $exists = query("SELECT 1 FROM `{$relationMap[$fieldName]['relatedTable']}` WHERE id='$fieldValue' LIMIT 1");
                if (!$exists || mysqli_num_rows($exists) === 0) {
                    $response->error("Invalid relation value for field '$fieldName'", 400);
                    return;
                }
            }

            $updates[] = "$fieldName = '$fieldValue'";
        }

        $updatesStr = implode(', ', $updates);
        $sql = "UPDATE $tableName SET $updatesStr WHERE id='$id'";

        if (query($sql)) {
            $triggerSystem = new TableTriggers();
            $triggerData = $form;
            $triggerData['id'] = $id;
            $triggerData['table'] = $tableName;
            $triggerSystem->executeTriggers($project, $tableName, 'update', $triggerData);

            $response->json(['success' => true, 'message' => 'Entry updated successfully']);
        } else {
            $response->error('Error updating entry', 500);
        }
    }

    /**
     * GET /v2/tables/exists
     * Check if a form exists
     */
    public function exists(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $query = query("SELECT * FROM table_settings WHERE table_name='$tableName' AND project='$project'");
        $exists = mysqli_num_rows($query) > 0;

        $response->json(['exists' => $exists]);
    }

    /**
     * POST /v2/tables/rename
     * Rename a form
     */
    public function rename(Request $request, Response $response): void
    {
        $oldTableName = escape_string($request->input('old_table_name'));
        $newTableName = escape_string($request->input('new_table_name'));
        $project = escape_string($request->input('project'));

        if (!$oldTableName || !$newTableName || !$project) {
            $response->error('old_table_name, new_table_name and project are required', 400);
            return;
        }

        if (!preg_match('/^[a-zA-Z0-9-_]+$/', $newTableName)) {
            $response->json(['success' => false, 'error' => 'Ungültiger Formname. Verwenden Sie nur Buchstaben, Zahlen, Bindestriche und Unterstriche.']);
            return;
        }

        $checkQuery = query("SELECT * FROM table_settings WHERE table_name='$newTableName' AND project='$project'");
        if (mysqli_num_rows($checkQuery) > 0) {
            $response->json(['success' => false, 'error' => 'Eine Form mit diesem Namen existiert bereits.']);
            return;
        }

        $oldFormQuery = query("SELECT * FROM table_settings WHERE table_name='$oldTableName' AND project='$project'");
        if (mysqli_num_rows($oldFormQuery) == 0) {
            $response->json(['success' => false, 'error' => 'Ursprüngliche Form nicht gefunden.']);
            return;
        }

        $oldPhysicalTableName = self::buildTableName($project, $oldTableName);
        $newPhysicalTableName = self::buildTableName($project, $newTableName);

        mysqli_autocommit($GLOBALS['con'], false);

        try {
            $updateFormQuery = "UPDATE table_settings SET table_name='$newTableName' WHERE table_name='$oldTableName' AND project='$project'";
            if (!query($updateFormQuery)) {
                throw new Exception('Fehler beim Aktualisieren der Form-Einstellungen');
            }

            $tableExistsQuery = query("SHOW TABLES LIKE '$oldPhysicalTableName'");
            if (mysqli_num_rows($tableExistsQuery) > 0) {
                $renameTableQuery = "RENAME TABLE `$oldPhysicalTableName` TO `$newPhysicalTableName`";
                if (!query($renameTableQuery)) {
                    throw new Exception('Fehler beim Umbenennen der Datentabelle');
                }
            }

            if (class_exists('TableTriggers')) {
                $triggerSystem = new TableTriggers();
                $triggerSystem->renameTableTriggers($project, $oldPhysicalTableName, $newPhysicalTableName);
            }

            mysqli_commit($GLOBALS['con']);
            $response->json(['success' => true, 'message' => 'Form erfolgreich umbenannt']);
        } catch (Exception $e) {
            mysqli_rollback($GLOBALS['con']);
            $response->json(['success' => false, 'error' => $e->getMessage()]);
        }

        mysqli_autocommit($GLOBALS['con'], true);
    }

    /**
     * PUT /v2/tables/structure
     * Update form structure
     */
    public function updateStructure(Request $request, Response $response): void
    {
        $tableJSON = $request->input('table');
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableJSON || !$tableName || !$project) {
            $response->error('form, table_name and project are required', 400);
            return;
        }

        $formData = json_decode($tableJSON, true);
        if (!$formData || !isset($formData['title'], $formData['inputs'])) {
            $response->json(['success' => false, 'error' => 'Ungültiges JSON-Format']);
            return;
        }

        mysqli_autocommit($GLOBALS['con'], false);

        try {
            $updateFormQuery = "UPDATE table_settings SET table_json='$tableJSON' WHERE table_name='$tableName' AND project='$project'";
            if (!query($updateFormQuery)) {
                throw new Exception('Fehler beim Aktualisieren der Form-Einstellungen');
            }

            $tableName = createTableName($project . "_" . $tableName);

            $tableExistsQuery = query("SHOW TABLES LIKE '$tableName'");
            if (mysqli_num_rows($tableExistsQuery) > 0) {
                $existingColumnsResult = query("SHOW COLUMNS FROM `$tableName`");
                $existingColumns = [];
                while ($column = fetch_assoc($existingColumnsResult)) {
                    $existingColumns[] = $column['Field'];
                }

                foreach ($formData['inputs'] as $field) {
                    $fieldName = self::sanitizeName($field['name']);

                    if (!in_array($fieldName, $existingColumns)) {
                        $fieldType = self::mapFieldType($field['type']);
                        $alterSql = "ALTER TABLE `$tableName` ADD COLUMN `$fieldName` $fieldType";
                        if (!query($alterSql)) {
                            throw new Exception("Fehler beim Hinzufügen der Spalte: $fieldName");
                        }

                        if (($field['type'] ?? '') === 'relation' && !empty($field['relatedTable'])) {
                            $relatedPhysical = self::buildTableName($project, $field['relatedTable']);
                            $constraint = self::relationConstraintName($tableName, $fieldName);
                            if (!query("ALTER TABLE `$tableName` ADD CONSTRAINT `$constraint` FOREIGN KEY (`$fieldName`) REFERENCES `$relatedPhysical`(id) ON DELETE SET NULL")) {
                                throw new Exception("Fehler beim Erstellen der Relation: $fieldName");
                            }
                        }
                    }
                }
            }

            mysqli_commit($GLOBALS['con']);
            $response->json(['success' => true, 'message' => 'Form-Struktur erfolgreich aktualisiert']);
        } catch (Exception $e) {
            mysqli_rollback($GLOBALS['con']);
            $response->json(['success' => false, 'error' => $e->getMessage()]);
        }

        mysqli_autocommit($GLOBALS['con'], true);
    }

    /**
     * GET /v2/tables/schema
     * Get form schema
     */
    public function getSchema(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $query = query("SELECT table_json FROM table_settings WHERE table_name='$tableName' AND project='$project'");
        if (mysqli_num_rows($query) > 0) {
            $form = fetch_assoc($query);
            $formData = json_decode($form['table_json'], true);

            if ($formData && isset($formData['inputs'])) {
                $schema = [];
                foreach ($formData['inputs'] as $input) {
                    $schema[] = [
                        'name' => self::sanitizeName($input['name']),
                        'label' => $input['label'] ?? $input['name'],
                        'type' => $input['type'] ?? 'text',
                        'placeholder' => $input['placeholder'] ?? '',
                        'options' => $input['options'] ?? [],
                        'relatedTable' => $input['relatedTable'] ?? '',
                        'relatedDisplayField' => $input['relatedDisplayField'] ?? ''
                    ];
                }
                $response->json(['success' => true, 'schema' => $schema]);
            } else {
                $response->json(['success' => false, 'error' => 'Invalid form schema']);
            }
        } else {
            $response->json(['success' => false, 'error' => 'Form not found']);
        }
    }

    /**
     * GET /v2/tables/entry/{id}
     * Get a single form entry
     */
    public function getEntry(Request $request, Response $response): void
    {
        $entryId = escape_string($request->params['id']);
        $shortTableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$entryId || !$shortTableName || !$project) {
            $response->error('id, table_name and project are required', 400);
            return;
        }

        $relationMap = self::getRelationMap($project, $shortTableName);
        $tableName = self::buildTableName($project, $shortTableName);

        $query = query("SELECT * FROM `$tableName` WHERE id='$entryId'");
        if (mysqli_num_rows($query) > 0) {
            $entry = fetch_assoc($query);
            foreach ($relationMap as $field => $related) {
                $entry[$field . '_label'] = self::resolveRelationLabel($related, $entry[$field] ?? null);
            }
            $response->json(['success' => true, 'entry' => $entry]);
        } else {
            $response->json(['success' => false, 'error' => 'Entry not found']);
        }
    }

    /**
     * GET /v2/tables/tables
     * Get all tables for a project
     */
    public function getTables(Request $request, Response $response): void
    {
        $project = escape_string($request->input('project'));

        if (!$project) {
            $response->error('project is required', 400);
            return;
        }

        $tablesQuery = query("SELECT table_name, table_json, created_at FROM table_settings WHERE project='$project' ORDER BY created_at DESC");
        $tables = [];

        while ($form = fetch_assoc($tablesQuery)) {
            $tableName = self::buildTableName($project, $form['table_name']);

            $tableExistsQuery = query("SHOW TABLES LIKE '$tableName'");
            $exists = mysqli_num_rows($tableExistsQuery) > 0;
            $rowCount = 0;

            if ($exists) {
                $countQuery = query("SELECT COUNT(*) as count FROM `$tableName`");
                if ($countQuery) {
                    $countResult = fetch_assoc($countQuery);
                    $rowCount = $countResult['count'];
                }
            }

            $formData = json_decode($form['table_json'], true);
            $fieldCount = isset($formData['inputs']) ? count($formData['inputs']) : 0;

            $tables[] = [
                'name' => $form['table_name'],
                'table_name' => $tableName,
                'exists' => $exists,
                'row_count' => $rowCount,
                'field_count' => $fieldCount,
                'created_at' => $form['created_at']
            ];
        }

        $response->json(['success' => true, 'tables' => $tables]);
    }

    /**
     * DELETE /v2/tables/table
     * Drop a form table
     */
    public function dropTable(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $physicalTableName = self::buildTableName($project, $tableName);

        mysqli_autocommit($GLOBALS['con'], false);

        try {
            $dropQuery = "DROP TABLE IF EXISTS `$physicalTableName`";
            if (!query($dropQuery)) {
                throw new Exception('Fehler beim Löschen der Tabelle');
            }

            $deleteFormQuery = "DELETE FROM table_settings WHERE table_name='$tableName' AND project='$project'";
            if (!query($deleteFormQuery)) {
                throw new Exception('Fehler beim Löschen der Form-Einstellungen');
            }

            mysqli_commit($GLOBALS['con']);
            $response->json(['success' => true, 'message' => 'Form und Tabelle erfolgreich gelöscht']);
        } catch (Exception $e) {
            mysqli_rollback($GLOBALS['con']);
            $response->json(['success' => false, 'error' => $e->getMessage()]);
        }

        mysqli_autocommit($GLOBALS['con'], true);
    }

    /**
     * GET /v2/tables/tables-from-project
     * Get tables from a source project for import
     */
    public function getTablesFromProject(Request $request, Response $response): void
    {
        $sourceProject = escape_string($request->input('source_project'));

        if (!$sourceProject) {
            $response->error('source_project is required', 400);
            return;
        }

        $tables = [];
        $result = query("SELECT table_name, table_json FROM table_settings WHERE project = '$sourceProject'");

        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $formData = json_decode($row['table_json'], true);
                $tables[] = [
                    'name' => $row['table_name'],
                    'display_name' => $formData['title'] ?? $row['table_name'],
                    'description' => $formData['description'] ?? ''
                ];
            }
        }

        $response->json($tables);
    }

    /**
     * POST /v2/tables/import
     * Import table from another project
     */
    public function importTable(Request $request, Response $response): void
    {
        $sourceProject = escape_string($request->input('source_project'));
        $sourceTable = escape_string($request->input('source_table'));
        $targetProject = escape_string($request->input('target_project'));
        $newTableName = escape_string($request->input('new_table_name'));

        if (!$sourceProject || !$sourceTable || !$targetProject || !$newTableName) {
            $response->error('source_project, source_table, target_project and new_table_name are required', 400);
            return;
        }

        try {
            mysqli_autocommit($GLOBALS['con'], false);
            $result = query("SELECT table_json FROM table_settings WHERE project = '$sourceProject' AND table_name = '$sourceTable'");

            if (!$result || mysqli_num_rows($result) == 0) {
                throw new Exception("Source table configuration not found");
            }

            $row = mysqli_fetch_assoc($result);
            $tableJSON = $row['table_json'];
            $formData = json_decode($tableJSON, true);

            if (!$formData) {
                throw new Exception("Invalid form configuration");
            }

            $formData['title'] = str_replace('project_', '', $newTableName);
            $updatedTableJSON = json_encode($formData);

            if (!query("INSERT INTO table_settings (table_name, table_json, project) VALUES ('$newTableName', '$updatedTableJSON', '$targetProject')")) {
                throw new Exception("Failed to create form configuration");
            }

            $title = self::sanitizeName($formData['title']);
            $tableName = str_replace(["-", " ", "ä", "Ä", "ü", "Ü", "ö", "Ö"], ["_", "_", "a", "a", "u", "u", "o", "o"], strtolower($targetProject . "_" . $title));

            $sql = "CREATE TABLE $tableName (
                id INT AUTO_INCREMENT PRIMARY KEY";

            foreach ($formData['inputs'] as $field) {
                $name = self::sanitizeName($field['name']);
                $type = self::mapFieldType($field['type']);
                $sql .= ", $name $type";
            }
            $sql .= ", created_at DATETIME DEFAULT CURRENT_TIMESTAMP";
            $sql .= ");";

            if (!query($sql)) {
                throw new Exception("Failed to create table structure");
            }

            $sourceTableName = str_replace(["-", " ", "ä", "Ä", "ü", "Ü", "ö", "Ö"], ["_", "_", "a", "a", "u", "u", "o", "o"], strtolower($sourceProject . "_" . $sourceTable));
            $checkTable = query("SHOW TABLES LIKE '$sourceTableName'");

            if ($checkTable && mysqli_num_rows($checkTable) > 0) {
                $columns = [];
                $columnsResult = query("SHOW COLUMNS FROM $sourceTableName");
                while ($col = mysqli_fetch_assoc($columnsResult)) {
                    if ($col['Field'] != 'id' && $col['Field'] != 'created_at') {
                        $columns[] = $col['Field'];
                    }
                }

                if (!empty($columns)) {
                    $columnsList = implode(', ', $columns);
                    if (!query("INSERT INTO $tableName ($columnsList) SELECT $columnsList FROM $sourceTableName")) {
                        throw new Exception("Failed to copy table data");
                    }
                }
            }

            mysqli_commit($GLOBALS['con']);
            $response->json(['success' => true, 'message' => 'Table imported successfully']);
        } catch (Exception $e) {
            mysqli_rollback($GLOBALS['con']);
            $response->json(['success' => false, 'message' => $e->getMessage()]);
        }

        mysqli_autocommit($GLOBALS['con'], true);
    }

    public function getInfo(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $query = query("SELECT * FROM table_settings WHERE table_name='$tableName' AND project='$project'");
        if (mysqli_num_rows($query) > 0) {
            $form = fetch_assoc($query);
            $response->json([
                'id' => $form['table_id'],
                'title' => json_decode($form['table_json'], true)['title'] ?? '',
                'createdOn' => $form['created_at'],
                'projectID' => getProjectID($project),
            ]);
        } else {
            $response->json([]);
        }
    }

    /**
     * GET /v2/tables/relation-options
     * Search rows of a relation field's related table, for the picker UI
     */
    public function getRelationOptions(Request $request, Response $response): void
    {
        $project = escape_string($request->input('project'));
        $tableName = escape_string($request->input('table'));
        $field = escape_string($request->input('field'));

        if (!$project || !$tableName || !$field) {
            $response->error('project, table and field are required', 400);
            return;
        }

        $relationMap = self::getRelationMap($project, $tableName);
        $fieldName = self::sanitizeName($field);

        if (!isset($relationMap[$fieldName])) {
            $response->error('Not a relation field', 400);
            return;
        }

        $relatedTable = $relationMap[$fieldName]['relatedTable'];
        $displayField = $relationMap[$fieldName]['relatedDisplayField'];

        $columnsResult = query("SHOW COLUMNS FROM `$relatedTable`");
        $columns = [];
        if ($columnsResult) {
            while ($col = mysqli_fetch_assoc($columnsResult)) {
                $columns[] = $col['Field'];
            }
        }

        if (!in_array($displayField, $columns, true)) {
            $response->error('Invalid display field configuration', 400);
            return;
        }

        $searchSql = '';
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $term = escape_string(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search));
            $searchSql = " WHERE `$displayField` LIKE '%$term%'";
        }

        $result = query("SELECT id, `$displayField` AS label FROM `$relatedTable`$searchSql ORDER BY `$displayField` LIMIT 50");
        $values = [];
        if ($result) {
            while ($row = fetch_assoc($result)) {
                $values[] = ['id' => $row['id'], 'label' => $row['label']];
            }
        }

        $response->json(['success' => true, 'values' => $values]);
    }

    /**
     * GET /v2/tables/export/csv
     * Export form data as CSV
     */
    public function exportCSV(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $tableName = self::buildTableName($project, $tableName);

        $tableCheck = query("SHOW TABLES LIKE '$tableName'");
        if (!$tableCheck || mysqli_num_rows($tableCheck) === 0) {
            $response->error('Form table not found', 404);
            return;
        }

        $data = query(self::exportSelect($tableName, $request));

        if (!$data) {
            $response->error('Error fetching data', 500);
            return;
        }

        $fields = query("SHOW COLUMNS FROM `$tableName`");
        $columns = [];
        while ($field = mysqli_fetch_assoc($fields)) {
            $columns[] = $field['Field'];
        }

        ob_start();
        $output = fopen('php://output', 'w');

        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($output, $columns);

        while ($row = mysqli_fetch_assoc($data)) {
            $rowData = [];
            foreach ($columns as $column) {
                $rowData[] = $row[$column];
            }
            fputcsv($output, $rowData);
        }

        fclose($output);
        $content = ob_get_clean();

        $response->download($content, $tableName . '_export_' . date('Y-m-d') . '.csv', 'text/csv; charset=utf-8');
    }

    /**
     * GET /v2/tables/export/excel
     * Export form data as Excel (XLSX)
     */
    public function exportExcel(Request $request, Response $response): void
    {
        $tableName = escape_string($request->input('table_name'));
        $project = escape_string($request->input('project'));

        if (!$tableName || !$project) {
            $response->error('table_name and project are required', 400);
            return;
        }

        $tableName = self::buildTableName($project, $tableName);

        $tableCheck = query("SHOW TABLES LIKE '$tableName'");
        if (!$tableCheck || mysqli_num_rows($tableCheck) === 0) {
            $response->error('Form table not found', 404);
            return;
        }

        $data = query(self::exportSelect($tableName, $request));

        if (!$data) {
            $response->error('Error fetching data', 500);
            return;
        }

        $fields = query("SHOW COLUMNS FROM `$tableName`");
        $columns = [];
        while ($field = mysqli_fetch_assoc($fields)) {
            $columns[] = $field['Field'];
        }

        $rows = [];
        while ($row = mysqli_fetch_assoc($data)) {
            $rowData = [];
            foreach ($columns as $column) {
                $rowData[] = $row[$column];
            }
            $rows[] = $rowData;
        }

        if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
            require_once __DIR__ . '/../vendor/autoload.php';

            try {
                $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();

                $col = 'A';
                foreach ($columns as $column) {
                    $sheet->setCellValue($col . '1', $column);
                    $sheet->getStyle($col . '1')->getFont()->setBold(true);
                    $col++;
                }

                $rowNum = 2;
                foreach ($rows as $row) {
                    $col = 'A';
                    foreach ($row as $cell) {
                        $sheet->setCellValue($col . $rowNum, $cell);
                        $col++;
                    }
                    $rowNum++;
                }

                foreach (range('A', $col) as $columnID) {
                    $sheet->getColumnDimension($columnID)->setAutoSize(true);
                }

                $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

                while (ob_get_level()) {
                    ob_end_clean();
                }

                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="' . $tableName . '_export_' . date('Y-m-d') . '.xlsx"');
                header('Cache-Control: max-age=0');
                header('Pragma: public');

                $writer->save('php://output');
                exit;
            } catch (\Exception $e) {
                error_log('Excel export error: ' . $e->getMessage());
            }
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $tableName . '_export_' . date('Y-m-d') . '.csv"');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($output, $columns);

        foreach ($rows as $row) {
            fputcsv($output, $row);
        }

        fclose($output);
        exit;
    }
}
