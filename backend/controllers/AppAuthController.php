<?php

require_once __DIR__ . '/../helpers/api_keys.php';

class AppAuthController
{
    private const APP_AUTH_SLUG = 'app-auth';

    private function resolvePublicProjectId(Request $request): ?string
    {
        $headerProjectId = $_SERVER['HTTP_X_FRINGELO_PROJECT'] ?? null;
        if (!$headerProjectId) {
            return null;
        }

        $key = $request->bearerToken();
        if (!$key) {
            return null;
        }

        $apiRow = fetch_assoc(query("SELECT id FROM cms_apis WHERE slug='" . self::APP_AUTH_SLUG . "' LIMIT 1"));
        if (!$apiRow) {
            return null;
        }

        $subscription = api_lookup_subscription($key, $apiRow['id']);
        if (!$subscription) {
            return null;
        }

        if ((string) $subscription['projectID'] !== (string) $headerProjectId) {
            return null;
        }

        return (string) $subscription['projectID'];
    }

    private function resolveProject(Request $request): ?string
    {
        $projectLink = $request->input('project', '');
        if ($projectLink === '') {
            return null;
        }

        try {
            $projectID = getProjectID($projectLink);
        } catch (Exception $e) {
            return null;
        }

        if (!checkUserProjectPermission($request->userID, $projectID)) {
            return null;
        }

        return $projectID;
    }

    private function findAppUser(string $projectID, $userId): ?array
    {
        $userId = (int) $userId;
        $projectIDEsc = escape_string($projectID);
        $result = query("SELECT * FROM app_users WHERE id='$userId' AND project_id='$projectIDEsc'");
        if (!$result || mysqli_num_rows($result) === 0) {
            return null;
        }
        return fetch_assoc($result);
    }

    public function signUp(Request $request, Response $response): void
    {
        $projectID = $this->resolvePublicProjectId($request);
        if (!$projectID) {
            $response->error('Unauthorized', 401);
            return;
        }

        $emailIn = $request->input('email');
        $passwordIn = $request->input('password');
        $displayNameIn = (string) $request->input('display_name', '');

        if (empty($emailIn) || empty($passwordIn)) {
            $response->error('email and password are required', 400);
            return;
        }

        if (!filter_var($emailIn, FILTER_VALIDATE_EMAIL)) {
            $response->error('Invalid email address', 400);
            return;
        }

        if (strlen($passwordIn) < 8) {
            $response->error('Password must be at least 8 characters', 400);
            return;
        }

        $email = escape_string(strtolower(trim($emailIn)));
        $displayName = escape_string(substr($displayNameIn, 0, 255));
        $projectIDEsc = escape_string($projectID);

        $existing = query("SELECT id FROM app_users WHERE project_id='$projectIDEsc' AND email='$email'");
        if ($existing && mysqli_num_rows($existing) > 0) {
            $response->error('An account with this email already exists', 409);
            return;
        }

        $passwordHash = password_hash($passwordIn, PASSWORD_DEFAULT);

        $insert = query("INSERT INTO app_users (project_id, email, password_hash, display_name) VALUES ('$projectIDEsc', '$email', '$passwordHash', '$displayName')");
        if (!$insert) {
            $response->error('Failed to create account', 500);
            return;
        }

        $userId = mysqli_insert_id($GLOBALS['con']);

        $response->success([
            'user' => [
                'id' => $userId,
                'email' => $email,
                'display_name' => $displayNameIn,
                'role' => 'member'
            ]
        ], 'Account created');
    }

