<?php
require_once "head.php";
$json = [];

// Primary key of a table, resolved via information_schema. Never warns and
// never returns null: falls back to the first column (then 'id') when the
// lookup fails, e.g. on a different schema name or a table without PK.
function mysql_table_pk($table, $columnsArray)
{
    $res = query("SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE (`TABLE_SCHEMA` = 'control_center') AND (`TABLE_NAME` = '$table') AND (`COLUMN_KEY` = 'PRI')");
    $row = $res ? fetch_assoc($res) : null;
    if ($row && !empty($row['COLUMN_NAME'])) {
        return $row['COLUMN_NAME'];
    }
    if (!empty($columnsArray)) {
        return $columnsArray[0];
    }
    return 'id';
}

// Relation fields (type 'relation') configured for a physical table, resolved
// by scanning table_settings for the row whose project+table_name builds this
// physical name. Returns [columnName => ['relatedTable' => physical name, 'relatedDisplayField' => column]].
function mysql_relation_fields($physicalTableName)
{
    $relations = [];
    $rows = query("SELECT table_name, project, table_json FROM table_settings");
    if (!$rows) {
        return $relations;
    }

    while ($row = fetch_assoc($rows)) {
        if (createTableName($row['project'] . "_" . $row['table_name']) !== $physicalTableName) {
            continue;
        }

        $data = json_decode($row['table_json'], true);
        if (!$data || !isset($data['inputs'])) {
            break;
        }

        foreach ($data['inputs'] as $input) {
            if (($input['type'] ?? '') !== 'relation' || empty($input['relatedTable']) || empty($input['relatedDisplayField'])) {
                continue;
            }

            $fieldName = str_replace(
                ["-", "ä", "Ä", "ü", "Ü", "ö", "Ö", "(", ")", " ", ".", ",", "!", "?", "@", "#", "$", "%", "^", "&", "*", "+", "=", "[", "]", "{", "}", "|", "\\", ":", ";", "\"", "'", "<", ">", "/"],
                ["_", "a", "a", "u", "u", "o", "o", "", "", "_", "_", "_", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", ""],
                strtolower($input['name'])
            );

            $relations[$fieldName] = [
                'relatedTable' => createTableName($row['project'] . "_" . $input['relatedTable']),
                'relatedDisplayField' => $input['relatedDisplayField'],
            ];
        }
        break;
    }

    return $relations;
}

// LEFT JOIN clause + extra SELECT columns ("<field>_label") for a table's relation fields.
function mysql_relation_join_sql($tbName, $relations)
{
    $joinSql = '';
    $selectExtra = '';
    $i = 0;
    foreach ($relations as $field => $rel) {
        $alias = "rel_$i";
        $relatedTable = escape_string($rel['relatedTable']);
        $displayField = escape_string($rel['relatedDisplayField']);
        $joinSql .= " LEFT JOIN `$relatedTable` AS `$alias` ON `$tbName`.`$field` = `$alias`.`id`";
        $selectExtra .= ", `$alias`.`$displayField` AS `{$field}_label`";
        $i++;
    }
    return [$joinSql, $selectExtra];
}

if (isset($_POST['getTables']) && $_POST['getTables']) {
    $tables = query("SHOW TABLES");
    $i = 0;
    foreach ($tables as $t) {
        $json[$i][0] = $t['Tables_in_control_center'];
        $i++;
    }
} elseif (isset($_POST['getDataById']) && isset($_POST['id']) && isset($_POST['project']) && isset($_POST['table'])) {
    $project = escape_string($_POST['project']);
    $table_name = escape_string($_POST['table']);
    $id = escape_string($_POST['id']);

    $tableName = createTableName($project . "_" . $table_name);
    $columns_query = "SHOW COLUMNS FROM $tableName";
    $columns_result = query($columns_query);

    if ($columns_result->num_rows > 0) {
        $columns = [];
        while ($column_row = $columns_result->fetch_assoc()) {
            $columns[] = $column_row["Field"];
        }

        $data_result = query("SELECT * FROM $tableName WHERE id = '$id'");

        if ($data_result->num_rows > 0) {
            $row = $data_result->fetch_assoc();
            foreach ($columns as $column) {
                $json[$column] = $row[$column];
            }
        } else {
            echo "Keine Daten gefunden.";
        }
    } else {
        echo "Keine Spalten gefunden.";
    }

} elseif (isset($_POST['getTableByName']) && $_POST['getTableByName']) {
    $i = 0;
    $tbName = strtolower(escape_string($_POST['getTableByName']));
    $columns = query("SHOW COLUMNS FROM `$tbName`");
    if ($columns) {
        while ($row = fetch_assoc($columns)) {
            $json['labels'][$i] = $row['Field'];
            $json['column_types'][$row['Field']] = $row['Type'];
            $columnsArray[] = $row['Field'];
            $i++;
        }
    } else {
        $json['error'] = "Table " . $tbName . " don't exists";
    }

    $sql_limit = "";
    if (isset($_POST['limit'])) {
        $limit = escape_string($_POST['limit']);
        $sql_limit = " LIMIT " . $limit;
    }

    $primary_key = mysql_table_pk($tbName, $columnsArray ?? []);
    $json['primary_key'] = $primary_key;

    // Optional sorting: sort the FULL table in SQL so pagination
    // (limit + load more) returns rows in the requested order.
    // Column is whitelisted against the real table columns.
    $sort_column = "`$tbName`.`$primary_key`";
    $sort_direction = "ASC";
    if (isset($_POST['sort_column']) && in_array($_POST['sort_column'], $columnsArray ?? [])) {
        $sort_column = "`$tbName`.`" . escape_string($_POST['sort_column']) . "`";
    }
    if (isset($_POST['sort_direction']) && strtolower($_POST['sort_direction']) === 'desc') {
        $sort_direction = "DESC";
    }
    $order_by = "ORDER BY $sort_column $sort_direction, `$tbName`.`$primary_key` $sort_direction";

    // Optional search: filter the FULL table in SQL across all columns.
    $search_sql = "";
    if (isset($_POST['search']) && trim($_POST['search']) !== '') {
        $term = escape_string(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($_POST['search'])));
        $likes = [];
        foreach ($columnsArray ?? [] as $col) {
            $likes[] = "`$tbName`.`" . escape_string($col) . "` LIKE '%$term%'";
        }
        if ($likes) {
            $search_sql = " WHERE (" . implode(" OR ", $likes) . ")";
        }
    }

    $relations = mysql_relation_fields($tbName);
    $json['relation_fields'] = array_keys($relations);
    list($relationJoinSql, $relationSelectExtra) = mysql_relation_join_sql($tbName, $relations);

    if (
        $data = query("SELECT `$tbName`.*$relationSelectExtra FROM `$tbName`$relationJoinSql$search_sql $order_by" . $sql_limit)
    ) {
        if (isset($_POST['limit'])) {
            $num_rows = 0;
            $count_result = query("SELECT COUNT(*) AS c FROM `$tbName`$search_sql");
            if ($count_result) {
                $num_rows = (int) fetch_assoc($count_result)['c'];
            }
            $json['total_rows'] = $num_rows;
            if ($num_rows > $limit) {
                $json['load_more_btn'] = true;
            }
        }
        $gg = 0;
        $columns = query("SHOW COLUMNS FROM `$tbName`");

        while ($d = fetch_assoc($data)) {
            $tr = [];

            for ($i = 0; $i < count($columnsArray); $i++) {
                $tr[] = $d[$columnsArray[$i]];

            }
            $json['data'][$gg] = $tr;

            foreach ($relations as $field => $rel) {
                $json['relation_labels'][$d[$primary_key]][$field] = $d[$field . '_label'] ?? null;
            }

            $gg++;
        }
    }
} elseif (isset($_POST['load_more']) && isset($_POST['current_limit']) && isset($_POST['table'])) {
    $tbName = strtolower(escape_string($_POST['table']));
    $current_limit = escape_string($_POST['current_limit']);
    $new_limit = ($current_limit + 1) * 30;
    $offset = $current_limit * 30;
    $json['load_more_btn'] = false;

    $i = 0;
    $columns = query("SHOW COLUMNS FROM `$tbName`");

    if ($columns) {
        while ($row = fetch_assoc($columns)) {
            $columnsArray[] = $row['Field'];
            $i++;
        }
    } else {
        $json['error'] = "Table " . $tbName . " don't exists";
    }

    $primary_key = mysql_table_pk($tbName, $columnsArray ?? []);

    // Same ordering as getTableByName so follow-up pages continue the sort order.
    $sort_column = "`$tbName`.`$primary_key`";
    $sort_direction = "ASC";
    if (isset($_POST['sort_column']) && in_array($_POST['sort_column'], $columnsArray ?? [])) {
        $sort_column = "`$tbName`.`" . escape_string($_POST['sort_column']) . "`";
    }
    if (isset($_POST['sort_direction']) && strtolower($_POST['sort_direction']) === 'desc') {
        $sort_direction = "DESC";
    }
    $order_by = "ORDER BY $sort_column $sort_direction, `$tbName`.`$primary_key` $sort_direction";

    // Same search filter as getTableByName so paging continues the filtered set.
    $search_sql = "";
    if (isset($_POST['search']) && trim($_POST['search']) !== '') {
        $term = escape_string(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($_POST['search'])));
        $likes = [];
        foreach ($columnsArray ?? [] as $col) {
            $likes[] = "`$tbName`.`" . escape_string($col) . "` LIKE '%$term%'";
        }
        if ($likes) {
            $search_sql = " WHERE (" . implode(" OR ", $likes) . ")";
        }
    }

    $num_rows = 0;
    $count_result = query("SELECT COUNT(*) AS c FROM `$tbName`$search_sql");
    if ($count_result) {
        $num_rows = (int) fetch_assoc($count_result)['c'];
    }
    if ($num_rows > $new_limit) {
        $json['load_more_btn'] = true;
    }

    $relations = mysql_relation_fields($tbName);
    list($relationJoinSql, $relationSelectExtra) = mysql_relation_join_sql($tbName, $relations);

    if ($data = query("SELECT `$tbName`.*$relationSelectExtra FROM `$tbName`$relationJoinSql$search_sql $order_by LIMIT 30 OFFSET " . $offset)) {

        $gg = 0;
        $columns = query("SHOW COLUMNS FROM `$tbName`");

        while ($d = fetch_assoc($data)) {
            $tr = [];

            for ($i = 0; $i < count($columnsArray); $i++) {
                $tr[] = $d[$columnsArray[$i]];

            }
            $json['data'][$gg] = $tr;

            foreach ($relations as $field => $rel) {
                $json['relation_labels'][$d[$primary_key]][$field] = $d[$field . '_label'] ?? null;
            }

            $gg++;
        }
    }
} elseif (isset($_POST['updateField']) && isset($_POST['tableName']) && isset($_POST['fieldName']) && isset($_POST['newValue'])) {
    $tableName = strtolower(escape_string($_POST['tableName']));

    $columnsArray = [];
    $columns = query("SHOW COLUMNS FROM `$tableName`");
    if ($columns) {
        while ($row = fetch_assoc($columns)) {
            $columnsArray[] = $row['Field'];
        }
    }

    if (!in_array($_POST['fieldName'] ?? '', $columnsArray)) {
        $json['error'] = "Unknown field.";
    } else {
        $rawFieldName = $_POST['fieldName'];
        $fieldName = "`" . escape_string($rawFieldName) . "`";
        $newValue = escape_string($_POST['newValue']);

        $relations = mysql_relation_fields($tableName);
        $relationError = null;
        if (isset($relations[$rawFieldName]) && $newValue !== '') {
            $related = $relations[$rawFieldName];
            $relatedTable = escape_string($related['relatedTable']);
            $relExists = query("SELECT 1 FROM `$relatedTable` WHERE id = '$newValue' LIMIT 1");
            if (!$relExists || mysqli_num_rows($relExists) === 0) {
                $relationError = "Invalid relation value for field '$rawFieldName'.";
            }
        }

        if ($relationError) {
            $json['error'] = $relationError;
        } else {
            $primaryKey = mysql_table_pk($tableName, $columnsArray);

            if (isset($_POST['keyValue']) && $_POST['keyValue'] !== '') {
                // Preferred: address the row by primary key value.
                // Stable under sorting, searching and pagination.
                $keyValue = escape_string($_POST['keyValue']);
                $exists = query("SELECT 1 FROM `$tableName` WHERE `$primaryKey` = '$keyValue' LIMIT 1");
                if ($exists && mysqli_num_rows($exists) > 0) {
                    if (query("UPDATE `$tableName` SET $fieldName = '$newValue' WHERE `$primaryKey` = '$keyValue' LIMIT 1")) {
                        $json['success'] = true;
                    } else {
                        $json['error'] = "Failed to update the field.";
                    }
                } else {
                    $json['error'] = "Row not found.";
                }
            } elseif (isset($_POST['rowIndex'])) {
                // Legacy fallback: resolve the row by position in default order.
                $rowIndex = (int) $_POST['rowIndex'];
                $primaryKeyValue = fetch_assoc(query("SELECT `$primaryKey` FROM `$tableName` LIMIT $rowIndex, 1"))[$primaryKey];
                if (query("UPDATE `$tableName` SET $fieldName = '$newValue' WHERE `$primaryKey` = '$primaryKeyValue'")) {
                    $json['success'] = true;
                } else {
                    $json['error'] = "Failed to update the field.";
                }
            } else {
                $json['error'] = "Missing row identifier.";
            }
        }
    }
} elseif (isset($_POST['deleteRow']) && isset($_POST['tableName'])) {
    $tableName = strtolower(escape_string($_POST['tableName']));

    if (!isset($_POST['keyValue']) || $_POST['keyValue'] === '') {
        $json['error'] = "Missing row identifier.";
    } else {
        $columnsArray = [];
        $columns = query("SHOW COLUMNS FROM `$tableName`");
        if ($columns) {
            while ($row = fetch_assoc($columns)) {
                $columnsArray[] = $row['Field'];
            }
        }

        if (!$columnsArray) {
            $json['error'] = "Table " . $tableName . " don't exists";
        } else {
            $primaryKey = mysql_table_pk($tableName, $columnsArray);

            $keyValue = escape_string($_POST['keyValue']);
            $exists = query("SELECT 1 FROM `$tableName` WHERE `$primaryKey` = '$keyValue' LIMIT 1");
            if ($exists && mysqli_num_rows($exists) > 0) {
                if (query("DELETE FROM `$tableName` WHERE `$primaryKey` = '$keyValue' LIMIT 1")) {
                    $json['success'] = true;
                } else {
                    $json['error'] = "Failed to delete the row.";
                }
            } else {
                $json['error'] = "Row not found.";
            }
        }
    }
} elseif (isset($_POST['insertRow']) && isset($_POST['tableName']) && isset($_POST['row'])) {
    $tableName = strtolower(escape_string($_POST['tableName']));

    $columnsArray = [];
    $extra = [];
    $columns = query("SHOW COLUMNS FROM `$tableName`");
    if ($columns) {
        while ($row = fetch_assoc($columns)) {
            $columnsArray[] = $row['Field'];
            $extra[$row['Field']] = $row['Extra'];
        }
    }

    if (!$columnsArray) {
        $json['error'] = "Table " . $tableName . " don't exists";
    } else {
        $data = json_decode($_POST['row'], true);
        if (!is_array($data)) {
            $json['error'] = "Invalid row data.";
        } else {
            $relations = mysql_relation_fields($tableName);
            $relationError = null;
            foreach ($data as $field => $value) {
                if (isset($relations[$field]) && $value !== '' && $value !== null) {
                    $related = $relations[$field];
                    $relatedTable = escape_string($related['relatedTable']);
                    $escapedValue = escape_string($value);
                    $relExists = query("SELECT 1 FROM `$relatedTable` WHERE id = '$escapedValue' LIMIT 1");
                    if (!$relExists || mysqli_num_rows($relExists) === 0) {
                        $relationError = "Invalid relation value for field '$field'.";
                        break;
                    }
                }
            }

            if ($relationError) {
                $json['error'] = $relationError;
            } else {
                $primaryKey = mysql_table_pk($tableName, $columnsArray);

                $fields = [];
                $values = [];
                foreach ($data as $field => $value) {
                    if (!in_array($field, $columnsArray, true)) {
                        continue;
                    }
                    if ($field === $primaryKey && ($extra[$field] ?? '') === 'auto_increment') {
                        continue;
                    }
                    $fields[] = "`" . escape_string($field) . "`";
                    $values[] = "'" . escape_string((string) $value) . "'";
                }

                if (!$fields) {
                    $json['error'] = "No valid values provided.";
                } elseif (query("INSERT INTO `$tableName` (" . implode(',', $fields) . ") VALUES (" . implode(',', $values) . ")")) {
                    $json['success'] = true;
                    $json['id'] = mysqli_insert_id($GLOBALS['con']);
                } else {
                    $json['error'] = "Failed to insert the row.";
                }
            }
        }
    }
} elseif (isset($_POST['distinctValues']) && isset($_POST['tableName']) && isset($_POST['column'])) {
    $tableName = strtolower(escape_string($_POST['tableName']));

    $columnsArray = [];
    $columns = query("SHOW COLUMNS FROM `$tableName`");
    if ($columns) {
        while ($row = fetch_assoc($columns)) {
            $columnsArray[] = $row['Field'];
        }
    }

    if (!$columnsArray) {
        $json['error'] = "Table " . $tableName . " don't exists";
    } elseif (!in_array($_POST['column'], $columnsArray, true)) {
        $json['error'] = "Unknown column.";
    } else {
        $col = "`" . escape_string($_POST['column']) . "`";
        $limit = 500;
        $res = query("SELECT DISTINCT $col AS v FROM `$tableName` ORDER BY $col LIMIT $limit");
        $values = [];
        if ($res) {
            while ($r = fetch_assoc($res)) {
                $values[] = $r['v'];
            }
        }
        $json['success'] = true;
        $json['column'] = $_POST['column'];
        $json['values'] = $values;
        $json['truncated'] = count($values) >= $limit;
    }
}

echo echoJson($json);
?>
