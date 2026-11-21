<?php

require_once __DIR__ . '/../helpers/deploy.php';

class GatewayProviderController
{
    private function isAdmin(int $userID): bool
    {
        $result = query("SELECT is_admin FROM control_center_users WHERE userID='$userID' LIMIT 1");
        $row = fetch_assoc($result);
        return $row && $row['is_admin'] != '0';
    }

    private function maskKey(string $value): string
    {
        $len = strlen($value);
        if ($len === 0) {
            return '(not set)';
        }
        if ($len <= 8) {
            return str_repeat('•', $len);
        }
        return substr($value, 0, 2) . str_repeat('•', min($len - 4, 12)) . substr($value, -2);
    }

    public function list(Request $request, Response $response): void
    {
        if (!$this->isAdmin($request->userID)) {
            $response->error('Admin only', 403);
            return;
        }

        $res = query("SELECT slug, name, upstream, auth_type, auth_header_name, auth_scheme, extra_headers, central_key_enc
                      FROM cms_apis WHERE source_type = 'external' ORDER BY slug ASC");
        $providers = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $key = $row['central_key_enc'] ? deploy_decrypt($row['central_key_enc']) : '';
                $providers[] = [
                    'slug' => $row['slug'],
                    'name' => $row['name'],
                    'upstream' => $row['upstream'],
                    'auth_type' => $row['auth_type'],
                    'auth_header_name' => $row['auth_header_name'],
                    'auth_scheme' => $row['auth_scheme'],
                    'extra_headers' => $row['extra_headers'] ? json_decode($row['extra_headers'], true) : null,
                    'central_key' => $this->maskKey($key),
                    'configured' => $key !== '',
                ];
            }
        }

        $response->json(['success' => true, 'providers' => $providers]);
    }

    public function register(Request $request, Response $response): void
    {
        if (!$this->isAdmin($request->userID)) {
            $response->error('Admin only', 403);
            return;
        }

        $slug = strtolower((string) $request->input('slug', ''));
        if (!preg_match('/^[a-z][a-z0-9_-]{1,49}$/', $slug)) {
            $response->error('Invalid slug. Use 2-50 chars: lowercase letters, digits, underscore, hyphen; must start with a letter.', 400);
            return;
        }

        $upstream = trim((string) $request->input('upstream_url', ''));
        if (!filter_var($upstream, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $upstream)) {
            $response->error('upstream_url must be a valid http(s) URL, e.g. https://api.example.com/v1', 400);
            return;
        }

        $authType = (string) $request->input('auth_type', '');
        if (!in_array($authType, ['header', 'query'], true)) {
            $response->error('auth_type must be "header" or "query"', 400);
            return;
        }

        $authHeaderName = trim((string) $request->input('auth_header_name', ''));
        if ($authHeaderName === '' || strlen($authHeaderName) > 100) {
            $response->error('auth_header_name is required (the header name for "header", or the query param name for "query"), max 100 chars', 400);
            return;
        }

        $authScheme = trim((string) $request->input('auth_scheme', ''));
        $authScheme = $authScheme === '' ? null : $authScheme;

        $extraHeadersInput = $request->input('extra_headers', null);
        $extraHeadersJson = null;
        if ($extraHeadersInput !== null && $extraHeadersInput !== '') {
            $extraHeaders = is_array($extraHeadersInput) ? $extraHeadersInput : json_decode((string) $extraHeadersInput, true);
            if (!is_array($extraHeaders)) {
                $response->error('extra_headers must be a JSON object of fixed headers, e.g. {"anthropic-version":"2023-06-01"}', 400);
                return;
            }
            $extraHeadersJson = json_encode($extraHeaders);
        }

        $apiKey = (string) $request->input('api_key', '');
        if ($apiKey === '') {
            $response->error('api_key is required', 400);
            return;
        }

        $name = trim((string) $request->input('name', '')) ?: $slug;
        $description = trim((string) $request->input('description', ''));
        $category = trim((string) $request->input('category', '')) ?: 'other';
        $endpointBase = '/sdk/' . $slug;

        $enc = deploy_encrypt($apiKey);

        $nameEsc = escape_string($name);
        $slugEsc = escape_string($slug);
        $descEsc = escape_string($description);
        $categoryEsc = escape_string($category);
        $endpointEsc = escape_string($endpointBase);
        $upstreamEsc = escape_string($upstream);
        $authTypeEsc = escape_string($authType);
        $authHeaderEsc = escape_string($authHeaderName);
        $authSchemeEsc = $authScheme === null ? 'NULL' : "'" . escape_string($authScheme) . "'";
        $extraHeadersEsc = $extraHeadersJson === null ? 'NULL' : "'" . escape_string($extraHeadersJson) . "'";
        $encEsc = escape_string($enc);

        query("INSERT INTO cms_apis
                (name, slug, description, icon, category, endpoint_base, documentation_url, source_type, upstream,
                 auth_type, auth_header_name, auth_scheme, extra_headers, central_key_enc)
               VALUES
                ('$nameEsc', '$slugEsc', '$descEsc', 'bulb-outline', '$categoryEsc', '$endpointEsc', '/docs/apis/$slugEsc', 'external', '$upstreamEsc',
                 '$authTypeEsc', '$authHeaderEsc', $authSchemeEsc, $extraHeadersEsc, '$encEsc')
               ON DUPLICATE KEY UPDATE
                name = '$nameEsc',
                description = '$descEsc',
                category = '$categoryEsc',
                source_type = 'external',
                upstream = '$upstreamEsc',
                auth_type = '$authTypeEsc',
                auth_header_name = '$authHeaderEsc',
                auth_scheme = $authSchemeEsc,
                extra_headers = $extraHeadersEsc,
                central_key_enc = '$encEsc'");

        $response->json([
            'success' => true,
            'slug' => $slug,
            'upstream' => $upstream,
            'note' => 'Registered. Project owners can now api_subscribe + codespace_activate_api with slug "' . $slug . '" like any other API. No gateway restart needed.',
        ]);
    }
}
