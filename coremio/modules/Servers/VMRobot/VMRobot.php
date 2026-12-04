<?php

namespace WISECP\Modules\Servers;

use Exception;
use Filter;
use Language;
use ServerModule;
use Utility;
use Validation;
use WISECP\Modules\Servers\VMRobot\ApiClient;
use WISECP\Modules\Servers\VMRobot\Helpers;

// Native customer dispatch creates a fresh instance for every action.
// Helpers must be available before an action initializes the API client.
require_once __DIR__ . '/src/Helpers.php';

/**
 * VMRobot 1.1.0 Server Module for WISECP v5
 *
 * Full-featured provisioning and server automation integration (Panel 1.6.25-beta compatible).
 * Supports Proxmox VE / KVM virtual machines, Cloud-Init, multi-target backups,
 * snapshots, OS rebuilds, service-scoped events and verified VM lifecycle management.
 */
class VMRobot extends ServerModule
{
    private ?ApiClient $api = null;
    private ?array $cachedDashboardData = null;
    private ?array $actionData = null;
    private bool $dispatchChecked = false;
    private string $rdnsUnavailableReason = '';

    /** @var bool Set to true when rendering in client area */
    public bool $client_area = false;

    /**
     * Allowlist of methods callable by clients from the dashboard via AJAX.
     * Guarded by CSRF token and active service check.
     */
    public array $client_callable_methods = [
        'get_status',
        'poll_status',
        'power_action',
        'change_password',
        'reset_password',
        'reinstall_os',
        'create_backup',
        'restore_backup',
        'delete_backup',
        'create_snapshot',
        'restore_snapshot',
        'delete_snapshot',
        'mount_iso',
        'unmount_iso',
        'update_rdns',
        'get_vnc_console',
        'get_metrics',
        'get_activity_logs',
        'get_templates',
        'get_backups',
    ];

    /**
     * Read-only methods callable without mutation CSRF token.
     */
    public array $client_readonly_methods = [
        'get_status',
        'poll_status',
        'get_metrics',
        'get_activity_logs',
        'get_templates',
        'get_backups',
    ];

    // -------------------------------------------------------------------------
    // Initialization & API Client Factory
    // -------------------------------------------------------------------------

    protected function define_server_info(array $server = []): void
    {
        // A server group may rebind the instance. Never retain a previous credential/client.
        $this->api = null;
        $this->cachedDashboardData = null;
    }

    public function api(): ApiClient
    {
        $this->guardBrowserDispatch();
        if ($this->api === null) $this->initApi();
        return $this->api;
    }

    private function initApi(): void
    {
        include_once __DIR__ . '/src/ApiClient.php';
        include_once __DIR__ . '/src/Helpers.php';
        include_once __DIR__ . '/src/EventLogger.php';
        $server = $this->server ?? [];
        $key = trim((string)($server['access_hash'] ?? ''));
        if ($key === '') $key = (string)($server['password'] ?? '');
        $base = trim((string)($server['fields']['api_url'] ?? ''));
        if ($base === '') $base = (string)($server['hostname'] ?? $server['ip'] ?? '');
        if ($base === '') throw new Exception('VMRobot API adresi yapılandırılmamış.');
        $this->api = new ApiClient($key, $base, false);
        $this->api->setEventCallback(function (array $event): void {
            // Polling success is intentionally quiet; mutations and failures are auditable.
            if (($event['method'] ?? 'GET') !== 'GET' || empty($event['success'])) {
                $this->recordEvent('api.' . strtolower((string)($event['method'] ?? 'request')),
                    !empty($event['success']), $event);
            }
        });
    }

    // -------------------------------------------------------------------------
    // Server & Connection Test
    // -------------------------------------------------------------------------

    public function test_connect(): array|bool
    {
        $api = $this->api();
        if ($api->getApiKey() === '') throw new Exception('Sunucu Access Hash alanına VMRobot panel API tokenı girilmelidir.');
        $me = $api->getMe();
        if (empty($me['success'])) {
            $code = (int)($me['httpCode'] ?? 0);
            $this->recordEvent('connection.failed', false, ['http_code' => $code]);
            if ($code === 401 || $code === 403) throw new Exception('VMRobot panel API anahtarı geçersiz veya erişim izni yok (HTTP ' . $code . ').');
            if ($code === 404) throw new Exception('Bu adres VMRobot panel Bearer API sağlamıyor. Bölgesel API yerine hosting firmanızın VMRobot panel adresini kullanın.');
            throw new Exception('VMRobot paneliyle güvenli bağlantı kurulamadı (HTTP ' . $code . ').');
        }
        $connections = $api->getConnections(false);
        if (empty($connections['success'])) throw new Exception('API anahtarı doğrulandı ancak Proxmox bağlantılarını okuma yetkisi yok.');
        if (!Helpers::extractList($connections['data'] ?? [])) throw new Exception('Panelde kullanılabilir Proxmox bağlantısı bulunmuyor.');
        $this->recordEvent('connection.verified', true);
        return true;
    }

    // -------------------------------------------------------------------------
    // Product Configuration (Admin -> Products -> Server Details -> Module)
    // -------------------------------------------------------------------------

    public function product_configuration(array $data = []): array
    {
        $fields = [];

        $api = $this->api();

        // 1. Proxmox Connection / Cluster
        $connOptions = ['' => '-- Otomatik / İlk Uygun Küme --'];
        $firstConnId = '';
        try {
            $connRes = $api->getConnections();
            if ($connRes['success'] && !empty($connRes['data'])) {
                $conns = Helpers::extractList($connRes['data']);
                foreach ($conns as $c) {
                    $cId   = (string)($c['id'] ?? '');
                    $cName = (string)($c['name'] ?? 'Proxmox Cluster');
                    if (!empty($cId)) {
                        $connOptions[$cId] = $cName;
                        if (empty($firstConnId)) {
                            $firstConnId = $cId;
                        }
                    }
                }
            }
        } catch (\Throwable $t) {}

        $selectedConn = (string)($data['connection_id'] ?? $firstConnId);

        // 2. OS Templates (Fetched per connection)
        $templateOptions = ['' => '-- Otomatik / Siparişte Seçilen OS --'];
        $targetConn = !empty($selectedConn) ? $selectedConn : $firstConnId;
        if (!empty($targetConn)) {
            try {
                $tplRes = $api->getTemplates($targetConn);
                if ($tplRes['success'] && !empty($tplRes['data'])) {
                    $templates = Helpers::extractList($tplRes['data']);
                    foreach ($templates as $tpl) {
                        $tId   = (string)($tpl['id'] ?? '');
                        $tName = (string)($tpl['name'] ?? $tpl['title'] ?? $tId);
                        $vmid  = !empty($tpl['vmid']) ? ' [VMID: ' . $tpl['vmid'] . ']' : '';
                        if (!empty($tId)) {
                            $templateOptions[$tId] = $tName . $vmid;
                        }
                    }
                }
            } catch (\Throwable $t) {}
        }

        // 3. Resource Pools
        $poolOptions = ['' => '-- Otomatik / Havuzsuz (Özel Kaynaklar) --'];
        try {
            $poolRes = $api->getPools();
            if ($poolRes['success'] && !empty($poolRes['data'])) {
                $pools = Helpers::extractList($poolRes['data']);
                foreach ($pools as $p) {
                    $pId   = (string)($p['id'] ?? '');
                    $pName = (string)($p['name'] ?? $pId);
                    if (!empty($pId)) {
                        $poolOptions[$pId] = $pName;
                    }
                }
            }
        } catch (\Throwable $t) {}

        // 4. Proxmox Nodes (Havuzsuz kurulumlarda hedef node seçimi için)
        $nodeOptions = ['' => '-- Otomatik / Şablonun Node\'u --'];
        if (!empty($targetConn)) {
            try {
                $nodeRes = $api->get('/connections/' . rawurlencode($targetConn) . '/nodes');
                if ($nodeRes['success'] && !empty($nodeRes['data'])) {
                    $nodes = Helpers::extractList($nodeRes['data']);
                    foreach ($nodes as $n) {
                        $nName = is_string($n) ? $n : (string)($n['node'] ?? $n['name'] ?? '');
                        if (!empty($nName)) {
                            $nodeOptions[$nName] = $nName;
                        }
                    }
                }
            } catch (\Throwable $t) {}
        }

        // 5. Ready Plans (Panel 1.6.25+ — eski panellerde 404 sessizce yoksayılır)
        $planOptions = ['' => '-- Hazır Plan Kullanma (Özel CPU/RAM/Disk) --'];
        try {
            $planRes = $api->getPlans();
            if (!empty($planRes['success']) && !empty($planRes['data'])) {
                $plans = Helpers::extractList($planRes['data']);
                foreach ($plans as $pl) {
                    if (!is_array($pl)) continue;
                    $plId = (string)($pl['id'] ?? '');
                    if (!$this->validUuid($plId)) continue;
                    $plName = trim((string)($pl['name'] ?? 'Plan'));
                    $specParts = [];
                    if (!empty($pl['cores'])) $specParts[] = (int)$pl['cores'] . ' vCPU';
                    if (!empty($pl['memory_mb'])) $specParts[] = (int)$pl['memory_mb'] . ' MB';
                    if (!empty($pl['disk_gb'])) $specParts[] = (int)$pl['disk_gb'] . ' GB';
                    $planOptions[strtolower($plId)] = $plName . ($specParts ? ' (' . implode(' / ', $specParts) . ')' : '');
                }
            }
        } catch (\Throwable $t) {}

        $fields['connection_id'] = [
            'name'        => $this->lang['product-connection'] ?? 'Bağlantı / Sunucu Kümesi',
            'description' => $this->lang['product-connection-desc'] ?? 'Sanal makinelerin açılacağı VMRobot bağlantı kümesi.',
            'type'        => 'dropdown',
            'options'     => $connOptions,
            'value'       => $data['connection_id'] ?? $firstConnId,
        ];

        $fields['template'] = [
            'name'        => $this->lang['product-os-template'] ?? 'Varsayılan İşletim Sistemi',
            'description' => $this->lang['product-os-template-desc'] ?? 'Opsiyoneldir. Önce siparişte seçilen işletim sistemi kullanılır. İkisi de boşsa kümenin varsayılanı veya ilk uygun işletim sistemi otomatik seçilir.',
            'type'        => 'dropdown',
            'options'     => $templateOptions,
            'value'       => $data['template'] ?? '',
        ];

        $fields['resource_pool_id'] = [
            'name'        => $this->lang['product-pool'] ?? 'Kaynak Havuzu',
            'description' => $this->lang['product-pool-desc'] ?? 'Sanal sunucunun dahil edileceği Proxmox kaynak havuzu. Havuz seçilmezse aşağıdaki özel kaynak limitleri (vCPU, RAM, Disk) kullanılır.',
            'type'        => 'dropdown',
            'options'     => $poolOptions,
            'value'       => $data['resource_pool_id'] ?? '',
        ];

        $fields['node'] = [
            'name'        => 'Hedef Proxmox Node (Opsiyonel)',
            'description' => 'Kaynak havuzsuz kurulumlarda sunucunun açılacağı fiziksel Proxmox sunucusu. Boş bırakılırsa şablonun bulunduğu node otomatik kullanılır.',
            'type'        => 'dropdown',
            'options'     => $nodeOptions,
            'value'       => $data['node'] ?? '',
        ];

        // Özel Kaynaklar (Kaynak havuzu olmadan veya özel konfigürasyonla sunucu kurulumu için)
        $fields['cores'] = [
            'name'        => 'vCPU Çekirdek Sayısı (Cores)',
            'description' => 'Kaynak havuzsuz özel kurulumlarda sanal sunucuya atanacak işlemci çekirdek sayısı (Örn: 2).',
            'type'        => 'text',
            'value'       => $data['cores'] ?? '2',
        ];

        $fields['memory_mb'] = [
            'name'        => 'RAM / Bellek MB (Memory)',
            'description' => 'Sanal sunucu bellek kotası MB cinsinden (Örn: 2048, 4096, 8192).',
            'type'        => 'text',
            'value'       => $data['memory_mb'] ?? '2048',
        ];

        $fields['disk_gb'] = [
            'name'        => 'Disk Alanı GB (Storage)',
            'description' => 'Sanal sunucu disk kapasitesi GB cinsinden (Örn: 25, 50, 100).',
            'type'        => 'text',
            'value'       => $data['disk_gb'] ?? '25',
        ];

        $fields['backup_target_id'] = [
            'name' => 'Hizmet Yedekleme Hedefi UUID', 'type' => 'text',
            'description' => 'Bu üründen alınan hizmetlerin kullanabileceği VMRobot yedekleme hedefi. Boşsa müşteri yedek oluşturamaz.',
            'value' => $data['backup_target_id'] ?? '',
        ];

        $fields['plan_id'] = [
            'name'        => $this->lang['product-plan'] ?? 'Hazır Plan (Opsiyonel)',
            'description' => $this->lang['product-plan-desc'] ?? 'Panel 1.6.25+ hazır plan eşleştirmesi (sunucu tarafı ürün politikası; müşteri tarafından değiştirilemez).',
            'type'        => count($planOptions) > 1 ? 'dropdown' : 'text',
            'options'     => $planOptions,
            'value'       => $data['plan_id'] ?? '',
        ];

        return $fields;
    }

