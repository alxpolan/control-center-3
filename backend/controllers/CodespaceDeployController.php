<?php

require_once __DIR__ . '/../helpers/deploy.php';

class CodespaceDeployController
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

    public function trigger(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $deployment = deploy_queue($codespace['id']);
        if (!$deployment) {
            $response->error('No committed code to deploy. Commit and push changes first.', 400);
            return;
        }

        $response->json(['success' => true, 'deployment' => $deployment]);
    }

    public function list(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $response->json([
            'success' => true,
            'deployments' => deploy_list_for_frontend((int) $codespace['id'])
        ]);
    }

    public function buildLogs(Request $request, Response $response): void
    {
        $codespace = $this->resolveCodespace($request);
        if (!$codespace) {
            $response->error('Codespace not found or no permission', 404);
            return;
        }

        $codespaceId = (int) $codespace['id'];
        $deploymentId = (int) $request->input('deployment', 0);

        if ($deploymentId > 0) {
            $dep = deploy_get($deploymentId);
            if (!$dep || (int) $dep['codespace_id'] !== $codespaceId) {
                $response->error('Deployment not found for this codespace', 404);
                return;
            }
        } else {
            $res = query("SELECT * FROM deployments WHERE codespace_id='$codespaceId' ORDER BY id DESC LIMIT 1");
            $dep = ($res && mysqli_num_rows($res) > 0) ? mysqli_fetch_assoc($res) : null;
            if (!$dep) {
                $response->error('No deployments yet for this codespace', 404);
                return;
            }
        }

        $log = '';
        if (!empty($dep['build_log']) && file_exists($dep['build_log'])) {
            $log = (string) file_get_contents($dep['build_log']);
        }

        $lines = (int) $request->input('lines', 500);
        if ($lines < 1) {
            $lines = 500;
        }
        if ($lines > 5000) {
            $lines = 5000;
        }
        $all = $log === '' ? [] : explode("\n", rtrim($log, "\n"));
        $truncated = count($all) > $lines;
        if ($truncated) {
            $log = implode("\n", array_slice($all, -$lines)) . "\n";
        }

        $response->json([
            'success' => true,
            'deployment' => [
                'uid' => (string) $dep['id'],
                'status' => $dep['status'],
                'readyState' => deploy_status_to_ready_state($dep['status']),
                'url' => $dep['url'],
                'commit' => $dep['commit_sha'],
                'created' => $dep['created_at'],
                'error' => $dep['error_msg'],
            ],
            'truncated' => $truncated,
            'log' => $log,
        ]);
    }
}
