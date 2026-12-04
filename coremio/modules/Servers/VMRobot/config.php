<?php
/** VMRobot 1.1.0 — WISECP v5 server automation. */
return [
    'name' => 'VMRobot', 'type' => 'server', 'version' => '1.1.0', 'status' => true, 'logo' => 'logo.svg',
    'description' => 'VMRobot paneliniz üzerinden Proxmox kurulumu, güç ve parola yönetimi, OS kurulumu, yedek, snapshot, VNC, rDNS ve hizmete özel olay kayıtları.',
    'meta' => ['name' => 'VMRobot', 'version' => '1.1.0', 'logo' => 'logo.svg'],
    'use-access-hash' => true, 'require-access-hash' => true,
    'use-test-connection' => true, 'use-port' => true,
    'not-secure-port' => 443, 'secure-port' => 443,
    'fields' => [
        'api_url' => ['type' => 'text', 'name' => '{lang.field-api-url}',
            'description' => '{lang.field-api-url-desc}', 'placeholder' => 'https://panel.firmaniz.com',
            'value' => '', 'col_class' => 'col-md-6', 'required' => true],
        'console_origins' => ['type' => 'text', 'name' => '{lang.field-console-origins}',
            'description' => '{lang.field-console-origins-desc}', 'value' => '', 'col_class' => 'col-md-6'],
    ],
    'service-relationship' => 'server',
    'addon-params' => [
        'cores' => ['label' => 'Ek vCPU çekirdeği', 'description' => 'Satın alınmış eklentiden toplam çekirdek miktarı.', 'type' => 'text'],
        'memory_mb' => ['label' => 'Ek RAM (MB)', 'description' => 'Satın alınmış eklentiden toplam RAM miktarı, MB.', 'type' => 'text'],
        'disk_gb' => ['label' => 'Ek disk (GB)', 'description' => 'Satın alınmış eklentiden toplam disk miktarı, GB.', 'type' => 'text'],
    ],
    'requirement-params' => [
        'template' => ['label' => 'İşletim sistemi şablonu UUID', 'type' => 'text'],
        'hostname' => ['label' => 'Sunucu ana makine adı (Hostname)', 'type' => 'text'],
        'password' => ['label' => 'Kurulum parolası', 'type' => 'password'],
        'root_password' => ['label' => 'Root / Administrator parolası', 'type' => 'password'],
    ],
    'supported' => ['tools' => ['power-management', 'backups', 'snapshots', 'rebuild', 'network', 'vnc-console']],
];