    public function save_product_configuration(array &$values): void
    {
        foreach (['cores' => [1, 64, 'cores'], 'memory_mb' => [512, 262144, 'memory'],
            'disk_gb' => [4, 2048, 'disk']] as $key => $rule) {
            if (!array_key_exists($key, $values)) continue;
            $number = $this->parseResourceAmount($values[$key], $rule[2]);
            if ($number < $rule[0] || $number > $rule[1]) throw new Exception('Geçersiz kaynak değeri: ' . $key);
            $values[$key] = $number;
        }
        if (!empty($values['backup_target_id']) && !$this->validUuid((string)$values['backup_target_id'])) {
            throw new Exception('Yedekleme hedefi geçerli bir UUID olmalıdır.');
        }
        if (!empty($values['plan_id']) && !$this->validUuid((string)$values['plan_id'])) {
            throw new Exception('Hazır plan geçerli bir UUID olmalıdır.');
        }
    }

    /**
     * WISECP Configurable Options / Gereksinim Listesi
     * Müşteri sipariş aşamasında seçilebilecek veya paket yükseltmelerinde kullanılabilecek alanlar.
     */
    public function configurable_options(): array
    {
        // Resource entitlement comes from the saved product and paid addon totals, not free text.
        return ['template' => ['name' => 'İşletim Sistemi', 'type' => 'text',
            'description' => 'Yalnız seçili bağlantıya ait işletim sistemi şablonu UUID değeri.']];
    }

    /** Read-only checkout catalogue, scoped to the product's configured cluster. */
    public function checkoutCatalog(array $creation): array
    {
        $connection=(string)($creation['connection_id']??'');
        if (!$this->validUuid($connection)) {
            try {
                $connections = $this->api()->getConnections(false);
                if (!empty($connections['success'])) {
                    foreach (Helpers::extractList($connections['data'] ?? []) as $row) {
                        if (is_array($row) && $this->validUuid((string)($row['id'] ?? ''))) {
                            $connection = (string)$row['id'];
                            break;
                        }
                    }
                }
            } catch (\Throwable $t) {}
        }
        if (!$this->validUuid($connection)) throw new Exception('Geçerli ürün bağlantısı seçilmelidir.');
        require_once __DIR__.'/src/checkout/Catalog.php';
        return \VMRobotCheckout\Catalog::rows($this->api()->getTemplates($connection,false),$connection);
    }

    /**
     * Güvenli parola çözümleyici.
     * Servis şifresi, config şifresi, sipariş gereksinimleri ve seçeneklerden şifreyi çözer.
     */
    public function resolvePassword(): string
    {
        foreach ([$this->options['config']['password'] ?? '', $this->options['vmrobot_provisioning']['password'] ?? ''] as $encrypted) {
            if ($encrypted === '') continue;
            $plain = $this->decode_str((string)$encrypted);
            if (!is_string($plain) || $plain === '') throw new Exception('Hizmet parolası çözülemedi; şifreli değer kullanıcıya gösterilmez.');
            return $plain;
        }
        foreach (['password','root_password'] as $key) {
            $plain = $this->requirement_params[$key] ?? '';
            if (is_string($plain) && $plain !== '') return $plain;
        }
        return '';
    }

    /**
     * Çok katmanlı kaynak limiti çözümleyici (Özel kaynaklar, configurable options, requirements, creation_info)
     * Türkçe / İngilizce anahtar kelimeleri, sayısal option ID'lerini ve dropdown metinlerini otomatik çözer.
     */
    public function resolve_resource_limit(string $type, int $default, int $min, int $max): int
    {
        $keys = match ($type) {
            'cores' => ['cores', 'cpu_limit'], 'memory' => ['memory_mb', 'memory_limit'],
            'disk' => ['disk_gb', 'disk_limit'], default => [$type],
        };
        $creation = $this->options['creation_info'] ?? [];
        $amount = null;
        foreach ($keys as $key) {
            if (isset($creation[$key]) && $creation[$key] !== '') {
                $amount = $this->parseResourceAmount($creation[$key], $type);
                break;
            }
        }
        if ($amount === null) $amount = $default;
        // WISECP resolves addon_params from active purchased addons, including their quantities.
        foreach ($keys as $key) {
            if (isset($this->addon_params[$key]) && $this->addon_params[$key] !== '') {
                $amount += $this->parseResourceAmount($this->addon_params[$key], $type);
                break;
            }
        }
        if ($amount === 0 && $default === 0) return 0;
        if ($amount < $min || $amount > $max) throw new Exception('Paket kaynak miktarı sınır dışında: ' . $type);
        return $amount;
    }

    /**
     * WISECP ServerModule::get_limit() uyumlu metod
     */
    public function get_limit(string $key): mixed
    {
        return match ($key) {
            'cpu_limit', 'cores' => $this->resolve_resource_limit('cores', 2, 1, 64),
            'memory_limit', 'memory_mb' => $this->resolve_resource_limit('memory', 2048, 512, 262144),
            'disk_limit', 'disk_gb' => $this->resolve_resource_limit('disk', 25, 4, 2048),
            default => parent::get_limit($key),
        };
    }

    // -------------------------------------------------------------------------
    // Provisioning Lifecycle (create, suspend, unsuspend, cancel, change_password, upgrade)
    // -------------------------------------------------------------------------