    public function signIn(Request $request, Response $response): void
    {
        global $jwt_secret;

        $projectID = $this->resolvePublicProjectId($request);
        if (!$projectID) {
            $response->error('Unauthorized', 401);
            return;
        }

        $emailIn = $request->input('email');
        $passwordIn = $request->input('password');

        if (empty($emailIn) || empty($passwordIn)) {
            $response->error('email and password are required', 400);
            return;
        }

        $email = escape_string(strtolower(trim($emailIn)));
        $projectIDEsc = escape_string($projectID);

        $select = query("SELECT * FROM app_users WHERE project_id='$projectIDEsc' AND email='$email'");
        if (!$select || mysqli_num_rows($select) === 0) {
            $response->error('Invalid email or password', 401);
            return;
        }

        $user = fetch_assoc($select);

        if ($user['status'] !== 'active' || !password_verify($passwordIn, $user['password_hash'])) {
            $response->error('Invalid email or password', 401);
            return;
        }

        $payload = [
            'sub' => (int) $user['id'],
            'project_id' => $projectID,
            'typ' => 'app_user',
            'iat' => time(),
            'exp' => time() + 60 * 60 * 24 * 7
        ];

        $response->success([
            'token' => SimpleJWT::encode($payload, $jwt_secret),
            'user' => [
                'id' => (int) $user['id'],
                'email' => $user['email'],
                'display_name' => $user['display_name'],
                'role' => $user['role']
            ]
        ]);
    }

    public function verify(Request $request, Response $response): void
    {
        global $jwt_secret;

        $projectID = $this->resolvePublicProjectId($request);
        if (!$projectID) {
            $response->json(['valid' => false]);
            return;
        }

        $token = $request->input('token');
        if (!$token) {
            $response->json(['valid' => false]);
            return;
        }

        $payload = SimpleJWT::verify($token, $jwt_secret);
        if (!$payload || ($payload['typ'] ?? null) !== 'app_user' || empty($payload['sub'])) {
            $response->json(['valid' => false]);
            return;
        }

        if ((string) ($payload['project_id'] ?? '') !== (string) $projectID) {
            $response->json(['valid' => false]);
            return;
        }

        $appUser = $this->findAppUser($projectID, $payload['sub']);
        if (!$appUser || $appUser['status'] !== 'active') {
            $response->json(['valid' => false]);
            return;
        }

        $response->json([
            'valid' => true,
            'user' => [
                'id' => (int) $appUser['id'],
                'email' => $appUser['email'],
                'display_name' => $appUser['display_name'],
                'role' => $appUser['role']
            ]
        ]);
    }

    public function list(Request $request, Response $response): void
    {
        $projectID = $this->resolveProject($request);
        if (!$projectID) {
            $response->error('Project not found or no permission', 404);
            return;
        }

        $projectIDEsc = escape_string($projectID);
        $result = query("SELECT id, email, display_name, role, status, created_at FROM app_users WHERE project_id='$projectIDEsc' ORDER BY created_at DESC");

        $users = [];
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $users[] = [
                    'id' => (int) $row['id'],
                    'email' => $row['email'],
                    'display_name' => $row['display_name'],
                    'role' => $row['role'],
                    'status' => $row['status'],
                    'created_at' => $row['created_at']
                ];
            }
        }

        $response->json(['success' => true, 'users' => $users]);
    }

    public function setRole(Request $request, Response $response): void
    {
        $projectID = $this->resolveProject($request);
        if (!$projectID) {
            $response->error('Project not found or no permission', 404);
            return;
        }

        $userId = $request->input('user_id');
        $role = (string) $request->input('role', '');

        if (!$userId || $role === '') {
            $response->error('user_id and role are required', 400);
            return;
        }

        if (strlen($role) > 50 || preg_match('/[\x00-\x1F\x7F]/', $role)) {
            $response->error('Invalid role', 400);
            return;
        }

        $appUser = $this->findAppUser($projectID, $userId);
        if (!$appUser) {
            $response->error('User not found', 404);
            return;
        }

        $roleEsc = escape_string($role);
        $idEsc = (int) $appUser['id'];
        query("UPDATE app_users SET role='$roleEsc' WHERE id='$idEsc'");

        $response->success([], 'Role updated');
    }

    public function delete(Request $request, Response $response): void
    {
        $projectID = $this->resolveProject($request);
        if (!$projectID) {
            $response->error('Project not found or no permission', 404);
            return;
        }

        $userId = $request->input('user_id');
        if (!$userId) {
            $response->error('user_id is required', 400);
            return;
        }

        $appUser = $this->findAppUser($projectID, $userId);
        if (!$appUser) {
            $response->error('User not found', 404);
            return;
        }

        $idEsc = (int) $appUser['id'];
        query("DELETE FROM app_users WHERE id='$idEsc'");

        $response->success([], 'User deleted');
    }
}
