<?php

namespace WISECP\Modules\Servers\VMRobot;

/**
 * VMRobot WISECP Modülü — Yardımcı Fonksiyonlar & Güvenlik Kuralları
 *
 * Implements AGENTS.md golden rules:
 * 1. Double verification (ready + access_ready)
 * 2. Safe machine ID persistence
 * 3. Robust backup target & schedule normalization
 */
class Helpers
{
    public static function templateLogo(string $name): string
    {
        static $logos = null;
        if ($logos === null) {
            $path = dirname(__DIR__) . '/assets/brand-logos.json';
            $logos = is_file($path) ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
        }
        $name = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        $aliases = ['cloud-panel'=>'cloudpanel','cyber-panel'=>'cyberpanel','isp-manager'=>'ispmanager','isp-config'=>'ispconfig','fast-panel'=>'fastpanel','aa-panel'=>'aapanel','node-js'=>'nodejs','uptime-kuma'=>'uptime-kuma','rocky-linux'=>'rocky','alma-linux'=>'almalinux','vmware'=>'esxi'];
        $keys = array_keys($logos);
        usort($keys, static fn($a, $b) => strlen($b) <=> strlen($a));
        // Applications precede their base OS in composite template names.
        $os = ['windows','ubuntu','debian','almalinux','rocky','centos','oracle','fedora','freebsd'];
        foreach ([array_diff($keys, $os), $os] as $group) {
            foreach ($group as $key) {
                $candidates = [$key];
                foreach ($aliases as $alias => $canonical) if ($canonical === $key) $candidates[] = $alias;
                foreach ($candidates as $candidate) {
                    if (preg_match('/(?:^|-)' . preg_quote($candidate, '/') . '(?=[0-9-]|$)/', $name)) {
                        $image = $logos[$key] ?? '';
                        return is_string($image) && preg_match('~^data:image/(?:png|webp|svg\+xml);base64,[A-Za-z0-9+/=]+$~D', $image) ? $image : '';
                    }
                }
            }
        }
        return '';
    }

    public static function machineUptime(array $machine): ?int
    {
        $runtime = is_array($machine['runtime'] ?? null) ? $machine['runtime'] : [];
        $value = array_key_exists('uptime_seconds', $runtime)
            ? $machine['runtime']['uptime_seconds']
            : ($machine['uptime_seconds'] ?? $machine['uptime'] ?? null);
        return !is_bool($value) && is_numeric($value) && is_finite((float)$value) && (float)$value >= 0 && (float)$value <= PHP_INT_MAX ? (int)$value : null;
    }

    /** Only active operating systems from the service's verified connection. */
    public static function operatingSystemTemplates(array $response, string $connection): array
    {
        if (!class_exists('\VMRobotCheckout\Catalog')) require_once __DIR__ . '/checkout/Catalog.php';
        return array_values(array_filter(\VMRobotCheckout\Catalog::rows($response, $connection),
            static fn(array $row): bool => ($row['kind'] ?? '') === 'os'));
    }