    public function create(): array|bool
    {
        $serviceId = (int)($this->service['id'] ?? 0);
        if ($serviceId <= 0) throw new Exception('Kurulum için kayıtlı WISECP hizmeti gereklidir.');
        $lock = $this->serviceLock($serviceId);
        try {
            return $this->performCreate($serviceId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function performCreate(int $serviceId): array
    {
        $api = $this->api();
        $existingId = (string)($this->options['config']['machine_id'] ?? '');
        if ($existingId !== '') {
            if (!$this->validUuid($existingId)) throw new Exception('Kayıtlı VM kimliği geçersiz; otomatik yeniden kurulum durduruldu.');
            $res = $api->getMachine($existingId);
            if (empty($res['success'])) throw new Exception('Kayıtlı VM doğrulanamadı; tekrar oluşturma engellendi.');
            $machine = $res['data']['data'] ?? $res['data'];
            return ['config' => $this->options['config'],
                'status' => 'active',
                'ip' => (string)($machine['ip'] ?? $machine['ipv4'] ?? $machine['ip_address'] ?? '')];
        }
        $intent = $this->options['vmrobot_provisioning'] ?? [];
        if (!$intent) {
            $creation = $this->options['creation_info'] ?? [];
            $connection = (string)($creation['connection_id'] ?? '');
            if ($connection === '') {
                $connections = $api->getConnections(false);
                if (empty($connections['success'])) throw new Exception('VMRobot bağlantı listesi alınamadı.');
                foreach (Helpers::extractList($connections['data'] ?? []) as $row) {
                    if (is_array($row) && $this->validUuid((string)($row['id'] ?? ''))) {
                        $connection = (string)$row['id']; break;
                    }
                }
            }
            if (!$this->validUuid($connection)) throw new Exception('Ürün için geçerli VMRobot bağlantısı bulunamadı.');
            $selected = $this->resolveInitialTemplate($api, $connection, $creation);
            $template = (string)$selected['id'];
            $windows = strtolower((string)($selected['os_family'] ?? $selected['osFamily'] ?? '')) === 'windows'
                || Helpers::detectOsInfo((string)($selected['name'] ?? $selected['title'] ?? ''), $this->url ?? '')['family'] === 'windows';
            $alphabet='abcdefghijklmnopqrstuvwxyz234567';$nameToken='';
            foreach (str_split(random_bytes(13)) as $byte) $nameToken.=$alphabet[ord($byte)&31];
            $suffix = $windows ? '-'.$nameToken : '-s'.$serviceId.'-'.$nameToken;
            $length = ($windows ? 15 : 63) - strlen($suffix);
            if ($length < 1) throw new Exception('Hizmet kimliği işletim sistemi hostname sınırını aşıyor.');
            $reference = bin2hex(random_bytes(16));

            $userHostname = trim((string)(
                $this->requirement_params['hostname']
                ?? $this->requirement_params['serverhostname']
                ?? $this->requirement_params['domain']
                ?? $this->options['hostname']
                ?? ''
            ));
            $hostname = '';
            if ($userHostname !== '') {
                $cleanHost = strtolower((string)preg_replace('/[^a-zA-Z0-9\-]/', '-', $userHostname));
                $cleanHost = trim($cleanHost, '.-');
                if ($cleanHost !== '') {
                    $hostname = rtrim(substr($cleanHost, 0, $length),'-') . $suffix;
                }
            }
            if ($hostname === '') {
                $hostname = substr('v' . $reference, 0, min($length, 25)) . $suffix;
            }

            $password = $this->resolvePassword();
            if (strlen($password) < 12 || strlen($password) > 64
                || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password)
                || !preg_match('/[0-9]/', $password) || !preg_match('/[!@#$%^&*_+=\-]/', $password)) {
                $password = Helpers::generateSecurePassword(16);
            }
            $intent = ['reference' => $reference, 'name_token' => $nameToken, 'service_id' => $serviceId,
                'hostname' => $hostname, 'connection_id' => $connection, 'template_id' => $template,
                'password' => $this->encode_str($password), 'user' => $windows ? 'Administrator' : 'root',
                'is_windows' => $windows ? 1 : 0, 'state' => 'prepared',
                'cores' => $this->resolve_resource_limit('cores', 2, 1, 64),
                'memory_mb' => $this->resolve_resource_limit('memory', 2048, 512, 262144),
                'disk_gb' => $this->resolve_resource_limit('disk', 25, 4, 2048)];
            $pool = (string)($creation['resource_pool_id'] ?? '');
            if ($pool !== '') {
                if (!$this->validUuid($pool)) throw new Exception('Kaynak havuzu UUID değeri geçersiz.');
                $intent['resource_pool_id'] = strtolower($pool);
            } elseif (!empty($creation['node'])) $intent['node'] = (string)$creation['node'];
            $planId = trim((string)($creation['plan_id'] ?? ''));
            if ($planId !== '') {
                if (!$this->validUuid($planId)) throw new Exception('Hazır plan UUID değeri geçersiz.');
                $intent['plan_id'] = strtolower($planId);
            }
            $this->options['vmrobot_provisioning'] = $intent;
            $this->persistOptions();
            $this->recordEvent('provisioning.prepared', true);
        }
        if ((int)($intent['service_id'] ?? 0) !== $serviceId || empty($intent['hostname'])) {
            throw new Exception('Kurulum kaydı hizmet kimliğiyle eşleşmiyor.');
        }
        if (!in_array($intent['state']??'',['prepared','rejected'],true)) {
            if (empty($intent['name_token']) || !preg_match('/^[a-z2-7]{13}$/D',(string)$intent['name_token']) || !str_ends_with($intent['hostname'],(string)$intent['name_token'])) throw new Exception('Eski kurulum kaydının makine sahipliği yönetici tarafından doğrulanmalıdır; yeni kurulum gönderilmedi.');
            $found = Helpers::findExistingMachine($api, $serviceId, $intent['hostname'], '', null, 2, 1, $intent['connection_id'], $intent['resource_pool_id'] ?? null);
            if ($found !== null) {
                return $this->adoptProvisionedMachine($found, $intent);
            }
            $this->scheduleProvisioningCheck($serviceId);
            throw new Exception('Gönderilen kurulum isteği henüz doğrulanamadı; yeni istek gönderilmedi. Kayıt ve parola korunmuştur.');
        }
        if (($intent['state'] ?? '') === 'rejected' && in_array($intent['error_code'] ?? '', ['duplicate_name', 'name_already_exists'], true)) {
            $alphabet='abcdefghijklmnopqrstuvwxyz234567';$nameToken='';
            foreach (str_split(random_bytes(13)) as $byte) $nameToken.=$alphabet[ord($byte)&31];
            $windows = !empty($intent['is_windows']);
            $suffix = $windows ? '-'.$nameToken : '-s'.$serviceId.'-'.$nameToken;
            $length = ($windows ? 15 : 63) - strlen($suffix);
            $base = preg_replace('/-(?:s\d+-)?[a-z2-7]{13}$/', '', (string)$intent['hostname']);
            $base = trim((string)$base, '-') ?: 'vps';
            $intent['name_token'] = $nameToken;
            $intent['hostname'] = rtrim(substr($base, 0, max(1, $length)), '-') . $suffix;
            unset($intent['error_code']);
        }
        $password = $this->decode_str((string)$intent['password']);
        if ($password === '') throw new Exception('Kurulum parolası çözülemedi; API isteği durduruldu.');
        $payload = array_intersect_key($intent, array_flip(['connection_id','template_id','cores','memory_mb','disk_gb','resource_pool_id','node','plan_id']));
        $payload['name'] = $intent['hostname'];
        $payload['ci_password'] = $password;
        $intent['state'] = 'submitted';
        $this->options['vmrobot_provisioning'] = $intent;
        $this->persistOptions();
        $res = $api->createMachine($payload);
        if (empty($res['success'])) {
            // Yalnız sunucu tarafında VM/iş oluşturmadan kesin reddedilen ön kontrol hatalarında
            // düzeltme sonrası yeniden denemeye izin verilir. Zaman aşımı, 5xx veya belirsiz yanıtlarda
            // çift kurulumu önlemek için intent submitted durumunda kilitli kalır.
            $rejectedCode = Helpers::isDeterministicProvisionRejection($res);
            if ($rejectedCode !== null) {
                $intent['state'] = 'rejected';
                $intent['error_code'] = $rejectedCode;
                $this->options['vmrobot_provisioning'] = $intent;
                $this->persistOptions();
            } else {
                $this->scheduleProvisioningCheck($serviceId);
            }
            $errCode = Helpers::extractErrorCode($res);
            $errDetail = $errCode !== ''
                ? Helpers::translateError($errCode, (string)($res['error'] ?? ''))
                : trim((string)($res['error'] ?? $res['message'] ?? ($res['data']['message'] ?? '')));
            $errSuffix = $errDetail !== '' ? ": {$errDetail}" : '';
            throw new Exception("VMRobot kurulum isteği başarısız{$errSuffix} (HTTP " . (int)($res['httpCode'] ?? 0) . ").");
        }
        $body = $res['data']['data'] ?? $res['data'] ?? [];
        $this->options['vmrobot_provisioning']['api_accepted'] = true;
        $this->persistOptions();
        if (!$this->validUuid((string)($body['id'] ?? ''))) {
            $body = Helpers::findExistingMachine($api, $serviceId, $intent['hostname'], '', null, 2, 1, $intent['connection_id'], $intent['resource_pool_id'] ?? null);
        }
        if (!is_array($body) || !$this->validUuid((string)($body['id'] ?? ''))) {
            $this->scheduleProvisioningCheck($serviceId);
            $this->recordEvent('provisioning.accepted_waiting_uuid', true);
            return ['options' => ['vmrobot_provisioning' => $this->options['vmrobot_provisioning']], 'status' => 'active'];
        }
        return $this->adoptProvisionedMachine($body, $intent);
    }

    private function resolveInitialTemplate(ApiClient $api, string $connection, array $creation): array
    {
        $choice = '';
        // Empty customer options do not erase a saved product default.
        foreach ([$this->requirement_params['template_id'] ?? '', $this->requirement_params['template'] ?? '',
            $this->requirement_params['os'] ?? '', $this->requirement_params['operating_system'] ?? '',
            $this->options['template_id'] ?? '', $this->options['template'] ?? '',
            $creation['template_id'] ?? '', $creation['template'] ?? ''] as $value) {
            if (is_array($value)) $value = $value['value'] ?? $value['id'] ?? '';
            if (!is_string($value) && !is_int($value)) throw new Exception('İşletim sistemi seçimi geçersiz.');
            if (trim((string)$value) !== '') { $choice = trim((string)$value); break; }
        }
        $response = $api->getTemplates($connection, false);
        if (empty($response['success'])) throw new Exception('Seçili kümenin işletim sistemi listesi alınamadı.');
        if (!class_exists('\VMRobotCheckout\Catalog')) require_once __DIR__ . '/src/checkout/Catalog.php';
        $available = [];
        foreach (Helpers::extractList($response['data'] ?? []) as $row) {
            if (!is_array($row) || !$this->validUuid((string)($row['id'] ?? ''))) continue;
            $bound=(string)($row['connection_id'] ?? $row['connectionId'] ?? $row['proxmox_connection_id'] ?? '');
            if ($bound!=='' && strcasecmp($bound,$connection)!==0) continue;
            if (!\VMRobotCheckout\Catalog::isRowAvailable($row)) continue;
            $available[] = $row;
        }
        if (!$available) throw new Exception('Seçili VMRobot kümesinde kurulum için kullanılabilir işletim sistemi bulunamadı.');
        if ($choice !== '') {
            $matches = array_values(array_filter($available, static function ($row) use ($choice) {
                return (string)$row['id'] === $choice
                    || strcasecmp(trim((string)($row['name'] ?? $row['title'] ?? '')), $choice) === 0
                    || (ctype_digit($choice) && (string)($row['vmid'] ?? '') === $choice);
            }));
            if (count($matches) === 1) return $matches[0];

            throw new Exception('Siparişte seçilen işletim sistemi (' . $choice . ') seçili kümeye ait değil veya eşleşen şablon bulunamadı.');
        }
        // Product OS is optional: use API default, otherwise its first eligible template.
        foreach ($available as $row) {
            if (in_array($row['is_default'] ?? $row['default'] ?? false, [true,1,'1'], true)) return $row;
        }
        return $available[0];
    }

    private function adoptProvisionedMachine(array $machine, array $intent): array
    {
        $id = (string)($machine['id'] ?? '');
        if (!$this->validUuid($id)) throw new Exception('API geçerli VM UUID döndürmedi.');
        $name = (string)($machine['name'] ?? $machine['hostname'] ?? '');
        if ($name !== '' && strcasecmp($name, $intent['hostname']) !== 0) throw new Exception('API VM adı kurulum kaydıyla uyuşmuyor.');
        $this->options['config'] = array_replace($this->options['config'] ?? [],
            array_intersect_key($intent, array_flip(['hostname','connection_id','template_id','password','user','is_windows','reference','resource_pool_id'])));
        $actualConn = trim((string)($machine['connection_id'] ?? $machine['connectionId'] ?? $machine['proxmox_connection_id'] ?? ''));
        if ($this->validUuid($actualConn)) {
            $this->options['config']['connection_id'] = strtolower($actualConn);
        }
        $this->options['config']['machine_id'] = $id;
        $this->options['vmrobot_provisioning']['state'] = 'identified';
        $this->persistOptions();
        $this->recordEvent('provisioning.identified', true, ['machine_id' => $id]);
        if (!Helpers::resolveMachineState($machine)['can_manage']) {
            $this->scheduleProvisioningCheck((int)$intent['service_id']);
        }
        return ['config' => $this->options['config'],
            'options' => ['vmrobot_provisioning' => $this->options['vmrobot_provisioning']],
            'status' => 'active',
            'ip' => (string)($machine['ip'] ?? $machine['ipv4'] ?? $machine['ip_address'] ?? '')];
    }


    public function suspend(): bool
    {
        $machineId = $this->getMachineId();
        $res = $this->api()->powerAction($machineId, 'stop');
        if (!$res['success']) {
            throw new Exception($res['error'] ?? 'Could not stop server on suspend.');
        }
        return true;
    }

    public function unsuspend(): bool
    {
        $machineId = $this->getMachineId();
        $res = $this->api()->powerAction($machineId, 'start');
        if (!$res['success']) {
            throw new Exception($res['error'] ?? 'Could not start server on unsuspend.');
        }
        return true;
    }

    public function cancel(): bool
    {
        $machineId = $this->getMachineId(false);
        $intent = $this->options['vmrobot_provisioning'] ?? [];
        if ($machineId === '') {
            if ($intent && ($intent['state'] ?? '') !== 'prepared') {
                throw new Exception('Gönderilmiş kurulumun VM kimliği doğrulanmadı; iptal tamamlanamaz.');
            }
            if (!$intent && !empty($this->options['config'])) {
                throw new Exception('Eski hizmetin VM eşleştirmesi eksik; uzak VM yokluğu doğrulanmadan iptal tamamlanmaz.');
            }
            // No submitted provider request means there is no remote account to delete.
            unset($this->options['vmrobot_provisioning']);
            $this->persistOptions();
            return true;
        }
        $check = $this->api()->getMachine($machineId);
        if (empty($check['success']) && (int)($check['httpCode'] ?? 0) !== 404) {
            throw new Exception('İptal öncesi VM sahipliği doğrulanamadı; kayıt korunmuştur.');
        }
        if (!empty($check['success'])) {
            $remote = $check['data']['data'] ?? $check['data'];
            $expected = (string)($this->options['config']['hostname'] ?? '');
            if ((string)($remote['id'] ?? '') !== $machineId || ($expected !== ''
                && strcasecmp((string)($remote['name'] ?? $remote['hostname'] ?? ''), $expected) !== 0)) {
                throw new Exception('VM kimliği/adı hizmet eşleştirmesiyle uyuşmuyor; silme durduruldu.');
            }
        }
        $res = empty($check['success']) ? $check : $this->api()->deleteMachine($machineId, false);
        if (empty($res['success']) && (int)($res['httpCode'] ?? 0) !== 404) {
            throw new Exception('VM silinemedi; hizmet eşleştirmesi korunmuştur.');
        }
        unset($this->options['config']['machine_id'], $this->options['config']['password'], $this->options['vmrobot_provisioning']);
        $this->persistOptions();
        $this->cachedDashboardData = null;
        $this->recordEvent('service.cancelled', true, ['machine_id' => $machineId]);
        return true;
    }

    public function terminate(): bool
    {
        return $this->cancel();
    }

    public function change_password(string $password = ''): mixed
    {
        if ($password === '') {
            return $this->handle_change_password();
        }
        $machineId = $this->getMachineId();
        $res = $this->api()->changePassword($machineId, $password);
        if (!$res['success']) {
            $rawErr = (string)($res['error'] ?? '');
            $code   = Helpers::extractErrorCode($res);
            $msg    = Helpers::translateError($code, $rawErr);
            throw new Exception($msg);
        }

        $this->options['config']['password'] = $this->encode_str($password);
        $this->persistOptions();
        $this->invalidateDashboard($machineId);

        return true;
    }

    public function upgrade(array $new_product = []): bool
    {
        $machineId = $this->getMachineId();
        $res = $this->api()->getMachine($machineId);
        if (empty($res['success'])) throw new Exception('Mevcut VM kaynakları doğrulanamadı.');
        $machine = $res['data']['data'] ?? $res['data'];
        $moduleData = $new_product['module_data'] ?? $new_product['options']['creation_info'] ?? [];
        if (isset($moduleData['VMRobot']) && is_array($moduleData['VMRobot'])) $moduleData = $moduleData['VMRobot'];
        if (!is_array($moduleData)) throw new Exception('Yeni ürünün modül ayarları geçersiz.');
        if ($new_product && !$moduleData) throw new Exception('Yeni ürünün kaynak ayarları bulunamadı; mevcut VM değiştirilmedi.');
        $previous = $this->options['creation_info'] ?? [];
        $this->options['creation_info'] = $moduleData ?: $previous;
        try {
            $cores = $this->resolve_resource_limit('cores', (int)($machine['cores'] ?? $machine['config']['cores'] ?? 0), 1, 64);
            $memory = $this->resolve_resource_limit('memory', (int)($machine['memory_mb'] ?? $machine['config']['memory_mb'] ?? 0), 512, 262144);
            $disk = $this->resolve_resource_limit('disk', (int)($machine['disk_gb'] ?? $machine['config']['disk_gb'] ?? 0), 4, 2048);
            if ($cores === 0 || $memory === 0 || $disk === 0) throw new Exception('Eksik kaynak değerleriyle yükseltme yapılmaz.');
            $update = $this->api()->updateMachine($machineId, ['cores' => $cores, 'memory_mb' => $memory, 'disk_gb' => $disk]);
            if (empty($update['success'])) throw new Exception('Paket yükseltmesi API tarafından uygulanamadı.');
        } finally {
            $this->options['creation_info'] = $previous;
        }
        $this->api()->invalidateMachineCache($machineId);
        $this->cachedDashboardData = null;
        $this->recordEvent('service.upgraded', true, ['machine_id' => $machineId]);
        return true;
    }

    // -------------------------------------------------------------------------
    // Client Area Dashboard Data Preloader
    // -------------------------------------------------------------------------

    public function dashboard_data(): array
    {
        if ($this->cachedDashboardData !== null) {
            return $this->cachedDashboardData;
        }

        $machineId = $this->getMachineId(false);
        if (empty($machineId)) {
            $emptyRes = [
                'provisioning' => true,
                'step'         => 1,
                'ready'        => false,
                'access_ready' => false,
                'is_admin'     => $this->isAdminSession(),
                'machine_id'   => '',
            ];
            $this->cachedDashboardData = $emptyRes;
            return $emptyRes;
        }

        $api = $this->api();

        // Perform fast multi-GET to load all tab data concurrently (with smart cache TTLs)
        $multi = $api->multiGet([
            'machine'   => '/machines/' . urlencode($machineId),
            'snapshots' => '/machines/' . urlencode($machineId) . '/snapshots',
            'logs'      => '/activity-logs?machine_id=' . urlencode($machineId) . '&per_page=50',
        ], [
            'machine'   => 15,
            'targets'   => 300,
            'schedules' => 60,
            'backups'   => 30,
            'snapshots' => 30,
            'logs'      => 30,
        ]);

        $machineRaw = $multi['machine']['data']['data'] ?? $multi['machine']['data'] ?? [];
        if (empty($machineRaw) || empty($machineRaw['id'])) {
            try {
                $mRes = $api->getMachine($machineId);
                if ($mRes['success']) {
                    $machineRaw = $mRes['data']['data'] ?? $mRes['data'] ?? [];
                }
            } catch (\Throwable $t) {}
        }

        if (empty($machineRaw['template_name']) && !empty($this->options['config']['template_name'])) {
            $machineRaw['template_name'] = $this->options['config']['template_name'];
        }

        $machineRaw = Helpers::enrichMachineData($this->api(), $machineRaw, $machineId);
        $state      = Helpers::resolveMachineState($machineRaw);
        $state      = $this->applyManualBindState($state, $machineRaw);

        $connId = (string)($machineRaw['connection_id'] ?? $machineRaw['connectionId'] ?? $this->options['config']['connection_id'] ?? $this->options['creation_info']['connection_id'] ?? '');

        $targets = $this->authorizedBackupTargets();
        $schedules = [];
        $backups   = []; // Remote storage is loaded when the backup tab is opened.

        $snapshots = [];
        $snapsRaw  = Helpers::extractList($multi['snapshots']['data'] ?? []);
        if (is_array($snapsRaw)) {
            foreach ($snapsRaw as $s) {
                if (!is_array($s)) continue;
                $snapshots[] = [
                    'id'          => (string)($s['id'] ?? $s['name'] ?? ''),
                    'name'        => (string)($s['name'] ?? $s['title'] ?? ''),
                    'description' => (string)($s['description'] ?? ''),
                    'created_at'  => Helpers::formatDateTime($s['created_at'] ?? $s['date'] ?? null),
                ];
            }
        }

        $logs    = [];
        $logsRaw = $multi['logs']['data']['entries'] ?? Helpers::extractList($multi['logs']['data'] ?? []);
        if (is_array($logsRaw)) {
            foreach ($logsRaw as $l) {
                if (!is_array($l) || (string)($l['machine_id'] ?? '') !== $machineId) continue;
                $actionRaw = (string)($l['action'] ?? $l['description'] ?? 'İşlem');
                $outcome   = strtolower((string)($l['outcome'] ?? $l['status'] ?? 'success'));
                $isSuccess = ($outcome === 'success' || $outcome === 'completed');
                $details = $isSuccess ? 'İşlem başarıyla tamamlandı.' : 'İşlem tamamlanamadı. Destek ekibiyle iletişime geçin.';
                $logs[] = [
                    'action'     => Helpers::translateActionName($actionRaw),
                    'details'    => $details,
                    'ip'         => (string)($l['source_ip'] ?? $l['ip'] ?? $l['ip_address'] ?? '-'),
                    'date'       => Helpers::formatDateTime($l['created_at'] ?? $l['date'] ?? null),
                    'outcome'    => $outcome,
                    'is_success' => $isSuccess,
                ];
            }
        }

        // Fetch OS templates for Reinstall OS tab from active cluster connection (cached for 10 min)
        $templates = [];
        try {
            $tplRes = $this->validUuid($connId) ? $api->getTemplates($connId) : ['success' => false, 'data' => []];
            $tplsRaw = Helpers::extractList($tplRes['data'] ?? []);
            if (is_array($tplsRaw)) {
                foreach ($tplsRaw as $tpl) {
                    if (!is_array($tpl)) continue;
                    $tId    = (string)($tpl['id'] ?? '');
                    $tName  = (string)($tpl['name'] ?? $tpl['title'] ?? $tId);
                    $osInfo = Helpers::detectOsInfo($tName, $this->url);
                    $templates[] = [
                        'id'     => $tId,
                        'name'   => $tName,
                        'family' => $osInfo['family'],
                        'logo'   => $osInfo['logo'],
                    ];
                }
            }
        } catch (\Throwable $t) {}

        $rdns = $this->ownedRdnsAddress($machineId, null, (string)$state['ip']);
        $logs = array_merge($this->serviceEvents(), $logs);
        $resolvedUser = (string)($machineRaw['ci_user'] ?? $machineRaw['ciUser'] ?? $this->options['config']['user'] ?? '');
        $access = Helpers::resolveAccessEndpoint($machineRaw, [
            'os_name' => (string)($machineRaw['template_name'] ?? $machineRaw['templateName'] ?? $machineRaw['os_name'] ?? ''),
            'user'    => $resolvedUser,
            'ip'      => (string)$state['ip'],
        ]);
        $appAccess = Helpers::resolveAppAccessInfo($machineRaw);
        $networkBridge = trim((string)($machineRaw['bridge'] ?? $machineRaw['net_bridge'] ?? $machineRaw['network_bridge'] ?? ''));
        if ($networkBridge === '') $networkBridge = 'vmbr0';
        $netRateMbps = isset($machineRaw['net_rate_mbps']) && is_numeric($machineRaw['net_rate_mbps']) && (float)$machineRaw['net_rate_mbps'] > 0
            ? (int)$machineRaw['net_rate_mbps'] : 0;
        $rootPassword = '';
        try {
            $rootPassword = $this->resolvePassword();
        } catch (\Throwable $_) {}
        $res = [
            'rdns_address_id' => (string)($rdns['id'] ?? ''),
            'rdns_hostname' => (string)($rdns['hostname'] ?? $rdns['ptr'] ?? ''),
            'rdns_unavailable_reason' => $this->rdnsUnavailableReason,
            'console_origins' => $this->consoleOrigins(),
            'machine_id'    => $machineId,
            'machine'       => $machineRaw,
            'state'         => $state,
            'access'        => $access,
            'app_access'    => $appAccess,
            'network_bridge'=> $networkBridge,
            'net_rate_mbps' => $netRateMbps,
            'is_admin'      => $this->isAdminSession(),
            'ip'            => $state['ip'],
            'status'        => $state['status'],
            'ready'         => $state['ready'],
            'access_ready'  => $state['access_ready'],
            'step'          => $state['step'],
            'targets'       => $targets,
            'schedules'     => $schedules,
            'backups'       => $backups,
            'backups_loaded' => false,
            'snapshots'     => $snapshots,
            'logs'          => $logs,
            'templates'     => $templates,
            'reinstall_templates' => isset($tplRes) && !empty($tplRes['success']) ? Helpers::operatingSystemTemplates($tplRes, $connId) : [],
            'root_password' => $rootPassword,
        ];

        $this->cachedDashboardData = $res;
        return $res;
    }

    public function service_management_page(): string
    {
        if (empty($this->page) || $this->page === 'dashboard') {
            return $this->clientArea();
        }
        return parent::service_management_page();
    }

    public function clientArea(): string
    {
        $module = $this;
        ob_start();
        include __DIR__ . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . 'dashboard.php';
        return (string)ob_get_clean();
    }

    public function dashboard(): string
    {
        return $this->clientArea();
    }

    /**
     * WISECP Client AJAX Call Router
     * Maps client area requests (e.g. method=power_action) directly to handle_{method}()
     */
    public function __call(string $name, array $arguments): mixed
    {
        $handler = 'handle_' . $name;
        if (method_exists($this, $handler)) {
            return $this->$handler(...$arguments);
        }
        throw new Exception("Method '{$name}' is not supported in VMRobot module.");
    }

    // Explicit forwarders for reflection and method_exists() compatibility in WISECP Core
    public function get_status(): array { return $this->handle_get_status(); }
    public function reset_password(): array { return $this->handle_change_password(); }
    public function handle_reset_password(): array { return $this->handle_change_password(); }
    public function poll_status(): array { return $this->handle_poll_status(); }
    public function power_action(): array { return $this->handle_power_action(); }
    public function reinstall_os(): array { return $this->handle_reinstall_os(); }
    public function create_backup(): array { return $this->handle_create_backup(); }
    public function restore_backup(): array { return $this->handle_restore_backup(); }
    public function delete_backup(): array { return $this->handle_delete_backup(); }
    public function run_backup_schedule(): array { return $this->handle_run_backup_schedule(); }
    public function refresh_backup_target(): array { return $this->handle_refresh_backup_target(); }
    public function create_snapshot(): array { return $this->handle_create_snapshot(); }
    public function restore_snapshot(): array { return $this->handle_restore_snapshot(); }
    public function delete_snapshot(): array { return $this->handle_delete_snapshot(); }
    public function mount_iso(): array { return $this->handle_mount_iso(); }
    public function unmount_iso(): array { return $this->handle_unmount_iso(); }
    public function update_rdns(): array { return $this->handle_update_rdns(); }
    public function get_vnc_console(): array { return $this->handle_get_vnc_console(); }
    public function get_metrics(): array { return $this->handle_get_metrics(); }
    public function get_activity_logs(): array { return $this->handle_get_activity_logs(); }
    public function get_backups(): array { return $this->handle_get_backups(); }
    public function handle_get_backups(): array
    {
        $this->guardBrowserDispatch();
        $api = $this->api();
        $res = $api->getBackups($this->getMachineId());
        $backupConfigured = $this->validUuid((string)($this->options['creation_info']['backup_target_id'] ?? ''));
        if (!empty($res['success'])) {
            return [
                'status'        => 'successful',
                'data'          => Helpers::parseBackupList($res['data'] ?? []),
                'backup_status' => [
                    'state'      => 'ok',
                    'can_create' => $backupConfigured,
                    'can_manage' => true,
                    'code'       => $backupConfigured ? 'ok' : 'target_unconfigured',
                    'message'    => $backupConfigured ? '' : 'Bu ürün için yedekleme hedefi tanımlanmamış; yeni yedek oluşturulamaz.',
                ],
            ];
        }
        $licRes = in_array((int)($res['httpCode'] ?? 0), [401, 402, 403, 422], true) ? $api->getLicense(false) : null;
        $cls = Helpers::classifyBackupAccess($res, $licRes);
        $statusPayload = $this->buildBackupStatusPayload($cls);
        return [
            'status'        => 'successful',
            'data'          => [],
            'backup_status' => $statusPayload,
            'message'       => $statusPayload['message'],
        ];
    }
    public function get_templates(): array { return $this->handle_get_templates(); }
    public function list_bindable_machines(): array { return $this->handle_list_bindable_machines(); }
    public function bind_machine(): array { return $this->handle_bind_machine(); }

    /**
     * Non-blocking activity logger to prevent fatal exceptions when invoked from handlers.
     */
    public function logActivity(string $action, string $details = '', bool $isSuccess = true): void
    {
        // Never persist caller-controlled details or credentials.
        $this->recordEvent($action, $isSuccess);
    }

    /**
     * WISECP Native Server Tools Read Bridge
     */
    public function tool_data(string $tool = '', string $action = 'index', array $params = []): array
    {
        $this->guardBrowserDispatch();
        $dashboard = $this->dashboard_data();
        return match ($tool) {
            'power-management' => ['machine' => $dashboard['machine'] ?? [], 'state' => $dashboard['state'] ?? []],
            'backups' => ['items' => $this->get_backups()['data'] ?? [], 'targets' => $dashboard['targets'] ?? []],
            'snapshots' => ['items' => $dashboard['snapshots'] ?? []],
            'rebuild' => ['templates' => $dashboard['reinstall_templates'] ?? []],
            'network' => ['ip' => $dashboard['ip'] ?? '', 'machine' => $dashboard['machine'] ?? []],
            'vnc-console' => ['ready' => !empty($dashboard['state']['can_manage'])],
            default => throw new Exception('Desteklenmeyen modül aracı.'),
        };
    }

    /**
     * WISECP Native Server Tools Write Bridge
     */
    public function tool_action(string $tool = '', string $action = '', array $data = []): array
    {
        $previous = $this->actionData;
        $this->actionData = $data;
        try {
            $this->guardBrowserDispatch(true);
            return match ($tool) {
                'power-management' => $this->nativePowerAction($action),
                'rebuild' => in_array($action, ['create','reinstall'], true) ? $this->handle_reinstall_os() : throw new Exception('Desteklenmeyen format işlemi.'),
                'snapshots' => match ($action) {
                    'create' => $this->handle_create_snapshot(), 'delete' => $this->handle_delete_snapshot(),
                    'restore', 'rollback' => $this->handle_restore_snapshot(), default => throw new Exception('Desteklenmeyen snapshot işlemi.'),
                },
                'backups' => match ($action) {
                    'create' => $this->handle_create_backup(), 'delete' => $this->handle_delete_backup(),
                    'restore' => $this->handle_restore_backup(), default => throw new Exception('Desteklenmeyen yedek işlemi.'),
                },
                'network' => $action === 'update_rdns' ? $this->handle_update_rdns() : throw new Exception('Desteklenmeyen ağ işlemi.'),
                'vnc-console' => in_array($action, ['open','create'], true) ? $this->handle_get_vnc_console() : throw new Exception('Desteklenmeyen konsol işlemi.'),
                default => throw new Exception('Desteklenmeyen modül aracı.'),
            };
        } finally {
            $this->actionData = $previous;
        }
    }

    private function nativePowerAction(string $action): array
    {
        $this->actionData['action'] = $action;
        return $this->handle_power_action();
    }

    // -------------------------------------------------------------------------
    // Client AJAX Handlers ($client_callable_methods)
    // -------------------------------------------------------------------------

    public function handle_get_status(): array
    {
        $machineId = $this->getMachineId(false);
        if ($machineId === '' && ($this->options['vmrobot_provisioning']['state'] ?? '') === 'submitted') {
            $lock = $this->serviceLock((int)($this->service['id'] ?? 0));
            try {
                $intent = $this->options['vmrobot_provisioning'];
                if (empty($intent['name_token']) || !str_ends_with($intent['hostname'],(string)$intent['name_token'])) throw new Exception('Kurulum kaydının makine sahipliği otomatik doğrulanamadı.');
                $found = Helpers::findExistingMachine($this->api(), (int)$this->service['id'], (string)$intent['hostname'], '', null, 1, 0, $intent['connection_id'], $intent['resource_pool_id'] ?? null);
                if ($found !== null) {
                    $this->adoptProvisionedMachine($found, $intent);
                    $machineId = $this->getMachineId(false);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        if (empty($machineId)) {
            return ['status' => 'successful', 'data' => ['status' => 'queued', 'step' => 1, 'ready' => false, 'access_ready' => false, 'can_manage' => false]];
        }

        $res = $this->api()->getMachine($machineId);
        if (!$res['success']) {
            return ['status' => 'error', 'message' => $res['error'] ?? 'API error'];
        }

        $machine = $res['data']['data'] ?? $res['data'] ?? [];
        $machine = Helpers::enrichMachineData($this->api(), $machine, $machineId);
        $state   = Helpers::resolveMachineState($machine);
        $state   = $this->applyManualBindState($state, $machine);
        $access  = Helpers::resolveAccessEndpoint($machine, [
            'os_name' => (string)($machine['template_name'] ?? $machine['templateName'] ?? $machine['os_name'] ?? ''),
            'user'    => (string)($machine['ci_user'] ?? $machine['ciUser'] ?? $this->options['config']['user'] ?? ''),
            'ip'      => (string)$state['ip'],
        ]);

        return [
            'status' => 'successful',
            'data'   => [
                'machine_id'   => $machineId,
                'status'       => $state['status'],
                'ready'        => $state['ready'],
                'access_ready' => $state['access_ready'],
                'step'         => $state['step'],
                'ip'           => $state['ip'],
                'can_manage'   => $state['can_manage'],
                'access'       => $access,
                'app_access'   => Helpers::resolveAppAccessInfo($machine),
                'machine'      => $machine,
            ],
        ];
    }

    public function handle_power_action(): array
    {
        $action = (string)$this->input('action');
        if (empty($action)) {
            return ['status' => 'error', 'message' => 'Güç işlemi belirtilmedi.'];
        }

        try {
            $machineId = $this->getMachineId();
            $res = $this->api()->powerAction($machineId, $action);
            if (!$res['success']) {
                $rawErr = (string)($res['error'] ?? '');
                $code   = Helpers::extractErrorCode($res);
                $msg    = Helpers::translateError($code, $rawErr ?: 'Güç işlemi gerçekleştirilemedi.');
                return ['status' => 'error', 'message' => $msg];
            }

            $msgKey = match ($action) {
                'start'            => 'msg_start',
                'stop'             => 'msg_stop',
                'shutdown'         => 'msg_shutdown',
                'reboot', 'reset'  => 'msg_reboot',
                default            => 'msg_start',
            };

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang[$msgKey] ?? 'İşlem başarıyla iletildi.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_change_password(): array
    {
        $pass = (string)$this->input('password');
        if (strlen($pass) < 8 || strlen($pass) > 64) {
            return [
                'status'  => 'error',
                'message' => 'Parola en az 8, en fazla 64 karakter uzunluğunda olmalıdır.',
            ];
        }

        if (preg_match('/[\s:]/', $pass)) {
            return [
                'status'  => 'error',
                'message' => 'Parola boşluk veya iki nokta (:) karakteri içeremez.',
            ];
        }

        try {
            $machineId = $this->getMachineId();
            $this->change_password($pass);
            $this->invalidateDashboard($machineId);
            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_pass_changed'] ?? 'Parola başarıyla güncellendi.',
            ];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'guest_agent') !== false || strpos($msg, 'agent') !== false) {
                $msg = 'Canlı parola değişimi için sunucunuzun açık olması ve sanal makine içinde QEMU Guest Agent servisinin çalışır durumda olması gereklidir. Dilerseniz VNC Konsolundan oturum açarak veya Yeniden Kurulum sekmesinden şifrenizi yenileyebilirsiniz.';
            } elseif (strpos($msg, 'machine_not_running') !== false) {
                $msg = 'Parola değişimi için sunucunuzun açık olması gereklidir. Lütfen önce sunucuyu başlatınız.';
            }
            return [
                'status'  => 'error',
                'message' => $msg,
            ];
        }
    }

    public function handle_reinstall_os(): array
    {
        $templateId = trim((string)$this->input('template_id'));
        $password = (string)$this->input('password');

        if (empty($templateId)) {
            return ['status' => 'error', 'message' => 'İşletim sistemi şablonu belirtilmedi.'];
        }

        try {
            $machineId = $this->getMachineId();
            $selectedTemplate = $this->assertOwnedTemplate($templateId);
            $rebuildData = [
                'template_id' => $templateId,
                'confirm'     => true,
            ];
            if (!empty($password)) {
                if (strlen($password) < 8 || strlen($password) > 64 || preg_match('/[\s:]/', $password)) {
                    return ['status' => 'error', 'message' => 'Yeni parola en az 8 karakter olmalı, boşluk ve iki nokta (:) içermemelidir.'];
                }
                $rebuildData['password'] = $password;
            }

            $res = $this->api()->rebuildMachine($machineId, $rebuildData);
            if (!$res['success']) {
                $rawErr = (string)($res['error'] ?? '');
                $code   = Helpers::extractErrorCode($res);
                $msg    = Helpers::translateError($code, $rawErr ?: 'Yeniden kurulum başlatılamadı.');
                return ['status' => 'error', 'message' => $msg];
            }

            $this->options['config']['template_id'] = $templateId;
            $isWindows = strtolower((string)($selectedTemplate['os_family'] ?? $selectedTemplate['osFamily'] ?? '')) === 'windows'
                || stripos((string)($selectedTemplate['name'] ?? ''), 'windows') !== false;
            $this->options['config']['is_windows'] = $isWindows ? 1 : 0;
            $this->options['config']['user'] = $isWindows ? 'Administrator' : 'root';
            if (!empty($password)) {
                $this->options['config']['password'] = $this->encode_str($password);
            }
            $this->persistOptions();

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_reinstalled'] ?? 'Yeniden kurulum (Format) işlemi başarıyla başlatıldı.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_get_templates(): array
    {
        $this->guardBrowserDispatch();
        $connection = (string)($this->options['config']['connection_id'] ?? $this->options['creation_info']['connection_id'] ?? '');
        if (!$this->validUuid($connection)) return ['status' => 'error', 'message' => 'Hizmet bağlantısı doğrulanamadı.'];
        $res = $this->api()->getTemplates($connection, false);
        if (empty($res['success'])) return ['status' => 'error', 'message' => 'İşletim sistemi listesi alınamadı.'];
        $templates = Helpers::operatingSystemTemplates($res, $connection);
        return ['status' => 'successful', 'data' => $templates];
    }

    public function handle_create_backup(): array
    {
        try {
            $machineId = $this->getMachineId();
            $target = (string)($this->options['creation_info']['backup_target_id'] ?? '');
            $posted = (string)$this->input('target_id');
            if (!$this->validUuid($target) || ($posted !== '' && $posted !== $target)) {
                throw new Exception('Ürün için yetkili yedekleme hedefi seçilmemiş veya hedef hizmete ait değil.');
            }
            $api = $this->api();
            $res = $api->createBackup($machineId, ['target_id' => strtolower(trim($target))]);
            if (empty($res['success'])) {
                $licRes = in_array((int)($res['httpCode'] ?? 0), [401, 402, 403, 422], true) ? $api->getLicense(false) : null;
                $cls = Helpers::classifyBackupAccess($res, $licRes);
                $statusPayload = $this->buildBackupStatusPayload($cls);
                return ['status' => 'error', 'message' => $statusPayload['message'], 'backup_status' => $statusPayload];
            }
            $this->invalidateDashboard($machineId);
            return ['status' => 'successful', 'message' => 'Hizmet yedeği oluşturma işlemi başlatıldı.'];
        } catch (\Throwable $e) { return $this->clientError($e); }
    }

    public function handle_restore_backup(): array
    {
        try {
            $machineId = $this->getMachineId();
            $backupId = (string)$this->input('backup_id');
            if (empty($backupId)) {
                return ['status' => 'error', 'message' => 'Yedek ID belirtilmedi.'];
            }

            $this->assertOwnedChild($machineId, 'backups', $backupId);

            $api = $this->api();
            $res = $api->restoreBackup($machineId, $backupId);
            if (!$res['success']) {
                $licRes = in_array((int)($res['httpCode'] ?? 0), [401, 402, 403, 422], true) ? $api->getLicense(false) : null;
                $cls = Helpers::classifyBackupAccess($res, $licRes);
                $statusPayload = $this->buildBackupStatusPayload($cls);
                return ['status' => 'error', 'message' => $statusPayload['message'], 'backup_status' => $statusPayload];
            }

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_backup_restored'] ?? 'Yedek geri yükleme işlemi başlatıldı.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_delete_backup(): array
    {
        try {
            $machineId = $this->getMachineId();
            $backupId = (string)$this->input('backup_id');
            if (empty($backupId)) {
                return ['status' => 'error', 'message' => 'Yedek ID belirtilmedi.'];
            }

            $this->assertOwnedChild($machineId, 'backups', $backupId);

            $api = $this->api();
            $res = $api->deleteBackup($machineId, $backupId);
            if (!$res['success']) {
                $licRes = in_array((int)($res['httpCode'] ?? 0), [401, 402, 403, 422], true) ? $api->getLicense(false) : null;
                $cls = Helpers::classifyBackupAccess($res, $licRes);
                $statusPayload = $this->buildBackupStatusPayload($cls);
                return ['status' => 'error', 'message' => $statusPayload['message'], 'backup_status' => $statusPayload];
            }

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_backup_deleted'] ?? 'Yedek başarıyla silindi.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_run_backup_schedule(): array
    {
        throw new Exception('Bu global veya desteklenmeyen işlem müşteri hizmeti üzerinden kullanılamaz.');
    }

    public function handle_refresh_backup_target(): array
    {
        throw new Exception('Bu global veya desteklenmeyen işlem müşteri hizmeti üzerinden kullanılamaz.');
    }

    public function handle_create_snapshot(): array
    {
        try {
            $machineId   = $this->getMachineId();
            $rawName = (string)$this->input('name');
            $description = (string)$this->input('description');
            $withMemory = Helpers::normalizeBoolField($this->input('with_memory'));

            // Strictly sanitize snapshot name for Central API regex: /\A[A-Za-z][A-Za-z0-9_-]{1,39}\z/
            $name = trim($rawName);
            $name = preg_replace('/[^A-Za-z0-9_\-]/', '_', $name);
            if (empty($name) || !preg_match('/^[A-Za-z]/', $name)) {
                $name = 'snap_' . ($name ?: date('Ymd_His'));
            }
            $name = preg_replace('/_+/', '_', $name);
            $name = substr($name, 0, 40);
            if (strlen($name) < 2) {
                $name .= '_1';
            }

            $snapData = [
                'name'        => $name,
                'description' => substr($description, 0, 200),
            ];
            if ($withMemory) {
                $snapData['with_memory'] = true;
            }

            $res = $this->api()->createSnapshot($machineId, $snapData);
            if (!$res['success']) {
                $rawErr = (string)($res['error'] ?? '');
                $code   = Helpers::extractErrorCode($res);
                $msg    = Helpers::translateError($code, $rawErr ?: 'Snapshot oluşturulamadı.');
                return ['status' => 'error', 'message' => $msg];
            }

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_snapshot_created'] ?? 'Anlık görüntü (Snapshot) başarıyla oluşturuldu.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_restore_snapshot(): array
    {
        try {
            $machineId  = $this->getMachineId();
            $snapshotId = (string)$this->input('snapshot_id', $this->input('name'));
            if (empty($snapshotId)) {
                return ['status' => 'error', 'message' => 'Snapshot adı belirtilmedi.'];
            }

            $this->assertOwnedChild($machineId, 'snapshots', $snapshotId);

            $res = $this->api()->restoreSnapshot($machineId, $snapshotId);
            if (!$res['success']) {
                $rawErr = (string)($res['error'] ?? '');
                $code   = Helpers::extractErrorCode($res);
                $msg    = Helpers::translateError($code, $rawErr ?: 'Snapshot geri yüklenemedi.');
                return ['status' => 'error', 'message' => $msg];
            }

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_snapshot_rollbacked'] ?? 'Sunucu seçilen snapshot durumuna geri döndürüldü.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_delete_snapshot(): array
    {
        try {
            $machineId  = $this->getMachineId();
            $snapshotId = (string)$this->input('snapshot_id', $this->input('name'));
            if (empty($snapshotId)) {
                return ['status' => 'error', 'message' => 'Snapshot adı belirtilmedi.'];
            }

            $this->assertOwnedChild($machineId, 'snapshots', $snapshotId);

            $res = $this->api()->deleteSnapshot($machineId, $snapshotId);
            if (!$res['success']) {
                $rawErr = (string)($res['error'] ?? '');
                $code   = Helpers::extractErrorCode($res);
                $msg    = Helpers::translateError($code, $rawErr ?: 'Snapshot silinemedi.');
                return ['status' => 'error', 'message' => $msg];
            }

            $this->invalidateDashboard($machineId);

            return [
                'status'  => 'successful',
                'message' => $this->lang['msg_snapshot_deleted'] ?? 'Snapshot başarıyla silindi.',
            ];
        } catch (\Throwable $e) {
            return $this->clientError($e);
        }
    }

    public function handle_mount_iso(): array
    {
        throw new Exception('Bu global veya desteklenmeyen işlem müşteri hizmeti üzerinden kullanılamaz.');
    }

    public function handle_unmount_iso(): array
    {
        throw new Exception('Bu global veya desteklenmeyen işlem müşteri hizmeti üzerinden kullanılamaz.');
    }

    public function handle_update_rdns(): array
    {
        try {
            $machineId = $this->getMachineId();
            $id = (string)$this->input('address_id');
            $address = $this->ownedRdnsAddress($machineId, $id);
            $hostname = strtolower(rtrim(trim((string)$this->input('ptr', $this->input('hostname'))), '.'));
            if (!$address || $id !== (string)$address['id']) throw new Exception('Adres bu hizmetin VM kaydına ait değil.');
            if (!preg_match('/\A(?=.{4,253}\z)(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}\z/', $hostname)) {
                throw new Exception('Geçerli bir PTR alan adı giriniz.');
            }
            $res = $this->api()->updateRdns($id, $hostname);
            if (empty($res['success'])) throw new Exception('PTR güncellenemedi. HTTP ' . (int)($res['httpCode'] ?? 0));
            $this->invalidateDashboard($machineId);
            return ['status' => 'successful', 'message' => 'Hizmet IP adresinin PTR kaydı güncellendi.'];
        } catch (\Throwable $e) { return $this->clientError($e); }
    }

    public function handle_get_vnc_console(): array
    {
        try {
            $machineId = $this->getMachineId();
            if (empty($machineId)) {
                return [
                    'status'  => 'error',
                    'message' => 'Sanal makine ID bulunamadı. Lütfen önce sunucunun kurulmasını bekleyin.',
                ];
            }
            $clientIp = Helpers::clientIp();
            $res = $this->api()->getVncConsole($machineId, $clientIp);
            if ($res['success']) {
                $url = $res['data']['url'] ?? $res['data']['data']['url'] ?? '';
                if (!empty($url)) {
                    $verifiedOrigin = null;
                    $url = $this->validatedConsoleUrl((string)$url, $verifiedOrigin);
                    $this->logActivity('open_console', 'Web VNC Konsolu oturumu başlatıldı.', true);
                    return [
                        'status' => 'successful',
                        'data'   => [
                            'url'        => $url,
                            'origin'     => $verifiedOrigin,
                            'expires_in' => $res['data']['expires_in'] ?? 120,
                        ],
                    ];
                }
            }

            $errMsg = $res['error'] ?? 'VNC Konsol bileti oluşturulamadı. Sunucu açık olmayabilir veya QEMU VNC hazır değil.';
            $errorCode = $res['data']['error']['code'] ?? $res['data']['code'] ?? '';
            $errMsg = Helpers::translateError(is_string($errorCode) ? $errorCode : '', (string)$errMsg);
            $this->logActivity('open_console', 'Web VNC konsolu açılamadı: ' . $errMsg, false);
            return [
                'status'  => 'error',
                'message' => $errMsg,
            ];
        } catch (\Throwable $e) {
            return [
                'status'  => 'error',
                'message' => 'VNC Hatası: ' . $e->getMessage(),
            ];
        }
    }

    public function handle_get_metrics(): array
    {
        $machineId = $this->getMachineId(false);
        if (empty($machineId)) {
            return ['status' => 'successful', 'data' => []];
        }

        $res = $this->api()->getMetrics($machineId);
        $data = $res['success'] ? ($res['data']['data'] ?? $res['data']) : [];
        return [
            'status' => $res['success'] ? 'successful' : 'error',
            'data'   => $data,
            'message' => $res['error'] ?? '',
        ];
    }

    public function handle_get_activity_logs(): array
    {
        $machineId = $this->getMachineId(false);
        $rows = $this->serviceEvents();
        if ($machineId !== '') {
            $res = $this->api()->getActivityLogs($machineId);
            if (!empty($res['success'])) {
                foreach (Helpers::extractList($res['data']['entries'] ?? $res['data'] ?? []) as $row) {
                    if (!is_array($row) || (string)($row['machine_id'] ?? '') !== $machineId) continue;
                    $rows[] = ['action' => Helpers::translateActionName((string)($row['action'] ?? '')),
                        'details' => ($row['outcome'] ?? '') === 'success' ? 'İşlem başarıyla tamamlandı.' : 'İşlem tamamlanamadı. Destek ekibiyle iletişime geçin.',
                        'date' => Helpers::formatDateTime($row['created_at'] ?? null),
                        'ip' => '-', 'outcome' => $row['outcome'] ?? '',
                        'is_success' => ($row['outcome'] ?? '') === 'success'];
                }
            }
        }
        return ['status' => 'successful', 'data' => array_slice($rows, 0, 100)];
    }

    // -------------------------------------------------------------------------
    // Private Helpers
    // -------------------------------------------------------------------------

    public function getMachineId(bool $required = true): string
    {
        $this->guardBrowserDispatch();
        $id = trim((string)($this->options['config']['machine_id'] ?? ''));
        if ($id !== '' && !$this->validUuid($id)) throw new Exception('Hizmet VM UUID değeri geçersiz.');
        if ($id === '' && $required) throw new Exception('Hizmetin doğrulanmış VM kimliği yok; tahmini VM üzerinde işlem yapılmaz.');
        return $id;
    }

    public function handle_poll_status(): array
    {
        return $this->handle_get_status();
    }


    private function validUuid(string $id): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id);
    }

    private function persistOptions(): void
    {
        if ($this->save_options() === false) throw new Exception('Hizmet ayarları kalıcı kaydedilemedi; API işlemi durduruldu.');
    }

    private function parseResourceAmount(mixed $value, string $type): int
    {
        if (!is_scalar($value) || !preg_match('/\A\s*(\d+(?:\.\d+)?)\s*(mb|mib|gb|gib|tb|tib)?\s*\z/i', (string)$value, $match)) {
            throw new Exception('Geçersiz kaynak miktarı.');
        }
        $amount = (float)$match[1];
        $unit = strtolower($match[2] ?? '');
        $factor = match ($type) {
            'memory' => match ($unit) { 'gb','gib' => 1024, 'tb','tib' => 1048576, '', 'mb','mib' => 1, default => throw new Exception('Geçersiz RAM birimi.') },
            'disk' => match ($unit) { 'tb','tib' => 1024, 'mb','mib' => 1/1024, '', 'gb','gib' => 1, default => throw new Exception('Geçersiz disk birimi.') },
            'cores' => $unit === '' ? 1 : throw new Exception('CPU miktarı birim içeremez.'),
            default => 1,
        };
        $resolved = $amount * $factor;
        if (!is_finite($resolved) || $resolved > PHP_INT_MAX || abs($resolved - round($resolved)) > 0.000001) {
            throw new Exception('Kaynak miktarı tam sayı olarak ifade edilmelidir.');
        }
        return (int)round($resolved);
    }

    private function input(string $key, mixed $default = ''): mixed
    {
        $source = $this->actionData ?? $_POST;
        $value = $source[$key] ?? $default;
        if (!is_scalar($value) && $value !== null) throw new Exception('Geçersiz işlem alanı: ' . $key);
        return $value;
    }

    private function guardBrowserDispatch(bool $nativeMutation = false): void
    {
        if ($this->dispatchChecked) return;
        $operation = (string)($_POST['operation'] ?? $_GET['operation'] ?? '');
        if ($operation !== 'use_module_method' && !$nativeMutation) return;
        if (!class_exists('\UserManager')) throw new Exception('WISECP oturum kontrolü kullanılamıyor.');
        $admin = \UserManager::LoginData('admin');
        $member = \UserManager::LoginData('member');
        if (empty($admin['id'])) {
            if (empty($member['id']) || (int)$member['id'] !== (int)($this->service['owner_id'] ?? 0)) {
                throw new Exception('Bu hizmete erişim yetkiniz yok.');
            }
            $method = (string)($_POST['method'] ?? $_GET['method'] ?? '');
            if (!$nativeMutation && !in_array($method, $this->client_callable_methods, true)) {
                throw new Exception('Bu müşteri işlemi desteklenmiyor.');
            }
            $mutation = $nativeMutation || !in_array($method, $this->client_readonly_methods, true);
            if ($mutation && ($this->service['status'] ?? '') !== 'active') {
                throw new Exception('Yönetim işlemleri yalnız aktif hizmetlerde kullanılabilir.');
            }
        } else {
            $method = (string)($_POST['method'] ?? $_GET['method'] ?? '');
            $mutation = $nativeMutation || !in_array($method, $this->client_readonly_methods, true);
        }
        if ($mutation) {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !class_exists('\Validation')
                || !\Validation::verify_csrf_token((string)($_POST['token'] ?? ''), 'services')) {
                throw new Exception('İşlem için geçerli POST/CSRF doğrulaması gereklidir.');
            }
            if (empty($admin['id'])) {
                // Service activation opens the stepper; guest readiness gates mutations.
                $this->dispatchChecked = true;
                try {
                    $state = $this->handle_get_status();
                    if (($state['status'] ?? '') !== 'successful' || empty($state['data']['can_manage'])) {
                        throw new Exception('Sunucu kurulumu henüz tamamlanmadı; yönetim işlemleri hazır olduğunda açılacaktır.');
                    }
                } catch (\Throwable $error) {
                    $this->dispatchChecked = false;
                    throw $error;
                }
            }
        }
        $this->dispatchChecked = true;
    }

    private function serviceLock(int $serviceId)
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/vmrobot-locks-' . hash('sha256', __DIR__);
        if (is_link($dir)) throw new Exception('Geçersiz kurulum kilidi.');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new Exception('Kurulum kilidi oluşturulamadı.');
        @chmod($dir, 0700);
        $path = $dir . '/service-' . $serviceId . '.lock';
        if (is_link($path)) throw new Exception('Geçersiz kurulum kilit dosyası.');
        $handle = @fopen($path, 'c');
        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) fclose($handle);
            throw new Exception('Bu hizmetin kurulum işlemi zaten çalışıyor.');
        }
        @chmod($path, 0600);
        return $handle;
    }

    private function invalidateDashboard(string $machineId): void
    {
        $this->api()->invalidateMachineCache($machineId);
        $this->cachedDashboardData = null;
    }

    private function eventLogger(): \WISECP\Modules\Servers\VMRobot\EventLogger
    {
        include_once __DIR__ . '/src/EventLogger.php';
        // Never share journals between installations or provider/server assignments.
        return new \WISECP\Modules\Servers\VMRobot\EventLogger(__DIR__ . '|' . ($this->server['id'] ?? '') . '|' . ($this->server['fields']['api_url'] ?? $this->server['hostname'] ?? ''));
    }

    private function recordEvent(string $action, bool $success, array $metadata = []): void
    {
        include_once __DIR__ . '/src/EventLogger.php';
        $safe = \WISECP\Modules\Servers\VMRobot\EventLogger::safe($metadata);
        $id = (int)($this->service['id'] ?? 0);
        try { if ($id > 0) $this->eventLogger()->write($id, $action, $success, $safe); }
        catch (\Throwable $error) { error_log('VMRobot 1.1.0 event journal unavailable for service ' . $id); }
        try {
            $this->save_log($action, ['service_id' => $id, 'api_url' => ($this->api?->getBaseUrl() ?? '') . ($safe['path'] ?? '')],
                ['success' => $success, 'http_code' => $safe['http_code'] ?? null], $safe);
        } catch (\Throwable $error) { error_log('VMRobot 1.1.0 WISECP module log unavailable for service ' . $id); }
        try {
            if ($id > 0 && class_exists('\Services') && method_exists('\Services', 'add_history')) {
                $actor = 0;
                if (class_exists('\UserManager')) {
                    foreach (['admin', 'member'] as $type) {
                        $identity = \UserManager::LoginData($type);
                        if (is_array($identity) && !empty($identity['id'])) { $actor = (int)$identity['id']; break; }
                    }
                }
                \Services::add_history($actor, $id, 'VMRobot: ' . $action, ['success' => $success, 'metadata' => $safe]);
            }
        } catch (\Throwable $error) { error_log('VMRobot 1.1.0 service history unavailable for service ' . $id); }
    }

    private function serviceEvents(): array
    {
        include_once __DIR__ . '/src/EventLogger.php';
        $rows = [];
        // Native history is shared by cron and every PHP worker; system temp
        // journals alone can disappear or be isolated by the hosting runtime.
        if (class_exists('\WDB')) {
            try {
                $query = \WDB::select()->from('events')->where('owner', '=', 'users_products')
                    ->where('owner_id', '=', (int)($this->service['id'] ?? 0))
                    ->where('name', 'LIKE', 'VMRobot: %')->order_by('id DESC')->limit(100);
                foreach ($query->build() ? \WDB::fetch_assoc() : [] as $event) {
                    $raw = $event['data'] ?? [];
                    $payload = is_array($raw) ? $raw : json_decode((string)$raw, true);
                    if (!is_array($payload) || !array_key_exists('success', $payload)) continue;
                    $meta = \WISECP\Modules\Servers\VMRobot\EventLogger::safe($payload['metadata'] ?? []);
                    $success = $payload['success'] === true || $payload['success'] === 1;
                    $rows[] = ['action' => Helpers::translateActionName(substr((string)$event['name'], 9)), 'details' =>
                        $success ? 'İşlem başarıyla tamamlandı.' : 'İşlem tamamlanamadı. Destek ekibiyle iletişime geçin.',
                        'date' => Helpers::formatDateTime($event['cdate'] ?? $event['created_at'] ?? null),
                        'ip' => '-', 'outcome' => $success ? 'success' : 'failed', 'is_success' => $success];
                }
                if ($rows) return $rows;
            } catch (\Throwable $error) { /* Older cores use the private journal fallback. */ }
        }
        try {
            foreach ($this->eventLogger()->read((int)($this->service['id'] ?? 0)) as $event) {
                $meta = $event['metadata'] ?? [];
                $rows[] = ['action' => Helpers::translateActionName((string)$event['action']), 'details' =>
                    $event['outcome'] === 'success' ? 'İşlem başarıyla tamamlandı.' : 'İşlem tamamlanamadı. Destek ekibiyle iletişime geçin.',
                    'date' => Helpers::formatDateTime($event['created_at']), 'ip' => '-',
                    'outcome' => $event['outcome'], 'is_success' => $event['outcome'] === 'success'];
            }
        } catch (\Throwable $error) {}
        return $rows;
    }

    private function clientError(\Throwable $error): array
    {
        $this->recordEvent('client.action_failed', false, ['code' => 'module_error']);
        return ['status' => 'error', 'message' => substr($error->getMessage(), 0, 300)];
    }

    private function authorizedBackupTargets(): array
    {
        $id = (string)($this->options['creation_info']['backup_target_id'] ?? '');
        if (!$this->validUuid($id)) return [];
        return [['id' => $id, 'name' => 'Hizmet yedekleme deposu', 'label' => 'Hizmet yedekleme deposu', 'kind' => 'storage', 'capacity' => '-', 'icon' => 'solar:database-bold-duotone']];
    }

    private function ownedRdnsAddress(string $machineId, ?string $requestedId = null, ?string $primaryIp = null): ?array
    {
        $res = $this->api()->getRdns(false);
        if (empty($res['success'])) {
            $code = $res['data']['error']['code'] ?? '';
            $this->rdnsUnavailableReason = $code === 'module_disabled'
                ? 'Bu bağlantıda Reverse DNS hizmeti etkin değil.'
                : 'Reverse DNS bilgisi şu anda alınamıyor. Hosting firmanızla iletişime geçin.';
            return null;
        }
        $this->rdnsUnavailableReason = '';
        $data = $res['data']['data'] ?? $res['data'] ?? [];
        $rows = $data['addresses'] ?? [];
        foreach ($rows as $row) {
            if (!is_array($row) || (string)($row['machine_id'] ?? $row['machineId'] ?? $row['machine']['id'] ?? '') !== $machineId) continue;
            if (!$this->validUuid((string)($row['id'] ?? ''))) continue;
            if ($requestedId !== null) {
                if ((string)$row['id'] === $requestedId) return $row;
                continue;
            }
            if ($primaryIp !== null && (string)($row['address'] ?? $row['ip'] ?? '') !== $primaryIp) continue;
            return $row;
        }
        return null;
    }

    private function assertOwnedTemplate(string &$template): array
    {
        $connection = (string)($this->options['config']['connection_id'] ?? $this->options['creation_info']['connection_id'] ?? '');
        if (!$this->validUuid($connection)) throw new Exception('Hizmet bağlantısı bulunamadı.');
        $res = $this->api()->getTemplates($connection, false);
        if (empty($res['success'])) throw new Exception('OS şablonu sahipliği doğrulanamadı.');
        $eligible = array_column(Helpers::operatingSystemTemplates($res, $connection), 'id');
        if (!class_exists('\VMRobotCheckout\Catalog')) require_once __DIR__ . '/src/checkout/Catalog.php';
        $available = Helpers::extractList($res['data'] ?? []);

        foreach ($available as $row) {
            if (!is_array($row) || !$this->validUuid((string)($row['id'] ?? ''))) continue;
            $bound = (string)($row['connection_id'] ?? $row['connectionId'] ?? $row['proxmox_connection_id'] ?? '');
            if ($bound !== '' && strcasecmp($bound, $connection) !== 0) continue;
            if (!\VMRobotCheckout\Catalog::isRowAvailable($row)) continue;
            if (strcasecmp((string)$row['id'], $template) === 0 && in_array(strtolower((string)$row['id']), $eligible, true)) {$template=(string)$row['id']; return $row;}
        }

        throw new Exception('OS şablonu hizmetin bağlantısına ait değil veya kullanıma hazır değil.');
    }

    private function assertOwnedChild(string $machineId, string $kind, string $id): void
    {
        $res = $kind === 'backups' ? $this->api()->getBackups($machineId) : $this->api()->getSnapshots($machineId);
        if (empty($res['success'])) throw new Exception('Hizmete ait kayıtlar doğrulanamadı; işlem durduruldu.');
        $rows = $kind === 'backups' ? Helpers::parseBackupList($res['data'] ?? []) : Helpers::extractList($res['data'] ?? []);
        $matches = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            if (isset($row['machine_id']) && (string)$row['machine_id'] !== $machineId) continue;
            $rowId = (string)($row['id'] ?? $row['volid'] ?? $row['name'] ?? '');
            if ($rowId === $id) {
                if ($kind === 'backups' && ($row['status'] ?? '') !== 'completed') throw new Exception('Yedek henüz tamamlanmadı; bu işlem kullanılamaz.');
                $matches++;
            }
        }
        if ($matches !== 1) throw new Exception('Seçilen kayıt hizmete ait değil veya belirsiz.');
    }

    private function applyManualBindState(array $state, array $machine): array
    {
        $isManualOrPreexisting = !empty($this->options['config']['manual_bind'])
            || empty($this->options['vmrobot_provisioning']['state']);
        $vmid = (int)($machine['vmid'] ?? 0);
        if ($isManualOrPreexisting && $vmid > 0
            && in_array($state['status'] ?? '', ['running', 'stopped', 'shutdown', 'active'], true)) {
            $state['ready'] = true;
            $state['access_ready'] = true;
            $state['can_manage'] = true;
            $state['step'] = 4;
        }
        return $state;
    }

    public function handle_list_bindable_machines(): array
    {
        $this->guardBrowserDispatch();
        if (!$this->isAdminSession()) {
            return ['status' => 'error', 'message' => 'Bu işlem yalnızca yönetici oturumunda kullanılabilir.'];
        }
        $res = $this->api()->getMachines();
        if (empty($res['success'])) {
            return ['status' => 'error', 'message' => $res['error'] ?? 'Sanal makineler listelenemedi.'];
        }
        $rows = Helpers::extractList($res['data'] ?? []);
        $list = [];
        foreach ($rows as $m) {
            if (!is_array($m)) continue;
            $id = (string)($m['id'] ?? '');
            if (!$this->validUuid($id)) continue;
            $ip = (string)($m['ip'] ?? $m['ipv4'] ?? $m['ip_address'] ?? $m['ipAddress'] ?? '');
            $list[] = [
                'id'            => $id,
                'vmid'          => (int)($m['vmid'] ?? 0),
                'name'          => (string)($m['name'] ?? $m['hostname'] ?? 'VM'),
                'node'          => (string)($m['node'] ?? ''),
                'ip'            => $ip,
                'status'        => strtolower((string)($m['status'] ?? 'unknown')),
                'connection_id' => (string)($m['connection_id'] ?? $m['connectionId'] ?? $m['proxmox_connection_id'] ?? ''),
            ];
        }
        return ['status' => 'successful', 'data' => $list];
    }

    public function handle_bind_machine(): array
    {
        $this->guardBrowserDispatch(true);
        if (!$this->isAdminSession()) {
            return ['status' => 'error', 'message' => 'Bu işlem yalnızca yönetici oturumunda kullanılabilir.'];
        }
        $rawTarget = trim((string)$this->input('machine_target', ''));
        if ($rawTarget === '') {
            $rawTarget = trim((string)$this->input('machine_id', ''));
        }
        if ($rawTarget === '') {
            return ['status' => 'error', 'message' => 'Lütfen bir VM UUID veya Proxmox VMID girin.'];
        }

        $api = $this->api();
        $machine = null;
        if ($this->validUuid($rawTarget)) {
            $res = $api->getMachine($rawTarget);
            if (!empty($res['success'])) {
                $machine = $res['data']['data'] ?? $res['data'] ?? null;
            }
        } elseif (ctype_digit($rawTarget) && (int)$rawTarget > 0) {
            $targetVmid = (int)$rawTarget;
            $res = $api->getMachines();
            if (!empty($res['success'])) {
                foreach (Helpers::extractList($res['data'] ?? []) as $row) {
                    if (is_array($row) && (int)($row['vmid'] ?? 0) === $targetVmid) {
                        $machine = $row;
                        break;
                    }
                }
            }
        } else {
            return ['status' => 'error', 'message' => 'Geçerli bir VM UUID veya sayısal Proxmox VMID girin.'];
        }

        if (!is_array($machine) || !$this->validUuid((string)($machine['id'] ?? ''))) {
            return ['status' => 'error', 'message' => 'Belirtilen sanal makine VMRobot panelinde bulunamadı.'];
        }

        $id = (string)$machine['id'];
        $connId = trim((string)($machine['connection_id'] ?? $machine['connectionId'] ?? $machine['proxmox_connection_id'] ?? ''));
        $vmid = (int)($machine['vmid'] ?? 0);
        $name = trim((string)($machine['name'] ?? $machine['hostname'] ?? ''));

        $this->options['config'] = is_array($this->options['config'] ?? null) ? $this->options['config'] : [];
        $this->options['config']['machine_id'] = $id;
        $this->options['config']['manual_bind'] = true;
        if ($vmid > 0) $this->options['config']['vmid'] = $vmid;
        if ($name !== '' && empty($this->options['config']['hostname'])) {
            $this->options['config']['hostname'] = $name;
        }
        if ($this->validUuid($connId)) {
            $this->options['config']['connection_id'] = strtolower($connId);
        }
        unset($this->options['vmrobot_provisioning']);

        $this->persistOptions();
        $this->invalidateDashboard($id);
        $this->recordEvent('service.manual_bind', true, ['machine_id' => $id, 'vmid' => $vmid]);

        return [
            'status' => 'successful',
            'message' => 'Sanal makine hizmete başarıyla bağlandı.',
            'machine_id' => $id,
        ];
    }

    private function isAdminSession(): bool
    {
        if (!class_exists('\UserManager')) return false;
        try {
            $admin = \UserManager::LoginData('admin');
            return is_array($admin) && !empty($admin['id']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Yedekleme lisans/erişim durumunu müşteri ve yönetici sınırına göre güvenli hazırlar.
     * Satın alma/yenileme bağlantısı yalnızca aktif WISECP yönetici oturumlarına döndürülür.
     */
    private function buildBackupStatusPayload(array $cls): array
    {
        $isAdmin = $this->isAdminSession();
        $payload = [
            'state'      => (string)($cls['state'] ?? 'storage_unavailable'),
            'can_create' => !empty($cls['can_create']),
            'can_manage' => !empty($cls['can_manage']),
            'code'       => (string)($cls['code'] ?? ''),
            'message'    => $isAdmin && !empty($cls['admin_message'])
                ? (string)$cls['admin_message']
                : (string)($cls['customer_message'] ?? ''),
        ];
        if ($isAdmin && !empty($cls['purchase_url'])) {
            $payload['purchase_url'] = (string)$cls['purchase_url'];
        }
        return $payload;
    }

    private function consoleAllowedOrigins(): array
    {
        $origins = $this->consoleOrigins();
        try {
            $base = $this->api()->getBaseUrl();
            $url = parse_url($base);
            if ($url && strtolower((string)($url['scheme'] ?? '')) === 'https' && !empty($url['host'])) {
                $origins[] = 'https://' . strtolower($url['host'])
                    . (isset($url['port']) && (int)$url['port'] !== 443 ? ':' . (int)$url['port'] : '');
            }
        } catch (\Throwable $ignored) {}
        return array_values(array_unique($origins));
    }

    private function validatedConsoleUrl(string $value, ?string &$verifiedOrigin = null): string
    {
        $url = parse_url($value);
        if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || !preg_match('~^/console/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~iD', $url['path'] ?? '')
            || !preg_match('/^k=[A-Za-z0-9]{48}$/D', $url['query'] ?? '') || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) throw new \RuntimeException('Konsol adresi doğrulanamadı.');
        $origin = 'https://' . strtolower($url['host']) . (isset($url['port']) && (int)$url['port'] !== 443 ? ':' . (int)$url['port'] : '');
        if (!in_array($origin, $this->consoleAllowedOrigins(), true)) throw new \RuntimeException('Konsol kaynağı izinli değil.');
        $verifiedOrigin = $origin;
        return $value;
    }

    private function consoleOrigins(): array
    {
        // Never publish the private licensed panel hostname to customer HTML.
        $origins = ['https://api-tr.vmrobot.io', 'https://tr-api2.vmrobot.io', 'https://api-tr-2.vmrobot.io', 'https://api-de.vmrobot.io'];
        $configured = trim((string)($this->server['fields']['console_origins'] ?? ''));
        foreach (preg_split('/[\s,]+/', $configured) as $origin) {
            $url = parse_url($origin);
            if ($url && ($url['scheme'] ?? '') === 'https' && !empty($url['host']) && !isset($url['user'])
                && !isset($url['query']) && !isset($url['fragment']) && empty($url['path'])) $origins[] = $origin;
        }
        return array_values(array_unique($origins));
    }

    private function scheduleProvisioningCheck(int $serviceId): void
    {
        if ($serviceId <= 0 || !class_exists('\CronJobQueue')) return;
        try {
            if (method_exists('\CronJobQueue', 'resolve_handler')
                && !\CronJobQueue::resolve_handler('vmrobot.provisioning.execute')) {
                $this->recordEvent('provisioning.scheduler_unavailable', false);
                return;
            }
            \CronJobQueue::dispatch('vmrobot.provisioning.execute', ['service_id' => $serviceId],
                ['idempotency_key' => 'vmrobot-ready-' . $serviceId . '-' . (int)floor(time() / 60),
                    'scheduled_at' => date('Y-m-d H:i:s', time() + 60), 'max_attempts' => 3,
                    'title' => 'VMRobot hizmet #' . $serviceId . ' kurulum kontrolü']);
        } catch (\Throwable $error) { $this->recordEvent('provisioning.scheduler_failed', false); }
    }

    /** Native scheduler only; never exposed through the customer method allowlist. */
    public function synchronizeProvisioning(): array
    {
        if ((string)($_POST['operation'] ?? $_GET['operation'] ?? '') === 'use_module_method') {
            throw new Exception('Kurulum senkronizasyonu müşteri işlemi değildir.');
        }
        if (!in_array($this->service['status'] ?? '', ['inprocess','active'], true)) return ['complete' => true, 'changed' => false];
        $status = $this->handle_get_status();
        if (($status['status'] ?? '') !== 'successful') throw new Exception('Kurulum durumu API üzerinden doğrulanamadı.');
        $ready = !empty($status['data']['can_manage']);
        if (!$ready) {
            $this->scheduleProvisioningCheck((int)$this->service['id']);
        }
        if (!class_exists('\Services') || !method_exists('\Services', 'change_status')) throw new Exception('WISECP hizmet durum API kullanılamıyor.');
        $current = \Services::get((int)$this->service['id']);
        // A concurrent cancellation/suspension must never be reactivated.
        if (!in_array($current['status'] ?? '', ['inprocess','active'], true) || ($current['module'] ?? '') !== 'VMRobot') {
            return ['complete' => true, 'changed' => false];
        }
        $changed = false;
        if (($current['status'] ?? '') === 'inprocess' && $this->getMachineId(false) !== '') {
            $ok = \Services::change_status((int)$this->service['id'], 'active',
                ['apply_on_module' => false, 'module_completed' => true, 'notify' => false]);
            if (!$ok) throw new Exception('Kabul edilen kurulum WISECP durumuna kaydedilemedi.');
            $this->recordEvent('provisioning.active', true, ['machine_id' => $this->getMachineId()]);
            $changed = true;
        }
        if ($ready && ($this->options['vmrobot_provisioning']['state'] ?? '') !== 'ready') {
            $this->options['vmrobot_provisioning']['state'] = 'ready';$this->persistOptions();
            $this->recordEvent('provisioning.ready', true, ['machine_id' => $this->getMachineId()]);
        }
        return ['complete' => $ready, 'changed' => $changed];
    }

}
