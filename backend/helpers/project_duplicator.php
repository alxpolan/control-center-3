<?php

require_once __DIR__ . '/project.php';
require_once __DIR__ . '/deploy.php';
require_once __DIR__ . '/api_keys.php';
require_once __DIR__ . '/git.php';

class ProjectDuplicator
{
    private const FILESYSTEM_ROOT = '/var/www/api.fringelo.com/project_filesystems';
    private const MAX_REWRITE_BYTES = 2 * 1024 * 1024;

    private array $source;
    private string $oldId;
    private string $oldLink;
    private string $newId;
    private string $newLink;
    private array $undo = [];
    private array $sections = [];
    private array $codespaces = [];
    private array $apis = [];
    private array $subscriptions = [];
    private array $tables = [];
    private array $replacements = [];
    private array $warnings = [];

    public function __construct(array $source)
    {
        $this->source = $source;
        $this->oldId = $source['projectID'];
        $this->oldLink = $source['link'];
    }

    public function duplicate(string $name, string $link): array
    {
        $this->newId = generateRandomString(20);
        $this->newLink = $link;
        $this->replacements = [$this->oldId => $this->newId];

        try {
            $this->copyProject($name);
            $this->copyMembers();
            $this->copySidebar();
            $this->copyPages();
            $this->copyTables();
            $this->copyDashboards();
            $this->copySettings();
            $this->copyFilesystem();
            $this->copyCodespaces();
            $this->copySubscriptions();
            $this->configureCodespaces();
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }

        $this->deployCodespaces();

        return ['projectID' => $this->newId, 'link' => $this->newLink, 'warnings' => $this->warnings];
    }

    private function copyProject(string $name): void
    {
        $this->insert('projects', [
            'name' => $name,
            'link' => $this->newLink,
            'createdOn' => date('Y-m-d'),
            'projectID' => $this->newId,
        ] + $this->source);
    }

    private function copyMembers(): void
    {
        $this->copyRows('control_center_user_projects', 'projectID', $this->oldId, $this->newId);
        $this->copyRows('user_project_assignments', 'project_link', $this->oldLink, $this->newLink);
    }

    private function copySidebar(): void
    {
        foreach ($this->rows('project_sidebar_sections', 'projectID', $this->oldId) as $row) {
            foreach (['add_button_route', 'info_route', 'manage_route'] as $column) {
                $row[$column] = $this->relink($row[$column]);
            }
            $this->sections[$row['id']] = $this->insert('project_sidebar_sections', ['projectID' => $this->newId] + $row);
        }

        foreach ($this->rows('project_tools', 'projectID', $this->oldId) as $row) {
            $row['section_id'] = $this->sections[$row['section_id'] ?? 0] ?? $row['section_id'];
            $row['link'] = $this->relink($row['link']);
            $this->insert('project_tools', ['projectID' => $this->newId] + $row);
        }
    }

    private function copyPages(): void
    {
        foreach ($this->rows('control_center_project_views', 'projectID', $this->oldId) as $view) {
            $pageId = $view['pageID'];
            $page = $this->rows('control_center_pages', 'id', $pageId)[0] ?? null;
            if (!$page) {
                continue;
            }

            $url = preg_replace('#^project/' . preg_quote($this->oldLink, '#') . '(?=/|$)#', 'project/' . $this->newLink, $page['url']);
            if ($url !== $page['url']) {
                $page['url'] = $url;
                $pageId = $this->insert('control_center_pages', $page);
            }

            $this->insert('control_center_project_views', ['pageID' => $pageId, 'projectID' => $this->newId]);
        }
    }

