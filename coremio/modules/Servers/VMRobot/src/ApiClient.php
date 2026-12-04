<?php

namespace WISECP\Modules\Servers\VMRobot;

/**
 * VMRobot API Client for WISECP v5
 *
 * Handles all HTTP REST communication with VMRobot API v1.
 * Supports token authentication, cURL multi-requests, retry handling, and rate limiting.
 */
class ApiClient
{
    private string $apiKey;
    private string $baseUrl;
    private bool $insecureSsl = false;
    private $eventCallback = null;
    private array $pendingResponses = [];
    private int $timeout = 15;
    private static array $runtimeCache = [];

    /**
     * @param string $apiKey  API Key / Bearer Token
     * @param string $baseUrl Base API URL, e.g. https://customer.vmrobot.io
     * @param bool   $insecureSsl Disable SSL verification (dev only)
     */
    public function __construct(string $apiKey, string $baseUrl = 'https://customer.vmrobot.io', bool $insecureSsl = false)
    {
        $key = trim($apiKey, " \t\n\r\0\x0B\"'");
        $key = preg_replace('/^Bearer\s+/i', '', $key);
        $this->apiKey = trim($key);
        if (preg_match('/[\x00-\x20\x7f]/', $this->apiKey)) {
            throw new \InvalidArgumentException('API token contains invalid characters.');
        }

        $url = trim($baseUrl, " \t\n\r\0\x0B/");
        if (!empty($url) && !preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $url = !empty($url) ? rtrim($url, '/') : 'https://customer.vmrobot.io';
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('API URL must be an HTTPS URL without credentials, query or fragment.');
        }
        $url = preg_replace('#/api/v1$#i', '', $url);
        $this->baseUrl = rtrim($url, '/') . '/api/v1';
        // Credentials must always be protected by certificate and hostname verification.
        $this->insecureSsl = false;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    // -------------------------------------------------------------------------
    // Core HTTP Methods
    // -------------------------------------------------------------------------

    public function get(string $path, array $params = []): array
    {
        $url = $this->baseUrl . $path;
        if (!empty($params)) {
            $url .= (strpos($url, '?') !== false ? '&' : '?') . http_build_query($params);
        }
        return $this->request('GET', $url);
    }

    // -------------------------------------------------------------------------
    // Persistent File-Based & Memory Caching
    // -------------------------------------------------------------------------

    // API responses may contain credentials or customer data: cache only in this PHP process.
    // Retain legacy entry points without writing public or shared disk caches.
    public static function getFileCache(string $key, int $ttl, string $tag = ''): ?array { return null; }
    public static function setFileCache(string $key, array $data, string $tag = ''): void {}
    public static function clearFileCache(?string $pattern = null): void
    {
        if ($pattern !== null) self::clearMachineCache($pattern);
    }

    public static function clearMachineCache(string $machineId): void
    {
        foreach (self::$runtimeCache as $key => $entry) {
            if (($entry['machine_id'] ?? null) === $machineId) unset(self::$runtimeCache[$key]);
        }
    }

    public function invalidateMachineCache(string $machineId): void
    {
        foreach (self::$runtimeCache as $key => $entry) {
            if (($entry['scope'] ?? '') === $this->cacheScope() && ($entry['machine_id'] ?? null) === $machineId) {
                unset(self::$runtimeCache[$key]);
            }
        }
    }

    private function cacheScope(): string { return hash('sha256', $this->baseUrl . '|' . $this->apiKey); }

    public function getCached(string $path, array $params = [], int $ttl = 300): array
    {
        ksort($params);
        $cacheKey = hash('sha256', $this->cacheScope() . '|' . $path . '?' . http_build_query($params));
        if ($ttl > 0 && isset(self::$runtimeCache[$cacheKey]) && time() - self::$runtimeCache[$cacheKey]['time'] < $ttl) {
            return self::$runtimeCache[$cacheKey]['response'];
        }
        $res = $this->get($path, $params);
        if ($ttl > 0 && $res['success']) {
            preg_match('#^/machines/([^/?]+)(?:/|$)#', $path, $match);
            self::$runtimeCache[$cacheKey] = ['time' => time(), 'response' => $res,
                'scope' => $this->cacheScope(), 'machine_id' => isset($match[1]) ? rawurldecode($match[1]) : null];
        }
        return $res;
    }

    public function setEventCallback(?callable $callback): void { $this->eventCallback = $callback; }

    public function post(string $path, array $data = [], ?int $customTimeout = null): array
    {
        return $this->request('POST', $this->baseUrl . $path, $data, $customTimeout);
    }

    public function put(string $path, array $data = [], ?int $customTimeout = null): array
    {
        return $this->request('PUT', $this->baseUrl . $path, $data, $customTimeout);
    }

    public function delete(string $path, array $data = [], ?int $customTimeout = null): array
    {
        return $this->request('DELETE', $this->baseUrl . $path, $data, $customTimeout);
    }

    // -------------------------------------------------------------------------
    // cURL Multi-Request
    // -------------------------------------------------------------------------

    public function multiGet(array $requests, array $ttls = []): array
    {
        $results = [];
        $needed = [];
        foreach ($requests as $key => $path) {
            if (!is_string($path) || substr($path, 0, 1) !== '/' || substr($path, 0, 2) === '//'
                || preg_match('/[\x00-\x20]/', $path)) {
                $results[$key] = $this->failure('Only relative API paths are allowed.', 400);
                continue;
            }
            if (preg_match('#^/machines/([^/?]+)#', $path, $match)
                && !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', rawurldecode($match[1]))) {
                $results[$key] = $this->failure('A valid machine UUID is required.', 400);
                continue;
            }
            $cacheKey = hash('sha256', $this->cacheScope() . '|' . $path . '?');
            $ttl = (int)($ttls[$key] ?? 0);
            if ($ttl > 0 && isset(self::$runtimeCache[$cacheKey]) && time() - self::$runtimeCache[$cacheKey]['time'] < $ttl) {
                $results[$key] = self::$runtimeCache[$cacheKey]['response'];
            } else $needed[$key] = $path;
        }
        if ($needed) {
            $batch = $this->transportBatch($needed);
            foreach ($needed as $key => $path) {
                $url = $this->baseUrl . $path;
                $this->pendingResponses[$url] = $batch[$key] ?? ['raw' => false, 'code' => 0, 'transport_error' => 1];
                $ttl = (int)($ttls[$key] ?? 0);
                $results[$key] = $ttl > 0 ? $this->getCached($path, [], $ttl) : $this->get($path);
                unset($this->pendingResponses[$url]);
            }
        }
        return $results;
    }

    protected function transportBatch(array $paths): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paths as $key => $path) {
            $handle = curl_init();
            curl_setopt_array($handle, [CURLOPT_URL => $this->baseUrl . $path, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: VMRobot-WISECP-Module/1.1.0',
                    'Authorization: Bearer ' . $this->apiKey]]);
            curl_multi_add_handle($multi, $handle);
            $handles[$key] = $handle;
        }
        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                if (curl_multi_select($multi, 0.5) === -1) usleep(10000);
            }
        } while ($active && $status === CURLM_OK);
        $responses = [];
        foreach ($handles as $key => $handle) {
            $responses[$key] = ['raw' => curl_multi_getcontent($handle),
                'code' => (int)curl_getinfo($handle, CURLINFO_HTTP_CODE), 'transport_error' => curl_errno($handle)];
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
        return $responses;
    }

    // -------------------------------------------------------------------------
    // System & Ping
    // -------------------------------------------------------------------------

    public function ping(): array
    {
        return $this->get('/ping');
    }

    public function getMe(): array
    {
        return $this->get('/auth/me');
    }

    public function getOverview(): array
    {
        return $this->getCached('/overview', [], 120);
    }

    public function getLicense(bool $fresh = false): array
    {
        return $fresh ? $this->get('/license', ['fresh' => 1]) : $this->getCached('/license', ['fresh' => 0], 300);
    }

    // -------------------------------------------------------------------------
    // Machine Operations
    // -------------------------------------------------------------------------

    public function getMachines(array $params = []): array
    {
        return $this->get('/machines', $params);
    }

    public function getMachine(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $id)) {
            return ['success' => false, 'error' => 'Machine ID is required.', 'httpCode' => 400, 'data' => null];
        }
        return $this->get('/machines/' . urlencode($id));
    }

    public function findExistingMachine(string $name, ?string $ip = null, ?string $identifier = null): ?array
    {
        $items = [];
        $page = 1;
        do {
            $res = $this->getMachines(['per_page' => 100, 'page' => $page]);
            if (!$res['success'] || empty($res['data'])) return null;
            $rows = Helpers::extractList($res['data']);
            $items = array_merge($items, $rows);
            $raw = $res['data'];
            $lastPage = (int)($raw['meta']['last_page'] ?? $raw['last_page'] ?? $raw['data']['last_page'] ?? 0);
            if ($lastPage > 50) return null;
            $more = $lastPage > 0 ? $page < $lastPage : count($rows) === 100;
            if ($more && $page >= 50) return null;
            $page++;
        } while ($more);

        $matches = [];
        foreach ($items as $m) {
            if (!is_array($m)) continue;
            $mId = (string)($m['id'] ?? $m['uuid'] ?? '');
            if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $mId)) continue;
            $mName = (string)($m['name'] ?? $m['hostname'] ?? '');
            $mIp = (string)($m['ip'] ?? $m['ipv4'] ?? $m['ip_address'] ?? '');
            if (!$identifier && !$name) continue; // An IP alone is not a stable service identity.
            if ($identifier && $mId !== $identifier) continue;
            if ($name && strcasecmp($mName, $name) !== 0) continue;
            if ($ip && $mIp !== $ip) continue;
            $matches[] = $m;
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public function createMachine(array $data): array
    {
        return $this->post('/machines', $data);
    }

    public function deleteMachine(string $id, bool $force = false): array
    {
        $url = '/machines/' . urlencode($id);
        if ($force) {
            $url .= '?force=1';
        }
        return $this->delete($url, [], 45);
    }

    public function updateMachine(string $id, array $data): array
    {
        return $this->put('/machines/' . rawurlencode($id) . '/resources', $data);
    }

    public function powerAction(string $id, string $action): array
    {
        $validActions = ['start', 'stop', 'shutdown', 'reboot', 'reset'];
        $action = strtolower(trim($action));
        if ($action === 'reset') $action = 'reboot';
        if ($action === 'force_reboot') {
            $action = 'reboot';
        }

        if (!in_array($action, $validActions, true)) {
            return ['success' => false, 'error' => "Invalid power action: $action", 'httpCode' => 400, 'data' => null];
        }

        return $this->post('/machines/' . rawurlencode($id) . '/power/' . $action);
    }

    public function getMachineStatus(string $id): array
    {
        return $this->get('/machines/' . rawurlencode($id) . '/status');
    }

    public function changePassword(string $id, string $password): array
    {
        return $this->put('/machines/' . rawurlencode($id) . '/password', ['password' => $password]);
    }

    public function rebuildMachine(string $id, array $data, int $timeout = 120): array
    {
        if (!isset($data['confirm'])) {
            $data['confirm'] = true;
        }
        return $this->post('/machines/' . rawurlencode($id) . '/reinstall', $data, $timeout);
    }

    // -------------------------------------------------------------------------
    // Connections & Nodes
    // -------------------------------------------------------------------------

    public function getConnections(bool $useCache = true): array
    {
        return $useCache ? $this->getCached('/connections', [], 300) : $this->get('/connections');
    }

    public function getTemplates(?string $connectionId = null, bool $useCache = true): array
    {
        if (!empty($connectionId)) {
            $path = '/connections/' . rawurlencode($connectionId) . '/templates';
            return $useCache ? $this->getCached($path, [], 300) : $this->get($path);
        }

        // When no connection specified, fetch from all active cluster connections
        $connRes = $this->getConnections($useCache);
        $conns = Helpers::extractList($connRes['data'] ?? []);
        if (empty($conns)) {
            return ['success' => false, 'data' => [], 'error' => 'Proxmox server connection not found.', 'httpCode' => 404];
        }

        $allTemplates = [];
        $seenIds = [];
        $hasSuccess = false;

        foreach ($conns as $c) {
            $cId = (string)($c['id'] ?? '');
            if (empty($cId)) {
                continue;
            }
            $path = '/connections/' . rawurlencode($cId) . '/templates';
            $tRes = $useCache ? $this->getCached($path, [], 300) : $this->get($path);
            if ($tRes['success']) {
                $hasSuccess = true;
                $items = Helpers::extractList($tRes['data'] ?? []);
                foreach ($items as $item) {
                    if (!is_array($item)) continue;
                    $id = (string)($item['id'] ?? '');
                    if (!empty($id) && !isset($seenIds[$id])) {
                        $seenIds[$id] = true;
                        $item['connection_id'] = $cId;
                        $allTemplates[] = $item;
                    }
                }
            }
        }

        return [
            'success'  => $hasSuccess,
            'data'     => ['templates' => $allTemplates],
            'httpCode' => $hasSuccess ? 200 : 404,
            'error'    => $hasSuccess ? null : 'Operating system templates could not be fetched.',
        ];
    }

    public function getIpPools(string $connectionId): array
    {
        return $this->getCached('/connections/' . urlencode($connectionId) . '/ip-pools', [], 120);
    }

    public function getStorages(string $connectionId): array
    {
        return $this->getCached('/connections/' . urlencode($connectionId) . '/storages', [], 300);
    }

    public function getPlans(): array
    {
        return $this->getCached('/plans', [], 300);
    }

    public function getOperatingSystems(): array
    {
        return $this->getCached('/operating-systems', [], 600);
    }

    public function getPools(bool $useCache = true): array
    {
        return $useCache ? $this->getCached('/pools', [], 300) : $this->get('/pools');
    }

    // -------------------------------------------------------------------------
    // Backups & Targets
    // -------------------------------------------------------------------------

    public function getBackups(string $id): array
    {
        // The panel allows 45 seconds for a remote storage listing.
        return $this->request('GET', $this->baseUrl . '/machines/' . rawurlencode($id) . '/backups', [], 55);
    }

    public function createBackup(string $id, array $data = []): array
    {
        return $this->post('/machines/' . urlencode($id) . '/backups', $data, 55);
    }

    public function restoreBackup(string $id, string $backupId): array
    {
        return $this->post('/machines/' . rawurlencode($id) . '/backups/' . rawurlencode($backupId) . '/restore', [
            'confirm' => true,
        ], 55);
    }

    public function deleteBackup(string $id, string $backupId): array
    {
        return $this->delete('/machines/' . rawurlencode($id) . '/backups/' . rawurlencode($backupId), [], 55);
    }

    public function getBackupSchedules(string $id = ''): array
    {
        return $this->getCached('/backup/schedules', [], 120);
    }

    public function runBackupSchedule(string $id, string $scheduleId): array
    {
        return $this->post('/backup/schedules/' . rawurlencode($scheduleId) . '/run');
    }

    public function getBackupTargets(bool $refresh = false): array
    {
        $path = $refresh ? '/backup/targets?refresh=1' : '/backup/targets';
        return $refresh ? $this->get($path) : $this->getCached($path, [], 300);
    }

    public function refreshBackupTarget(string $targetId): array
    {
        return $this->post('/backup/targets/' . rawurlencode($targetId) . '/refresh');
    }

    // -------------------------------------------------------------------------
    // Snapshots
    // -------------------------------------------------------------------------

    public function getSnapshots(string $id): array
    {
        return $this->get('/machines/' . rawurlencode($id) . '/snapshots');
    }

    public function createSnapshot(string $id, array|string $name, string $description = ''): array
    {
        $payload = is_array($name) ? $name : [
            'name'        => $name,
            'description' => $description,
        ];
        return $this->post('/machines/' . rawurlencode($id) . '/snapshots', $payload);
    }

    public function restoreSnapshot(string $id, string $snapId): array
    {
        return $this->post('/machines/' . rawurlencode($id) . '/snapshots/' . rawurlencode($snapId) . '/rollback', [
            'confirm' => true,
        ]);
    }

    public function deleteSnapshot(string $id, string $snapId): array
    {
        return $this->delete('/machines/' . rawurlencode($id) . '/snapshots/' . rawurlencode($snapId));
    }

    // -------------------------------------------------------------------------
    // ISO Management
    // -------------------------------------------------------------------------

    public function getIsoList(): array
    {
        return $this->failure('ISO management is not supported by API v1.', 501);
    }

    public function mountIso(string $id, string $isoId): array
    {
        return $this->failure('ISO management is not supported by API v1.', 501);
    }

    public function unmountIso(string $id): array
    {
        return $this->failure('ISO management is not supported by API v1.', 501);
    }

    // -------------------------------------------------------------------------
    // Reverse DNS & Firewall
    // -------------------------------------------------------------------------

    public function getRdns(bool $useCache = false): array
    {
        return $useCache ? $this->getCached('/rdns', [], 60) : $this->get('/rdns');
    }

    public function updateRdns(string $addressId, string $ptr): array
    {
        return $this->put('/rdns/' . rawurlencode($addressId), [
            'hostname' => trim($ptr),
        ]);
    }

    public function getFirewallRules(string $id): array
    {
        return $this->get('/machines/' . urlencode($id) . '/firewall');
    }

    public function toggleFirewall(string $id, bool $enable): array
    {
        return $this->post('/machines/' . urlencode($id) . '/firewall/toggle', ['enabled' => $enable]);
    }

    public function addFirewallRule(string $id, array $rule): array
    {
        return $this->post('/machines/' . urlencode($id) . '/firewall/rules', $rule);
    }

    public function deleteFirewallRule(string $id, string $ruleId): array
    {
        return $this->delete('/machines/' . urlencode($id) . '/firewall/rules/' . urlencode($ruleId));
    }

    // -------------------------------------------------------------------------
    // VNC Console & Metrics & Logs
    // -------------------------------------------------------------------------

    public function getVncConsole(string $id, ?string $clientIp = null): array
    {
        $payload = [];
        if (!empty($clientIp)) {
            $payload['client_ip'] = $clientIp;
        }
        $res = $this->post('/machines/' . urlencode($id) . '/console', $payload);
        if (!$res['success'] && (($res['httpCode'] ?? 0) === 404 || strpos($res['error'] ?? '', 'Not Found') !== false)) {
            $res = $this->post('/machines/' . urlencode($id) . '/vnc', $payload);
        }
        return $res;
    }

    public function getMetrics(string $id): array
    {
        return $this->get('/machines/' . urlencode($id) . '/metrics');
    }

    public function getActivityLogs(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $id)) {
            return $this->failure('A valid machine UUID is required.', 400);
        }
        $res = $this->get('/activity-logs', ['machine_id' => $id, 'per_page' => 100]);
        if (!$res['success']) return $res;
        $rows = Helpers::extractList($res['data'] ?? []);
        $rows = array_values(array_filter($rows, static function ($row) use ($id) {
            return is_array($row) && isset($row['machine_id']) && (string)$row['machine_id'] === $id;
        }));
        $res['data'] = ['logs' => $rows];
        return $res;
    }

    // -------------------------------------------------------------------------
    // Private Request Executor
    // -------------------------------------------------------------------------

    private function failure(string $message, int $httpCode = 0, string $errorCode = ''): array
    {
        return ['success' => false, 'data' => null, 'error' => $message, 'error_code' => $errorCode, 'httpCode' => $httpCode];
    }

    protected function transport(string $method, string $url, array $data, int $timeout): array
    {
        $ch = curl_init();
        $options = [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json',
                'User-Agent: VMRobot-WISECP-Module/1.1.0', 'Authorization: Bearer ' . $this->apiKey],
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($method !== 'GET' && !empty($data)) $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_THROW_ON_ERROR);
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_errno($ch);
        curl_close($ch);
        return ['raw' => $raw, 'code' => $code, 'transport_error' => $error];
    }

    private function request(string $method, string $url, array $data = [], ?int $customTimeout = null): array
    {
        $method = strtoupper($method);
        if (strpos($url, $this->baseUrl . '/') !== 0 || preg_match('/[\x00-\x20]/', $url)) {
            return $this->failure('Invalid API request URL.', 400);
        }
        $path = substr($url, strlen($this->baseUrl));
        if (preg_match('#^/machines/([^/?]+)#', $path, $match)
            && !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', rawurldecode($match[1]))) {
            return $this->failure('A valid machine UUID is required.', 400);
        }
        $timeout = ($customTimeout !== null && $customTimeout > 0) ? min($customTimeout, 180) : $this->timeout;
        $start = microtime(true);
        $attempts = 0;
        do {
            $attempts++;
            try {
                if (isset($this->pendingResponses[$url])) {
                    $wire = $this->pendingResponses[$url];
                    unset($this->pendingResponses[$url]);
                } else $wire = $this->transport($method, $url, $data, $timeout);
            }
            catch (\Throwable $e) { $wire = ['raw' => false, 'code' => 0, 'transport_error' => 1]; }
            $code = (int)$wire['code'];
            $transient = !empty($wire['transport_error']) || in_array($code, [429, 502, 503, 504], true);
            if ($method === 'GET' && $transient && $customTimeout === null && $attempts < 3) usleep(100000 * $attempts);
            else break;
        } while (true);
        $decoded = json_decode((string)$wire['raw'], true);
        $validJson = json_last_error() === JSON_ERROR_NONE && is_array($decoded);
        $success = empty($wire['transport_error']) && $code >= 200 && $code < 300 && $validJson;
        if ($validJson && ((isset($decoded['success']) && $decoded['success'] !== true)
            || (isset($decoded['status']) && in_array($decoded['status'], [false, 'error', 'failed', 'failure'], true))
            || !empty($decoded['error']) || !empty($decoded['errors']))) $success = false;
        $error = null;
        $errorCode = '';
        if (!$success) {
            if (!empty($wire['transport_error'])) {
                $error = 'API connection failed.';
                $errorCode = 'connection_failed';
            } elseif (!$validJson) {
                $error = 'API returned an invalid JSON response.';
                $errorCode = 'invalid_json';
            } else {
                if (isset($decoded['error']['code']) && is_string($decoded['error']['code'])) {
                    $errorCode = strtolower(trim($decoded['error']['code']));
                } elseif (isset($decoded['code']) && is_string($decoded['code'])) {
                    $errorCode = strtolower(trim($decoded['code']));
                } elseif (isset($decoded['error']) && is_string($decoded['error'])) {
                    $errorCode = strtolower(trim($decoded['error']));
                }
                $candidate = $decoded['error']['message'] ?? $decoded['message'] ?? $decoded['error'] ?? ('API request failed (HTTP ' . $code . ').');
                $error = is_string($candidate) ? $candidate : ($errorCode !== '' ? $errorCode : 'API request failed (HTTP ' . $code . ').');
            }
        }
        $result = ['success' => $success, 'data' => $validJson ? $decoded : null, 'error' => $error, 'error_code' => $errorCode, 'httpCode' => $code];
        if ($method !== 'GET') {
            // A timed-out mutation may still have run remotely; invalidate on every attempt.
            foreach (self::$runtimeCache as $key => $entry) {
                if (($entry['scope'] ?? '') === $this->cacheScope()) unset(self::$runtimeCache[$key]);
            }
        }
        if (is_callable($this->eventCallback)) {
            try { ($this->eventCallback)(['action' => 'api.request', 'method' => $method,
                'path' => explode('?', $path, 2)[0], 'success' => $success, 'http_code' => $code,
                'duration_ms' => (int)round((microtime(true) - $start) * 1000), 'attempts' => $attempts]); }
            catch (\Throwable $e) { /* Logging failure must not replay or abort a remote operation. */ }
        }
        return $result;
    }
}
