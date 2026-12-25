<?php

if (!defined('CLOUDFLARE_APPS_TARGET')) {
    define('CLOUDFLARE_APPS_TARGET', 'apps.fringelo.com');
}
if (!defined('CLOUDFLARE_SERVER_IP')) {
    define('CLOUDFLARE_SERVER_IP', '144.21.36.217');
}

class CloudflareHelper
{
    private $zone_id;
    private $api_token;
    private $base_url = 'https://api.cloudflare.com/client/v4';

    public function __construct($zone_id = null)
    {
        global $cloudflare_zone_id, $cloudflare_api_token;
        $this->zone_id = $zone_id ?? ($cloudflare_zone_id ?? '');
        $this->api_token = $cloudflare_api_token ?? '';
    }

    public function isConfigured(): bool
    {
        return !empty($this->zone_id) && !empty($this->api_token);
    }

    public function getAllZones(): array
    {
        global $cloudflare_api_token;
        if (empty($cloudflare_api_token)) {
            return ['success' => false, 'message' => 'API Token nicht konfiguriert'];
        }

        $url = "{$this->base_url}/zones?per_page=100";
        $headers = [
            "Authorization: Bearer {$cloudflare_api_token}",
            "Content-Type: application/json"
        ];

        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers) . "\r\n",
                'timeout' => 10,
                'ignore_errors' => true
            ]
        ];

        $context = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return ['success' => false, 'message' => 'API Request fehlgeschlagen'];
        }

        $result = json_decode($response, true);
        if (!isset($result['success']) || !$result['success']) {
            return ['success' => false, 'message' => 'Zone-Abruf fehlgeschlagen'];
        }

        return ['success' => true, 'data' => $result['result'] ?? []];
    }

    public function findZoneIdForDomain(string $domain): ?string
    {
        $zonesResult = $this->getAllZones();
        if (!$zonesResult['success']) {
            return null;
        }

        $zones = $zonesResult['data'];
        $domainParts = explode('.', $domain);

        usort($zones, function ($a, $b) {
            return strlen($b['name']) - strlen($a['name']);
        });

        foreach ($zones as $zone) {
            $zoneName = $zone['name'];

            if ($domain === $zoneName || str_ends_with($domain, '.' . $zoneName)) {
                return $zone['id'];
            }
        }

        return null;
    }

    private function request(string $endpoint, string $method = 'GET', ?array $data = null): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Cloudflare API nicht konfiguriert'];
        }

        $url = "{$this->base_url}/zones/{$this->zone_id}$endpoint";

        $headers = [
            "Authorization: Bearer {$this->api_token}",
            "Content-Type: application/json"
        ];

        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'timeout' => 10,
                'ignore_errors' => true
            ]
        ];

        if ($data !== null && in_array($method, ['POST', 'PUT', 'PATCH'])) {
            $opts['http']['content'] = json_encode($data);
        }

        $context = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return ['success' => false, 'message' => 'Cloudflare API Request fehlgeschlagen'];
        }

        $result = json_decode($response, true);

        if (!isset($result['success']) || !$result['success']) {
            $error = $result['errors'][0]['message'] ?? 'Unbekannter Cloudflare Fehler';
            return ['success' => false, 'message' => $error, 'errors' => $result['errors'] ?? []];
        }

        return ['success' => true, 'data' => $result['result'] ?? null];
    }

    public function createARecord(string $domain, string $ip, bool $proxied = false, int $ttl = 300): array
    {
        $data = [
            'type' => 'A',
            'name' => $domain,
            'content' => $ip,
            'ttl' => $proxied ? 1 : $ttl,
            'proxied' => $proxied
        ];

        return $this->request('/dns_records', 'POST', $data);
    }

    public function createCNAMERecord(string $domain, string $target, bool $proxied = false, int $ttl = 300): array
    {
        $data = [
            'type' => 'CNAME',
            'name' => $domain,
            'content' => $target,
            'ttl' => $proxied ? 1 : $ttl,
            'proxied' => $proxied
        ];

        return $this->request('/dns_records', 'POST', $data);
    }

    public function deleteRecord(string $recordId): array
    {
        if (empty($recordId)) {
            return ['success' => false, 'message' => 'Record ID fehlt'];
        }

        return $this->request("/dns_records/$recordId", 'DELETE');
    }

    public function findRecords(string $domain, ?string $type = null): array
    {
        $query = "?name=" . urlencode($domain);
        if ($type) {
            $query .= "&type=" . urlencode($type);
        }

        return $this->request("/dns_records$query", 'GET');
    }

    public function updateRecord(string $recordId, array $data): array
    {
        if (empty($recordId)) {
            return ['success' => false, 'message' => 'Record ID fehlt'];
        }

        return $this->request("/dns_records/$recordId", 'PATCH', $data);
    }

    public function listRecords(int $page = 1, int $perPage = 100): array
    {
        return $this->request("/dns_records?page=$page&per_page=$perPage", 'GET');
    }
}