    private function copyTables(): void
    {
        $settings = $this->rows('table_settings', 'project', $this->oldLink);

        foreach ($settings as $row) {
            $old = $this->physicalName($this->oldLink, $row['table_name']);
            if ($old === null) {
                $this->warnings[] = "Table {$row['table_name']} has no data table in the original";
                continue;
            }

            $new = createTableName($this->newLink) . substr($old, strlen(createTableName($this->oldLink)));
            if (strlen($new) > 64) {
                throw new Exception("The project name is too long for table {$row['table_name']}");
            }
            if ($this->tableExists($new)) {
                throw new Exception("A data table named $new already exists, choose another project name");
            }
            $this->tables[$old] = $new;
            $this->replacements[$old] = $new;
        }

        $this->run('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($this->tables as $old => $new) {
                $this->run($this->createStatement($old));
                $this->undo[] = fn() => query("DROP TABLE IF EXISTS `$new`");
                $this->run("INSERT INTO `$new` SELECT * FROM `$old`");
            }
        } finally {
            query('SET FOREIGN_KEY_CHECKS=1');
        }

        foreach ($settings as $row) {
            $row['section_id'] = $this->sections[$row['section_id'] ?? 0] ?? $row['section_id'];
            unset($row['table_id']);
            $this->insert('table_settings', ['project' => $this->newLink] + $row);
        }

