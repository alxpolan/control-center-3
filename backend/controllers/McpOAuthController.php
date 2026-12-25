<?php

require_once __DIR__ . '/../helpers/api_keys.php';

class McpOAuthController
{
    private const API_SLUG = 'mcp';
    private const CODE_TTL = 300;
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 2592000;
    private const FAILURE_WINDOW = 900;
    private const MAX_FAILURES = 10;
    private const MAX_REGISTRATIONS_PER_HOUR = 60;
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    private const BLOCKED_SCHEMES = ['javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'ftp', 'ws', 'wss'];

    private function run(string $sql, array $params = [])
    {
        return mysqli_execute_query($GLOBALS['con'], $sql, $params);
    }

    private function row(string $sql, array $params = []): ?array
    {
        return mysqli_fetch_assoc($this->run($sql, $params)) ?: null;
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_string($value) ? $value : '';
    }

    private function oauthError(Response $response, string $error, string $description, int $status = 400): void
    {
        header('Cache-Control: no-store');
        $response->json(['error' => $error, 'error_description' => $description], $status);
    }

    private function resolveServer(Request $request, Response $response): ?array
    {
        $key = $request->bearerToken();
        $api = $key ? $this->row('SELECT id FROM cms_apis WHERE slug = ? AND is_active = 1', [self::API_SLUG]) : null;
        $subscription = $api ? api_lookup_subscription($key, $api['id']) : null;
        if (!$subscription) {
            $this->oauthError($response, 'invalid_server', 'Invalid MCP API key', 401);
            return null;
        }

        $origin = strtolower($this->text($request, 'origin'));
        if (!$this->originBelongsToProject($origin, (string) $subscription['projectID'])) {
            $this->oauthError($response, 'invalid_server', 'Origin does not belong to this project', 403);
            return null;
        }

        return ['project_id' => (string) $subscription['projectID'], 'origin' => $origin];
    }

    private function originBelongsToProject(string $origin, string $projectId): bool
    {
        if (!preg_match('#^https://([a-z0-9.-]+)$#', $origin, $match)) {
            return false;
        }
        $host = $match[1];

        if (preg_match('/^cs-(\d+)\.' . preg_quote(DEPLOY_APPS_DOMAIN, '/') . '$/', $host, $slug)) {
            return $this->row('SELECT id FROM project_codespaces WHERE id = ? AND project_id = ?', [$slug[1], $projectId]) !== null;
        }

        return $this->row(
            "SELECT cd.id FROM codespace_domains cd
             JOIN project_codespaces pc ON pc.id = cd.codespace_id
             WHERE cd.domain = ? AND cd.status = 'active' AND pc.project_id = ?",
            [$host, $projectId]
        ) !== null;
    }

    private function isAllowedRedirectUri($uri): bool
    {
        if (!is_string($uri) || strlen($uri) > 2000 || preg_match('/[\s\x00-\x1F\x7F#\\\\]/', $uri)) {
            return false;
        }
        if (!preg_match('/^([a-z][a-z0-9+.-]*):/i', $uri, $match)) {
            return false;
        }

        $scheme = strtolower($match[1]);
        if (in_array($scheme, self::BLOCKED_SCHEMES, true)) {
            return false;
        }
        if ($scheme === 'https' || $scheme === 'http') {
            $parts = parse_url($uri);
            if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                return false;
            }
            return $scheme === 'https' || in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true);
        }
        return true;
    }

    private function withoutLoopbackPort(string $uri): string
    {
        return preg_replace('#^(http://(?:localhost|127\.0\.0\.1|\[::1\])):\d+(?=[/?]|$)#i', '$1', $uri);
    }

    private function redirectUriRegistered(array $client, string $uri): bool
    {
        if (!$this->isAllowedRedirectUri($uri)) {
            return false;
        }
        foreach (json_decode($client['redirect_uris'], true) as $registered) {
            if ($uri === $registered || $this->withoutLoopbackPort($uri) === $this->withoutLoopbackPort($registered)) {
                return true;
            }
        }
        return false;
    }

    private function cleanLabel(string $value, string $fallback): string
    {
        $value = trim(preg_replace('/[\p{C}\s]+/u', ' ', $value) ?? '');
        return mb_substr($value !== '' ? $value : $fallback, 0, 120);
    }

    private function resourceMatches(string $resource, string $origin): bool
    {
        if ($resource === '') {
            return true;
        }
        return preg_match('#^(https://[^/?\#]+)(?:[/?]|$)#i', $resource, $match) === 1
            && strtolower($match[1]) === $origin;
    }

    private function newToken(string $prefix): string
    {
        return $prefix . bin2hex(random_bytes(32));
    }

    public function register(Request $request, Response $response): void
    {
        $server = $this->resolveServer($request, $response);
        if (!$server) {
            return;
        }

        $metadata = $request->input('client', []);
        $uris = is_array($metadata) ? ($metadata['redirect_uris'] ?? null) : null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            $this->oauthError($response, 'invalid_redirect_uri', 'Between 1 and 10 redirect_uris are required');
            return;
        }
        foreach ($uris as $uri) {
            if (!$this->isAllowedRedirectUri($uri)) {
                $this->oauthError($response, 'invalid_redirect_uri', 'redirect_uris must use https, a loopback http address or an app scheme');
                return;
            }
        }

        $recent = $this->row(
            'SELECT COUNT(*) AS n FROM mcp_oauth_clients WHERE origin = ? AND created_at > ?',
            [$server['origin'], time() - 3600]
        );
        if ((int) $recent['n'] >= self::MAX_REGISTRATIONS_PER_HOUR) {
            $this->oauthError($response, 'temporarily_unavailable', 'Too many client registrations, try again later', 429);
            return;
        }

        $clientId = 'mcp_client_' . bin2hex(random_bytes(16));
        $rawName = $metadata['client_name'] ?? '';
        $clientName = $this->cleanLabel(is_string($rawName) ? $rawName : '', 'MCP client');
        $serverName = $this->cleanLabel($this->text($request, 'server_name'), $server['origin']);
        $uris = array_values($uris);

        $this->run(
            'INSERT INTO mcp_oauth_clients (client_id, project_id, origin, server_name, client_name, redirect_uris, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$clientId, $server['project_id'], $server['origin'], $serverName, $clientName, json_encode($uris, JSON_UNESCAPED_SLASHES), time()]
        );

        header('Cache-Control: no-store');
        $response->json([
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_name' => $clientName,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp',
        ], 201);
    }

    private function validateAuthorization(Request $request): ?array
    {
        $client = $this->row('SELECT * FROM mcp_oauth_clients WHERE client_id = ?', [$this->text($request, 'client_id')]);
        if (!$client) {
            $this->renderError('This application is not registered. Remove the connection in your client and connect again.');
            return null;
        }

        $redirectUri = $this->text($request, 'redirect_uri');
        if (!$this->redirectUriRegistered($client, $redirectUri)) {
            $this->renderError('The redirect address does not match the registered application.');
            return null;
        }

        $auth = [
            'client' => $client,
            'params' => [
                'response_type' => $this->text($request, 'response_type'),
                'client_id' => $client['client_id'],
                'redirect_uri' => $redirectUri,
                'code_challenge' => $this->text($request, 'code_challenge'),
                'code_challenge_method' => $this->text($request, 'code_challenge_method'),
                'state' => $this->text($request, 'state'),
                'resource' => $this->text($request, 'resource'),
            ],
        ];

        if ($auth['params']['response_type'] !== 'code') {
            $this->redirectBack($auth, ['error' => 'unsupported_response_type']);
            return null;
        }
        if ($auth['params']['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/', $auth['params']['code_challenge'])) {
            $this->redirectBack($auth, ['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required']);
            return null;
        }
        if (!$this->resourceMatches($auth['params']['resource'], $client['origin'])) {
            $this->redirectBack($auth, ['error' => 'invalid_target']);
            return null;
        }

        return $auth;
    }

    private function redirectBack(array $auth, array $result): void
    {
        if ($auth['params']['state'] !== '') {
            $result['state'] = $auth['params']['state'];
        }
        $result['iss'] = $auth['client']['origin'];
        $uri = $auth['params']['redirect_uri'];
        $separator = str_contains($uri, '?') ? '&' : '?';
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $uri . $separator . http_build_query($result), true, 302);
    }

    public function showLogin(Request $request, Response $response): void
    {
        $auth = $this->validateAuthorization($request);
        if ($auth) {
            $this->renderLogin($auth);
        }
    }

    public function login(Request $request, Response $response): void
    {
        $auth = $this->validateAuthorization($request);
        if (!$auth) {
            return;
        }

        if ($this->text($request, 'action') === 'deny') {
            $this->redirectBack($auth, ['error' => 'access_denied']);
            return;
        }

        $email = mb_substr(strtolower(trim($this->text($request, 'email'))), 0, 255);
        $password = $this->text($request, 'password');
        $ip = substr($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '', 0, 64);
        $since = time() - self::FAILURE_WINDOW;

        $byIp = $this->row('SELECT COUNT(*) AS n FROM mcp_oauth_login_failures WHERE ip = ? AND created_at > ?', [$ip, $since]);
        $byEmail = $this->row('SELECT COUNT(*) AS n FROM mcp_oauth_login_failures WHERE email = ? AND created_at > ?', [$email, $since]);
        if ((int) $byIp['n'] >= self::MAX_FAILURES || (int) $byEmail['n'] >= self::MAX_FAILURES) {
            $this->renderLogin($auth, 'Too many failed attempts. Please wait 15 minutes.', $email, 429);
            return;
        }

        $user = $this->row('SELECT userID, password FROM control_center_users WHERE email = ?', [$email]);
        if (!$user || $password === '' || !password_verify(escape_string($password), $user['password'])) {
            $this->run('INSERT INTO mcp_oauth_login_failures (ip, email, created_at) VALUES (?, ?, ?)', [$ip, $email, time()]);
            $this->renderLogin($auth, 'Invalid email or password.', $email, 401);
            return;
        }

        $userId = (int) $user['userID'];
        if (!$this->isMember($userId, $auth['client']['project_id'])) {
            $this->renderLogin($auth, 'Your account is not a member of this project.', $email, 403);
            return;
        }

        $this->cleanup();
        $code = $this->newToken('mcp_code_');
        $this->run(
            'INSERT INTO mcp_oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
            [hash('sha256', $code), $auth['client']['client_id'], $userId, $auth['params']['redirect_uri'], $auth['params']['code_challenge'], time() + self::CODE_TTL]
        );
        $this->redirectBack($auth, ['code' => $code]);
    }

    private function isMember(int $userId, string $projectId): bool
    {
        return $this->row('SELECT userID FROM control_center_user_projects WHERE userID = ? AND projectID = ?', [$userId, $projectId]) !== null;
    }

    private function cleanup(): void
    {
        $now = time();
        $this->run('DELETE FROM mcp_oauth_codes WHERE expires_at < ?', [$now]);
        $this->run('DELETE FROM mcp_oauth_tokens WHERE refresh_expires_at < ?', [$now]);
        $this->run('DELETE FROM mcp_oauth_login_failures WHERE created_at < ?', [$now - self::FAILURE_WINDOW]);
    }

    public function token(Request $request, Response $response): void
    {
        $server = $this->resolveServer($request, $response);
        if (!$server) {
            return;
        }

        $clientId = $this->text($request, 'client_id');
        $client = $this->row(
            'SELECT client_id FROM mcp_oauth_clients WHERE client_id = ? AND project_id = ? AND origin = ?',
            [$clientId, $server['project_id'], $server['origin']]
        );
        if (!$client) {
            $this->oauthError($response, 'invalid_client', 'Unknown client', 401);
            return;
        }
        if (!$this->resourceMatches($this->text($request, 'resource'), $server['origin'])) {
            $this->oauthError($response, 'invalid_target', 'The token is only valid for this server');
            return;
        }

        switch ($this->text($request, 'grant_type')) {
            case 'authorization_code':
                $this->exchangeCode($request, $response, $server, $clientId);
                return;
            case 'refresh_token':
                $this->refresh($request, $response, $server, $clientId);
                return;
            default:
                $this->oauthError($response, 'unsupported_grant_type', 'Use authorization_code or refresh_token');
        }
    }

    private function exchangeCode(Request $request, Response $response, array $server, string $clientId): void
    {
        $hash = hash('sha256', $this->text($request, 'code'));
        $code = $this->row('SELECT * FROM mcp_oauth_codes WHERE code_hash = ? AND client_id = ?', [$hash, $clientId]);
        if (!$code) {
            $this->oauthError($response, 'invalid_grant', 'Invalid authorization code');
            return;
        }

        $this->run('DELETE FROM mcp_oauth_codes WHERE code_hash = ?', [$hash]);
        $claimed = mysqli_affected_rows($GLOBALS['con']) === 1;
        $verifier = $this->text($request, 'code_verifier');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        if (
            !$claimed
            || (int) $code['expires_at'] < time()
            || $this->text($request, 'redirect_uri') !== $code['redirect_uri']
            || !hash_equals($code['code_challenge'], $challenge)
            || !$this->isMember((int) $code['user_id'], $server['project_id'])
        ) {
            $this->oauthError($response, 'invalid_grant', 'Invalid authorization code');
            return;
        }

        $access = $this->newToken('mcp_at_');
        $refresh = $this->newToken('mcp_rt_');
        $now = time();
        $this->run(
            'INSERT INTO mcp_oauth_tokens (access_hash, refresh_hash, client_id, project_id, origin, user_id, access_expires_at, refresh_expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [hash('sha256', $access), hash('sha256', $refresh), $clientId, $server['project_id'], $server['origin'], (int) $code['user_id'], $now + self::ACCESS_TTL, $now + self::REFRESH_TTL, $now]
        );
        $this->sendTokens($response, $access, $refresh);
    }

    private function refresh(Request $request, Response $response, array $server, string $clientId): void
    {
        $oldHash = hash('sha256', $this->text($request, 'refresh_token'));
        $token = $this->row(
            'SELECT id, user_id FROM mcp_oauth_tokens WHERE refresh_hash = ? AND client_id = ? AND project_id = ? AND origin = ? AND refresh_expires_at > ?',
            [$oldHash, $clientId, $server['project_id'], $server['origin'], time()]
        );
        if (!$token || !$this->isMember((int) $token['user_id'], $server['project_id'])) {
            $this->oauthError($response, 'invalid_grant', 'Invalid refresh token');
            return;
        }

        $access = $this->newToken('mcp_at_');
        $refresh = $this->newToken('mcp_rt_');
        $now = time();
        $this->run(
            'UPDATE mcp_oauth_tokens SET access_hash = ?, refresh_hash = ?, access_expires_at = ?, refresh_expires_at = ? WHERE id = ? AND refresh_hash = ?',
            [hash('sha256', $access), hash('sha256', $refresh), $now + self::ACCESS_TTL, $now + self::REFRESH_TTL, $token['id'], $oldHash]
        );
        if (mysqli_affected_rows($GLOBALS['con']) !== 1) {
            $this->oauthError($response, 'invalid_grant', 'Invalid refresh token');
            return;
        }
        $this->sendTokens($response, $access, $refresh);
    }

    private function sendTokens(Response $response, string $access, string $refresh): void
    {
        header('Cache-Control: no-store');
        $response->json([
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => 'mcp',
        ]);
    }

    public function introspect(Request $request, Response $response): void
    {
        $server = $this->resolveServer($request, $response);
        if (!$server) {
            return;
        }

        header('Cache-Control: no-store');
        $token = $this->row(
            'SELECT t.client_id, t.access_expires_at, u.userID, u.email, u.firstname, u.lastname
             FROM mcp_oauth_tokens t
             JOIN control_center_users u ON u.userID = t.user_id
             WHERE t.access_hash = ? AND t.project_id = ? AND t.origin = ? AND t.access_expires_at > ?',
            [hash('sha256', $this->text($request, 'token')), $server['project_id'], $server['origin'], time()]
        );
        if (!$token || !$this->isMember((int) $token['userID'], $server['project_id'])) {
            $response->json(['active' => false]);
            return;
        }

        $response->json([
            'active' => true,
            'client_id' => $token['client_id'],
            'exp' => (int) $token['access_expires_at'],
            'user' => [
                'id' => (int) $token['userID'],
                'email' => $token['email'],
                'firstName' => $token['firstname'],
                'lastName' => $token['lastname'],
            ],
        ]);
    }

    public function revoke(Request $request, Response $response): void
    {
        $server = $this->resolveServer($request, $response);
        if (!$server) {
            return;
        }

        $hash = hash('sha256', $this->text($request, 'token'));
        $this->run(
            'DELETE FROM mcp_oauth_tokens WHERE (access_hash = ? OR refresh_hash = ?) AND project_id = ? AND origin = ?',
            [$hash, $hash, $server['project_id'], $server['origin']]
        );
        $response->json(['success' => true]);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function renderError(string $message): void
    {
        $this->renderPage('<h1>Connection failed</h1><div class="error" role="alert">' . $this->escape($message) . '</div>', 400);
    }

    private function renderLogin(array $auth, string $error = '', string $email = '', int $status = 200): void
    {
        $client = $auth['client'];
        $project = $this->row('SELECT name FROM projects WHERE projectID = ?', [$client['project_id']]);
        $redirect = parse_url($auth['params']['redirect_uri']);
        $target = in_array($redirect['scheme'] ?? '', ['http', 'https'], true) ? $redirect['host'] : ($redirect['scheme'] ?? '') . '://';
        $hidden = '';
        foreach ($auth['params'] as $name => $value) {
            $hidden .= '<input type="hidden" name="' . $name . '" value="' . $this->escape($value) . '">';
        }

        $this->renderPage(
            '<h1>Connect to ' . $this->escape($client['server_name']) . '</h1>'
            . '<p class="sub"><b>' . $this->escape($client['client_name']) . '</b> wants to use this MCP server with your Fringelo account.</p>'
            . '<dl><dt>Project</dt><dd>' . $this->escape($project['name'] ?? '') . '</dd>'
            . '<dt>Server</dt><dd>' . $this->escape(substr($client['origin'], 8)) . '</dd>'
            . '<dt>Returns to</dt><dd>' . $this->escape($target) . '</dd></dl>'
            . ($error !== '' ? '<div class="error" role="alert">' . $this->escape($error) . '</div>' : '')
            . '<form method="post" action="/v2/mcp-oauth/authorize">' . $hidden
            . '<label for="email">Email</label><input id="email" name="email" type="email" autocomplete="username" required autofocus value="' . $this->escape($email) . '">'
            . '<label for="password">Password</label><input id="password" name="password" type="password" autocomplete="current-password" required>'
            . '<button type="submit">Sign in &amp; allow</button>'
            . '<button type="submit" name="action" value="deny" class="secondary" formnovalidate>Cancel</button></form>'
            . '<p class="foot">Only continue if you started this connection yourself.</p>',
            $status
        );
    }

    private function renderPage(string $content, int $status): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src https://app.fringelo.com; base-uri 'none'; frame-ancestors 'none'");
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Connect · Fringelo</title><style>'
            . ':root{color-scheme:light dark;--bg:#f6f6f8;--card:#fff;--text:#1a1a1a;--muted:#666;--line:#d9d9de}'
            . '@media(prefers-color-scheme:dark){:root{--bg:#16161a;--card:#202027;--text:#eee;--muted:#aaa;--line:#3a3a44}}'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:var(--bg);color:var(--text)}'
            . '.card{width:100%;max-width:400px;background:var(--card);border-radius:14px;box-shadow:0 8px 30px rgba(0,0,0,.1);padding:32px 28px;overflow-wrap:anywhere}'
            . '.logo{display:block;width:56px;height:56px;margin:0 auto 8px}h1{font-size:20px;text-align:center;margin:8px 0}.sub,.foot{text-align:center;color:var(--muted);font-size:14px}.foot{font-size:12px;margin:20px 0 0}'
            . 'dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;font-size:14px;border:1px solid var(--line);border-radius:9px;padding:12px;margin:18px 0}dt{color:var(--muted)}dd{margin:0;text-align:right}'
            . 'label{display:block;font-size:13px;font-weight:600;margin:14px 0 6px}input{width:100%;padding:11px 12px;font-size:16px;border:1px solid var(--line);border-radius:9px;background:transparent;color:inherit}input:focus{outline:2px solid #0078d4}'
            . 'button{width:100%;margin-top:20px;padding:12px;font-size:15px;font-weight:600;color:#fff;background:#0078d4;border:0;border-radius:9px;cursor:pointer}button.secondary{margin-top:8px;background:transparent;color:var(--muted)}'
            . '.error{background:#fdecea;color:#b3261e;border:1px solid #f5c2c0;padding:10px 12px;border-radius:9px;font-size:14px}'
            . '</style></head><body><main class="card"><img class="logo" src="https://app.fringelo.com/favicon.png" alt="Fringelo">' . $content . '</main></body></html>';
    }
}
