<?php

require_once __DIR__ . '/../helpers/git.php';
require_once __DIR__ . '/../helpers/deploy.php';
require_once __DIR__ . '/../helpers/codespace_files.php';

class CodespaceUploadController
{
    private const VALID_SECONDS = 900;

    public function createUrl(Request $request, Response $response): void
    {
        try {
            $codespaceId = requireExistingCodespace($request->userID, $request->input('project', ''), $request->input('codespace', ''));
        } catch (Exception $e) {
            $response->error($e->getMessage(), 404);
            return;
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $userId = (int) $request->userID;
        $replace = filter_var($request->input('replace', false), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $deploy = filter_var($request->input('deploy', false), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $message = escape_string(mb_substr(trim((string) $request->input('message', '')), 0, 200));
        $now = time();
        $expires = $now + self::VALID_SECONDS;

        query("DELETE FROM codespace_uploads WHERE expires_at < '" . ($now - 86400) . "'");
        $saved = query("INSERT INTO codespace_uploads (token_hash, codespace_id, user_id, replace_files, deploy, message, expires_at)
                        VALUES ('$hash', '$codespaceId', '$userId', '$replace', '$deploy', '$message', '$expires')");

        if (!$saved) {
            $response->error('Could not create the upload URL', 500);
            return;
        }

        $response->json([
            'success' => true,
            'url' => 'https://api.fringelo.com/v2/codespace-upload/' . $token,
            'expires_in' => self::VALID_SECONDS,
            'max_bytes' => CodespaceFiles::MAX_ARCHIVE_BYTES,
        ]);
    }

    public function receive(Request $request, Response $response): void
    {
        $hash = hash('sha256', $request->params['token']);
        $now = time();

        query("UPDATE codespace_uploads SET used_at='$now' WHERE token_hash='$hash' AND used_at IS NULL AND expires_at > '$now'");
        if (mysqli_affected_rows($GLOBALS['con']) !== 1) {
            $response->error('This upload URL is invalid, expired or already used. Request a new one.', 403);
            return;
        }

        set_time_limit(300);
        ignore_user_abort(true);

        $upload = fetch_assoc(query("SELECT u.*, c.project_id FROM codespace_uploads u
                                     JOIN project_codespaces c ON c.id = u.codespace_id
                                     WHERE u.token_hash='$hash'"));

        if (!$upload || !checkUserProjectPermission($upload['user_id'], $upload['project_id'])) {
            $response->error('No permission for this codespace', 403);
            return;
        }

        $workspace = dirname(codespaceDataDir($upload['codespace_id'])) . '/.uploads/' . bin2hex(random_bytes(8));

        try {
            mkdir($workspace . '/files', 0700, true);
            $this->saveBody($workspace . '/archive');
            CodespaceFiles::unpack($workspace . '/archive', $workspace . '/files');
            $response->json($this->apply($upload, $workspace . '/files'));
        } catch (Throwable $e) {
            query("UPDATE codespace_uploads SET used_at=NULL WHERE token_hash='$hash'");
            $response->error($e->getMessage(), 400);
        } finally {
            CodespaceFiles::removeTree($workspace);
        }
    }

    private function saveBody(string $target): void
    {
        $limit = CodespaceFiles::MAX_ARCHIVE_BYTES;

        if (disk_free_space(dirname($target)) < 2 * CodespaceFiles::MAX_UNPACKED_BYTES) {
            throw new Exception('The server is low on disk space, so the upload was refused');
        }

        $input = fopen('php://input', 'rb');
        $output = fopen($target, 'wb');
        $bytes = stream_copy_to_stream($input, $output, $limit + 1);
        fclose($input);
        fclose($output);

        if (!$bytes) {
            throw new Exception('The upload is empty. Send the archive as the request body.');
        }
        if ($bytes > $limit) {
            throw new Exception('The archive is larger than ' . ($limit / 1048576) . ' MB');
        }
    }

    private function apply(array $upload, string $source): array
    {
        $codespaceId = (int) $upload['codespace_id'];
        $root = codespaceDataDir($codespaceId);
        $content = CodespaceFiles::collect($source);

        $lock = fopen(dirname($root) . '/.uploads/cs-' . $codespaceId . '.lock', 'c');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new Exception('Another upload to this codespace is running. Try again in a moment.');
        }

        try {
            git_ensureRepo($root, $codespaceId);
            $this->commit($root, 'Save changes before upload');

            try {
                $deleted = $upload['replace_files'] ? $this->deleteMissing($root, $content['files']) : 0;
                $this->moveFiles($source, $root, $content['files']);
                $message = $upload['message'] ?: 'Upload ' . count($content['files']) . ' files';
                $changed = $this->commit($root, $message);
            } catch (Throwable $e) {
                git_exec($root, ['reset', '--hard', 'HEAD']);
                git_exec($root, ['clean', '-fd']);
                throw $e;
            }

            $this->git($root, ['push', 'origin', 'HEAD:main']);
            $sha = trim($this->git($root, ['rev-parse', 'HEAD']));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return [
            'success' => true,
            'files' => count($content['files']),
            'bytes' => $content['bytes'],
            'deleted' => $deleted,
            'skipped' => array_slice($content['skipped'], 0, 50),
            'changed' => $changed,
            'commit' => $sha,
            'deployment' => $upload['deploy'] ? deploy_queue($codespaceId) : null,
        ];
    }

    private function deleteMissing(string $root, array $files): int
    {
        $keep = array_flip($files);
        $deleted = 0;

        foreach (explode("\0", $this->git($root, ['ls-files', '-z'])) as $file) {
            if ($file === '' || isset($keep[$file])) {
                continue;
            }
            $path = $root . '/' . $file;
            if (is_link($path) || is_file($path)) {
                unlink($path);
                $deleted++;
            }
            for ($dir = dirname($path); $dir !== $root && @rmdir($dir); $dir = dirname($dir));
        }

        return $deleted;
    }

    private function moveFiles(string $source, string $root, array $files): void
    {
        foreach ($files as $file) {
            $target = CodespaceFiles::resolve($root, $file);
            $dir = dirname($target);

            if (is_dir($target) || (!is_dir($dir) && !@mkdir($dir, 0755, true))) {
                throw new Exception("Cannot write $file: a file and a folder have the same name");
            }

            $mode = is_executable($source . '/' . $file) ? 0755 : 0644;
            if (!rename($source . '/' . $file, $target)) {
                throw new Exception("Cannot write $file");
            }
            chmod($target, $mode);
        }
    }

    private function commit(string $root, string $message): bool
    {
        $this->git($root, ['add', '-A']);
        list($code) = git_exec($root, ['diff', '--cached', '--quiet']);
        if ($code === 0) {
            return false;
        }

        $this->git($root, ['commit', '-m', $message]);
        return true;
    }

    private function git(string $root, array $args): string
    {
        list($code, $output) = git_exec($root, $args);
        if ($code !== 0) {
            throw new Exception('git ' . $args[0] . ' failed: ' . trim($output));
        }

        return $output;
    }
}