        $this->copyRows('table_triggers', 'project', $this->oldLink, $this->newLink);
    }

    private function createStatement(string $table): string
    {
        $create = $this->fetch("SHOW CREATE TABLE `$table`")[0]['Create Table'];

        $create = preg_replace_callback('/^CREATE TABLE `[^`]+`/', fn() => "CREATE TABLE `{$this->tables[$table]}`", $create);
        $create = preg_replace_callback(
            '/REFERENCES `([^`]+)`/',
            fn($match) => 'REFERENCES `' . ($this->tables[$match[1]] ?? $match[1]) . '`',
            $create
        );

        return preg_replace_callback('/CONSTRAINT `[^`]+` /', fn() => '', $create);
    }

    private function copyDashboards(): void
    {
        foreach ($this->rows('control_center_dashboards', 'project', $this->oldLink) as $row) {
            $json = strtr($row['dashboard_json'], ['"' . $this->oldLink . '"' => '"' . $this->newLink . '"'] + $this->replacements);
            $row['dashboard_json'] = $this->relink($json);
            unset($row['dashboard_id']);
            $this->insert('control_center_dashboards', ['project' => $this->newLink] + $row);
        }
    }

    private function copySettings(): void
    {
        foreach ([$this->oldLink => $this->newLink, $this->oldId => $this->newId] as $old => $new) {
            $this->copyRows('control_center_modules', 'project', $old, $new);
            $this->copyRows('control_center_telegram_bot_configurations', 'project', $old, $new);
            $this->copyRows('app_users', 'project_id', $old, $new);
        }

        $this->copyRows('project_packages', 'projectID', $this->oldId, $this->newId);
        $this->copyRows('project_tasks', 'projectID', $this->oldId, $this->newId);

        foreach ($this->rows('project_services', 'projectID', $this->oldId) as $row) {
            $row['link'] = $this->relink($row['link']);
            $this->insert('project_services', ['projectID' => $this->newId] + $row);
        }
    }

    private function copyFilesystem(): void
    {
        $ids = [];
        $rows = $this->rows('project_filesystem', 'projectID', $this->oldId);

        foreach ($rows as $row) {
            $ids[$row['id']] = $this->insert('project_filesystem', ['projectID' => $this->newId] + $row);
        }

        foreach ($rows as $row) {
            if ($row['parent'] !== null && isset($ids[$row['parent']])) {
                $this->run("UPDATE project_filesystem SET parent='{$ids[$row['parent']]}' WHERE id='{$ids[$row['id']]}'");
            }
        }

        $this->copyDirectory(self::FILESYSTEM_ROOT . '/' . $this->oldId, self::FILESYSTEM_ROOT . '/' . $this->newId);
    }

    private function copyCodespaces(): void
    {
        foreach ($this->rows('project_codespaces', 'project_id', $this->oldId) as $row) {
            $old = (int) $row['id'];
            unset($row['created_at'], $row['updated_at']);
            $new = $this->insert('project_codespaces', ['project_id' => $this->newId] + $row);
            $this->codespaces[$old] = $new;
            $this->replacements[deploy_host($old)] = deploy_host($new);

            $this->copyDirectory(codespaceDataDir($old), codespaceDataDir($new));
            $this->copyDirectory(git_barePath($old), git_barePath($new));

            foreach ($this->rows('cms_apis', 'codespace_id', $old) as $api) {
                $apiId = $api['id'];
                $api['slug'] = $api['slug'] . '-' . $new;
                $api['codespace_id'] = $new;
                unset($api['created_at'], $api['updated_at']);
                $this->apis[$apiId] = $this->insert('cms_apis', $api);

                foreach ($this->rows('cms_api_endpoints', 'api_id', $apiId) as $endpoint) {
                    $this->insert('cms_api_endpoints', ['api_id' => $this->apis[$apiId]] + $endpoint);
                }
            }
        }
    }

    private function copySubscriptions(): void
    {
        foreach ($this->rows('project_api_subscriptions', 'projectID', $this->oldId) as $row) {
            $old = $row['id'];
            $oldKey = api_decrypt_key($row);
            $key = api_generate_key($this->newId);

            unset($row['created_at']);
            $new = $this->insert('project_api_subscriptions', [
                'projectID' => $this->newId,
                'api_id' => $this->apis[$row['api_id']] ?? $row['api_id'],
                'api_key' => '',
                'usage_count' => 0,
                'last_used' => null,
            ] + $row);
            api_store_key($new, $key);

            $this->subscriptions[$old] = $new;
            if ($oldKey !== '') {
                $this->replacements[$oldKey] = $key;
            }
        }
    }

    private function configureCodespaces(): void
    {
        foreach ($this->codespaces as $old => $new) {
            $this->copyRows('codespace_deploy_config', 'codespace_id', $old, $new);

            foreach ($this->rows('codespace_env_vars', 'codespace_id', $old) as $row) {
                $value = deploy_decrypt($row['value_encrypted']);
                $value = $value === $this->oldLink ? $this->newLink : strtr($value, $this->replacements);
                unset($row['created_at'], $row['updated_at']);
                $this->insert('codespace_env_vars', ['codespace_id' => $new, 'value_encrypted' => deploy_encrypt($value)] + $row);
            }

            foreach ($this->rows('codespace_api_activations', 'codespace_id', $old) as $row) {
                if (!isset($this->subscriptions[$row['subscription_id']])) {
                    continue;
                }
                unset($row['created_at'], $row['updated_at']);
                $this->insert('codespace_api_activations', [
                    'codespace_id' => $new,
                    'subscription_id' => $this->subscriptions[$row['subscription_id']],
                    'api_key' => $row['api_key'] === null ? null : strtr($row['api_key'], $this->replacements),
                ] + $row);
            }

            $this->rewriteFiles($new);
        }
    }

    private function rewriteFiles(int $codespaceId): void
    {
        $root = codespaceDataDir($codespaceId);
        if (!is_dir($root)) {
            return;
        }

        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn($file) => !$file->isLink() && !in_array($file->getFilename(), ['.git', 'node_modules'], true)
        );
        $mentions = [];
        $changed = false;

        foreach (new RecursiveIteratorIterator($filter) as $file) {
            if (!$file->isFile() || $file->getSize() > self::MAX_REWRITE_BYTES) {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            if ($content === false || strpos($content, "\0") !== false) {
                continue;
            }

            $updated = strtr($content, $this->replacements);
            if ($updated !== $content) {
                file_put_contents($file->getPathname(), $updated);
                $changed = true;
            }
            if (preg_match('/(?<![\w-])' . preg_quote($this->oldLink, '/') . '(?![\w-])/', $updated)) {
                $mentions[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        if ($mentions) {
            $this->warnings[] = "Code still mentions \"{$this->oldLink}\": " . implode(', ', array_slice($mentions, 0, 5));
        }

        if (!is_dir($root . '/.git')) {
            return;
        }

        git_exec($root, ['remote', 'set-url', 'origin', git_barePath($codespaceId)]);

        if ($changed) {
            git_exec($root, ['add', '-u']);
            git_exec($root, ['commit', '-m', 'Point duplicated project at its own keys']);
            [$code] = git_exec($root, ['push', 'origin', 'HEAD:main']);
            if ($code !== 0) {
                throw new Exception('The copied code could not be saved to its repository');
            }
        }
    }

    private function deployCodespaces(): void
    {
        foreach ($this->codespaces as $old => $new) {
            $ready = $this->fetch("SELECT id FROM deployments WHERE codespace_id='$old' AND status='ready' LIMIT 1");
            if ($ready && !deploy_queue($new)) {
                $this->warnings[] = "Codespace $new could not be deployed automatically";
            }
        }
    }

    private function copyDirectory(string $source, string $target): void
    {
        if (!is_dir($source)) {
            return;
        }

        $this->undo[] = fn() => exec('rm -rf -- ' . escapeshellarg($target));
        exec('cp -a -- ' . escapeshellarg($source) . ' ' . escapeshellarg($target) . ' 2>&1', $output, $code);

        if ($code !== 0) {
            throw new Exception('Files could not be copied');
        }
    }

    private function physicalName(string $project, string $table): ?string
    {
        $prefix = createTableName($project) . '_';
        $names = [$prefix . str_replace([' ', '-'], ['', '_'], mb_strtolower($table)), createTableName($project . '_' . $table)];

        foreach ($names as $name) {
            if ($this->tableExists($name)) {
                return $name;
            }
        }

        return null;
    }

    private function tableExists(string $name): bool
    {
        $name = escape_string($name);

        return (bool) $this->fetch("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$name'");
    }

    private function relink(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_replace('#(?<![\w-])project/' . preg_quote($this->oldLink, '#') . '(?![\w-])#', 'project/' . $this->newLink, $value);
    }

    private function run(string $sql)
    {
        $result = query($sql);
        if ($result === false) {
            throw new Exception('Database error: ' . mysqli_error($GLOBALS['con']));
        }

        return $result;
    }

    private function fetch(string $sql): array
    {
        return mysqli_fetch_all($this->run($sql), MYSQLI_ASSOC);
    }

    private function rows(string $table, string $column, $value): array
    {
        $value = escape_string((string) $value);

        return $this->fetch("SELECT * FROM `$table` WHERE `$column`='$value'");
    }

    private function copyRows(string $table, string $column, $old, $new): void
    {
        if (!$this->tableExists($table)) {
            return;
        }

        foreach ($this->rows($table, $column, $old) as $row) {
            unset($row['created_at'], $row['updated_at']);
            $this->insert($table, [$column => $new] + $row);
        }
    }

    private function insert(string $table, array $row): int
    {
        unset($row['id']);
        $columns = implode(',', array_map(fn($column) => "`$column`", array_keys($row)));
        $values = implode(',', array_map(
            fn($value) => $value === null ? 'NULL' : "'" . escape_string((string) $value) . "'",
            $row
        ));

        $this->run("INSERT INTO `$table` ($columns) VALUES ($values)");
        $id = (int) mysqli_insert_id($GLOBALS['con']);
        $primary = $table === 'table_settings' ? 'table_id' : ($table === 'control_center_dashboards' ? 'dashboard_id' : 'id');
        if ($id) {
            $this->undo[] = fn() => query("DELETE FROM `$table` WHERE `$primary`='$id'");
        }

        return $id;
    }

    private function rollback(): void
    {
        foreach (array_reverse($this->undo) as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                error_log('Duplicate rollback failed: ' . $e->getMessage());
            }
        }
    }
}
