<?php

require_once __DIR__ . '/../helpers/deploy.php';

class CodespaceEnvController
{
    private function resolveCodespace(Request $request): ?array
    {
        $project = $request->input('project', '');
        $codespace = $request->input('codespace', 'main');

        if ($project === '') {
            return null;
        }

        $cs = deploy_resolve_codespace($project, $codespace);
        if (!$cs || !checkUserProjectPermission($request->userID, $cs['project_id'])) {
            return null;
        }

        return $cs;
    }

    private function maskValue(string $value): string
    {
        $len = strlen($value);
        if ($len === 0) {
            return '(empty)';
        }
        if ($len <= 8) {
            return str_repeat('•', $len);
        }
        return substr($value, 0, 2) . str_repeat('•', min($len - 4, 12)) . substr($value, -2);
    }

    public function list(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $id = (int) $codespace['id'];
        $reveal = in_array(strtolower((string) $request->input('reveal', '')), ['1', 'true', 'yes'], true);

        $res = query("SELECT var_key, value_encrypted, target, updated_at FROM codespace_env_vars WHERE codespace_id='$id' ORDER BY var_key ASC");
        $vars = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $value = deploy_decrypt($row['value_encrypted']);
                $vars[] = [
                    'key' => $row['var_key'],
                    'target' => $row['target'],
                    'updated_at' => $row['updated_at'],
                    'value' => $reveal ? $value : $this->maskValue($value),
                ];
            }
        }

        $response->json([
            'success' => true,
            'revealed' => $reveal,
            'vars' => $vars,
        ]);
    }

    public function set(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $key = (string) $request->input('key', '');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) || strlen($key) > 128) {
            $response->error('Invalid key. Use 1-128 chars: letters, digits, underscore; must not start with a digit.', 400);
            return;
        }

        if (!$request->has('value')) {
            $response->error('value is required', 400);
            return;
        }
        $value = (string) $request->input('value', '');
        if (strlen($value) > 8192) {
            $response->error('value too long (max 8192 chars)', 400);
            return;
        }
        if (strpos($value, "\n") !== false || strpos($value, "\r") !== false) {
            $response->error('value must not contain line breaks (the deploy runtime strips them)', 400);
            return;
        }

        $target = strtolower((string) $request->input('target', 'both'));
        if (!in_array($target, ['build', 'runtime', 'both'], true)) {
            $response->error('target must be build, runtime or both', 400);
            return;
        }

        deploy_set_env_var((int) $codespace['id'], $key, $value, $target);

        $response->json([
            'success' => true,
            'key' => $key,
            'target' => $target,
            'note' => 'Takes effect on the next deploy. Redeploy the codespace to apply.',
        ]);
    }

    public function delete(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $key = trim((string) $request->input('key', ''));
        if ($key === '') {
            $response->error('key is required', 400);
            return;
        }

        deploy_delete_env_var((int) $codespace['id'], $key);

        $response->json([
            'success' => true,
            'key' => $key,
            'note' => 'Takes effect on the next deploy. Redeploy the codespace to apply.',
        ]);
    }
}
