<?php
/**
 * VMRobot WISECP v5 Management Dashboard
 * Netiyo / Gilroy / Solar Icons Ultra Premium Theme
 *
 * @var \WISECP\Modules\Servers\VMRobot $module
 */

use WISECP\Modules\Servers\VMRobot\Helpers;

// Escape script delimiters as well as quotes in browser context values.
$vmrJson = static function ($value) {
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
};

$data           = $module->dashboard_data();
$state          = $data['state'] ?? [];
$showAdminBind  = !empty($data['is_admin']) && empty($data['machine_id']);
$isProvisioning = !($state['can_manage'] ?? false) && !$showAdminBind;
$vmName         = htmlspecialchars($module->options['domain'] ?? $module->service['name'] ?? 'Virtual Server');
$ip             = htmlspecialchars($state['ip'] ?? 'Atanmadı', ENT_QUOTES, 'UTF-8');
$status         = htmlspecialchars($state['status'] ?? 'unknown');
try {
    $cores  = (int)($data['machine']['cores'] ?? ($module->get_limit('cpu_limit') ?: 2));
    $ramMb  = (int)($data['machine']['memory_mb'] ?? ($module->get_limit('memory_limit') ?: 2048));
    $ramGb  = round($ramMb / 1024, 1);
    $diskGb = (int)($data['machine']['disk_gb'] ?? ($module->get_limit('disk_limit') ?: 40));
} catch (\Throwable $_) {
    $cores  = (int)($data['machine']['cores'] ?? 2);
    $ramGb  = round(((int)($data['machine']['memory_mb'] ?? 2048)) / 1024, 1);
    $diskGb = (int)($data['machine']['disk_gb'] ?? 40);
}
$vmid           = htmlspecialchars($data['machine']['vmid'] ?? $module->options['config']['vmid'] ?? $module->service['id'] ?? '100');
$node           = htmlspecialchars($data['machine']['node'] ?? 'Atanmadı', ENT_QUOTES, 'UTF-8');
$gateway        = htmlspecialchars($data['machine']['gateway'] ?? 'Atanmadı', ENT_QUOTES, 'UTF-8');
$rootPassword   = $data['root_password'] ?? '';
$templates      = $data['templates'] ?? [];
$reinstallTemplates = $data['reinstall_templates'] ?? [];
$rawOsName      = $data['machine']['template_name']
    ?? $data['machine']['templateName']
    ?? $data['machine']['os_name']
    ?? $module->options['config']['template_name']
    ?? $module->options['config']['os_name']
    ?? '';

if (empty($rawOsName) && !empty($templates)) {
    $tplId = (string)($data['machine']['template_id'] ?? $module->options['config']['template_id'] ?? '');
    foreach ($templates as $t) {
        if ((string)($t['id'] ?? '') === $tplId) {
            $rawOsName = $t['name'] ?? '';
            break;
        }
    }
}
if (empty($rawOsName)) {
    $rawOsName = 'Linux';
}
$osInfo = Helpers::detectOsInfo($rawOsName, $module->url);
$isWindows = ($osInfo['family'] === 'windows') || stripos($rawOsName, 'win') !== false || !empty($module->options['config']['is_windows']);
$defaultUser = $isWindows ? 'Administrator' : 'root';
$access = is_array($data['access'] ?? null)
    ? $data['access']
    : Helpers::resolveAccessEndpoint($data['machine'] ?? [], ['os_name' => $rawOsName, 'user' => $defaultUser, 'ip' => $state['ip'] ?? '']);
$isWindows = !empty($access['is_windows']);
$defaultUser = (string)($access['user'] ?? $defaultUser);
$appAccess = is_array($data['app_access'] ?? null) ? $data['app_access'] : null;
$networkBridge = htmlspecialchars((string)($data['network_bridge'] ?? 'vmbr0'), ENT_QUOTES, 'UTF-8');
$netRateMbps = (int)($data['net_rate_mbps'] ?? 0);

