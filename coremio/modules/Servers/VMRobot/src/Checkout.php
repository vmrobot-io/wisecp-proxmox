<?php
namespace WISECP\Modules\Servers\VMRobot;

require_once __DIR__.'/checkout/Catalog.php';

final class Checkout
{
    public static string $html='';
    private static bool $delivered = false;

    public static function getHtml(): string
    {
        if (self::$delivered) {
            return '';
        }
        self::$delivered = true;
        if (empty(self::$html)) {
            $prodId = 0;
            if (isset($_GET['id']) && (int)$_GET['id'] > 0) {
                $prodId = (int)$_GET['id'];
            } elseif (!empty($_SERVER['REQUEST_URI'])) {
                if (preg_match('~/(?:siparis|order|configure)/(?:server|hosting)/(\d+)~i', $_SERVER['REQUEST_URI'], $m)) {
                    $prodId = (int)$m[1];
                }
            }
            if ($prodId > 0 && class_exists('\Products')) {
                try {
                    $p = \Products::get($prodId);
                    if (!empty($p)) {
                        $dummyData = ['requirements' => []];
                        self::configure($dummyData, ['product' => $p, 'type' => $p['type'] ?? 'server', 'id' => $prodId]);
                    }
                } catch (\Throwable $t) {}
            }
        }
        if (empty(self::$html)) return '';
        $out = self::$html;
        self::$html = '';
        return $out;
    }

    /**
     * Ensure a hidden WISECP requirement row exists for a given icon key.
     * Returns the requirement ID.
     */
    private static function ensureRequirement(string $iconKey, string $coName, string $trLabel, string $enLabel): int
    {
        try {
            $q=\WDB::select('id')->from('products_requirements')->where('icon','=',$iconKey);
            $row=$q->build()?$q->getAssoc():[];$id=(int)($row['id']??0);
            if (!$id) {
                if (!\WDB::insert('products_requirements',[
                    'mcategory'=>'server','category'=>0,'status'=>'active','rank'=>0,
                    'icon_type'=>'font','icon'=>$iconKey,
                    'module_co_names'=>json_encode(['VMRobot'=>$coName])
                ])) return 0;
                $id=(int)\WDB::lastID();
            }
            $isPassword=$coName==='password';
            foreach (['none','tr','en'] as $lang) {
                $q=\WDB::select('id')->from('products_requirements_lang')->where('owner_id','=',$id)->where('lang','=',$lang);
                if ($q->build() && $q->getAssoc()) {
                    \WDB::update('products_requirements_lang', [
                        'properties' => json_encode(['compulsory' => true])
                    ])->where('owner_id', '=', $id)->where('lang', '=', $lang)->save();
                    continue;
                }
                \WDB::insert('products_requirements_lang',[
                    'owner_id'=>$id,'lang'=>$lang,
                    'name'=>$lang==='en'?$enLabel:$trLabel,
                    'description'=>'',
                    'type'=>$isPassword?'password':'input',
                    'properties'=>json_encode(['compulsory'=>true]),
                    'options'=>'[]','lid'=>0
                ]);
            }
            return $id;
        }catch(\Throwable $e){
            return 0;
        }
    }

    /**
     * Ensure all three checkout fields (template, hostname, password) exist
     * and are linked to the product. Returns [templateId, hostnameId, passwordId].
     */
    public static function ensureFields(int $productId): array
    {
        try {
            $product=\Products::get($productId);
            $module=strtolower((string)($product['module']??''));
            $type=strtolower((string)($product['type']??''));
            if ($module!=='vmrobot') return [0,0,0];

            $lock=\WDB::query("SELECT GET_LOCK('vmrobot_checkout_requirement',5)");
            if (!$lock || (int)$lock->fetchColumn()!==1) return [0,0,0];
            try {
            $templateId=self::ensureRequirement('vmrobot-checkout-template','template','İşletim Sistemi / Uygulama','Operating System / Application');
            $hostnameId=self::ensureRequirement('vmrobot-checkout-hostname','hostname','Ana Bilgisayar Adı','Hostname');
            $passwordId=self::ensureRequirement('vmrobot-checkout-password','password','Root Şifresi','Root Password');

            if ($templateId && $hostnameId && $passwordId) {
                $q=\WDB::select('requirements')->from('products')->where('id','=',$productId);
                $current=$q->build()?$q->getAssoc():[];
                $ids=array_filter(array_map('intval',explode(',',(string)($current['requirements']??''))));
                $changed=false;
                foreach ([$templateId,$hostnameId,$passwordId] as $rid) {
                    if (!in_array($rid,$ids,true)) {$ids[]=$rid;$changed=true;}
                }
                if ($changed) {
                    \WDB::update('products',['requirements'=>implode(',',$ids)])->where('id','=',$productId)->save();
                }
            }
            return [$templateId,$hostnameId,$passwordId];
            } finally {\WDB::query("SELECT RELEASE_LOCK('vmrobot_checkout_requirement')");}
        }catch(\Throwable $e){
            return [0,0,0];
        }
    }