    public static function displayTemplateName(string $name): string
    {
        if (!preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $name, $match)) return $name;
        $labels = ['docker'=>'Docker','wordpress'=>'WordPress','wp'=>'WordPress','cpanel'=>'cPanel','plesk'=>'Plesk','aapanel'=>'aaPanel','nodejs'=>'Node.js','node'=>'Node.js','n8n'=>'n8n','mysql'=>'MySQL','mongodb'=>'MongoDB','postgresql'=>'PostgreSQL','redis'=>'Redis','cloudpanel'=>'CloudPanel','cyberpanel'=>'CyberPanel','directadmin'=>'DirectAdmin','ispmanager'=>'ISPmanager','ispconfig'=>'ISPConfig','fastpanel'=>'FastPanel','grafana'=>'Grafana','pterodactyl'=>'Pterodactyl','portainer'=>'Portainer','gitlab'=>'GitLab','nextcloud'=>'Nextcloud','mailcow'=>'Mailcow','wireguard'=>'WireGuard','openvpn'=>'OpenVPN','teamspeak'=>'TeamSpeak','nginx'=>'Nginx','uptimekuma'=>'Uptime Kuma'];
        $key = str_replace(['-','_'], '', strtolower($match[1]));
        return $labels[$key] ?? ucwords(str_replace(['-','_'], ' ', $match[1]));
    }

    /**
     * Boolean normalizasyonu — PHP !empty() string "false" için true döndürür.
     * Bu fonksiyon güvenli boolean kontrolü sağlar (Kritik Kural 1).
     *
     * @param  mixed $val
     * @return bool
     */
    public static function normalizeBoolField($val): bool
    {
        if ($val === true || $val === 1 || $val === '1') {
            return true;
        }
        if ($val === false || $val === 0 || $val === '0' || $val === null || $val === '') {
            return false;
        }
        if (is_string($val)) {
            $lower = strtolower(trim($val));
            if ($lower === 'true' || $lower === 'yes' || $lower === 'on') {
                return true;
            }
            if ($lower === 'false' || $lower === 'no' || $lower === 'off') {
                return false;
            }
        }
        return (bool)$val;
    }

    /**
     * Sanal makinenin hem hazır (ready) hem de erişilebilir (access_ready) olduğunu doğrular.
     * Sadece "running" ve IP gelmesi makinenin hazır olduğu anlamına GELMEZ.
     *
     * @param  array $machine
     * @return bool
     */
    public static function isAccessReady(array $machine): bool
    {
        $rawAccessReady = null;
        if (array_key_exists('access_ready', $machine) && $machine['access_ready'] !== null) {
            $rawAccessReady = $machine['access_ready'];
        } elseif (array_key_exists('accessReady', $machine) && $machine['accessReady'] !== null) {
            $rawAccessReady = $machine['accessReady'];
        } elseif (isset($machine['status_details']['access_ready'])) {
            $rawAccessReady = $machine['status_details']['access_ready'];
        } elseif (isset($machine['status_details']['accessReady'])) {
            $rawAccessReady = $machine['status_details']['accessReady'];
        }

        if ($rawAccessReady !== null) {
            return self::normalizeBoolField($rawAccessReady) && self::isApplicationReady($machine);
        }

        // Running status and assigned IP do not prove guest access is configured.
        return false;
    }

    /**
     * Makine durumunu ve adımını (stepper step 1-4) çözümler.
     *
     * @param  array $machine
     * @return array
     */
    public static function resolveMachineState(array $machine): array
    {
        $status = strtolower((string)($machine['status'] ?? 'unknown'));
        $vmid   = (int)($machine['vmid'] ?? 0);
        $ip     = (string)($machine['ip'] ?? $machine['ipv4'] ?? $machine['ip_address'] ?? $machine['ipAddress'] ?? '');
        $hasIp  = (!empty($ip) && $ip !== 'Atanmadı' && $ip !== '0.0.0.0');

        $accessReady = self::isAccessReady($machine);

        $rawReady = $machine['ready'] ?? $machine['status_details']['ready'] ?? null;
        $ready = $rawReady !== null
            ? self::normalizeBoolField($rawReady)
            : ($accessReady && $vmid>0 && in_array($status,['running','stopped','shutdown'],true));

        $canManage = ($ready && $accessReady);

        // Step hesaplama (1-4)
        $step = 1;
        if ($status === 'creating' || $status === 'pending') {
            $step = 1;
        } elseif ($status === 'cloning' || $status === 'configuring') {
            $step = 2;
        } elseif ($status === 'running' && !$accessReady) {
            $step = 3;
        } elseif ($canManage) {
            $step = 4;
        } elseif ($hasIp && !$accessReady) {
            $step = 3;
        }

        return [
            'status'       => $status,
            'ready'        => $ready,
            'access_ready' => $accessReady,
            'ip'           => $ip,
            'step'         => $step,
            'is_online'    => ($status === 'running' || $status === 'active'),
            'can_manage'   => $canManage,
        ];
    }

    /**
     * Tekil makine yanıtında eksik olabilecek access_ready/accessReady alanını
     * makineler listesinden tamamlar.
     *
     * @param  ApiClient $api
     * @param  array     $machine
     * @param  string    $machineId
     * @return array
     */
    public static function enrichMachineData(ApiClient $api, array $machine, string $machineId): array
    {
        $needsAccessReady = !array_key_exists('access_ready', $machine)
            && !array_key_exists('accessReady', $machine)
            && !isset($machine['status_details']['access_ready'])
            && !isset($machine['status_details']['accessReady']);
        $needsReady = !isset($machine['ready']) && !isset($machine['status_details']['ready']);
        $needsTemplate    = empty($machine['template_name']) && empty($machine['templateName']) && empty($machine['os_name']);

        if (!$needsAccessReady && !$needsReady && !$needsTemplate) {
            return $machine;
        }

        try {
            $entries = [];
            $previousFingerprint = null;
            for ($page = 1; $page <= 50; $page++) {
                $listRes = $api->getCached('/machines', ['per_page' => 100, 'page' => $page], 60);
                if (empty($listRes['success'])) break;
                $pageEntries = self::extractList($listRes['data'] ?? []);
                $fingerprint = hash('sha256', json_encode($pageEntries));
                if ($fingerprint === $previousFingerprint) break;
                $previousFingerprint = $fingerprint;
                foreach ($pageEntries as $entry) {
                    if (is_array($entry) && ($entry['id'] ?? $entry['uuid'] ?? '') === $machineId) {
                        $entries = [$entry];
                        break 2;
                    }
                }
                $pagination = $listRes['data'] ?? [];
                $lastPage = null;
                for ($depth = 0; $depth < 4; $depth++) {
                    $meta = isset($pagination['meta']) && is_array($pagination['meta']) ? $pagination['meta'] : $pagination;
                    $lastPage = $meta['last_page'] ?? $meta['lastPage'] ?? null;
                    if ($lastPage !== null || !isset($pagination['data']) || !is_array($pagination['data'])) break;
                    $pagination = $pagination['data'];
                }
                if ($lastPage !== null ? $page >= (int)$lastPage : count($pageEntries) < 100) break;
            }
            foreach ($entries as $entry) {
                if (($entry['id'] ?? $entry['uuid'] ?? '') === $machineId) {
                    if ($needsReady && isset($entry['ready'])) {
                        $machine['ready'] = self::normalizeBoolField($entry['ready']);
                    }
                    if (isset($entry['accessReady'])) {
                        if ($needsAccessReady) {
                            $machine['access_ready'] = self::normalizeBoolField($entry['accessReady']);
                            $machine['accessReady']  = $machine['access_ready'];
                        }
                    } elseif (isset($entry['access_ready'])) {
                        if ($needsAccessReady) {
                            $machine['access_ready'] = self::normalizeBoolField($entry['access_ready']);
                            $machine['accessReady']  = $machine['access_ready'];
                        }
                    }
                    if (empty($machine['ip_address']) && !empty($entry['ipAddress'])) {
                        $machine['ip_address'] = $entry['ipAddress'];
                    }
                    if (empty($machine['node']) && !empty($entry['node'])) {
                        $machine['node'] = $entry['node'];
                    }
                    if (!empty($entry['templateName'])) {
                        $machine['template_name'] = (string)$entry['templateName'];
                        $machine['templateName']  = (string)$entry['templateName'];
                        $machine['os_name']       = (string)$entry['templateName'];
                    }
                    if (!empty($entry['created_at']) && empty($machine['created_at'])) {
                        $machine['created_at'] = (string)$entry['created_at'];
                    }
                    foreach ([
                        'connection_id'      => ['connection_id', 'connectionId', 'proxmox_connection_id'],
                        'resource_pool_id'   => ['resource_pool_id', 'resourcePoolId', 'pool_id'],
                        'ssh_port'           => ['ssh_port', 'sshPort'],
                        'rdp_port'           => ['rdp_port', 'rdpPort'],
                        'access_port'        => ['access_port', 'accessPort', 'connection_port', 'connectionPort'],
                        'access_protocol'    => ['access_protocol', 'accessProtocol', 'connection_protocol', 'connectionProtocol'],
                        'os_family'          => ['os_family', 'osFamily'],
                        'ci_user'            => ['ci_user', 'ciUser'],
                        'app_ready'          => ['app_ready', 'appReady'],
                        'application_ready'  => ['application_ready', 'applicationReady'],
                        'application_status' => ['application_status', 'applicationStatus', 'app_status', 'appStatus'],
                        'app_url'            => ['app_url', 'appUrl', 'application_url', 'applicationUrl'],
                        'bridge'             => ['bridge', 'net_bridge', 'network_bridge'],
                        'net_rate_mbps'      => ['net_rate_mbps', 'netRateMbps', 'bandwidth_limit_mbps'],
                    ] as $target => $aliases) {
                        if (isset($machine[$target]) && $machine[$target] !== '' && $machine[$target] !== null) continue;
                        foreach ($aliases as $alias) {
                            if (array_key_exists($alias, $entry) && $entry[$alias] !== null && $entry[$alias] !== '') {
                                $machine[$target] = $entry[$alias];
                                break;
                            }
                        }
                    }
                    break;
                }
            }
        } catch (\Throwable $_) {}

        return $machine;
    }

    /**
     * Her türlü VMRobot API yanıtından liste (dizi) içeriğini güvenle çıkarır.
     * data.entries, data.records, data.data, düz dizi vb. tüm formatları otomatik çözer.
     *
     * @param  mixed $raw
     * @return array
     */
    public static function extractList($raw): array
    {
        if (empty($raw) || !is_array($raw)) {
            return [];
        }

        // 1. Sıralı dizi (zaten liste): [0 => [...], 1 => [...]]
        if (isset($raw[0]) && is_array($raw[0])) {
            return $raw;
        }

        // 2. data anahtarı altında sarmalanmışsa
        if (isset($raw['data']) && is_array($raw['data'])) {
            $sub = self::extractList($raw['data']);
            if (!empty($sub)) {
                return $sub;
            }
        }

        // 3. Bilinen liste anahtarları
        foreach (['entries', 'records', 'items', 'targets', 'schedules', 'backups', 'snapshots', 'logs', 'pools', 'plans', 'templates', 'oses'] as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                if (isset($raw[$key][0]) && is_array($raw[$key][0])) {
                    return $raw[$key];
                }
                if (empty($raw[$key])) {
                    return [];
                }
                return $raw[$key];
            }
        }

        // 4. İlişkisel dizi içindeki nesneleri topla
        $collected = [];
        foreach ($raw as $val) {
            if (is_array($val) && (isset($val['id']) || isset($val['uuid']) || isset($val['name']))) {
                $collected[] = $val;
            }
        }
        if (!empty($collected)) {
            return $collected;
        }

        return [];
    }

    /**
     * VMRobot makine listesini sorgulayarak mevcut bir sanal makineyi arar.
     * WHMCS findExistingMachine mantığı ile birebir uyumludur.
     *
     * @param  ApiClient   $api
     * @param  int         $serviceId
     * @param  string      $expectedName
     * @param  string      $domain
     * @param  string|null $ip
     * @param  int         $maxRetries
     * @param  int         $sleepSeconds
    /**
     * VMRobot Central API uyumlu (Password::min(12)->mixedCase()->numbers()->symbols())
     * güvenli şifre üretici. Kolon ':' ve boşluk içermez.
     *
     * @param  int $length
     * @return string
     */
    public static function generateSecurePassword(int $length = 16): string
    {
        $length = max(14, $length);
        $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower   = 'abcdefghijkmnopqrstuvwxyz';
        $digits  = '23456789';
        $symbols = '!@#$%^&*-_+=';

        // Her zorunlu kategoriden en az 2'şer karakter garanti et
        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
        ];

        $all = $upper . $lower . $digits . $symbols;
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Cryptographic Fisher-Yates; shuffle() uses a predictable PRNG.
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $chars[$i];
            $chars[$i] = $chars[$j];
            $chars[$j] = $tmp;
        }
        return implode('', $chars);
    }

    /**
     * Çoklu Proxmox bağlantılı kaynak havuzu üyelerinin doğrulanmış connection UUID listesini çözer.
     *
     * @param  ApiClient $api
     * @param  string    $poolId
     * @return array<int, string>
     */
    public static function poolMemberConnectionIds(ApiClient $api, string $poolId): array
    {
        $poolId = strtolower(trim($poolId));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $poolId)) {
            return [];
        }
        $res = $api->getPools(false);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) return [];
        $entries = self::extractList($res['data']);
        $ids = [];
        $addId = static function ($candidate) use (&$ids): void {
            if (is_string($candidate) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', trim($candidate))) {
                $ids[strtolower(trim($candidate))] = true;
            }
        };

        foreach ($entries as $pool) {
            if (!is_array($pool)) continue;
            $pid = strtolower(trim((string)($pool['id'] ?? $pool['pool_id'] ?? '')));
            if ($pid !== $poolId) continue;

            foreach (['connection_id', 'connectionId', 'proxmox_connection_id', 'proxmoxConnectionId'] as $singleKey) {
                $addId($pool[$singleKey] ?? null);
            }
            foreach (['connection_ids', 'connectionIds', 'proxmox_connection_ids'] as $listKey) {
                if (is_array($pool[$listKey] ?? null)) {
                    foreach ($pool[$listKey] as $cid) $addId($cid);
                }
            }
            foreach (['connections', 'members', 'nodes', 'targets'] as $nestedKey) {
                if (!is_array($pool[$nestedKey] ?? null)) continue;
                foreach ($pool[$nestedKey] as $member) {
                    if (is_string($member)) {
                        $addId($member);
                    } elseif (is_array($member)) {
                        foreach (['connection_id', 'connectionId', 'proxmox_connection_id', 'id'] as $mk) {
                            if ($mk === 'id' && $nestedKey !== 'connections') continue;
                            $addId($member[$mk] ?? null);
                        }
                    }
                }
            }
            break;
        }
        return array_keys($ids);
    }

    /**
     * VMRobot makine listesini sorgulayarak mevcut bir sanal makineyi arar.
     * Çoklu Proxmox havuzlarında (Panel 1.6.25+) doğrulama sınırı kaldırılmaz:
     * ya doğrudan $connectionId eşleşmeli ya da $resourcePoolId üyeliği API üzerinden doğrulanmalıdır.
     *
     * @param  ApiClient   $api
     * @param  int         $serviceId
     * @param  string      $expectedName
     * @param  string      $domain
     * @param  string|null $ip
     * @param  int         $maxRetries
     * @param  int         $sleepSeconds
     * @param  string|null $connectionId
     * @param  string|null $resourcePoolId
     * @return array|null
     */
    public static function findExistingMachine(ApiClient $api, int $serviceId, string $expectedName = '', string $domain = '', ?string $ip = null, int $maxRetries = 1, int $sleepSeconds = 1, ?string $connectionId = null, ?string $resourcePoolId = null): ?array
    {
        // Only a persisted provisioning intent may recover a missing UUID.
        // Domains, IPs and partial names are mutable and never establish ownership.
        $expectedName = strtolower(trim($expectedName));
        if ($serviceId <= 0 || $expectedName === '') {
            return null;
        }
        $intentPool = strtolower(trim((string)($resourcePoolId ?? '')));
        $hasValidPool = (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $intentPool);
        $poolConnections = null;

        for ($attempt = 0; $attempt < max(1, min(5, $maxRetries)); $attempt++) {
            $matches = [];
            $complete = false;
            $previousPageFingerprint = null;
            for ($page = 1; $page <= 50; $page++) {
                $res = $api->getMachines(['per_page' => 100, 'page' => $page]);
                if (empty($res['success']) || !isset($res['data']) || !is_array($res['data'])) {
                    throw new \RuntimeException('Machine recovery scan failed; provisioning must not be repeated.');
                }
                $raw = $res['data'];
                $entries = self::extractList($raw);
                $fingerprint = hash('sha256', json_encode($entries));
                if ($entries && $fingerprint === $previousPageFingerprint) {
                    throw new \RuntimeException('Machine recovery pagination did not advance.');
                }
                $previousPageFingerprint = $fingerprint;
                foreach ($entries as $entry) {
                    if (!is_array($entry)) continue;
                    $name = strtolower(trim((string)($entry['name'] ?? $entry['hostname'] ?? '')));
                    if ($name !== $expectedName) continue;
                    $id = (string)($entry['id'] ?? $entry['uuid'] ?? '');
                    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id)) {
                        throw new \RuntimeException('Recovered machine has an invalid UUID.');
                    }
                    if (($connectionId !== null && $connectionId !== '') || $hasValidPool) {
                        $entryConnection = strtolower(trim((string)($entry['connection_id'] ?? $entry['connectionId'] ?? $entry['proxmox_connection_id'] ?? $entry['connection']['id'] ?? '')));
                        $entryPool = strtolower(trim((string)($entry['resource_pool_id'] ?? $entry['resourcePoolId'] ?? $entry['pool_id'] ?? $entry['poolId'] ?? '')));

                        $connMatch = ($entryConnection !== '' && $connectionId !== null && $connectionId !== '' && strcasecmp($entryConnection, $connectionId) === 0);
                        $poolMatch = false;
                        if (!$connMatch && $hasValidPool) {
                            if ($entryPool !== '' && $entryPool === $intentPool) {
                                $poolMatch = true;
                            } elseif ($entryConnection !== '') {
                                if ($poolConnections === null) {
                                    $poolConnections = self::poolMemberConnectionIds($api, $intentPool);
                                }
                                if (in_array($entryConnection, $poolConnections, true)) {
                                    $poolMatch = true;
                                }
                            }
                        }

                        if (!$connMatch && !$poolMatch) {
                            if ($entryConnection === '' && !$hasValidPool) {
                                throw new \RuntimeException('Recovered machine connection ownership cannot be verified.');
                            }
                            continue;
                        }
                    }
                    $matches[] = $entry;
                }
                // Full decoded response, Laravel paginator, and data/meta envelopes.
                $pagination = $raw;
                $lastPage = null;
                for ($depth = 0; $depth < 4; $depth++) {
                    $meta = isset($pagination['meta']) && is_array($pagination['meta']) ? $pagination['meta'] : $pagination;
                    $lastPage = $meta['last_page'] ?? $meta['lastPage'] ?? null;
                    if ($lastPage !== null || !isset($pagination['data']) || !is_array($pagination['data'])) break;
                    $pagination = $pagination['data'];
                }
                if ($lastPage !== null) {
                    if (!is_numeric($lastPage) || (int)$lastPage < $page || (int)$lastPage > 50) {
                        throw new \RuntimeException('Machine recovery pagination is incomplete or invalid.');
                    }
                    if ($page === (int)$lastPage) {
                        $complete = true;
                        break;
                    }
                } elseif (count($entries) < 100) {
                    $complete = true;
                    break;
                }
            }
            if (!$complete) {
                throw new \RuntimeException('Machine recovery scan exceeded the safety limit.');
            }
            if (count($matches) > 1) {
                throw new \RuntimeException('Multiple machines match this provisioning intent; manual reconciliation required.');
            }
            if (count($matches) === 1) return $matches[0];
            if ($attempt < max(1, min(5, $maxRetries)) - 1) sleep(max(0, min(10, $sleepSeconds)));
        }
        return null;
    }

    /**
     * Yedekleme depolama hedeflerini ayrıştırır ve standartlaştırır.
     * Desteklenen türler: Google Drive, Hetzner Storage Box, NAS NFS, PBS, Local
     *
     * @param  mixed $raw
     * @return array
     */
    public static function parseBackupTargets($raw): array
    {
        $items = self::extractList($raw);

        $targets = [];
        foreach ($items as $t) {
            if (!is_array($t)) {
                continue;
            }

            $id = (string)($t['id'] ?? $t['target_id'] ?? $t['uuid'] ?? $t['storage_id'] ?? $t['storage'] ?? '');
            if (empty($id)) {
                continue;
            }

            $name = (string)($t['name'] ?? $t['title'] ?? $t['label'] ?? $t['storage'] ?? $id);
            $type = strtolower((string)($t['type'] ?? $t['kind'] ?? $t['driver'] ?? $t['storage_type'] ?? 'local'));

            // Normalize kind and icons
            $kind = 'local';
            $icon = 'bi bi-hdd';
            $kindLabel = 'Yerel Depolama';

            if (strpos($type, 'gdrive') !== false || strpos($type, 'google') !== false) {
                $kind = 'gdrive';
                $icon = 'bi bi-google';
                $kindLabel = 'Google Drive';
            } elseif (strpos($type, 'hetzner') !== false || strpos($type, 'smb') !== false || strpos($type, 'cifs') !== false || strpos($type, 'box') !== false) {
                $kind = 'hetzner';
                $icon = 'bi bi-box-seam';
                $kindLabel = 'Hetzner Box';
            } elseif (strpos($type, 'nfs') !== false || strpos($type, 'nas') !== false) {
                $kind = 'nas';
                $icon = 'bi bi-hdd-network';
                $kindLabel = 'NAS (NFS)';
            } elseif (strpos($type, 'pbs') !== false || strpos($type, 'proxmox') !== false) {
                $kind = 'pbs';
                $icon = 'bi bi-shield-check';
                $kindLabel = 'Proxmox PBS';
            } elseif (strpos($type, 's3') !== false || strpos($type, 'aws') !== false) {
                $kind = 's3';
                $icon = 'bi bi-cloud-check';
                $kindLabel = 'S3 Cloud';
            }

            // Capacity calculation
            $totalBytes = (float)($t['total_bytes'] ?? $t['capacity_bytes'] ?? $t['total'] ?? $t['size'] ?? 0);
            $usedBytes  = (float)($t['used_bytes'] ?? $t['used'] ?? 0);
            $freeBytes  = (float)($t['free_bytes'] ?? $t['available_bytes'] ?? ($totalBytes > $usedBytes ? $totalBytes - $usedBytes : 0));

            $capacityStr = '';
            if (!empty($t['capacity_formatted'])) {
                $capacityStr = (string)$t['capacity_formatted'];
            } elseif ($totalBytes > 0) {
                $capacityStr = ($usedBytes > 0 ? self::formatBytes($usedBytes) . ' / ' : '') . self::formatBytes($totalBytes);
            } else {
                $capacityStr = 'Kapasite Belirsiz';
            }

            $status = strtolower((string)($t['status'] ?? 'active'));
            $isHealthy = in_array($status, ['active', 'ok', 'healthy', 'ready', 'online'], true);

            $targets[] = [
                'id'          => $id,
                'name'        => $name,
                'label'       => $name,
                'type'        => $type,
                'kind'        => $kind,
                'kind_label'  => $kindLabel,
                'icon'        => $icon,
                'capacity'    => $capacityStr,
                'total_bytes' => $totalBytes,
                'used_bytes'  => $usedBytes,
                'free_bytes'  => $freeBytes,
                'status'      => $status,
                'is_healthy'  => $isHealthy,
            ];
        }

        return $targets;
    }

    /**
     * Yedekleme zamanlayıcılarını ayrıştırır.
     *
     * @param  mixed $raw
     * @return array
     */
    public static function parseBackupSchedules($raw, ?string $machineId = null): array
    {
        $items = self::extractList($raw);

        $schedules = [];
        foreach ($items as $s) {
            if (!is_array($s)) {
                continue;
            }

            $id = (string)($s['id'] ?? $s['schedule_id'] ?? $s['uuid'] ?? '');
            if (empty($id)) {
                continue;
            }

            // A shared/global schedule can execute backups for other customers.
            // Only explicitly single-machine schedules belong in a service view.
            if ($machineId !== null) {
                if ($machineId === '' || !isset($s['machines']) || !is_array($s['machines']) || count($s['machines']) !== 1) {
                    continue;
                }
                $m = reset($s['machines']);
                $scheduleMachineId = is_array($m) ? (string)($m['id'] ?? $m['uuid'] ?? '') : (is_string($m) ? $m : '');
                if ($scheduleMachineId !== $machineId) continue;
            }

            $nextRunStr = !empty($s['next_run']) ? self::formatDateTime($s['next_run']) : (!empty($s['next_run_at']) ? self::formatDateTime($s['next_run_at']) : '-');

            $schedules[] = [
                'id'          => $id,
                'name'        => (string)($s['label'] ?? $s['name'] ?? $s['title'] ?? 'Zamanlayıcı #' . $id),
                'cron'        => (string)($s['cron'] ?? $s['schedule'] ?? $s['frequency'] ?? '0 0 * * *'),
                'target'      => (string)($s['target_label'] ?? $s['target_name'] ?? $s['target'] ?? 'Varsayılan Hedef'),
                'target_id'   => (string)($s['target_id'] ?? ''),
                'enabled'     => self::normalizeBoolField($s['enabled'] ?? $s['active'] ?? true),
                'next_run'    => $nextRunStr,
                'next_run_at' => $nextRunStr,
                'last_run'    => !empty($s['last_run']) ? self::formatDateTime($s['last_run']) : (!empty($s['last_run_at']) ? self::formatDateTime($s['last_run_at']) : '-'),
            ];
        }

        return $schedules;
    }

    /**
     * Yedek listesini (grup veya düz liste) standartlaştırır.
     * VMRobot API'sinden gelen gruplandırılmış (groups: [...]) ve düz liste formatlarını çözer.
     *
     * @param  mixed $raw
     * @return array
     */
    public static function parseBackupList($raw): array
    {
        if (!is_array($raw)) return [];
        $data = isset($raw['data']) && is_array($raw['data']) ? $raw['data'] : $raw;
        $files = [];
        foreach ($data['groups'] ?? [] as $group) {
            if (!is_array($group)) continue;
            foreach ($group['backups'] ?? [] as $file) {
                if (!is_array($file)) continue;
                $file['target_label'] = $group['label'] ?? $group['storage'] ?? 'Depolama';
                $file['target_id'] = $group['target_id'] ?? $group['targetId'] ?? '';
                $file['target_kind'] = $group['kind'] ?? 'local';
                $files[] = $file;
            }
        }
        if (!isset($data['groups'])) {
            $files = $data['records'] ?? $data['entries'] ?? $data['backups'] ?? (array_is_list($data) ? $data : []);
        }
        $files = array_merge($files, is_array($data['pending'] ?? null) ? $data['pending'] : []);
        $parsed = []; $seen = [];
        foreach ($files as $file) {
            if (!is_array($file)) continue;
            // Public API DTOs use camelCase. A volume name is not a record UUID.
            $id = (string)($file['recordId'] ?? $file['record_id'] ?? $file['id'] ?? '');
            if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $id)) $id = '';
            $name = (string)($file['filename'] ?? $file['volid'] ?? $file['name'] ?? ($id ?: 'Yedek'));
            $key = $id ?: $name;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $bytes = (float)($file['sizeBytes'] ?? $file['size_bytes'] ?? $file['size'] ?? 0);
            $size = (string)($file['size_human'] ?? ($bytes > 0 ? round($bytes / 1073741824, 2).' GB' : '-'));
            $date = self::formatDateTime($file['createdAt'] ?? $file['created_at'] ?? $file['finishedAt'] ?? $file['finished_at'] ?? $file['startedAt'] ?? $file['started_at'] ?? $file['date'] ?? $file['ctime'] ?? null);
            $kind = strtolower((string)($file['targetKind'] ?? $file['target_kind'] ?? $file['kind'] ?? 'local'));
            $target = (string)($file['targetLabel'] ?? $file['target_label'] ?? $file['storage'] ?? 'Depolama');
            $status = strtolower((string)($file['status'] ?? 'completed'));
            $parsed[] = ['id'=>$id,'name'=>$name,'filename'=>$name,'target'=>$target,'target_label'=>$target,
                'target_id'=>(string)($file['targetId'] ?? $file['target_id'] ?? ''),'kind'=>$kind,
                'icon'=>str_contains($kind,'gdrive') ? 'solar:cloud-bold-duotone' : 'solar:database-bold-duotone',
                'size'=>$size,'size_bytes'=>$bytes,'date'=>$date,'created_at'=>$date,'status'=>$status,
                'manageable'=>$id !== '' && $status === 'completed',
                'status_label'=>['completed'=>'Tamamlandı','running'=>'Yedekleniyor','uploading'=>'Yükleniyor','failed'=>'Başarısız'][$status] ?? $status];
        }
        return $parsed;
    }


    /**
     * Şablon isminden işletim sistemi ailesini ve yerel logo yolunu çözümler.
     *
     * @param  string $templateName
     * @param  string $moduleUrl
     * @return array ['family' => string, 'logo' => string, 'label' => string]
     */
    public static function detectOsInfo(string $templateName, string $moduleUrl = ''): array
    {
        $rawName   = trim($templateName);
        $nameLower = strtolower($rawName);
        $family    = 'linux';
        $label     = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'Linux';
        $logoFile  = 'linux.png';

        if (strpos($nameLower, 'alma') !== false) {
            $family   = 'almalinux';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'AlmaLinux';
            $logoFile = 'almalinux.png';
        } elseif (strpos($nameLower, 'centos') !== false) {
            $family   = 'centos';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'CentOS';
            $logoFile = 'centos.webp';
        } elseif (strpos($nameLower, 'debian') !== false) {
            $family   = 'debian';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'Debian';
            $logoFile = 'debian.webp';
        } elseif (strpos($nameLower, 'rocky') !== false) {
            $family   = 'rocky';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'Rocky Linux';
            $logoFile = 'rocky.png';
        } elseif (strpos($nameLower, 'ubuntu') !== false) {
            $family   = 'ubuntu';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'Ubuntu';
            $logoFile = 'ubuntu.png';
        } elseif (strpos($nameLower, 'windows') !== false || strpos($nameLower, 'win') !== false) {
            $family   = 'windows';
            $label    = (!empty($rawName) && $nameLower !== 'linux') ? $rawName : 'Windows Server';
            $logoFile = 'windows.png';
        }

        $logoUrl = self::templateLogo($rawName);

        return [
            'family'   => $family,
            'name'     => $label,
            'label'    => $label,
            'logo'     => $logoUrl,
            'filename' => $logoFile,
        ];
    }

    /**
     * VMRobot ve Proxmox hata kodlarını kullanıcı dostu Türkçe açıklamalara dönüştürür.
     *
     * @param  string $code
     * @param  string $fallback
     * @return string
     */
    public static function translateError(string $code, string $fallback = ''): string
    {
        $codeLower = strtolower(trim($code));

        $messages = [
            'console_tls_untrusted' => 'Güvenli konsol bağlantısı doğrulanamadı. Altyapı sunucusunun sertifika zinciri veya erişimi yönetici tarafından kontrol edilmelidir.',
            'pool_exhausted' => 'Kurulum için kullanılabilir IP adresi kalmadı. Destek ekibiyle iletişime geçin.',
            'guest_agent_unavailable' => 'Sanal sunucu içinde QEMU Guest Agent servisi yanıt vermiyor veya henüz başlamadı. Canlı parola değişimi için sunucunuzda "qemu-guest-agent" servisinin aktif olması gerekir. Sunucunuzu yeniden başlatıp birkaç dakika sonra tekrar deneyebilirsiniz.',
            'connection_failed'       => 'Proxmox sanallaştırma sunucusuna (node) bağlanılamadı veya zaman aşımına uğradı. Sunucu düğümü çevrimdışı veya Proxmox servisi yanıt vermiyor. Lütfen Proxmox sunucunuzun açık ve ağ erişiminin aktif olduğunu kontrol edin.',
            'duplicate_name'          => 'Bu isimde bir sanal sunucu zaten mevcut. Lütfen farklı bir sunucu adı belirleyin.',
            'machine_not_found'       => 'Belirtilen sanal sunucu sistemde bulunamadı.',
            'node_unavailable'        => 'Proxmox sunucu düğümü (node) şu anda çevrimdışı veya bakımda.',
            'insufficient_resources'  => 'İşlem için sunucu düğümünde (node) yeterli kaynak bulunmuyor.',
            'timeout'                 => 'Sunucu işlemi zaman aşımına uğradı. İşlem arka planda devam ediyor olabilir.',
            'task_running'            => 'Sunucu üzerinde şu anda başka bir işlem yürütülüyor. Lütfen birkaç saniye bekleyip tekrar deneyin.',
            'unauthenticated'         => 'API kimlik doğrulama hatası. Lütfen yönetici ile iletişime geçin.',
            'vm_is_locked'            => 'Sunucu kilitli durumda (yedekleme veya başka bir işlem devam ediyor olabilir).',
            'server_stopped'          => 'Sunucu kapalı durumda olduğu için bu işlem gerçekleştirilemedi. Lütfen önce sunucuyu başlatın.',
            'validation_failed'       => 'Gönderilen yapılandırma parametrelerinden biri geçersiz (HTTP 422).',
            'module_disabled'         => 'Gerekli VMRobot modülü bu panelde devre dışı.',
            'license_blocked'         => 'VMRobot lisansı süresi dolmuş veya askıda.',
            'license_expired'         => 'VMRobot lisansı veya ilgili eklentinin süresi dolmuş.',
            'backup_addon_required'   => 'Yedekleme eklentisi bu VMRobot lisansında aktif değil.',
            'backup_addon_expired'    => 'Yedekleme eklentisinin lisans süresi dolmuş.',
            'addon_required'          => 'Bu işlem için gerekli VMRobot eklentisi lisansınızda bulunmuyor.',
            'addon_expired'           => 'İlgili VMRobot eklentisinin süresi dolmuş.',
            'addon_not_owned'         => 'İlgili VMRobot eklentisi hesabınızda tanımlı değil.',
            'forbidden'               => 'Yetki Hatası (403): API anahtarının bu işlem için yetkisi bulunmuyor.',
            'permission_denied'       => 'Yetki Hatası (403): API anahtarının bu işlem için yetkisi bulunmuyor.',
            'insufficient_permissions'=> 'Yetki Hatası (403): API anahtarında gerekli kapsam (scope) tanımlı değil.',
            'insufficient_scope'      => 'Yetki Hatası (403): API anahtarında gerekli kapsam (scope) tanımlı değil.',
            'storage_unavailable'     => 'Yedekleme veya disk depolama hedefine şu anda ulaşılamıyor.',
            'target_unavailable'      => 'Yedekleme depolama hedefine şu anda ulaşılamıyor.',
            'backup_target_unavailable'=> 'Yedekleme depolama hedefine şu anda ulaşılamıyor.',
            'backup_target_not_found' => 'Tanımlı yedekleme hedefi panelde bulunamadı.',
            'storage_full'            => 'Depolama Dolu: Hedef Proxmox depolama alanında yeterli boş alan yok.',
            'storage_capacity_exceeded'=> 'Depolama Kapasitesi Aşıldı: Hedef depolamada yeterli boş alan yok.',
            'insufficient_storage'    => 'Yetersiz Depolama Alanı: Hedef depolamada yeterli boş alan yok.',
            'host_quota_exceeded'     => 'Sunucu Kotası Aşıldı: Hedef Proxmox düğümünde izin verilen kaynak kotası dolu.',
            'node_quota_exceeded'     => 'Node Kotası Aşıldı: Hedef Proxmox düğümünde izin verilen kaynak kotası dolu.',
            'quota_exceeded'          => 'Kota Aşıldı: Hedef kaynak kotası dolu.',
            'resource_limit_exceeded' => 'Kaynak Limiti Aşıldı: İstenen kaynak değerleri izin verilen sınırların üzerinde.',
            'minimum_resources_not_met'=> 'Minimum Kaynak Gereksinimi Karşılanmadı: Seçilen şablon daha yüksek CPU/RAM/Disk gerektiriyor.',
            'node_in_maintenance'     => 'Bakım Modu: Hedef Proxmox düğümü bakım modunda olduğu için kurulum başlatılamadı.',
            'no_eligible_node'        => 'Uygun Node Bulunamadı: Havuzda kurulum için uygun/müsait düğüm kalmadı.',
            'pool_not_found'          => 'Kaynak Havuzu Bulunamadı: Ürün üzerinde tanımlı havuz panelde mevcut değil.',
            'resource_pool_not_found' => 'Kaynak Havuzu Bulunamadı: Ürün üzerinde tanımlı havuz panelde mevcut değil.',
            'pool_disabled'           => 'Kaynak Havuzu Devre Dışı: Tanımlı kaynak havuzu şu anda kapalı.',
            'plan_not_found'          => 'Hazır Plan Bulunamadı: Ürün üzerinde tanımlı VMRobot planı panelde mevcut değil.',
            'plan_disabled'           => 'Hazır Plan Devre Dışı: Seçilen VMRobot planı şu anda kapalı.',
            'template_not_found'      => 'Seçilen işletim sistemi şablonu Proxmox üzerinde bulunamadı.',
            'template_not_ready'      => 'Şablon Hazır Değil: Seçilen şablon henüz indirilmemiş veya eşitlemesi tamamlanmamış.',
            'template_unavailable'    => 'Şablon Kullanılamıyor: Seçilen şablon şu anda kurulum için uygun değil.',
            'template_incompatible'   => 'Uyumsuz Şablon: Seçilen şablon bu bağlantı veya kaynak profiliyle uyumlu değil.',
            'connection_not_found'    => 'Seçilen Proxmox bağlantısı panelde bulunamadı.',
            'ip_pool_exhausted'       => 'IP Havuzu Dolu: VMRobot IP havuzunda boş IP adresi kalmadı.',
        ];

        if (isset($messages[$codeLower])) {
            return $messages[$codeLower];
        }

        if (strpos($codeLower, 'guest_agent') !== false || strpos($codeLower, 'guest-agent') !== false || strpos($codeLower, 'qga') !== false) {
            return $messages['guest_agent_unavailable'];
        }

        if (strpos($codeLower, 'connection') !== false && strpos($codeLower, 'failed') !== false) {
            return $messages['connection_failed'];
        }

        if (strpos($codeLower, 'duplicate') !== false) {
            return $messages['duplicate_name'];
        }

        return !empty($fallback) ? $fallback : ($code !== '' ? $code : 'Bilinmeyen bir hata oluştu.');
    }

    /**
     * VMRobot etkinlik günlüğü eylem kodunu anlaşılır Türkçe başlığa dönüştürür.
     *
     * @param  string $action
     * @return string
     */
    public static function translateActionName(string $action): string
    {
        $actionLower = strtolower(trim($action));
        $map = [
            'provision_accepted' => 'Kurulum isteği kabul edildi',
            'provision_accepted_waiting_uuid' => 'Kurulum isteği kabul edildi; sunucu eşleştiriliyor',
            'provision_recovered' => 'Sunucu hizmetle yeniden eşleştirildi',
            'change_package' => 'Sunucu kaynakları güncellendi',
            'power_action' => 'Sunucu güç işlemi gönderildi',
            'provision_submitted' => 'Kurulum isteği gönderildi',
            'provision_rejected' => 'Kurulum başlatılamadı',
            'provision_failed' => 'Kurulum tamamlanamadı',
            'provision_ready' => 'Sunucu kullanıma hazır',
            'open_console' => 'VNC konsolu açıldı',
            'power_start' => 'Sunucu başlatıldı',
            'power_stop' => 'Sunucu durduruldu',
            'power_reboot' => 'Sunucu yeniden başlatıldı',
            'power_shutdown' => 'Sunucu güvenli kapatıldı',
            'reinstall' => 'İşletim sistemi yeniden kuruldu',
            'api.get' => 'Sunucu bilgileri sorgulandı',
            'api.post' => 'Sunucu işlem isteği gönderildi',
            'api.put' => 'Sunucu ayarları güncellendi',
            'api.patch' => 'Sunucu ayarları güncellendi',
            'api.delete' => 'Silme isteği gönderildi',
            'provisioning.prepared' => 'Kurulum bilgileri hazırlandı',
            'provisioning.submitted' => 'Kurulum isteği gönderildi',
            'provisioning.identified' => 'Sunucu hizmetle eşleştirildi',
            'provisioning.accepted_waiting_uuid' => 'Kurulum isteği kabul edildi',
            'provisioning.ready' => 'Sunucu kullanıma hazır',
            'provisioning.active' => 'Hizmet etkinleştirildi',
            'provisioning.scheduler_failed' => 'Kurulum takibi başlatılamadı',
            'provisioning.scheduler_unavailable' => 'Kurulum takip hizmetine ulaşılamadı',
            'connection.verified' => 'Sunucu bağlantısı doğrulandı',
            'connection.failed' => 'Sunucu bağlantısı kurulamadı',
            'client.action_failed' => 'Sunucu işlemi tamamlanamadı',
            'service.cancelled' => 'Hizmet iptal edildi',
            'machine.start'       => 'Sunucu Başlatıldı',
            'machine.started'     => 'Sunucu Başlatıldı',
            'server.start'        => 'Sunucu Başlatıldı',
            'server.started'      => 'Sunucu Başlatıldı',
            'machine.stop'        => 'Sunucu Durduruldu (Zorla)',
            'machine.stopped'     => 'Sunucu Durduruldu (Zorla)',
            'server.stop'         => 'Sunucu Durduruldu (Zorla)',
            'server.stopped'      => 'Sunucu Durduruldu (Zorla)',
            'machine.reboot'      => 'Sunucu Yeniden Başlatıldı',
            'machine.rebooted'    => 'Sunucu Yeniden Başlatıldı',
            'server.reboot'       => 'Sunucu Yeniden Başlatıldı',
            'server.rebooted'     => 'Sunucu Yeniden Başlatıldı',
            'machine.shutdown'    => 'Sunucu Güvenli Kapatıldı',
            'machine.shutdowned'  => 'Sunucu Güvenli Kapatıldı',
            'server.shutdown'     => 'Sunucu Güvenli Kapatıldı',
            'machine.create'      => 'Sunucu Kuruldu',
            'machine.created'     => 'Sunucu Kuruldu',
            'machine created'     => 'Sunucu Kuruldu',
            'machine.destroy'     => 'Sunucu Silindi',
            'machine.destroyed'   => 'Sunucu Silindi',
            'machine.delete'      => 'Sunucu Silindi',
            'machine.deleted'     => 'Sunucu Silindi',
            'machine deleted'     => 'Sunucu Silindi',
            'machine.reinstall'   => 'İşletim Sistemi Yeniden Kuruldu',
            'machine.reinstalled' => 'İşletim Sistemi Yeniden Kuruldu',
            'machine reinstalled' => 'İşletim Sistemi Yeniden Kuruldu',
            'snapshot.create'     => 'Snapshot Alındı',
            'snapshot.created'    => 'Snapshot Alındı',
            'snapshot.rollback'   => 'Snapshot Geri Yüklendi',
            'snapshot.deleted'    => 'Snapshot Silindi',
            'backup.create'       => 'Yedek Alındı',
            'backup.created'      => 'Yedek Alındı',
            'backup.restore'      => 'Yedek Geri Yüklendi',
            'backup.restored'     => 'Yedek Geri Yüklendi',
            'backup.delete'       => 'Yedek Silindi',
            'backup.deleted'      => 'Yedek Silindi',
            'password.change'     => 'Root Parolası Değiştirildi',
            'password.changed'    => 'Root Parolası Değiştirildi',
            'rdns.update'         => 'Reverse DNS Güncellendi',
            'rdns.updated'        => 'Reverse DNS Güncellendi',
            'module.tested'       => 'Modül Bağlantısı Test Edildi',
            'branding.updated'    => 'Marka Ayarları Güncellendi',
            'connection.added'    => 'Sunucu Kümeye Eklendi',
            'api_key.created'     => 'API Anahtarı Oluşturuldu',
            'api_key.revoked'     => 'API Anahtarı İptal Edildi',
        ];

        if (isset($map[$actionLower])) {
            return $map[$actionLower];
        }

        if (preg_match('/[çğıöşüÇĞİÖŞÜ]/u', $action) && !preg_match('/[{}<>]/', $action)) return mb_substr(trim($action), 0, 150);
        return 'Sunucu işlemi';
    }

    /**
     * Bayt değerini insan tarafından okunabilir birime dönüştürür.
     *
     * @param  float|int $bytes
     * @param  int $precision
     * @return string
     */
    public static function formatBytes($bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $bytes = max((float)$bytes, 0);
        $pow   = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow   = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    /**
     * Zaman damgasını biçimlendirir.
     *
     * @param  mixed $dt
     * @param  string $format
     * @return string
     */
    public static function formatDateTime($dt, string $format = 'd.m.Y H:i'): string
    {
        if (empty($dt)) {
            return '-';
        }

        try {
            if (is_numeric($dt)) {
                $ts = (int)$dt;
            } else {
                $ts = strtotime((string)$dt);
            }
            if (!$ts || $ts <= 0) {
                return (string)$dt;
            }
            return date($format, $ts);
        } catch (\Throwable $e) {
            return (string)$dt;
        }
    }

    /**
     * Tarih ve saat formatlayıcı (Örnek: 15.09.2026 - 21:57 veya 15.09.2026)
     *
     * @param  mixed $dt
     * @param  bool  $forceTime
     * @return string
     */
    public static function formatDisplayDate($dt, bool $forceTime = false): string
    {
        if (empty($dt)) {
            return '-';
        }

        $str = (string)$dt;
        if (stripos($str, '1881') !== false || strpos($str, '0000-00-00') !== false) {
            return 'Ömür Boyu';
        }

        try {
            $ts = is_numeric($dt) ? (int)$dt : strtotime($str);
            if (!$ts || $ts <= 0 || $ts < strtotime('2000-01-01')) {
                return 'Ömür Boyu';
            }

            $hasTime = (strpos($str, ':') !== false) || $forceTime;
            if ($hasTime) {
                return date('d.m.Y - H:i', $ts);
            }
            return date('d.m.Y', $ts);
        } catch (\Throwable $e) {
            return (string)$dt;
        }
    }

    /**
     * Fiyatı gereksiz sıfırları temizleyerek formatlar (Örnek: 100.0000 -> 100, 100.50 -> 100,50)
     *
     * @param  mixed $val
     * @return string
     */
    public static function formatPrice($val): string
    {
        if ($val === null || $val === '') {
            return '0';
        }

        $num = (float)$val;
        if ($num <= 0) {
            return '0';
        }

        if (floor($num) == $num) {
            return number_format($num, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($num, 2, ',', '.'), '0'), ',');
    }

    /**
     * WISECP güvenilir proxy çözümleyicisinden veya doğrudan bağlantıdan IP alır.
     *
     * @return string
     */
    public static function clientIp(): string
    {
        // WISECP owns trusted proxy configuration; do not trust raw forwarded headers.
        if (is_callable(['\\UserManager', 'GetIP'])) {
            try {
                $resolved = \UserManager::GetIP();
                if (is_string($resolved) && filter_var($resolved, FILTER_VALIDATE_IP)) return $resolved;
            } catch (\Throwable $e) {}
        }
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
    }

    /**
     * API yanıt zarfından normalize edilmiş makine-okunabilir hata kodunu çıkarır.
     */
    public static function extractErrorCode(array $response): string
    {
        $candidates = [
            $response['error_code'] ?? null,
            is_array($response['data'] ?? null) ? ($response['data']['error']['code'] ?? null) : null,
            is_array($response['data'] ?? null) ? ($response['data']['code'] ?? null) : null,
            is_string($response['error'] ?? null) ? $response['error'] : null,
        ];
        foreach ($candidates as $cand) {
            if (!is_string($cand)) continue;
            $clean = strtolower(trim($cand));
            if ($clean !== '' && preg_match('/^[a-z0-9_.-]{2,80}$/', $clean)) {
                return $clean;
            }
        }
        return '';
    }

    /**
     * Uygulama şablonunun kurulum/hazırlık durumunu denetler (Panel 1.6.x).
     */
    public static function isApplicationReady(array $machine): bool
    {
        foreach (['app_ready', 'appReady', 'application_ready', 'applicationReady'] as $key) {
            if (array_key_exists($key, $machine) && $machine[$key] !== null) {
                return self::normalizeBoolField($machine[$key]);
            }
        }
        $nested = is_array($machine['application'] ?? null) ? $machine['application'] : (is_array($machine['app'] ?? null) ? $machine['app'] : null);
        if ($nested !== null) {
            foreach (['ready', 'is_ready', 'isReady'] as $key) {
                if (array_key_exists($key, $nested) && $nested[$key] !== null) {
                    return self::normalizeBoolField($nested[$key]);
                }
            }
            $nestedStatus = strtolower(trim((string)($nested['status'] ?? $nested['state'] ?? '')));
            if (in_array($nestedStatus, ['pending', 'queued', 'installing', 'configuring', 'running_setup', 'provisioning', 'starting', 'failed', 'error'], true)) {
                return false;
            }
        }
        foreach (['application_status', 'applicationStatus', 'app_status', 'appStatus'] as $statusKey) {
            if (!empty($machine[$statusKey]) && is_string($machine[$statusKey])) {
                $st = strtolower(trim($machine[$statusKey]));
                if (in_array($st, ['pending', 'queued', 'installing', 'configuring', 'running_setup', 'provisioning', 'starting', 'failed', 'error'], true)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Makinenin gerçek erişim yöntemini (SSH / RDP) ve portunu çözer (Panel 1.6.21+).
     * Eski panellerde Linux için SSH :22, Windows için RDP :3389 varsayılanına geri döner.
     */
    public static function resolveAccessEndpoint(array $machine, array $context = []): array
    {
        $osName = trim((string)($context['os_name'] ?? $machine['template_name'] ?? $machine['templateName'] ?? $machine['os_name'] ?? $machine['osName'] ?? ''));
        $osFamily = strtolower(trim((string)($machine['os_family'] ?? $machine['osFamily'] ?? $machine['guest_os'] ?? $machine['guestOs'] ?? '')));
        $user = trim((string)($context['user'] ?? $machine['ci_user'] ?? $machine['ciUser'] ?? ''));

        $nestedAccess = is_array($machine['access'] ?? null) ? $machine['access'] : [];
        $nestedConn   = is_array($machine['connection'] ?? null) ? $machine['connection'] : [];
        $nestedNet    = is_array($machine['network'] ?? null) ? $machine['network'] : [];
        $nestedTpl    = is_array($machine['template'] ?? null) ? $machine['template'] : [];

        $rawProtocol = '';
        foreach ([
            $machine['access_protocol'] ?? null,
            $machine['accessProtocol'] ?? null,
            $machine['connection_protocol'] ?? null,
            $machine['connectionProtocol'] ?? null,
            $machine['protocol'] ?? null,
            $nestedAccess['protocol'] ?? null,
            $nestedConn['protocol'] ?? null,
            $nestedNet['protocol'] ?? null,
            $nestedTpl['access_protocol'] ?? null,
        ] as $cand) {
            if (is_string($cand) && trim($cand) !== '') {
                $rawProtocol = strtolower(trim($cand));
                break;
            }
        }

        $isWindows = (
            $rawProtocol === 'rdp'
            || str_contains($osFamily, 'win')
            || stripos($osName, 'windows') !== false
            || strcasecmp($user, 'Administrator') === 0
            || (!empty($machine['rdp_port']) || !empty($machine['rdpPort']))
        );
        if ($rawProtocol === 'ssh') {
            $isWindows = false;
        }

        $protocol = $isWindows ? 'RDP' : 'SSH';
        $defaultPort = $isWindows ? 3389 : 22;

        $portCandidates = $isWindows
            ? [
                $machine['rdp_port'] ?? null,
                $machine['rdpPort'] ?? null,
                $machine['access_port'] ?? null,
                $machine['accessPort'] ?? null,
                $machine['connection_port'] ?? null,
                $machine['connectionPort'] ?? null,
                $nestedAccess['rdp_port'] ?? $nestedAccess['port'] ?? null,
                $nestedConn['port'] ?? null,
                $nestedNet['rdp_port'] ?? null,
                $nestedTpl['rdp_port'] ?? $nestedTpl['access_port'] ?? null,
            ]
            : [
                $machine['ssh_port'] ?? null,
                $machine['sshPort'] ?? null,
                $machine['access_port'] ?? null,
                $machine['accessPort'] ?? null,
                $machine['connection_port'] ?? null,
                $machine['connectionPort'] ?? null,
                $nestedAccess['ssh_port'] ?? $nestedAccess['port'] ?? null,
                $nestedConn['port'] ?? null,
                $nestedNet['ssh_port'] ?? null,
                $nestedTpl['ssh_port'] ?? $nestedTpl['access_port'] ?? null,
            ];

        $port = $defaultPort;
        foreach ($portCandidates as $cand) {
            if ($cand === null || $cand === '' || is_bool($cand)) continue;
            if (is_numeric($cand)) {
                $p = (int)$cand;
                if ($p >= 1 && $p <= 65535 && (string)$p === trim((string)$cand)) {
                    $port = $p;
                    break;
                }
            }
        }

        if ($user === '') {
            $user = $isWindows ? 'Administrator' : 'root';
        }
        $ip = trim((string)($context['ip'] ?? $machine['ip_address'] ?? $machine['ipAddress'] ?? ''));
        $validIp = ($ip !== '' && $ip !== '-' && $ip !== 'Atanmadı' && $ip !== '0.0.0.0');
        $isCustomPort = ($port !== $defaultPort);

        $connectHint = '';
        if ($validIp) {
            if ($isWindows) {
                $connectHint = $isCustomPort ? ($ip . ':' . $port) : $ip;
            } else {
                $connectHint = $isCustomPort
                    ? ('ssh ' . $user . '@' . $ip . ' -p ' . $port)
                    : ('ssh ' . $user . '@' . $ip);
            }
        }

        return [
            'protocol'       => $protocol,
            'port'           => $port,
            'default_port'   => $defaultPort,
            'is_custom_port' => $isCustomPort,
            'is_windows'     => $isWindows,
            'user'           => $user,
            'connect_hint'   => $connectHint,
        ];
    }

    /**
     * Hazır uygulama şablonları için API'den dönen güvenli HTTP/HTTPS erişim adresini ayrıştırır.
     */
    public static function resolveAppAccessInfo(array $machine): ?array
    {
        $nested = is_array($machine['application'] ?? null) ? $machine['application'] : (is_array($machine['app'] ?? null) ? $machine['app'] : []);
        $rawUrl = '';
        foreach ([
            $machine['app_url'] ?? null,
            $machine['appUrl'] ?? null,
            $machine['application_url'] ?? null,
            $machine['applicationUrl'] ?? null,
            $machine['access_url'] ?? null,
            $machine['accessUrl'] ?? null,
            $nested['url'] ?? null,
            $nested['access_url'] ?? null,
        ] as $cand) {
            if (is_string($cand) && trim($cand) !== '') {
                $rawUrl = trim($cand);
                break;
            }
        }
        if ($rawUrl === '' || preg_match('/[\x00-\x20\x7f"\'<>]/', $rawUrl)) {
            return null;
        }
        $parts = parse_url($rawUrl);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        $label = trim((string)($nested['name'] ?? $machine['application_name'] ?? $machine['applicationName'] ?? 'Uygulama Paneli'));
        $port = isset($parts['port']) ? (int)$parts['port'] : (strtolower($parts['scheme']) === 'https' ? 443 : 80);
        return [
            'url'   => $rawUrl,
            'label' => $label !== '' ? substr($label, 0, 80) : 'Uygulama Paneli',
            'port'  => $port,
        ];
    }

    /**
     * Panel /license yanıtından yedekleme eklentisi sahiplik ve süre bilgisini çıkarır (Panel 1.6.23–24+).
     * Eski lisanslara tanınan süresiz (unlimited/lifetime) hakları asla süresi dolmuş olarak işaretlemez.
     */
    public static function extractBackupLicenseSummary(?array $licenseResponse): array
    {
        if (!is_array($licenseResponse) || empty($licenseResponse['success']) || !is_array($licenseResponse['data'] ?? null)) {
            return ['known' => false, 'state' => 'unknown', 'unlimited' => false, 'expires_at' => null];
        }
        $root = $licenseResponse['data'];
        $data = (isset($root['data']) && is_array($root['data'])) ? $root['data'] : $root;
        $addon = null;
        foreach ([
            $data['addons']['backup'] ?? null,
            $data['addons']['backups'] ?? null,
            $data['entitlements']['backup'] ?? null,
            $data['entitlements']['backups'] ?? null,
            $data['features']['backup'] ?? null,
            $data['backup_addon'] ?? null,
            $data['backupAddon'] ?? null,
        ] as $cand) {
            if (is_array($cand)) {
                $addon = $cand;
                break;
            }
        }

        if ($addon === null && (array_key_exists('has_backup_addon', $data) || array_key_exists('backup_enabled', $data) || array_key_exists('backup_addon_status', $data))) {
            $addon = [
                'owned'      => $data['has_backup_addon'] ?? $data['backup_enabled'] ?? null,
                'active'     => $data['backup_addon_active'] ?? $data['backup_enabled'] ?? null,
                'status'     => $data['backup_addon_status'] ?? null,
                'unlimited'  => $data['backup_addon_unlimited'] ?? $data['backup_unlimited'] ?? false,
                'expires_at' => $data['backup_addon_expires_at'] ?? $data['backup_expires_at'] ?? null,
            ];
        }

        if (!is_array($addon)) {
            return ['known' => false, 'state' => 'unknown', 'unlimited' => false, 'expires_at' => null];
        }

        $unlimited = (
            self::normalizeBoolField($addon['unlimited'] ?? false)
            || self::normalizeBoolField($addon['is_unlimited'] ?? false)
            || self::normalizeBoolField($addon['lifetime'] ?? false)
            || self::normalizeBoolField($addon['is_lifetime'] ?? false)
            || self::normalizeBoolField($addon['grandfathered'] ?? false)
        );
        $status = strtolower(trim((string)($addon['status'] ?? $addon['state'] ?? '')));
        $expiresAt = isset($addon['expires_at']) && is_string($addon['expires_at']) && trim($addon['expires_at']) !== ''
            ? trim($addon['expires_at'])
            : (isset($addon['expiresAt']) && is_string($addon['expiresAt']) && trim($addon['expiresAt']) !== '' ? trim($addon['expiresAt']) : null);

        $owned = array_key_exists('owned', $addon) && $addon['owned'] !== null
            ? self::normalizeBoolField($addon['owned'])
            : (array_key_exists('entitled', $addon) && $addon['entitled'] !== null ? self::normalizeBoolField($addon['entitled']) : null);
        $active = array_key_exists('active', $addon) && $addon['active'] !== null
            ? self::normalizeBoolField($addon['active'])
            : (array_key_exists('enabled', $addon) && $addon['enabled'] !== null ? self::normalizeBoolField($addon['enabled']) : null);
        $expiredFlag = array_key_exists('expired', $addon) && $addon['expired'] !== null
            ? self::normalizeBoolField($addon['expired'])
            : (array_key_exists('is_expired', $addon) && $addon['is_expired'] !== null ? self::normalizeBoolField($addon['is_expired']) : false);

        if ($unlimited && $owned !== false && $status !== 'missing' && $status !== 'not_owned') {
            return ['known' => true, 'state' => 'active', 'unlimited' => true, 'expires_at' => null];
        }
        if ($owned === false || in_array($status, ['missing', 'not_owned', 'none', 'unavailable', 'not_purchased'], true)) {
            return ['known' => true, 'state' => 'addon_missing', 'unlimited' => false, 'expires_at' => null];
        }
        if ($expiredFlag || $status === 'expired') {
            return ['known' => true, 'state' => 'addon_expired', 'unlimited' => false, 'expires_at' => $expiresAt];
        }
        if ($expiresAt !== null && !$unlimited) {
            $ts = strtotime($expiresAt);
            if ($ts !== false && $ts < time()) {
                return ['known' => true, 'state' => 'addon_expired', 'unlimited' => false, 'expires_at' => $expiresAt];
            }
        }
        if ($active === true || in_array($status, ['active', 'valid', 'lifetime', 'unlimited'], true) || ($owned === true && $active !== false)) {
            return ['known' => true, 'state' => 'active', 'unlimited' => $unlimited || $expiresAt === null, 'expires_at' => $expiresAt];
        }
        if ($active === false) {
            return ['known' => true, 'state' => 'addon_missing', 'unlimited' => false, 'expires_at' => $expiresAt];
        }
        return ['known' => false, 'state' => 'unknown', 'unlimited' => $unlimited, 'expires_at' => $expiresAt];
    }

    /**
     * Yedekleme API yanıtını 5 kesin duruma ayırır:
     * ok | addon_missing | addon_expired | token_forbidden | storage_unavailable
     */
    public static function classifyBackupAccess(array $response, ?array $licenseResponse = null): array
    {
        if (!empty($response['success'])) {
            return [
                'state'            => 'ok',
                'can_create'       => true,
                'can_manage'       => true,
                'code'             => 'ok',
                'customer_message' => '',
                'admin_message'    => '',
                'purchase_url'     => '',
            ];
        }

        $code = self::extractErrorCode($response);
        $httpCode = (int)($response['httpCode'] ?? 0);
        $rawDetail = strtolower(trim((string)(
            (is_array($response['data'] ?? null) ? ($response['data']['error']['message'] ?? $response['data']['message'] ?? '') : '')
            ?: ($response['error'] ?? '')
        )));

        $lic = self::extractBackupLicenseSummary($licenseResponse);

        $expiredCodes = [
            'backup_addon_expired', 'addon_expired', 'backup_license_expired',
            'entitlement_expired', 'license_expired', 'backup_subscription_expired',
        ];
        $missingCodes = [
            'backup_addon_required', 'addon_required', 'addon_not_owned', 'backup_not_licensed',
            'backup_disabled', 'backup_module_disabled', 'module_disabled', 'feature_disabled',
            'feature_not_licensed', 'license_blocked', 'plan_upgrade_required',
        ];
        $forbiddenCodes = [
            'forbidden', 'permission_denied', 'insufficient_permissions', 'insufficient_scope',
            'scope_required', 'token_scope_missing', 'unauthenticated', 'unauthorized', 'access_denied',
        ];
        $storageCodes = [
            'storage_unavailable', 'target_unavailable', 'backup_target_unavailable',
            'backup_target_not_found', 'storage_not_found', 'connection_failed',
            'proxmox_unreachable', 'upstream_unavailable', 'timeout',
        ];

        $state = 'storage_unavailable';
        if (in_array($code, $expiredCodes, true) || $lic['state'] === 'addon_expired') {
            $state = 'addon_expired';
        } elseif (in_array($code, $missingCodes, true) || $httpCode === 402 || $lic['state'] === 'addon_missing') {
            $state = 'addon_missing';
        } elseif (in_array($code, $forbiddenCodes, true)) {
            $state = 'token_forbidden';
        } elseif (in_array($code, $storageCodes, true)) {
            $state = 'storage_unavailable';
        } elseif (in_array($httpCode, [401, 403], true)) {
            if (str_contains($rawDetail, 'expired') || str_contains($rawDetail, 'süresi dol')) {
                $state = 'addon_expired';
            } elseif (str_contains($rawDetail, 'addon') || str_contains($rawDetail, 'eklenti') || str_contains($rawDetail, 'license') || str_contains($rawDetail, 'lisans')) {
                $state = 'addon_missing';
            } else {
                $state = 'token_forbidden';
            }
        }

        $purchaseUrl = in_array($state, ['addon_missing', 'addon_expired'], true) ? 'https://vmrobot.io' : '';

        switch ($state) {
            case 'addon_missing':
                return [
                    'state'            => 'addon_missing',
                    'can_create'       => false,
                    'can_manage'       => false,
                    'code'             => $code !== '' ? $code : 'backup_addon_required',
                    'customer_message' => 'Yedekleme özelliği bu hizmet için etkin değil. Detaylı bilgi için destek ekibimizle iletişime geçebilirsiniz.',
                    'admin_message'    => 'VMRobot Yedekleme eklentisi bu lisansta tanımlı değil. Eklentiyi vmrobot.io üzerinden satın alıp etkinleştirin.',
                    'purchase_url'     => $purchaseUrl,
                ];
            case 'addon_expired':
                return [
                    'state'            => 'addon_expired',
                    'can_create'       => false,
                    'can_manage'       => false,
                    'code'             => $code !== '' ? $code : 'backup_addon_expired',
                    'customer_message' => 'Yedekleme hizmeti şu anda geçici olarak kullanılamıyor. Lütfen destek ekibimizle iletişime geçin.',
                    'admin_message'    => 'VMRobot Yedekleme eklentisinin lisans süresi dolmuş. Eklentiyi vmrobot.io üzerinden yenileyin.',
                    'purchase_url'     => $purchaseUrl,
                ];
            case 'token_forbidden':
                return [
                    'state'            => 'token_forbidden',
                    'can_create'       => false,
                    'can_manage'       => false,
                    'code'             => $code !== '' ? $code : 'forbidden',
                    'customer_message' => 'Yedekleme işlemleri şu anda yetki nedeniyle kullanılamıyor. Lütfen destek ekibimizle iletişime geçin.',
                    'admin_message'    => 'Bağlı VMRobot API anahtarının yedekleme işlemleri için yetkisi (scope) bulunmuyor.',
                    'purchase_url'     => '',
                ];
            default:
                return [
                    'state'            => 'storage_unavailable',
                    'can_create'       => false,
                    'can_manage'       => false,
                    'code'             => $code !== '' ? $code : 'storage_unavailable',
                    'customer_message' => 'Yedekleme deposuna şu anda ulaşılamıyor. Lütfen kısa süre sonra tekrar deneyin.',
                    'admin_message'    => 'Yedekleme deposu erişilemiyor (' . ($code !== '' ? $code : 'HTTP ' . $httpCode) . ').',
                    'purchase_url'     => '',
                ];
        }
    }

    /**
     * Kurulum POST isteğinin sunucu tarafında VM/iş oluşturmadan KESİN reddedilip reddedilmediğini doğrular.
     * Zaman aşımı (HTTP 0), HTTP 5xx, invalid_json veya bilinmeyen hata kodlarında ASLA null dışında değer dönmez.
     */
    public static function isDeterministicProvisionRejection(array $response): ?string
    {
        if (!empty($response['success'])) {
            return null;
        }
        $httpCode = (int)($response['httpCode'] ?? 0);
        if (!in_array($httpCode, [400, 401, 402, 403, 404, 409, 422], true)) {
            return null;
        }
        $code = self::extractErrorCode($response);
        if ($code === '' || in_array($code, ['invalid_json', 'request_failed', 'connection_failed', 'timeout', 'upstream_timeout'], true)) {
            return null;
        }
        $verifiedPreFlightCodes = [
            'pool_exhausted',
            'ip_pool_exhausted',
            'no_available_ip',
            'validation_failed',
            'invalid_parameters',
            'unauthenticated',
            'unauthorized',
            'forbidden',
            'permission_denied',
            'insufficient_permissions',
            'insufficient_scope',
            'license_blocked',
            'license_expired',
            'module_disabled',
            'connection_not_found',
            'template_not_found',
            'template_inactive',
            'template_not_ready',
            'template_unavailable',
            'template_incompatible',
            'node_not_found',
            'node_in_maintenance',
            'node_unavailable',
            'no_eligible_node',
            'storage_not_found',
            'storage_unavailable',
            'storage_full',
            'storage_capacity_exceeded',
            'insufficient_storage',
            'pool_not_found',
            'pool_disabled',
            'resource_pool_not_found',
            'plan_not_found',
            'plan_disabled',
            'plan_inactive',
            'insufficient_resources',
            'host_quota_exceeded',
            'node_quota_exceeded',
            'quota_exceeded',
            'resource_limit_exceeded',
            'minimum_resources_not_met',
            'duplicate_name',
            'name_already_exists',
        ];
        return in_array($code, $verifiedPreFlightCodes, true) ? $code : null;
    }
}
