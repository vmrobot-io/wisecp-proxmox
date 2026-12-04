<?php
namespace VMRobotCheckout;

/** Public checkout data contains only eligible template identifiers and labels. */
final class Catalog
{
    public static function defaultRows(): array
    {
        return [];
    }

    /**
     * Panel 1.5–1.6.25 şablon indirme/hazır olma durumlarını kontrol eder.
     * İndirilen, bekleyen, iptal edilen, başarısız veya pasif şablonlar listelenmez.
     */
    public static function isRowAvailable(array $row): bool
    {
        foreach (['is_active', 'isActive', 'active', 'enabled'] as $flag) {
            if (array_key_exists($flag, $row) && in_array($row[$flag], [false, 0, '0', 'false'], true)) {
                return false;
            }
        }
        foreach (['is_ready', 'isReady', 'ready', 'is_available', 'available'] as $flag) {
            if (array_key_exists($flag, $row) && $row[$flag] !== null && in_array($row[$flag], [false, 0, '0', 'false'], true)) {
                return false;
            }
        }
        $blockedStatuses = [
            'downloading', 'pending', 'queued', 'installing', 'syncing', 'preparing',
            'failed', 'error', 'cancelled', 'canceled', 'incomplete', 'deleting',
            'unavailable', 'disabled', 'inactive', 'broken',
        ];
        foreach (['status', 'download_status', 'downloadStatus', 'state', 'sync_status', 'syncStatus'] as $statusKey) {
            if (isset($row[$statusKey]) && is_string($row[$statusKey]) && trim($row[$statusKey]) !== '') {
                if (in_array(strtolower(trim($row[$statusKey])), $blockedStatuses, true)) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function positiveInt(array $row, array $keys, int $multiplier = 1): int
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_numeric($row[$key]) && (float)$row[$key] > 0) {
                return (int)round((float)$row[$key] * $multiplier);
            }
        }
        return 0;
    }