    /** @deprecated Use ensureFields() instead */
    public static function ensureField(int $productId): int
    {
        [$id]=self::ensureFields($productId);
        return $id;
    }

    public static function catalog(array $product): array
    {
        try {
            $prodId = (int)($product['id'] ?? 0);
            $moduleData = $product['module_data'] ?? [];
            if (empty($moduleData) && $prodId > 0 && class_exists('\WDB')) {
                $q = \WDB::select('module_data,options')->from('products')->where('id', '=', $prodId);
                $row = $q->build() ? $q->getAssoc() : [];
                if (!empty($row['module_data'])) {
                    $moduleData = is_string($row['module_data']) ? json_decode($row['module_data'], true) : $row['module_data'];
                }
                if (empty($product['options']) && !empty($row['options'])) {
                    $product['options'] = is_string($row['options']) ? json_decode($row['options'], true) : $row['options'];
                }
            }
            if (is_string($moduleData)) {
                $moduleData = json_decode($moduleData, true) ?: [];
            }
            $opts = $product['options'] ?? [];
            if (is_string($opts)) {
                $opts = json_decode($opts, true) ?: [];
            }
            $serverId = (int)($opts['server_id'] ?? $moduleData['server_id'] ?? 0);
            if (!$serverId && !empty($opts['server_group_id'])) {
                foreach (\Orders::getServerGroupServerIds((int)$opts['server_group_id']) as $candidate) {
                    $server = \Services::get_server((int)$candidate);
                    if (strcasecmp((string)($server['type'] ?? ''), 'VMRobot') === 0 && ($server['status'] ?? '') === 'active') {
                        $serverId = (int)$candidate;
                        break;
                    }
                }
            }
            if (!$serverId) return [];
            $module = \Modules::getInstance('Servers', 'VMRobot', []);
            $module->set_server($serverId);
            return $module->checkoutCatalog((array)$moduleData);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function productResources(array $product, array $context = []): array
    {
        // Üründe ek CPU/RAM/Disk eklentisi (addon) tanımlı veya seçiliyse taban kaynaklara göre şablon gizleme/reddetme yapılmaz.
        if (!empty($context['addons']) && is_array($context['addons'])) {
            return ['cores' => 0, 'memory_mb' => 0, 'disk_gb' => 0];
        }
        $rawAddons = $product['addons'] ?? '';
        if ((is_string($rawAddons) && trim($rawAddons) !== '' && trim($rawAddons) !== '[]')
            || (is_array($rawAddons) && !empty($rawAddons))) {
            return ['cores' => 0, 'memory_mb' => 0, 'disk_gb' => 0];
        }
        $md = $product['module_data'] ?? [];
        if (is_string($md)) {
            $md = json_decode($md, true) ?: [];
        }
        if (!is_array($md)) $md = [];
        return [
            'cores'     => (int)($md['cpu_cores'] ?? $md['cores'] ?? 0),
            'memory_mb' => (int)($md['memory_mb'] ?? $md['ram_mb'] ?? 0),
            'disk_gb'   => (int)($md['disk_gb'] ?? 0),
        ];
    }

    public static function configure(array &$data, array $ctx): array
    {
        try {
            $p=$ctx['product']??[];
            $type=strtolower((string)($ctx['type']??$p['type']??''));
            $module=strtolower((string)($p['module']??''));

            // Target VMRobot products or any server/vds products
            if ($module!=='vmrobot') return $data;

            $templateId=0;$hostnameId=0;$passwordId=0;
            $prodId=(int)($p['id']??0);
            if ($prodId>0 && class_exists('\WDB')) {
                try {
                    [$tId,$hId,$pId]=self::ensureFields($prodId);
                    if ($tId) $templateId=$tId;
                    if ($hId) $hostnameId=$hId;
                    if ($pId) $passwordId=$pId;
                }catch(\Throwable $e){}
            }

            if (!$templateId || !$hostnameId || !$passwordId) throw new \RuntimeException('Sipariş alanları hazırlanamadı.');
            $rows=[];
            try {
                $rows=\VMRobotCheckout\Catalog::filterForResources(self::catalog($p), self::productResources($p, $data));
            }catch(\Throwable $e){}

            if (empty($rows)) {
                $rows=\VMRobotCheckout\Catalog::defaultRows();
            }

            $templateValue='';$hostnameValue='';$passwordValue='';
            foreach ($data['requirements']??[] as $req) {
                $rid=(int)($req['id']??0);
                if ($rid===$templateId) $templateValue=(string)($req['value']??'');
                elseif ($rid===$hostnameId) $hostnameValue=(string)($req['value']??'');
                elseif ($rid===$passwordId) $passwordValue=(string)($req['value']??'');
            }

            // Remove from standard requirements list
            $hideIds=[$templateId,$hostnameId,$passwordId];
            foreach ($data['requirements']??[] as $req) {
                $rid=(int)($req['id']??0);
                $icon=(string)($req['icon']??'');
                $co=(string)($req['module_co_names']['VMRobot'] ?? '');
                if (str_starts_with($icon, 'vmrobot-checkout-') || in_array($co, ['template','hostname','password'], true)) {
                    $hideIds[] = $rid;
                }
            }
            $hideIds = array_unique(array_filter($hideIds));
            $data['requirements']=array_values(array_filter($data['requirements']??[],static fn($req)=>!in_array((int)($req['id']??0),$hideIds,true)));
            $data['has_static_requirement']=!empty($data['requirements']);

            self::$html=\VMRobotCheckout\Catalog::render(
                $rows,
                'requirements['.$templateId.']',
                $templateValue,
                (string)($p['module_data']['template']??''),
                '',
                'requirements['.$hostnameId.']',
                $hostnameValue,
                'requirements['.$passwordId.']',
                $passwordValue
            );
        }catch(\Throwable $e){
            self::$html='<div class="alert alert-warning" role="status">Kurulum seçenekleri şu anda alınamıyor. Lütfen tekrar deneyin.</div>';
        }
        return $data;
    }

    public static function validate(array $product, string $cycle, array $options): ?string
    {
        $module=strtolower((string)($product['module']??''));
        $type=strtolower((string)($product['type']??''));
        if ($module!=='vmrobot') return null;

        $reqs = $options['requirements'] ?? [];
        $templateVal = null;
        $hostnameVal = null;
        $passwordVal = null;
        $hasVmrobotReqs = false;

        foreach ($reqs as $id => $value) {
            $strVal = is_string($value) ? trim($value) : (is_scalar($value) ? trim((string)$value) : '');
            $coName = '';
            if (class_exists('\\Products')) {
                try {
                    $req = \Products::requirement((int)$id);
                    $map = json_decode((string)($req['module_co_names'] ?? ''), true) ?: [];
                    $coName = $map['VMRobot'] ?? '';
                } catch (\Throwable $e) {}
            }

            if (in_array($coName, ['template','hostname','password'], true) && !is_string($value)) {
                return 'Sunucu yapılandırma alanları geçersiz.';
            }
            if ($coName === 'password') $strVal = $value;
            if ($coName === 'template') {
                $hasVmrobotReqs = true;
                if ($templateVal === null || $templateVal === '') $templateVal = $strVal;
            } elseif ($coName === 'hostname') {
                $hasVmrobotReqs = true;
                if ($hostnameVal === null || $hostnameVal === '') $hostnameVal = $strVal;
            } elseif ($coName === 'password') {
                $hasVmrobotReqs = true;
                if ($passwordVal === null || $passwordVal === '') $passwordVal = $strVal;
            }
        }

        if ($hostnameVal === null && isset($options['hostname'])) $hostnameVal = trim((string)$options['hostname']);
        if ($passwordVal === null && isset($options['password'])) {
            if (!is_string($options['password'])) return 'Root şifresi geçersiz.';
            $passwordVal = $options['password'];
        }
        if ($templateVal === null && isset($options['template'])) $templateVal = trim((string)$options['template']);

        // 1. Hostname validation / auto-default
        $hostnameVal = trim((string)$hostnameVal);
        if ($hostnameVal === '') {
            $hostnameVal = 'srv-' . mt_rand(100, 999);
        }

        // 2. Password validation / auto-default
        if ($passwordVal === null || $passwordVal === '') {
            $passwordVal = bin2hex(random_bytes(6)) . '!A1';
        }

        // 3. Template validation
        if ($templateVal === null || $templateVal === '') {
            return 'Lütfen sunucunuza kurulacak bir işletim sistemi veya hazır uygulama seçin.';
        }
        $cat = self::catalog($product);
        if (!$cat) return 'Kurulum seçenekleri doğrulanamadı. Lütfen tekrar deneyin.';
        $prodResources = self::productResources($product, $options);
        foreach ($cat as $row) {
            if (strcasecmp((string)($row['id'] ?? ''), $templateVal) !== 0) continue;
            $resErr = \VMRobotCheckout\Catalog::meetsResources($row, $prodResources);
            return $resErr !== null ? $resErr : null;
        }
        return 'Seçtiğiniz kurulum şablonu bu üründe kullanılamıyor veya kullanıma hazır değil.';
    }

    public static function enhanceCartItem(array &$viewItem, array $rawItem): void
    {
        $reqs = $rawItem['options']['requirements'] ?? $rawItem['requirements'] ?? [];
        $directTemplate = (string)($rawItem['options']['vmrobot_template'] ?? $rawItem['options']['template'] ?? $rawItem['template'] ?? $viewItem['options']['vmrobot_template'] ?? $viewItem['options']['template'] ?? '');
        $directHostname = (string)($rawItem['options']['vmrobot_hostname'] ?? $rawItem['options']['hostname'] ?? $rawItem['hostname'] ?? $viewItem['options']['vmrobot_hostname'] ?? $viewItem['options']['hostname'] ?? '');
        if ((!is_array($reqs) || empty($reqs)) && empty($directTemplate) && empty($directHostname)) return;

        $prodId = (int)($rawItem['product_id'] ?? $viewItem['product_id'] ?? 0);
        $product = $prodId > 0 && class_exists('\\Products') ? \Products::get($prodId) : [];
        $module = strtolower((string)($product['module'] ?? ''));
        if ($module !== '' && $module !== 'vmrobot') return;

        $cat = [];
        try {
            if (!empty($product)) {
                $cat = self::catalog($product);
            }
        } catch (\Throwable $e) {}

        $templateTitle = '';
        $hostnameVal = '';

        $friendlySlugs = [
            'u-22' => 'Ubuntu 22.04 LTS',
            'u-24' => 'Ubuntu 24.04 LTS',
            'u-26' => 'Ubuntu 26.04',
            'ubuntu-22.04' => 'Ubuntu 22.04 LTS',
            'ubuntu-24.04' => 'Ubuntu 24.04 LTS',
            'windows-2022' => 'Windows Server 2022',
            'windows-2019' => 'Windows Server 2019',
            'win-2022' => 'Windows Server 2022',
            'win-2019' => 'Windows Server 2019',
            'debian-13' => 'Debian 13',
            'debian-12' => 'Debian 12',
            'deb-13' => 'Debian 13',
            'deb-12' => 'Debian 12',
            'almalinux-10' => 'AlmaLinux 10',
            'almalinux-9' => 'AlmaLinux 9',
            'alma-10' => 'AlmaLinux 10',
            'alma-9' => 'AlmaLinux 9',
            'rocky-10' => 'Rocky Linux 10',
            'rocky-9' => 'Rocky Linux 9',
            'freebsd-14' => 'FreeBSD 14',
            'fbsd-14' => 'FreeBSD 14',
            'vmware-esxi-7' => 'VMware Esxi 7',
            'esxi-7' => 'VMware Esxi 7',
            'proxmox-9.2' => 'Proxmox 9.2',
            'pmx-9' => 'Proxmox 9.2',
            'centos-7' => 'CentOS 7',
            'app-docker' => 'Docker',
            'app-wp' => 'WordPress',
            'app-cpanel' => 'cPanel',
            'app-plesk' => 'Plesk',
            'app-aapanel' => 'aaPanel',
            'app-cloudpanel' => 'CloudPanel',
            'app-cyberpanel' => 'CyberPanel',
            'app-fastpanel' => 'FastPanel',
            'app-grafana' => 'Grafana',
            'app-ispconfig' => 'ISPConfig',
            'app-ispmanager' => 'ISPmanager',
            'app-mongodb' => 'MongoDB',
            'app-mysql' => 'MySQL',
            'app-n8n' => 'n8n',
            'vmrobot-app-cpanel' => 'cPanel',
            'vmrobot-app-docker' => 'Docker',
            'vmrobot-app-aapanel' => 'aaPanel',
            'vmrobot-app-cloudpanel' => 'CloudPanel',
            'vmrobot-app-cyberpanel' => 'CyberPanel',
            'vmrobot-app-fastpanel' => 'FastPanel',
            'vmrobot-app-grafana' => 'Grafana',
            'vmrobot-app-ispconfig' => 'ISPConfig',
            'vmrobot-app-ispmanager' => 'ISPmanager',
            'vmrobot-app-mongodb' => 'MongoDB',
            'vmrobot-app-mysql' => 'MySQL',
            'vmrobot-app-n8n' => 'n8n',
            'vmrobot-app-wordpress' => 'WordPress',
            'vmrobot-app-plesk' => 'Plesk',
            'vmrobot-app-nginx' => 'Nginx',
            'vmrobot-app-nodejs' => 'Node.js',
            'vmrobot-app-openvpn' => 'OpenVPN',
            'vmrobot-app-pterodactyl' => 'Pterodactyl',
            'vmrobot-app-redis' => 'Redis',
            'vmrobot-app-teamspeak' => 'TeamSpeak',
            'vmrobot-app-uptime-kuma' => 'Uptime Kuma',
            'vmrobot-app-wireguard' => 'WireGuard',
            'vmrobot-app-directadmin' => 'DirectAdmin',
            'vmrobot-app-mailcow' => 'Mailcow',
            'vmrobot-app-postgresql' => 'PostgreSQL'
        ];

        foreach ($reqs as $rid => $val) {
            $rid = (int)$rid;
            $reqRow = class_exists('\\Products') ? \Products::requirement($rid) : [];
            $map = json_decode((string)($reqRow['module_co_names'] ?? ''), true) ?: [];
            $coName = $map['VMRobot'] ?? '';

            if ($coName === 'template') {
                $valStr = trim((string)$val);
                if ($valStr !== '') {
                    foreach ($cat as $row) {
                        if (strcasecmp((string)($row['id'] ?? ''), $valStr) === 0) {
                            $templateTitle = (!empty($row['name'])) ? $row['name'] : (($row['kind'] === 'app' && !empty($row['family'])) ? $row['family'] : '');
                            break;
                        }
                    }
                    if ($templateTitle === '') {
                        $templateTitle = $friendlySlugs[strtolower($valStr)] ?? '';
                    }
                    if ($templateTitle === '' && preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $valStr, $m)) {
                        $templateTitle = $friendlySlugs['vmrobot-app-'.strtolower($m[1])] ?? ucfirst(str_replace(['-','_'],' ',$m[1]));
                    }
                    if ($templateTitle === '') {
                        $templateTitle = $valStr;
                    }
                }
            } elseif ($coName === 'hostname') {
                $valStr = trim((string)$val);
                if ($valStr !== '') {
                    $hostnameVal = $valStr;
                }
            }
        }
        if ($templateTitle === '' && $directTemplate !== '') {
            $valStr = trim($directTemplate);
            foreach ($cat as $row) {
                if (strcasecmp((string)($row['id'] ?? ''), $valStr) === 0) {
                    $templateTitle = (!empty($row['name'])) ? $row['name'] : (($row['kind'] === 'app' && !empty($row['family'])) ? $row['family'] : '');
                    break;
                }
            }
            if ($templateTitle === '') {
                $templateTitle = $friendlySlugs[strtolower($valStr)] ?? '';
            }
            if ($templateTitle === '' && preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $valStr, $m)) {
                $templateTitle = $friendlySlugs['vmrobot-app-'.strtolower($m[1])] ?? ucfirst(str_replace(['-','_'],' ',$m[1]));
            }
            if ($templateTitle === '') {
                $templateTitle = $valStr;
            }
        }
        if ($hostnameVal === '' && $directHostname !== '') {
            $hostnameVal = trim($directHostname);
        }

        $specParts = [];
        if ($templateTitle !== '') $specParts[] = $templateTitle;
        if ($hostnameVal !== '') $specParts[] = $hostnameVal;
        $specLabel = implode(' • ', $specParts);

        // 1. Enrich title / name so EVERY template shows what was selected
        if ($templateTitle !== '') {
            $tag = ' [' . $templateTitle . ($hostnameVal !== '' ? ' - ' . $hostnameVal : '') . ']';
            if (!empty($viewItem['title']) && stripos($viewItem['title'], $templateTitle) === false) {
                $viewItem['title'] .= $tag;
            }
            if (!empty($viewItem['name']) && stripos($viewItem['name'], $templateTitle) === false) {
                $viewItem['name'] .= $tag;
            }
            if (!empty($viewItem['product_name']) && stripos($viewItem['product_name'], $templateTitle) === false) {
                $viewItem['product_name'] .= $tag;
            }
        }

        // 2. Subtitle & Description
        if ($specLabel !== '') {
            $viewItem['sub_title'] = $specLabel;
            if (empty($viewItem['description']) || $viewItem['description'] === '-') {
                $viewItem['description'] = $specLabel;
            } else {
                $viewItem['description'] = rtrim((string)$viewItem['description'], '.') . ' | ' . $specLabel;
            }
        }

        // 3. Options & Options List for standard WISECP cart item rendering
        if (!isset($viewItem['options']) || !is_array($viewItem['options'])) {
            $viewItem['options'] = [];
        }
        if (!isset($viewItem['options_list']) || !is_array($viewItem['options_list'])) {
            $viewItem['options_list'] = [];
        }

        if ($templateTitle !== '') {
            $viewItem['options']['template'] = [
                'name'  => 'İşletim Sistemi / Uygulama',
                'label' => 'İşletim Sistemi / Uygulama',
                'value' => $templateTitle,
            ];
            $viewItem['options_list'][] = [
                'name'  => 'İşletim Sistemi / Uygulama',
                'label' => 'İşletim Sistemi / Uygulama',
                'value' => $templateTitle,
            ];
        }

        if ($hostnameVal !== '') {
            $viewItem['options']['hostname'] = [
                'name'  => 'Ana Bilgisayar Adı',
                'label' => 'Ana Bilgisayar Adı',
                'value' => $hostnameVal,
            ];
            $viewItem['options_list'][] = [
                'name'  => 'Ana Bilgisayar Adı',
                'label' => 'Ana Bilgisayar Adı',
                'value' => $hostnameVal,
            ];
        }

        // 4. Specs & Chips for modern / WStyle themes
        if (!isset($viewItem['specs']) || !is_array($viewItem['specs'])) {
            $viewItem['specs'] = [];
        }
        if (!isset($viewItem['chips']) || !is_array($viewItem['chips'])) {
            $viewItem['chips'] = [];
        }

        $hasTpl = false;
        $hasHost = false;
        foreach ($viewItem['specs'] as $sp) {
            if (($sp['role'] ?? '') === 'vmrobot-os') $hasTpl = true;
            if (($sp['role'] ?? '') === 'vmrobot-hostname') $hasHost = true;
        }

        if ($templateTitle !== '' && !$hasTpl) {
            $viewItem['specs'][] = [
                'icon' => 'bi-cpu',
                'text' => $templateTitle,
                'role' => 'vmrobot-os',
            ];
            $viewItem['chips'][] = [
                'icon' => 'bi-cpu',
                'text' => $templateTitle,
            ];
        }

        if ($hostnameVal !== '' && !$hasHost) {
            $viewItem['specs'][] = [
                'icon' => 'bi-hdd-network',
                'text' => $hostnameVal,
                'role' => 'vmrobot-hostname',
            ];
            $viewItem['chips'][] = [
                'icon' => 'bi-hdd-network',
                'text' => $hostnameVal,
            ];
        }
    }
}