function cloudflare_createARecord(string $domain, string $ip, bool $proxied = false): array
{
    $cf = new CloudflareHelper();
    $zoneId = $cf->findZoneIdForDomain($domain);

    if (!$zoneId) {
        return ['success' => false, 'message' => "Keine passende Cloudflare Zone für Domain {$domain} gefunden"];
    }

    $cf = new CloudflareHelper($zoneId);
    return $cf->createARecord($domain, $ip, $proxied);
}

function cloudflare_createCNAMERecord(string $domain, string $target, bool $proxied = false): array
{
    $cf = new CloudflareHelper();
    $zoneId = $cf->findZoneIdForDomain($domain);

    if (!$zoneId) {
        return ['success' => false, 'message' => "Keine passende Cloudflare Zone für Domain {$domain} gefunden"];
    }

    $cf = new CloudflareHelper($zoneId);
    return $cf->createCNAMERecord($domain, $target, $proxied);
}

function cloudflare_deleteRecord(string $recordId, ?string $zoneId = null): array
{
    $cf = new CloudflareHelper($zoneId);
    return $cf->deleteRecord($recordId);
}

function cloudflare_connectDomain(string $domain): array
{
    $found = cloudflare_findRecords($domain);
    if (!$found['success']) {
        return $found;
    }

    $records = array_filter($found['data'] ?? [], fn($record) => in_array($record['type'], ['A', 'AAAA', 'CNAME'], true));
    if (empty($records)) {
        $created = cloudflare_createCNAMERecord($domain, CLOUDFLARE_APPS_TARGET, false);
        return $created + ['created' => $created['success']];
    }

    foreach ($records as $record) {
        if (!in_array($record['content'], [CLOUDFLARE_APPS_TARGET, CLOUDFLARE_SERVER_IP], true)) {
            return [
                'success' => false,
                'message' => "{$domain} zeigt bereits auf {$record['content']} ({$record['type']}). Entferne oder ändere diesen DNS-Eintrag zuerst."
            ];
        }
    }

    return ['success' => true, 'created' => false];
}

function cloudflare_releaseDomain(string $domain): array
{
    $found = cloudflare_findRecords($domain, 'CNAME');
    if (!$found['success']) {
        return $found;
    }

    $zoneId = (new CloudflareHelper())->findZoneIdForDomain($domain);
    foreach ($found['data'] ?? [] as $record) {
        if ($record['name'] === $domain && $record['content'] === CLOUDFLARE_APPS_TARGET) {
            return cloudflare_deleteRecord($record['id'], $zoneId);
        }
    }

    return ['success' => true, 'message' => 'Kein von Fringelo angelegter DNS-Eintrag vorhanden'];
}

function cloudflare_findRecords(string $domain, ?string $type = null): array
{
    $cf = new CloudflareHelper();
    $zoneId = $cf->findZoneIdForDomain($domain);

    if (!$zoneId) {
        return ['success' => false, 'message' => "Keine passende Cloudflare Zone für Domain {$domain} gefunden"];
    }

    $cf = new CloudflareHelper($zoneId);
    return $cf->findRecords($domain, $type);
}