    public static function rows(array $response, string $connection): array
    {
        if (empty($response['success'])) throw new \RuntimeException('Kurulum seçenekleri şu anda alınamıyor. Lütfen tekrar deneyin.');
        $data=$response['data']??[]; $rows=$data['entries']??$data['templates']??$data['data']??$data; if(!is_array($rows))$rows=[]; $out=[];
        $appDict=[
            'aapanel'=>'aaPanel','aa-panel'=>'aaPanel',
            'cpanel'=>'cPanel',
            'docker'=>'Docker',
            'fastpanel'=>'FastPanel','fast-panel'=>'FastPanel',
            'grafana'=>'Grafana',
            'ispmanager'=>'ISPmanager','isp-manager'=>'ISPmanager',
            'mysql'=>'MySQL',
            'n8n'=>'n8n',
            'nginx'=>'Nginx',
            'nodejs'=>'Node.js','node'=>'Node.js',
            'openvpn'=>'OpenVPN',
            'plesk'=>'Plesk',
            'pterodactyl'=>'Pterodactyl',
            'teamspeak'=>'TeamSpeak',
            'wireguard'=>'WireGuard',
            'wordpress'=>'WordPress','wp'=>'WordPress',
            'ispconfig'=>'ISPConfig','isp-config'=>'ISPConfig',
            'cloudpanel'=>'CloudPanel','cloud-panel'=>'CloudPanel',
            'cyberpanel'=>'CyberPanel','cyber-panel'=>'CyberPanel',
            'directadmin'=>'DirectAdmin','direct-admin'=>'DirectAdmin',
            'uptime-kuma'=>'Uptime Kuma','uptimekuma'=>'Uptime Kuma',
            'postgresql'=>'PostgreSQL','postgres'=>'PostgreSQL',
            'redis'=>'Redis',
            'mongodb'=>'MongoDB','mongo'=>'MongoDB',
            'mailcow'=>'Mailcow',
            'gitlab'=>'GitLab',
            'nextcloud'=>'Nextcloud',
            'portainer'=>'Portainer'
        ];
        foreach ($rows as $row) {
            if (!is_array($row) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',(string)($row['id']??''))) continue;
            $bound=(string)($row['connection_id']??$row['connectionId']??$row['proxmox_connection_id']??'');
            if ($bound!=='' && $connection!=='' && strcasecmp($bound,$connection)!==0) continue;
            if (!self::isRowAvailable($row)) continue;
            $name=trim((string)($row['name']??$row['title']??'')); if ($name==='') continue;
            $family='Linux';$kind='os';$icon='linux';
            $iconUrl=!empty($row['template_icon_url'])?(string)$row['template_icon_url']:'';
            $cleanName=$name;

            if (preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $name, $appMatches)) {
                $appSlug = strtolower($appMatches[1]);
                $kind = 'app';
                $slugNoSep = str_replace(['-', '_'], '', $appSlug);
                $family = $appDict[$appSlug] ?? $appDict[$slugNoSep] ?? ucfirst(str_replace(['-', '_'], ' ', $appMatches[1]));
                $icon = $appSlug;
                $cleanName = $family;
            } elseif (in_array(strtolower((string)($row['type']??$row['kind']??$row['category']??'')),['application','app','marketplace'],true)
                || in_array($row['is_application']??$row['isApplication']??false,[true,1,'1'],true)) {
                $kind = 'app';
                $rawFam = (string)($row['application_name']??$row['applicationName']??$name);
                if (preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $rawFam, $afm)) {
                    $slug = strtolower($afm[1]);
                    $family = $appDict[$slug] ?? $appDict[str_replace(['-', '_'], '', $slug)] ?? ucfirst($afm[1]);
                } else {
                    $family = $rawFam;
                }
                $icon = strtolower(preg_replace('/[^a-z0-9]/i', '', $family));
                $cleanName = $family;
            } else {
                $os=['windows'=>'Windows','ubuntu'=>'Ubuntu','debian'=>'Debian','almalinux'=>'AlmaLinux','rocky'=>'Rocky Linux','freebsd'=>'FreeBSD','centos'=>'CentOS','oracle'=>'Oracle Linux','proxmox'=>'Proxmox','esxi'=>'VMware Esxi','fedora'=>'Fedora','opensuse'=>'openSUSE','arch'=>'Arch Linux'];
                foreach ($os as $needle=>$title) {
                    if (stripos($name,$needle)!==false) {$family=$title;$icon=$needle;break;}
                }
                foreach ($appDict as $needle=>$title) {
                    if (stripos($name,$needle)!==false) {
                        $family=$title;
                        $icon=$needle;
                        $kind='app';
                        $cleanName=$title;
                        break;
                    }
                }
            }

            if ($kind === 'app' && preg_match('/^(?:vmrobot-)?app-([a-z0-9_-]+)$/i', $cleanName, $cm)) {
                $cleanName = $family;
            }

            $minCores = self::positiveInt($row, ['min_cores', 'minCores', 'min_cpu', 'minCpu', 'minimum_cores', 'minimumCores']);
            $minMemMb = self::positiveInt($row, ['min_memory_mb', 'minMemoryMb', 'min_ram_mb', 'minRamMb', 'minimum_memory_mb', 'minimumMemoryMb']);
            if ($minMemMb === 0) {
                $minMemMb = self::positiveInt($row, ['min_memory_gb', 'minMemoryGb', 'min_ram_gb', 'minRamGb'], 1024);
            }
            $minDiskGb = self::positiveInt($row, ['min_disk_gb', 'minDiskGb', 'min_storage_gb', 'minStorageGb', 'minimum_disk_gb', 'minimumDiskGb']);

            $out[]=[
                'id'=>strtolower($row['id']),
                'name'=>function_exists('mb_substr')?mb_substr($cleanName,0,150):substr($cleanName,0,150),
                'family'=>$family,
                'icon'=>$icon,
                'icon_url'=>$iconUrl,
                'kind'=>$kind,
                'min_cores'=>$minCores,
                'min_memory_mb'=>$minMemMb,
                'min_disk_gb'=>$minDiskGb,
                'default'=>in_array($row['is_default']??false,[true,1,'1'],true)||in_array($row['default']??false,[true,1,'1'],true)
            ];
        }
        $hostingOrder = [
            'cpanel' => 1,
            'plesk' => 2,
            'directadmin' => 3,
            'cyberpanel' => 4,
            'cloudpanel' => 5,
            'aapanel' => 6,
            'fastpanel' => 7,
            'ispmanager' => 8,
            'ispconfig' => 9
        ];
        usort($out, static function ($a, $b) use ($hostingOrder) {
            if ($a['kind'] !== $b['kind']) {
                return $a['kind'] === 'os' ? -1 : 1;
            }
            if ($a['kind'] === 'app') {
                $aClean = preg_replace('/[^a-z0-9]/', '', strtolower((string)$a['family']));
                $bClean = preg_replace('/[^a-z0-9]/', '', strtolower((string)$b['family']));
                $aRank = $hostingOrder[$aClean] ?? 999;
                $bRank = $hostingOrder[$bClean] ?? 999;
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return $out;
    }

    /**
     * Şablonun minimum kaynak gereksinimlerini ürünün tanımlı kaynaklarıyla karşılaştırır.
     */
    public static function meetsResources(array $row, array $resources): ?string
    {
        $cores    = (int)($resources['cores'] ?? 0);
        $memoryMb = (int)($resources['memory_mb'] ?? 0);
        $diskGb   = (int)($resources['disk_gb'] ?? 0);

        $missing = [];
        $minCores = (int)($row['min_cores'] ?? 0);
        $minMem   = (int)($row['min_memory_mb'] ?? 0);
        $minDisk  = (int)($row['min_disk_gb'] ?? 0);

        if ($cores > 0 && $minCores > 0 && $cores < $minCores) {
            $missing[] = 'en az ' . $minCores . ' vCPU';
        }
        if ($memoryMb > 0 && $minMem > 0 && $memoryMb < $minMem) {
            $ramLabel = ($minMem % 1024 === 0) ? ((int)($minMem / 1024) . ' GB RAM') : ($minMem . ' MB RAM');
            $missing[] = 'en az ' . $ramLabel;
        }
        if ($diskGb > 0 && $minDisk > 0 && $diskGb < $minDisk) {
            $missing[] = 'en az ' . $minDisk . ' GB disk';
        }

        if (empty($missing)) {
            return null;
        }
        $name = trim((string)($row['name'] ?? 'Seçilen şablon'));
        return $name . ' için bu paketin kaynakları yetersiz (' . implode(', ', $missing) . ' gerekir).';
    }

    /**
     * Ürün kaynaklarının karşılamadığı şablonları listeden eler.
     */
    public static function filterForResources(array $rows, array $resources): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($resources): bool {
            return self::meetsResources($row, $resources) === null;
        }));
    }

    public static function selected(array $rows, string $value, string $default=''): string
    {
        foreach ([$value,$default] as $candidate) foreach ($rows as $row) if ($candidate!=='' && strcasecmp($row['id'],$candidate)===0) return $row['id'];
        foreach ($rows as $row) if ($row['default']) return $row['id'];
        return $rows[0]['id']??'';
    }

    public static function render(array $rows, string $field, string $value='', string $default='', string $native='', string $hostnameField='', string $hostnameValue='', string $passwordField='', string $passwordValue=''): string
    {
        if (empty($rows)) {
            $rows = self::defaultRows();
        }

        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $selected=self::selected($rows,$value,$default);$options='';
        foreach ($rows as $row) $options.='<option value="'.$esc($row['id']).'"'.($row['id']===$selected?' selected':'').'>'.$esc($row['name']).'</option>';
        $config=json_encode(['rows'=>$rows,'native'=>$native],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);

        $html='';

        // 1. Sunucu Yapılandırması (Ana Bilgisayar Adı & Root Şifresi)
        if ($hostnameField!=='' || $passwordField!=='') {
            $html.='<div class="card vmrc-card-section" data-vmrc-server>'
                .'<div class="card-body p-4">'
                .'<div class="vmrc-section-header">'
                .'<div class="vmrc-header-left">'
                .'<span class="vmrc-icon-disc"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="6.01" y1="6" y2="6"/><line x1="6" x2="6.01" y1="18" y2="18"/></svg></span>'
                .'<div>'
                .'<h2 class="h6 fw-semibold mb-0">Sunucu Yapılandırması</h2>'
                .'<p class="fs-8 text-body-secondary mb-0">Sunucunuzun ana makine adı ve root erişim parolasını belirleyin.</p>'
                .'</div>'
                .'</div>'
                .'<button type="button" class="btn btn-sm btn-outline-secondary vmrc-btn-autofill" data-vmrc-autofill>'
                .'<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3Z"/></svg>'
                .' <span>Otomatik Doldur</span>'
                .'</button>'
                .'</div>'
                .'<div class="vmrc-form-grid mt-3">';

            if ($hostnameField!=='') {
                $html.='<div class="vmrc-form-group">'
                    .'<label class="vmrc-field-label">Ana Bilgisayar Adı (Hostname) <span class="text-danger">*</span></label>'
                    .'<div class="vmrc-input-group">'
                    .'<span class="vmrc-input-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/></svg></span>'
                    .'<input type="text" class="form-control vmrc-input" name="'.$esc($hostnameField).'" value="'.$esc($hostnameValue).'" placeholder="srv1.alanadiniz.com" autocomplete="off" data-vmrc-hostname maxlength="63">'
                    .'</div>'
                    .'<div class="form-text fs-8 text-muted">Yalnızca harf, rakam, nokta (.) ve tire (-) içerebilir (Örn: srv1.alanadiniz.com).</div>'
                    .'<div class="vmrc-feedback invalid-feedback" data-vmrc-host-feedback style="display:none;"></div>'
                    .'</div>';
            }

            if ($passwordField!=='') {
                $html.='<div class="vmrc-form-group">'
                    .'<label class="vmrc-field-label">Root Şifresi <span class="text-danger">*</span></label>'
                    .'<div class="vmrc-input-group">'
                    .'<span class="vmrc-input-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>'
                    .'<input type="password" class="form-control vmrc-input vmrc-password-input" name="'.$esc($passwordField).'" value="'.$esc($passwordValue).'" placeholder="Güçlü bir şifre girin" autocomplete="new-password" data-vmrc-password maxlength="64">'
                    .'<button type="button" class="vmrc-btn-eye" data-vmrc-toggle-password aria-label="Şifreyi Göster/Gizle">'
                    .'<svg class="vmrc-eye-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>'
                    .'</button>'
                    .'</div>'
                    .'<div class="form-text fs-8 text-muted">En az 8 karakter; büyük harf, küçük harf, rakam ve sembol.</div>'
                    .'<div class="vmrc-feedback invalid-feedback" data-vmrc-pass-feedback style="display:none;"></div>'
                    .'</div>';
            }

            $html.='</div></div></div>';
        }

        // 2. İşletim Sistemi ve Uygulamalar Bölümü (Sunucu Lokasyonu tamamen kaldırıldı)
        $html.='<div class="card vmrc-card-section vmrc" data-vmrc>'
            .'<div class="card-body p-4">'
            .'<div class="vmrc-section-header">'
            .'<div class="vmrc-header-left">'
            .'<span class="vmrc-icon-disc"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="3" rx="2"/><line x1="8" x2="16" y1="21" y2="21"/><line x1="12" x2="12" y1="17" y2="21"/></svg></span>'
            .'<div>'
            .'<h2 class="h6 fw-semibold mb-0">İşletim Sistemi ve Sürüm</h2>'
            .'<p class="fs-8 text-body-secondary mb-0">Sunucunuz için otomatik kurulacak dağıtım ve sürümü seçin.</p>'
            .'</div>'
            .'</div>'
            .'<div data-vmrc-tabs-slot></div>'
            .'</div>'
            .'<label class="vmrc-fallback">İşletim Sistemi / Uygulama<select data-vmrc-native name="'.$esc($field).'"'.(!$rows?' disabled':'').'>'.$options.'</select></label>'
            .'<div data-vmrc-ui></div>'
            .(!$rows?'<p class="vmrc-empty">Bu bağlantıda kurulabilir şablon bulunamadı.</p>':'')
            .'<script type="application/json" data-vmrc-data>'.$config.'</script>'
            .'</div></div>'
            .'<style>'.file_get_contents(__DIR__.'/checkout.css').'</style>'
            .'<script>'.file_get_contents(__DIR__.'/checkout.js').'</script>';

        return $html;
    }
}