$displayOsName = Helpers::displayTemplateName((string)($osInfo['name'] ?? $osInfo['label'] ?? $rawOsName));
if (preg_match('/windows[-_]server[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'Windows Server ' . $m[1];
} elseif (preg_match('/ubuntu[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'Ubuntu ' . $m[1];
} elseif (preg_match('/debian[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'Debian ' . $m[1];
} elseif (preg_match('/centos[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'CentOS ' . $m[1];
} elseif (preg_match('/almalinux[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'AlmaLinux ' . $m[1];
} elseif (preg_match('/rocky[-_](\d+)/i', $displayOsName, $m)) {
    $displayOsName = 'Rocky Linux ' . $m[1];
}

// Missing telemetry is distinct from a newly booted guest with zero uptime.
$uptimeSec = Helpers::machineUptime($data['machine'] ?? []);
$runtimeStatus = $data['machine']['runtime']['status'] ?? ($state['status'] ?? 'unknown');
$uptimeFormatted = in_array($runtimeStatus, ['stopped','shutdown','offline'], true) ? 'Kapalı' : 'Ölçüm alınıyor…';

$targets        = $data['targets'] ?? [];
$schedules      = $data['schedules'] ?? [];
$backups        = $data['backups'] ?? [];
$snapshots      = $data['snapshots'] ?? [];
$logs           = $data['logs'] ?? [];
$lang           = $module->lang;
$moduleUrl      = rtrim($module->url ?? '', '/\\') . '/';
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && str_starts_with($moduleUrl, 'http://')) {
    $moduleUrl = 'https://' . substr($moduleUrl, 7);
}
if (empty($moduleUrl) || $moduleUrl === '/') {
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $moduleUrl = $proto . ($_SERVER['HTTP_HOST'] ?? '') . '/coremio/modules/Servers/VMRobot/';
}

// Clean CSRF token (strip HTML tag if returned as <input...>)
$rawCsrf   = class_exists('\Validation') ? \Validation::get_csrf_token('services') : '';
$csrfToken = '';
if (!empty($rawCsrf)) {
    if (preg_match('/value=["\']([^"\']+)["\']/', $rawCsrf, $m)) {
        $csrfToken = $m[1];
    } else {
        $csrfToken = strip_tags($rawCsrf);
    }
}

// Controller endpoint for module AJAX actions
// In WISECP client area, /hizmet/{id} is display-only friendly URL; controller is /hizmetlerim?id={id}
$serviceId = (int)($module->service['id'] ?? 0);
$areaLink  = $module->area_link ?? '';
if (!empty($areaLink) && preg_match('/\/hizmet\/(\d+)/', $areaLink, $m)) {
    $areaLink = preg_replace('/\/hizmet\/\d+.*$/', '/hizmetlerim?id=' . $m[1], $areaLink);
}
if (empty($areaLink) && $serviceId > 0) {
    if (class_exists('\Utility') && method_exists('\Utility', 'link')) {
        $areaLink = \Utility::link('ac-services') . '?id=' . $serviceId;
    } elseif (!empty($_SERVER['HTTP_HOST'])) {
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        $areaLink = $proto . $_SERVER['HTTP_HOST'] . '/hizmetlerim?id=' . $serviceId;
    } else {
        $areaLink = '/hizmetlerim?id=' . $serviceId;
    }
}

// Service expiry calculation for overview sidebar
$cDate            = $module->service['cdate'] ?? date('Y-m-d');
$dueDate          = $module->service['duedate'] ?? date('Y-m-d', strtotime('+30 days'));

// Lifetime / One-Time service detection (e.g. duedate in 1881, 0000-00-00, or period is onetime/lifetime/free)
$periodKey        = strtolower((string)($module->service['period'] ?? $module->service['billingcycle'] ?? $module->service['payment_type'] ?? ''));
$isLifetime       = false;
if (in_array($periodKey, ['onetime', 'one-time', 'free', 'lifetime', 'none', 'once'], true)
    || stripos((string)$dueDate, '1881') !== false
    || empty($dueDate)
    || strpos((string)$dueDate, '0000-00-00') !== false
    || (($tsDue = strtotime((string)$dueDate)) !== false && $tsDue < strtotime('2000-01-01'))) {
    $isLifetime = true;
}

if ($isLifetime) {
    $daysRemaining    = 'Ömür Boyu';
    $totalDays        = 100;
    $progressPct      = 100;
    $cDateFormatted   = Helpers::formatDisplayDate($cDate, false);
    $dueDateFormatted = 'Ömür Boyu';
} else {
    $tsDueVal         = strtotime((string)$dueDate) ?: time();
    $tsCDateVal       = strtotime((string)$cDate) ?: time();
    $daysRemaining    = max(0, ceil(($tsDueVal - time()) / 86400));
    $totalDays        = max(1, ceil(($tsDueVal - $tsCDateVal) / 86400));
    $progressPct      = min(100, max(0, round(($daysRemaining / $totalDays) * 100)));
    $cDateFormatted   = Helpers::formatDisplayDate($cDate, true);
    $dueDateFormatted = Helpers::formatDisplayDate($dueDate, false);
}
$amountFormatted  = Helpers::formatPrice($module->service['amount'] ?? 0);
$amount           = $amountFormatted;
$serviceCurrencyId = (int)($module->service['amount_cid'] ?? 0);
$serviceCurrencyCode = $serviceCurrencyId > 0 && method_exists('Money', 'currency_code')
    ? (string)\Money::currency_code($serviceCurrencyId) : '—';
?>

<!-- Global Stylesheet and Fonts (Synchronously Inlined to Eliminate FOUC) -->
<style id="vmr-inline-css">
<?= file_exists(__DIR__ . '/../assets/style/app.css') ? file_get_contents(__DIR__ . '/../assets/style/app.css') : '' ?>
</style>
<link rel="stylesheet" href="<?= $moduleUrl ?>assets/style/app.css?v=<?= file_exists(__DIR__ . '/../assets/style/app.css') ? filemtime(__DIR__ . '/../assets/style/app.css') : '1.1.0' ?>">
<script defer src="https://code.iconify.design/iconify-icon/1.0.8/iconify-icon.min.js"></script>


<!-- ========================================================================= -->
<!-- 0. ADMIN MEVCUT VM BAĞLAMA EKRANI (machine_id BOŞSA YALNIZCA ADMIN'DE)   -->
<!-- ========================================================================= -->
<?php if ($showAdminBind): ?>
<div id="vmr-admin-bind-screen" class="vmr-stepper-dark" style="display:block; text-align:left; max-width:680px; margin:20px auto; padding:28px 32px;">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:14px;">
        <div>
            <h1 style="font-size:20px; margin:0 0 6px 0; text-align:left;">Mevcut Sanal Makineyi Bağla</h1>
            <p style="margin:0; font-size:13px; color:#94a3b8;">Bu hizmete henüz bir VM tanımlanmamış. Kurulum ekranı yerine doğrudan mevcut bir Proxmox VMID veya VMRobot VM UUID bağlayabilirsiniz.</p>
        </div>
    </div>

    <div id="vmr-bind-alert" style="display:none; padding:10px 14px; border-radius:6px; margin-bottom:14px; font-size:13px;"></div>

    <div style="margin-bottom:16px;">
        <label style="display:block; font-size:12px; font-weight:600; color:#cbd5e1; margin-bottom:6px;">VMRobot Panelinden Seç (Opsiyonel)</label>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <select id="vmr-bind-select" style="flex:1; min-width:240px; background:#0b0d14; color:#f4f4f5; border:1px solid #2f354b; border-radius:6px; padding:9px 12px; font-size:13px;">
                <option value="">-- Önce makineleri yükleyin veya aşağıya VMID/UUID yazın --</option>
            </select>
            <button type="button" id="vmr-bind-load-btn" style="background:#181c27; color:#f4f4f5; border:1px solid #2f354b; border-radius:6px; padding:9px 14px; font-size:13px; font-weight:600; cursor:pointer;">Makineleri Getir</button>
        </div>
    </div>

    <div style="margin-bottom:18px;">
        <label for="vmr-bind-input" style="display:block; font-size:12px; font-weight:600; color:#cbd5e1; margin-bottom:6px;">VM UUID veya Proxmox VMID</label>
        <input id="vmr-bind-input" type="text" placeholder="Örn: 105 veya 019fde3c-28a6-714b-929f-07d2402019ac" style="width:100%; box-sizing:border-box; background:#0b0d14; color:#f4f4f5; border:1px solid #2f354b; border-radius:6px; padding:10px 12px; font-size:13px; font-family:monospace;">
    </div>

    <div style="display:flex; align-items:center; justify-content:flex-end; gap:10px;">
        <button type="button" id="vmr-bind-submit-btn" style="background:#a3e635; color:#050505; border:none; border-radius:6px; padding:10px 20px; font-size:13px; font-weight:700; cursor:pointer;">Hizmete Bağla</button>
    </div>
</div>
<script>
(function () {
    var box = document.getElementById('vmr-admin-bind-screen');
    if (!box) return;
    var loadBtn = document.getElementById('vmr-bind-load-btn');
    var sel = document.getElementById('vmr-bind-select');
    var inp = document.getElementById('vmr-bind-input');
    var submitBtn = document.getElementById('vmr-bind-submit-btn');
    var alertBox = document.getElementById('vmr-bind-alert');
    var endpoint = <?= $vmrJson($areaLink) ?>;
    var csrf = <?= $vmrJson($csrfToken) ?>;

    function showAlert(msg, ok) {
        alertBox.style.display = 'block';
        alertBox.style.background = ok ? 'rgba(74,222,128,0.12)' : 'rgba(248,113,113,0.12)';
        alertBox.style.border = '1px solid ' + (ok ? 'rgba(74,222,128,0.35)' : 'rgba(248,113,113,0.35)');
        alertBox.style.color = ok ? '#86efac' : '#fca5a5';
        alertBox.textContent = msg;
    }

    if (sel) {
        sel.addEventListener('change', function () {
            if (sel.value) inp.value = sel.value;
        });
    }

    if (loadBtn) {
        loadBtn.addEventListener('click', function () {
            loadBtn.disabled = true;
            loadBtn.textContent = 'Yükleniyor...';
            var sep = endpoint.indexOf('?') !== -1 ? '&' : '?';
            fetch(endpoint + sep + 'operation=use_module_method&method=list_bindable_machines', {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) { return r.json(); }).then(function (res) {
                if (res && res.status === 'successful' && Array.isArray(res.data)) {
                    sel.innerHTML = '<option value="">-- Bir sanal makine seçin (' + res.data.length + ') --</option>';
                    res.data.forEach(function (m) {
                        var opt = document.createElement('option');
                        opt.value = m.id;
                        opt.textContent = (m.name || 'VM') + ' · VMID ' + (m.vmid || '-') + (m.ip ? ' · ' + m.ip : '') + (m.node ? ' · ' + m.node : '') + ' (' + (m.status || 'unknown') + ')';
                        sel.appendChild(opt);
                    });
                    if (!res.data.length) showAlert('Panelde bağlı sanal makine bulunamadı.', false);
                } else {
                    showAlert((res && res.message) || 'Makineler yüklenemedi.', false);
                }
            }).catch(function () {
                showAlert('Sunucu ile iletişim kurulamadı.', false);
            }).finally(function () {
                loadBtn.disabled = false;
                loadBtn.textContent = 'Makineleri Getir';
            });
        });
    }

    if (submitBtn) {
        submitBtn.addEventListener('click', function () {
            var target = (inp.value || '').trim();
            if (!target) {
                showAlert('Lütfen bir VM UUID veya Proxmox VMID girin.', false);
                return;
            }
            submitBtn.disabled = true;
            submitBtn.textContent = 'Bağlanıyor...';
            var fd = new FormData();
            fd.append('operation', 'use_module_method');
            fd.append('method', 'bind_machine');
            fd.append('token', csrf);
            fd.append('machine_target', target);

            fetch(endpoint, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) { return r.json(); }).then(function (res) {
                if (res && res.status === 'successful') {
                    showAlert(res.message || 'Bağlandı, sayfa yenileniyor...', true);
                    setTimeout(function () { window.location.reload(); }, 600);
                } else {
                    showAlert((res && res.message) || 'Bağlama başarısız oldu.', false);
                }
            }).catch(function () {
                showAlert('Sunucu ile iletişim kurulamadı.', false);
            }).finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Hizmete Bağla';
            });
        });
    }
})();
</script>
<?php endif; ?>

<!-- ========================================================================= -->
<!-- 1. KURULUM / HOŞ GELDİNİZ EKRANI (DARK PREMIUM STEPPER)                     -->
<!-- ========================================================================= -->
<div id="vmr-setup-screen" class="vmr-stepper-dark" style="display:<?= $isProvisioning ? 'block' : 'none' ?>;">
    <h1><?= htmlspecialchars($lang['vmr_welcome'] ?? 'Sunucunuz Hazırlanıyor') ?></h1>
    <p><?= htmlspecialchars($lang['vmr_subtitle'] ?? 'Lütfen bekleyin, sanal makineniz ve işletim sisteminiz yapılandırılıyor.') ?></p>

    <div class="vmr-step-list">
        <div id="vmr-step-1" class="vmr-step-row">
            <div class="vmr-step-icon"><div class="vmr-circle"></div></div>
            <div class="vmr-step-title"><?= htmlspecialchars($lang['step1_base'] ?? 'Sunucu Yapılandırması Hazırlanıyor...') ?></div>
        </div>
        <div id="vmr-step-2" class="vmr-step-row">
            <div class="vmr-step-icon"><div class="vmr-circle"></div></div>
            <div class="vmr-step-title"><?= htmlspecialchars($lang['step2_base'] ?? 'Disk ve Kaynaklar Ayrılıyor...') ?></div>
        </div>
        <div id="vmr-step-3" class="vmr-step-row">
            <div class="vmr-step-icon"><div class="vmr-circle"></div></div>
            <div class="vmr-step-title"><?= htmlspecialchars($lang['step3_base'] ?? 'Ağ ve IP Adresi Tanımlanıyor...') ?></div>
        </div>
        <div id="vmr-step-4" class="vmr-step-row">
            <div class="vmr-step-icon"><div class="vmr-circle"></div></div>
            <div class="vmr-step-title"><?= htmlspecialchars($lang['step4_base'] ?? 'İşletim Sistemi Kuruluyor & Güvenlik Yapılandırılıyor...') ?></div>
        </div>
        <div id="vmr-step-5" class="vmr-step-row">
            <div class="vmr-step-icon"><div class="vmr-circle"></div></div>
            <div class="vmr-step-title"><?= htmlspecialchars($lang['step5_base'] ?? 'Sunucu Başlatılıyor & Doğrulanıyor...') ?></div>
        </div>
    </div>

    <!-- Setup Error Box -->
    <div id="vmr-setup-error-box" style="display:none; max-width:520px; margin: 25px auto 0 auto; background: rgba(220,53,69,0.15); border: 1px solid #dc3545; color: #ff8080; padding: 14px 18px; border-radius: 8px; font-size: 14px; text-align: center;">
        <div id="vmr-setup-error-text"></div>
        <button type="button" onclick="window.location.reload();" style="margin-top:12px; background:#ff7700; color:#000; border:none; padding:7px 18px; border-radius:4px; font-weight:600; cursor:pointer; font-size:13px;"><?= htmlspecialchars($lang['retry'] ?? 'Tekrar Dene') ?></button>
    </div>

    <div id="vmr-live-indicator" style="margin-top: 38px; font-size: 13px; color: #ff7700; display: inline-flex; align-items: center; background: rgba(255,119,0,0.08); padding: 9px 20px; border-radius: 24px; border: 1px solid rgba(255,119,0,0.25);">
        <span class="vmr-pulse-dot"></span>
        <span id="vmr-live-text"><?= htmlspecialchars($lang['live_connecting'] ?? 'Bağlantı kuruluyor...') ?></span>
    </div>
</div>

<!-- ========================================================================= -->
<!-- 2. YÖNETİM PANELİ (ULTRA MODERN GILROY + SOLAR ICONS THEME)                 -->
<!-- ========================================================================= -->
<div id="vmr-management-panel" class="vmr-wrapper" style="display:<?= $isProvisioning ? 'none' : 'block' ?>;">

    <!-- Dynamic Alert Box -->
    <div id="vmr-ajax-alert" class="alert-box" style="display:none; transition: all 0.3s ease;">
        <iconify-icon id="vmr-ajax-alert-icon" icon="solar:check-circle-bold-duotone" width="22" height="22"></iconify-icon>
        <div id="vmr-ajax-alert-text"></div>
    </div>

    <!-- HEADER SECTION -->
    <div class="ny-header">
        <div class="header-left">
            <div class="d-flex align-items-center mb-2" style="gap:12px;">
                <div class="server-title" id="vmr_live_vmname"><?= $vmName ?></div>
                <div id="vmr_live_status_dot" class="status-dot-pulse <?= $status === 'running' ? 'green' : 'red' ?>" title="<?= $status === 'running' ? 'AKTİF (ÇALIŞIYOR)' : 'DURDURULDU' ?>"></div>
            </div>

            <div class="d-flex align-items-center gap-2">
                <span class="node-badge" id="vmr_live_node"><iconify-icon icon="solar:cloud-bold-duotone"></iconify-icon> <?= $node ?></span>
                <div class="ip-pill" id="vmr_live_ip_pill" onclick="vmrCopy(document.getElementById('vmr_live_ip_val').innerText.trim(), this)" title="Kopyalamak için tıklayın">
                    <span id="vmr_live_ip_val"><?= $ip ?></span> <iconify-icon icon="solar:copy-bold-duotone"></iconify-icon>
                </div>
            </div>
        </div>

        <!-- CONTROLS CONTAINER -->
        <div class="controls-container">
            <div class="control-group-vibrant" id="vmr_live_controls">
                <?php if ($status !== 'running'): ?>
                    <button type="button" class="btn-ctrl-vibrant start" onclick="vmrSendAction('start', 'Sunucu başlatılsın mı?', this)" title="Başlat"><iconify-icon icon="solar:play-circle-bold-duotone"></iconify-icon></button>
                <?php else: ?>
                    <button type="button" class="btn-ctrl-vibrant restart" onclick="vmrSendAction('reboot', 'Sunucu yeniden başlatılsın mı?', this)" title="Yeniden Başlat"><iconify-icon icon="solar:restart-bold-duotone"></iconify-icon></button>
                    <button type="button" class="btn-ctrl-vibrant shutdown" onclick="vmrSendAction('shutdown', 'Sunucu kapatılsın mı?', this)" title="Kapat"><iconify-icon icon="solar:power-bold-duotone"></iconify-icon></button>
                    <button type="button" class="btn-ctrl-vibrant stop" onclick="vmrSendAction('stop', 'Sunucu zorla durdurulsun mu?', this)" title="Zorla Durdur"><iconify-icon icon="solar:stop-circle-bold-duotone"></iconify-icon></button>
                <?php endif; ?>
            </div>

            <div class="divider-v"></div>
            <button type="button" class="btn-vnc" onclick="vmrOpenVnc()" title="Web VNC Konsol">
                <iconify-icon icon="solar:terminal-bold-duotone" width="20" height="20"></iconify-icon> <?= htmlspecialchars($lang['vnc_console'] ?? 'VNC Konsol') ?>
            </button>
        </div>
    </div>

    <!-- TAB NAVIGATION -->
    <div class="ny-nav">
        <a href="javascript:void(0)" class="nav-link-c active" id="vmr-nav-overview" onclick="vmrShowTab('overview', this)"><iconify-icon icon="solar:widget-2-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_overview'] ?? 'Genel Bakış') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-graphics" onclick="vmrShowTab('graphics', this)"><iconify-icon icon="solar:chart-2-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_graphics'] ?? 'Grafikler') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-snapshots" onclick="vmrShowTab('snapshots', this)"><iconify-icon icon="solar:camera-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_snapshots'] ?? 'Anlık Görüntü') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-backups" onclick="vmrShowTab('backups', this)"><iconify-icon icon="solar:database-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_backups'] ?? 'Yedekler') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-network" onclick="vmrShowTab('network', this)"><iconify-icon icon="solar:global-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_network'] ?? 'Ağ & RDNS') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-activity" onclick="vmrShowTab('activity', this)"><iconify-icon icon="solar:history-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_activity'] ?? 'İşlem Geçmişi') ?></a>
        <a href="javascript:void(0)" class="nav-link-c" id="vmr-nav-settings" onclick="vmrShowTab('settings', this)"><iconify-icon icon="solar:settings-minimalistic-bold-duotone"></iconify-icon> <?= htmlspecialchars($lang['tab_settings'] ?? 'Ayarlar & Format') ?></a>
    </div>

    <!-- TAB 1: GENEL BAKIŞ (OVERVIEW) -->
    <div id="vmr-tab-overview" class="vmr-tab-content active">
        <div class="vmr-overview-grid">
            <!-- Left Column: Metrics & Server Details -->
            <div class="vmr-overview-main">
                <!-- 4 Rings Metric Cards -->
                <div class="vmr-overview-metrics">
                    <div class="col-6 col-md-3">
                        <div class="metric-card-fixed">
                            <div class="ring-container-sm">
                                <div class="ring-fill" style="background: conic-gradient(var(--vmr-ring-cpu, #0F172A) 0% 20%, var(--vmr-ring-track, #E2E8F0) 20% 100%);"></div>
                                <div class="ring-hole-sm"><?= $cores ?></div>
                            </div>
                            <div class="metric-info-fixed"><h6>İşlemci</h6><h3><?= $cores ?> <small>Core</small></h3></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="metric-card-fixed">
                            <div class="ring-container-sm">
                                <div class="ring-fill" style="background: conic-gradient(var(--vmr-info, #3B82F6) 0% 40%, var(--vmr-ring-track, #E2E8F0) 40% 100%);"></div>
                                <div class="ring-hole-sm"><?= $ramGb ?> GB</div>
                            </div>
                            <div class="metric-info-fixed"><h6>Bellek</h6><h3><?= $ramGb ?> <span>GB</span></h3></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="metric-card-fixed">
                            <div class="ring-container-sm">
                                <div class="ring-fill" style="background: conic-gradient(var(--vmr-success, #10B981) 0% 30%, var(--vmr-ring-track, #E2E8F0) 30% 100%);"></div>
                                <div class="ring-hole-sm"><?= $diskGb ?> GB</div>
                            </div>
                            <div class="metric-info-fixed"><h6>Depolama</h6><h3><?= $diskGb ?> <span>GB</span></h3></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="metric-card-fixed">
                            <div class="ring-container-sm d-flex align-items-center justify-content-center" style="background:var(--vmr-bg-subtle); border:1px solid var(--vmr-border); border-radius:50%;">
                                <iconify-icon icon="solar:global-bold-duotone" style="font-size:24px; color:var(--vmr-secondary);"></iconify-icon>
                            </div>
                            <div class="metric-info-fixed"><h6>Ağ Hızı</h6><h3><?= $netRateMbps > 0 ? ($netRateMbps . ' <small>Mbps</small>') : '—' ?></h3></div>
                        </div>
                    </div>
                </div>

                <!-- Sunucu Detay Bilgileri Kartı -->
                <div class="info-card">
                    <div class="info-header">
                        <div class="d-flex align-items-center gap-2">
                            <iconify-icon icon="solar:server-bold-duotone" width="20" height="20" style="color:var(--vmr-primary);"></iconify-icon>
                            <h6 class="m-0 fw-bold text-dark text-uppercase" style="letter-spacing:0.5px;font-size:0.85rem;">
                                Sunucu Detayları
                            </h6>
                        </div>
                        <span class="badge vmr-badge-subtle font-monospace">VMID: #<?= $vmid ?></span>
                    </div>

                    <div class="info-body">
                        <div class="vmr-server-details-grid">
                            <!-- Left Column -->
                            <div class="col-md-6 border-end-custom">
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:server-bold-duotone"></iconify-icon> Sunucu Adı</span><span class="val" id="vmr_live_info_name"><?= $vmName ?></span></div>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:user-bold-duotone"></iconify-icon> Kullanıcı</span><span class="val fw-bold" id="vmr_live_info_user"><?= htmlspecialchars($defaultUser) ?></span></div>
                                <div class="info-row">
                                    <span class="lbl"><iconify-icon icon="solar:terminal-bold-duotone"></iconify-icon> Bağlantı / Port</span>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="val font-monospace" id="vmr_live_access_val"><?= htmlspecialchars(($access['protocol'] ?? 'SSH') . ' :' . (int)($access['port'] ?? 22)) ?></span>
                                        <span class="badge vmr-badge-subtle" id="vmr_live_custom_port_badge" style="font-size:0.72rem;<?= empty($access['is_custom_port']) ? 'display:none;' : '' ?>">Özel Port</span>
                                        <button type="button" class="btn-credential-action" id="vmr_live_connect_copy" onclick="vmrCopy(this.dataset.copy, this)" data-copy="<?= htmlspecialchars((string)($access['connect_hint'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars((string)($access['connect_hint'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="<?= empty($access['connect_hint']) ? 'display:none;' : '' ?>"><iconify-icon icon="solar:copy-bold-duotone"></iconify-icon></button>
                                    </div>
                                </div>
                                <?php if (!empty($appAccess['url'])): ?>
                                <div class="info-row" id="vmr_app_access_row">
                                    <span class="lbl"><iconify-icon icon="solar:link-minimalistic-2-bold-duotone"></iconify-icon> Uygulama Erişimi</span>
                                    <a class="val font-monospace" href="<?= htmlspecialchars((string)$appAccess['url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars((string)($appAccess['label'] ?? 'Uygulama Paneli')) ?></a>
                                </div>
                                <?php endif; ?>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:shield-check-bold-duotone"></iconify-icon> Durum</span><span class="val <?= ($status === 'running' || $status === 'active') ? 'val-green' : 'text-danger' ?>" id="vmr_live_status_txt"><?= ($status === 'running' || $status === 'active') ? 'AKTİF (ÇALIŞIYOR)' : 'DURDURULDU' ?></span></div>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:box-bold-duotone"></iconify-icon> Paket</span><span class="val"><?= htmlspecialchars($module->product['name'] ?? 'Cloud VPS') ?></span></div>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:clock-circle-bold-duotone"></iconify-icon> Çalışma Süresi</span><span class="val" id="vmr_uptime_val" style="color:#10B981;font-weight:700;"><?= $uptimeFormatted ?></span></div>
                            </div>

                            <!-- Right Column -->
                            <div class="col-md-6 ps-md-3">
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:global-bold-duotone"></iconify-icon> IP Adresi</span><span class="val" id="vmr_live_info_ip"><?= $ip ?></span></div>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:routing-2-bold-duotone"></iconify-icon> Ağ Geçidi</span><span class="val"><?= $gateway ?></span></div>
                                <div class="info-row">
                                    <span class="lbl"><iconify-icon icon="solar:key-bold-duotone"></iconify-icon> <span id="vmr_live_pass_lbl"><?= $isWindows ? 'Administrator Parolası' : 'Root Parolası' ?></span></span>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="val password-mask font-monospace" id="vmr_pass_val" data-secret="<?= htmlspecialchars($rootPassword, ENT_QUOTES, 'UTF-8') ?>">••••••••</span>
                                        <button type="button" class="btn-credential-action" onclick="vmrTogglePassword()" title="Göster / Gizle"><iconify-icon id="vmr_pass_icon" icon="solar:eye-bold-duotone"></iconify-icon></button>
                                        <button type="button" class="btn-credential-action" onclick="vmrCopyPassword(this)" title="Kopyala"><iconify-icon icon="solar:copy-bold-duotone"></iconify-icon></button>
                                    </div>
                                </div>
                                <div class="info-row">
                                    <span class="lbl"><iconify-icon icon="solar:laptop-minimalistic-bold-duotone"></iconify-icon> İşletim Sistemi</span>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="val fw-bold" id="vmr_live_os_name"><?= htmlspecialchars($displayOsName) ?></span>
                                        <?php if (!empty($osInfo['logo'])): ?>
                                            <div class="os-logo-badge">
                                                <img src="<?= htmlspecialchars($osInfo['logo']) ?>" alt="OS" class="os-logo-img" onerror="this.parentElement.hidden=true;">
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="info-row"><span class="lbl"><iconify-icon icon="solar:calendar-date-bold-duotone"></iconify-icon> Oluşturulma</span><span class="val"><?= htmlspecialchars($cDateFormatted) ?></span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column: Service Expiry & Quick Actions -->
            <div class="vmr-overview-side">
                <div class="service-card-pro text-center">
                    <iconify-icon icon="solar:calendar-mark-bold-duotone" class="bg-icon"></iconify-icon>
                    <div class="svc-pro-body">
                        <div class="time-label text-center mb-2" style="letter-spacing:1px;">KALAN HİZMET SÜRESİ</div>
                        <?php if ($isLifetime): ?>
                            <div class="time-big text-center my-2" style="font-size:1.85rem;font-weight:800;color:var(--vmr-cyan, #06b6d4);letter-spacing:1.5px;">ÖMÜR BOYU</div>
                            <div class="pro-progress mx-auto" style="max-width:280px;">
                                <div class="pro-fill" style="width:100%;background:linear-gradient(90deg, #10b981, #06b6d4);"></div>
                            </div>
                        <?php else: ?>
                            <div class="time-big text-center my-2"><?= $daysRemaining ?> <span style="font-size:1.4rem;font-weight:400;color:var(--vmr-secondary);">GÜN</span></div>
                            <div class="pro-progress mx-auto" style="max-width:280px;">
                                <div class="pro-fill" style="width:<?= $progressPct ?>%;"></div>
                            </div>
                        <?php endif; ?>
                        <div class="svc-dates-container">
                            <div class="svc-date-box">
                                <span class="svc-date-lbl">Kayıt</span>
                                <strong class="svc-date-val"><?= htmlspecialchars($cDateFormatted) ?></strong>
                            </div>
                            <div class="svc-date-divider"></div>
                            <div class="svc-date-box">
                                <span class="svc-date-lbl">Bitiş</span>
                                <strong class="svc-date-val"><?= htmlspecialchars($dueDateFormatted) ?></strong>
                            </div>
                        </div>
                    </div>
                    <div class="svc-pro-footer">
                        <div>
                            <div class="text-secondary small mb-1"><?= $isLifetime ? 'Hizmet Türü' : 'Yenileme Bedeli' ?></div>
                            <div class="price-tag"><?= $isLifetime ? 'Tek Seferlik' : ($amountFormatted . ' <small style="font-size:0.9rem;font-weight:400;color:var(--vmr-secondary);">' . htmlspecialchars($serviceCurrencyCode, ENT_QUOTES, 'UTF-8') . '</small>') ?></div>
                        </div>
                        <span class="badge badge-active-svc px-3 py-2">Aktif Hizmet</span>
                    </div>
                </div>

                <!-- Quick Action Cards -->
                <div class="mb-4">
                    <div class="action-item" onclick="vmrShowTab('settings', document.getElementById('vmr-nav-settings'))">
                        <iconify-icon icon="solar:key-minimalistic-square-3-bold-duotone" width="24" height="24" style="color:var(--vmr-primary);"></iconify-icon>
                        <div><div class="fw-bold vmr-text-title small">Parola Değiştir</div><div class="text-muted" style="font-size:0.75rem;"><?= $isWindows ? 'Administrator' : 'Root' ?> erişim şifrenizi yenileyin</div></div>
                        <iconify-icon icon="solar:alt-arrow-right-bold" class="ms-auto text-muted"></iconify-icon>
                    </div>
                    <div class="action-item" onclick="vmrShowTab('settings', document.getElementById('vmr-nav-settings'))">
                        <iconify-icon icon="solar:danger-triangle-bold-duotone" width="24" height="24" style="color:#dc3545;"></iconify-icon>
                        <div><div class="fw-bold vmr-text-title small">İşletim Sistemi Yeniden Kur</div><div class="text-muted" style="font-size:0.75rem;">Farklı bir OS ile sıfırlayın</div></div>
                        <iconify-icon icon="solar:alt-arrow-right-bold" class="ms-auto text-muted"></iconify-icon>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- TAB 2: GRAFİKLER (GRAPHICS / CHARTS) -->
    <div id="vmr-tab-graphics" class="vmr-tab-content" style="display:none;">
        <div class="info-card p-4">
            <div class="graph-toolbar">
                <div class="filter-group">
                    <button type="button" class="filter-btn" onclick="vmrSetFilter('hourly', this)">Saatlik</button>
                    <button type="button" class="filter-btn active" onclick="vmrSetFilter('daily', this)">Günlük</button>
                    <button type="button" class="filter-btn" onclick="vmrSetFilter('weekly', this)">Haftalık</button>
                </div>
                <button type="button" class="refresh-btn" onclick="vmrRefreshCharts(this)" title="Yenile"><iconify-icon icon="solar:refresh-bold-duotone" width="20" height="20"></iconify-icon></button>
            </div>

            <div class="charts-container">
                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title"><iconify-icon icon="solar:cpu-bolt-bold-duotone" style="color:var(--vmr-primary);font-size:1.2rem;"></iconify-icon> CPU Kullanımı</div>
                        <span class="chart-badge" id="vmr-cpu-badge">Ölçüm bekleniyor</span>
                    </div>
                    <div class="chart-body"><canvas id="vmrCpuChart"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title"><iconify-icon icon="solar:database-bold-duotone" style="color:#3B82F6;font-size:1.2rem;"></iconify-icon> RAM Kullanımı</div>
                        <span class="chart-badge" id="vmr-ram-badge"><?= $ramGb ?> GB Kapasite</span>
                    </div>
                    <div class="chart-body"><canvas id="vmrRamChart"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title"><iconify-icon icon="solar:global-bold-duotone" style="color:#10B981;font-size:1.2rem;"></iconify-icon> Ağ Trafiği</div>
                        <span class="chart-badge" id="vmr-net-badge"><?= $netRateMbps > 0 ? ($netRateMbps . ' Mbps') : '1.0 Gbps Hat' ?></span>
                    </div>
                    <div class="chart-body"><canvas id="vmrNetChart"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-header">
                        <div class="chart-title"><iconify-icon icon="solar:hard-drive-bold-duotone" style="color:#64748B;font-size:1.2rem;"></iconify-icon> Disk I/O</div>
                        <span class="chart-badge" id="vmr-disk-badge"><?= $diskGb ?> GB NVMe</span>
                    </div>
                    <div class="chart-body"><canvas id="vmrDiskChart"></canvas></div>
                </div>
            </div>
        </div>
    </div>

    <!-- TAB 3: ANLIK GÖRÜNTÜ (SNAPSHOTS) -->
    <div id="vmr-tab-snapshots" class="vmr-tab-content" style="display:none;">
        <div class="info-card p-4">
            <div id="vmr-snapshot-alert" class="alert-box success mb-3" style="display:none;">
                <iconify-icon icon="solar:check-circle-bold-duotone" width="22" height="22"></iconify-icon>
                <div id="vmr-snapshot-alert-text"></div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                <div>
                    <h5 class="fw-bold text-dark mb-1" style="font-size:1.15rem;">Anlık Görüntüler (Snapshots)</h5>
                    <p class="text-secondary small m-0">Sunucunuzun o anki durumunu dondurun ve istediğiniz zaman tek tıkla geri dönün.</p>
                </div>
                <button type="button" class="btn-renew-pro" onclick="var el = document.getElementById('vmr-snapshot-create-box'); el.style.display = (el.style.display === 'none' ? 'block' : 'none');">
                    <iconify-icon icon="solar:camera-add-bold-duotone"></iconify-icon> Yeni Anlık Görüntü Al
                </button>
            </div>

            <!-- Create Snapshot Form Box -->
            <div id="vmr-snapshot-create-box" class="vmr-sub-box mb-4" style="display:none;">
                <h6 class="fw-bold vmr-text-title mb-3"><iconify-icon icon="solar:camera-bold-duotone" class="me-1 text-primary"></iconify-icon> Yeni Anlık Görüntü</h6>
                <form onsubmit="return vmrCreateSnapshot(event, this);">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-secondary">Snapshot Adı * <small class="text-muted fw-normal">(Harfle başlamalı)</small></label>
                            <input type="text" name="name" placeholder="snap_<?= time() ?>" class="form-control-custom" pattern="[A-Za-z][A-Za-z0-9_\-]{1,39}" title="Harfle başlamalı ve 2-40 karakter uzunluğunda olmalıdır (A-Z, a-z, 0-9, _, -)" required>
                        </div>
                        <div class="col-md-7">
                            <label class="form-label small fw-bold text-secondary">Açıklama</label>
                            <input type="text" name="description" placeholder="Örn: Güncelleme öncesi yedek" maxlength="200" class="form-control-custom">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="with_memory" value="1" id="vmr_snap_ram">
                                <label class="form-check-label small text-secondary" for="vmr_snap_ram">
                                    RAM durumunu da dahil et (Canlı durum dondurulur)
                                </label>
                            </div>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn-action-primary"><iconify-icon icon="solar:check-circle-bold"></iconify-icon> Anlık Görüntüyü Kaydet</button>
                        </div>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table table-custom">
                    <thead>
                        <tr>
                            <th>Adı</th>
                            <th>Açıklama</th>
                            <th>Tarih</th>
                            <th style="text-align:right;">İşlemler</th>
                        </tr>
                    </thead>
                    <tbody id="vmr-snapshots-tbody">
                        <?php if (!empty($snapshots)): ?>
                            <?php foreach ($snapshots as $sn): ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="snap-icon-box"><iconify-icon icon="solar:camera-bold-duotone"></iconify-icon></div>
                                            <strong class="text-dark"><?= htmlspecialchars($sn['name']) ?></strong>
                                        </div>
                                    </td>
                                    <td><span class="text-secondary"><?= htmlspecialchars($sn['description'] ?: '-') ?></span></td>
                                    <td><span class="text-secondary font-monospace small"><?= htmlspecialchars($sn['created_at']) ?></span></td>
                                    <td style="text-align:right;">
                                        <button type="button" class="btn-snap-rollback" data-vmr-action="snapshot-rollback" data-value="<?= htmlspecialchars($sn['name'], ENT_QUOTES, 'UTF-8') ?>"><iconify-icon icon="solar:history-bold-duotone"></iconify-icon> Geri Dön</button>
                                        <button type="button" class="btn-snap-delete ms-1" data-vmr-action="snapshot-delete" data-value="<?= htmlspecialchars($sn['name'], ENT_QUOTES, 'UTF-8') ?>"><iconify-icon icon="solar:trash-bin-trash-bold-duotone"></iconify-icon></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center py-4 text-secondary">
                                    <iconify-icon icon="solar:camera-line-duotone" width="32" height="32" class="d-block mx-auto mb-2 text-muted"></iconify-icon>
                                    Bu sunucu için henüz bir anlık görüntü kaydı bulunmuyor.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 4: YEDEKLER (BACKUPS & MULTI-TARGET STORAGE) -->
    <div id="vmr-tab-backups" class="vmr-tab-content" style="display:none;">
        <?php if (!empty($data['backup_error'])): ?>
            <div class="alert-box danger mb-3" role="alert"><?= htmlspecialchars($data['backup_error']) ?></div>
        <?php endif; ?>
        <div class="info-card p-4">
            <div id="vmr-backup-alert" class="alert-box success mb-3" style="display:none;">
                <iconify-icon icon="solar:check-circle-bold-duotone" width="22" height="22"></iconify-icon>
                <div id="vmr-backup-alert-text"></div>
            </div>

            <div id="vmr-backup-status-banner" class="alert-box error mb-3" style="display:<?= empty($targets) ? 'flex' : 'none' ?>;">
                <iconify-icon icon="solar:danger-triangle-bold-duotone" width="22" height="22"></iconify-icon>
                <div>
                    <span id="vmr-backup-status-banner-text"><?= empty($targets) ? 'Bu ürün için yedekleme hedefi tanımlanmamış; yeni yedek oluşturulamaz.' : '' ?></span>
                    <span id="vmr-backup-status-banner-link"></span>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                <div>
                    <h5 class="fw-bold text-dark mb-1" style="font-size:1.15rem;">Sunucu Yedekleri</h5>
                    <p class="text-secondary small m-0">Google Drive, Hetzner Storage Box, NAS NFS veya Yerel depolama hedeflerine tam yedek alın.</p>
                </div>
                <form onsubmit="return vmrCreateBackup(event, this);" class="d-inline-flex align-items-center gap-2">
                    <?php if (!empty($targets)): ?>
                        <select name="target_id" class="form-select-sm border rounded px-2 py-1" style="font-size:0.85rem; height:36px;">
                            <?php foreach ($targets as $tgt): ?>
                                <option value="<?= htmlspecialchars($tgt['id']) ?>"><?= htmlspecialchars($tgt['label']) ?> (<?= htmlspecialchars($tgt['kind']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" id="vmr-backup-create-btn" class="btn-renew-pro"><iconify-icon icon="solar:cloud-upload-bold-duotone"></iconify-icon> Yedek Al</button>
                    <?php else: ?>
                        <button type="button" id="vmr-backup-create-btn" class="btn-renew-pro" disabled style="opacity:0.6; cursor:not-allowed;"><iconify-icon icon="solar:cloud-upload-bold-duotone"></iconify-icon> Yedek Al</button>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Backup List Table -->
            <div class="table-responsive mb-4">
                <table class="table table-custom">
                    <thead>
                        <tr>
                            <th>Hedef Depo</th>
                            <th>Dosya Adı</th>
                            <th>Boyut</th>
                            <th>Tarih</th>
                            <th>Durum</th>
                            <th style="text-align:right;">İşlem</th>
                        </tr>
                    </thead>
                    <tbody id="vmr-backups-tbody">
                        <?php if (!empty($backups)): ?>
                            <?php foreach ($backups as $bk): ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="snap-icon-box" style="background:#EEF2FF; color:#4F46E5;">
                                                <iconify-icon icon="<?= htmlspecialchars($bk['icon']) ?>"></iconify-icon>
                                            </div>
                                            <strong class="text-dark"><?= htmlspecialchars($bk['target_label']) ?></strong>
                                        </div>
                                    </td>
                                    <td><?= htmlspecialchars($bk['filename']) ?></td>
                                    <td><span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($bk['size']) ?></span></td>
                                    <td><span class="text-secondary font-monospace small"><?= htmlspecialchars($bk['created_at']) ?></span></td>
                                    <td><span class="text-secondary"><?= htmlspecialchars($bk['status_label'] ?? $bk['status'] ?? '-') ?></span></td>
                                    <td style="text-align:right;">
                                        <button type="button" class="btn-snap-rollback" data-vmr-action="backup-restore" data-value="<?= htmlspecialchars($bk['id'], ENT_QUOTES, 'UTF-8') ?>" <?= empty($bk['manageable']) ? 'disabled' : '' ?>><iconify-icon icon="solar:restart-bold-duotone"></iconify-icon> Geri Yükle</button>
                                        <button type="button" class="btn-snap-delete ms-1" data-vmr-action="backup-delete" data-value="<?= htmlspecialchars($bk['id'], ENT_QUOTES, 'UTF-8') ?>" <?= empty($bk['manageable']) ? 'disabled' : '' ?>><iconify-icon icon="solar:trash-bin-trash-bold-duotone"></iconify-icon></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-secondary">
                                    <iconify-icon icon="solar:database-line-duotone" width="32" height="32" class="d-block mx-auto mb-2 text-muted"></iconify-icon>
                                    Yedek listesi yükleniyor.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </div>
    </div>

    <!-- TAB 5: AĞ & REVERSE DNS (NETWORK) -->
    <div id="vmr-tab-network" class="vmr-tab-content" style="display:none;">
        <div class="info-card p-4 mb-4">
            <h5 class="fw-bold text-dark mb-1" style="font-size:1.15rem;">Ağ Yapılandırması ve IP Yönetimi</h5>
            <p class="text-secondary small mb-4">Sunucunuza tanımlı IPv4/IPv6 adresleri ve Reverse DNS (PTR) kayıtları.</p>

            <div class="table-responsive mb-4">
                <table class="table table-custom">
                    <thead>
                        <tr>
                            <th>IP Adresi</th>
                            <th>Türü</th>
                            <th>Alt Ağ Maskesi</th>
                            <th>Ağ Geçidi</th>
                            <th>Reverse DNS (PTR)</th>
                            <th style="text-align:right;">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="snap-icon-box" style="background:#ECFDF5; color:#10B981;"><iconify-icon icon="solar:global-bold-duotone"></iconify-icon></div>
                                    <strong class="text-dark font-monospace"><?= $ip ?></strong>
                                </div>
                            </td>
                            <td><span class="badge" style="background:#EEF2FF; color:#4F46E5; border:1px solid #C7D2FE;"><iconify-icon icon="solar:star-bold"></iconify-icon> Birincil (Ana IP)</span></td>
                            <td><span class="text-secondary font-monospace small">255.255.255.0</span></td>
                            <td><span class="text-secondary font-monospace small"><?= $gateway ?></span></td>
                            <td><span class="badge" style="background:#F0FDF4; color:#15803D; border:1px solid #BBF7D0; font-family:monospace;"><?= htmlspecialchars(($data['rdns_unavailable_reason'] ?? '') ?: (($data['rdns_hostname'] ?? '') ?: 'Tanımlanmadı')) ?></span></td>
                            <td style="text-align:right;">
                                <button type="button" class="btn-snap-rollback" data-vmr-action="ptr-edit" data-ip="<?= $ip ?>" data-value="<?= htmlspecialchars($data['rdns_address_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-ptr="<?= htmlspecialchars($data['rdns_hostname'] ?? '', ENT_QUOTES, 'UTF-8') ?>" <?= empty($data['rdns_address_id']) ? 'disabled' : '' ?>>
                                    <iconify-icon icon="solar:pen-bold-duotone"></iconify-icon> PTR Düzenle
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- PTR Form & Specs -->
            <div class="row g-4">
                <div class="col-md-6">
                    <div class="vmr-sub-box">
                        <h6 class="fw-bold vmr-text-title mb-2"><iconify-icon icon="solar:link-circle-bold-duotone" class="text-success me-1"></iconify-icon> Reverse DNS (PTR) Güncelle</h6>
                        <p class="text-secondary small mb-3">E-posta sunucunuzun spam'a düşmemesi için IP adresinize alan adınızı işaretleyin.</p>
                        <form id="vmr-rdns-form" onsubmit="return vmrSubmitRdns(event, this);">
                            <input type="hidden" name="address_id" id="vmr_rdns_address_input" value="<?= htmlspecialchars($data['rdns_address_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-secondary">IP Adresi</label>
                                <input type="text" id="vmr_rdns_ip_display" value="<?= $ip ?>" class="form-control-custom vmr-input-readonly" readonly>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-secondary">PTR Kaydı (FQDN)</label>
                                <input type="text" name="ptr" id="vmr_rdns_ptr_input" value="<?= htmlspecialchars($data['rdns_hostname'] ?? '') ?>" placeholder="mail.alanadiniz.com" required class="form-control-custom">
                            </div>
                            <button type="submit" class="btn-action-primary" <?= empty($data['rdns_address_id']) ? 'disabled' : '' ?>><iconify-icon icon="solar:check-circle-bold"></iconify-icon> PTR Kaydet</button>
                        </form>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="vmr-sub-box">
                        <h6 class="fw-bold vmr-text-title mb-2"><iconify-icon icon="solar:server-square-bold-duotone" class="text-primary me-1"></iconify-icon> Proxmox Altyapı Bilgileri</h6>
                        <p class="text-secondary small mb-3">Bağlı olunan sanallaştırma katmanı ve ağ köprüsü.</p>
                        <ul class="list-group list-group-flush small">
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-2 bg-transparent">
                                <span class="text-secondary">Proxmox Node</span>
                                <strong class="badge vmr-badge-subtle"><?= $node ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-2 bg-transparent">
                                <span class="text-secondary">Ağ Köprüsü</span>
                                <strong class="font-monospace vmr-text-title"><?= $networkBridge ?></strong>
                            </li>
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-2 bg-transparent">
                                <span class="text-secondary">Ağ Geçidi</span>
                                <strong class="font-monospace vmr-text-title"><?= $gateway ?></strong>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- TAB 6: İŞLEM GEÇMİŞİ (ACTIVITY LOGS) -->
    <div id="vmr-tab-activity" class="vmr-tab-content" style="display:none;">
        <div class="info-card p-4">
            <h5 class="fw-bold text-dark mb-1" style="font-size:1.15rem;">İşlem Geçmişi (Activity Logs)</h5>
            <p class="text-secondary small mb-4">Sunucu üzerinde gerçekleştirilen son API ve güç yönetimi hareketleri.</p>

            <div class="table-responsive">
                <table class="table table-custom">
                    <thead>
                        <tr>
                            <th>İşlem</th>
                            <th>Açıklama</th>
                            <th>IP Adresi</th>
                            <th>Tarih</th>
                            <th>Durum</th>
                        </tr>
                    </thead>
                    <tbody id="vmr-activity-tbody">
                        <?php if (!empty($logs)): ?>
                            <?php foreach ($logs as $l): ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="snap-icon-box"><iconify-icon icon="solar:history-bold-duotone"></iconify-icon></div>
                                            <strong class="vmr-text-title"><?= htmlspecialchars($l['action']) ?></strong>
                                        </div>
                                    </td>
                                    <td><span class="text-secondary"><?= htmlspecialchars($l['details'] ?: '-') ?></span></td>
                                    <td><span class="badge vmr-badge-subtle font-monospace"><?= htmlspecialchars($l['ip']) ?></span></td>
                                    <td><span class="text-secondary font-monospace small"><?= htmlspecialchars($l['date']) ?></span></td>
                                    <td>
                                        <?php if (!empty($l['is_success'])): ?>
                                            <span class="badge-status-success"><iconify-icon icon="solar:check-circle-bold"></iconify-icon> Başarılı</span>
                                        <?php else: ?>
                                            <span class="badge-status-danger" style="background:rgba(220,53,69,0.1);color:#dc3545;padding:4px 8px;border-radius:6px;font-size:0.75rem;font-weight:600;"><iconify-icon icon="solar:close-circle-bold"></iconify-icon> Başarısız</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="5" class="text-center py-4 text-secondary">
                                    <iconify-icon icon="solar:history-line-duotone" width="32" height="32" class="d-block mx-auto mb-2 text-muted"></iconify-icon>
                                    Henüz kayıtlı bir işlem geçmişi bulunamadı.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- TAB 7: AYARLAR & FORMAT (SETTINGS / REINSTALL) -->
    <div id="vmr-tab-settings" class="vmr-tab-content" style="display:none;">
        <div class="row g-4">
            <!-- Root Password Change Form -->
            <div class="col-md-6">
                <div class="info-card p-4 h-100">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <iconify-icon icon="solar:key-minimalistic-square-3-bold-duotone" width="24" height="24" style="color:var(--vmr-gold);"></iconify-icon>
                        <h5 class="fw-bold text-dark m-0" style="font-size:1.05rem;"><?= $isWindows ? 'Yönetici (Administrator) Parolasını Güncelle' : 'Root Parolasını Güncelle' ?></h5>
                    </div>
                    <p class="text-secondary small mb-3"><?= $isWindows ? 'Sunucu Administrator parolanızı anında güncelleyin. Yeni parolanız Cloud-Init ve RDP erişiminizde anında geçerli olacaktır.' : 'Sunucu root parolanızı anında güncelleyin. Yeni parolanız Cloud-Init ve SSH erişiminizde anında geçerli olacaktır.' ?></p>
                    <form onsubmit="return vmrSubmitPasswordChange(event, this);">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary"><?= $isWindows ? 'Yeni Administrator Parolası' : 'Yeni Root Parolası' ?></label>
                            <input type="password" name="password" minlength="8" maxlength="64" placeholder="En az 8 karakterli güvenli parola" required class="form-control-custom">
                        </div>
                        <button type="submit" class="btn-action-primary"><iconify-icon icon="solar:shield-check-bold"></iconify-icon> Parolayı Güncelle</button>
                        <div class="mt-3 p-2 rounded" style="background:rgba(255,119,0,0.08);border:1px solid rgba(255,119,0,0.2);font-size:0.8rem;color:#b45309;">
                            <iconify-icon icon="solar:info-circle-bold-duotone" style="vertical-align:-2px;"></iconify-icon>
                            Canlı parola değişimi için sunucunuzun açık olması ve sanal makine içinde <strong>QEMU Guest Agent</strong> servisinin çalışıyor olması gereklidir.
                        </div>
                    </form>
                </div>
            </div>

            <!-- Reinstall OS Form -->
            <div class="col-md-6">
                <div class="info-card border-danger-subtle p-4 h-100">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <iconify-icon icon="solar:danger-triangle-bold-duotone" width="24" height="24" style="color:#dc3545;"></iconify-icon>
                        <h5 class="fw-bold text-danger m-0" style="font-size:1.05rem;">İşletim Sistemi Yeniden Kur (Format)</h5>
                    </div>
                    <p class="text-danger small mb-3"><strong>DİKKAT:</strong> Bu işlem sunucunuzun diskini tamamen temizleyecek ve seçtiğiniz temiz imajı kuracaktır. Lütfen önemli verilerinizi yedekleyiniz.</p>
                    <form onsubmit="return vmrSubmitReinstall(event, this);">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Yeni İşletim Sistemi Şablonu</label>
                            <select name="template_id" id="vmr_reinstall_template_id" class="form-control-custom" required>
                                <?php if (!empty($reinstallTemplates)): ?>
                                    <?php foreach ($reinstallTemplates as $tpl): ?>
                                        <option value="<?= htmlspecialchars($tpl['id']) ?>"><?= htmlspecialchars($tpl['name']) ?></option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="">İşletim sistemi listesi alınıyor...</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary">Yeni <?= $isWindows ? 'Administrator' : 'Root' ?> Parolası (Opsiyonel)</label>
                            <input type="password" name="password" minlength="8" maxlength="64" placeholder="Boş bırakılırsa mevcut parola korunur" class="form-control-custom">
                        </div>
                        <button type="submit" class="btn-action-danger"><iconify-icon icon="solar:restart-bold"></iconify-icon> Formatı Başlat ve Sıfırla</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

</div>

<!-- Synchronous Context Container (Available immediately in DOM before scripts run) -->
<div id="vmrobot-module-config" style="display:none;"
     data-area-link="<?= htmlspecialchars($areaLink) ?>"
     data-csrf-token="<?= htmlspecialchars($csrfToken) ?>"
     data-console-origins="<?= htmlspecialchars(json_encode($data['console_origins'] ?? []), ENT_QUOTES, 'UTF-8') ?>"
     data-os-name="<?= htmlspecialchars($displayOsName, ENT_QUOTES, 'UTF-8') ?>"
     data-is-provisioning="<?= $isProvisioning ? '1' : '0' ?>"
     data-status="<?= htmlspecialchars($status) ?>"
     data-step="<?= (int)($state['step'] ?? 1) ?>"
     data-uptime="<?= $uptimeSec === null ? '' : (int)$uptimeSec ?>"
     data-lang="<?= htmlspecialchars(json_encode($lang), ENT_QUOTES, 'UTF-8') ?>">
</div>

<!-- Client Context Initialization for JavaScript -->
<script>
    window.VMRobotContext = {
        areaLink:       <?= $vmrJson($areaLink) ?>,
        csrfToken:      <?= $vmrJson($csrfToken) ?>,
        isProvisioning: <?= $isProvisioning ? 'true' : 'false' ?>,
        status:         <?= $vmrJson($runtimeStatus) ?>,
        step:           <?= (int)($state['step'] ?? 1) ?>,
        uptimeSeconds:  <?= $vmrJson($uptimeSec) ?>,
        lang:           <?= $vmrJson($lang) ?>,
        osName:         <?= $vmrJson($displayOsName) ?>,
        consoleOrigins: <?= $vmrJson($data['console_origins'] ?? []) ?>
    };

</script>
<script src="<?= $moduleUrl ?>assets/js/app.js?v=<?= file_exists(__DIR__ . '/../assets/js/app.js') ? substr(hash_file('sha256', __DIR__ . '/../assets/js/app.js'), 0, 16) : '1.1.0' ?>"></script>
