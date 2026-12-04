# VMRobot WISECP Proxmox Automation Module (`v1.1.2`)

[![VMRobot](https://img.shields.io/badge/VMRobot-WISECP%20Module%20v1.1.2-0ea5e9?style=flat-square)](https://vmrobot.io/en/wisecp-proxmox)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4?style=flat-square)](https://vmrobot.io/en/docs/wisecp-modul-kurulumu)
[![Proxmox VE](https://img.shields.io/badge/Proxmox%20VE-API%20v1-e57000?style=flat-square)](https://vmrobot.io)

Official **WISECP v5 server automation module** for **VMRobot** - automate **Proxmox VE** VPS and VDS provisioning, lifecycle management, and client self-service directly inside WISECP.

- **Product Page:** https://vmrobot.io/en/wisecp-proxmox
- **Setup Guide (TR/EN):** https://vmrobot.io/en/docs/wisecp-modul-kurulumu
- **VMRobot Panel:** https://vmrobot.io

---

## Features

- **Automated Provisioning:** Automatic Proxmox VE KVM/LXC deployment upon payment approval with real-time provisioning progress stepper.
- **Checkout OS & App Templates:** Integrated cart/order OS and application template selection (`src/Checkout.php`, `models/website/cart.php`).
- **Full Client Dashboard (`pages/dashboard.php`):** Power controls (start/stop/restart/shutdown), noVNC web console, OS rebuild, password reset, resource scaling, backups, snapshots, rDNS/PTR management, and SSH/RDP port display.
- **Admin Existing VM Binding (`v1.1.2`):** Bind an already-imported Proxmox VM directly to a WISECP service by Proxmox VMID or machine ID without creating a duplicate VM.
- **Backup Add-on & Permission Separation (`Panel 1.6.23-24`):** Clean handling of backup entitlements, expiration states, and target UUIDs.
- **Multi-Pool Proxmox Recovery (`Panel 1.6.25+`):** Deterministic recovery via `connection_id` and `resource_pool_id`.
- **Bilingual UI:** English (`lang/en.php`) and Turkish (`lang/tr.php`).

---

## Requirements

- **WISECP:** v5 with PHP `8.1+`
- **PHP Extensions:** `curl`, `json`, `zip`
- **VMRobot Panel:** Active VMRobot panel (`1.6.25-beta` or compatible) with HTTPS + Bearer API token
- **Cron:** WISECP system cron running every minute

---

## Installation

1. Copy `coremio/modules/Servers/VMRobot` into your WISECP installation at:
   `coremio/modules/Servers/VMRobot/`
2. In **WISECP Admin -> Settings -> Hosting / Server Settings -> Add New Server**:
   - Select **VMRobot** as the server module.
   - Enter your **VMRobot Panel HTTPS URL** and **Bearer API Token** (Access Hash).
3. Configure your VPS/VDS product with the VMRobot server, Proxmox connection, default OS template, CPU, RAM (`memory_mb`), and Disk (`disk_gb`), and enable **Auto-Setup**.

For detailed instructions, see the [WISECP Module Documentation](https://vmrobot.io/en/docs/wisecp-modul-kurulumu) and the bundled [`coremio/modules/Servers/VMRobot/README.md`](coremio/modules/Servers/VMRobot/README.md).

---

## Repository Structure

```text
└── coremio/
    └── modules/
        └── Servers/
            └── VMRobot/
                ├── VMRobot.php            # Core WISECP server module
                ├── config.php             # Module configuration
                ├── hooks.php              # WISECP lifecycle hooks
                ├── manifest.json          # Module metadata
                ├── version.json           # Version & build info
                ├── pages/dashboard.php    # Client & admin service management UI
                ├── lang/                  # English & Turkish translations
                ├── assets/                # JS, CSS & brand logos
                └── src/                   # API client, checkout, logger & helpers
```

---

## Security & Support

- TLS certificate verification is enforced on all VMRobot panel API calls.
- Never commit API tokens, Access Hashes, or `.env` secrets to version control.
- Website: https://vmrobot.io | Support: https://vmrobot.io/en/company/destek-yukumlulukleri
