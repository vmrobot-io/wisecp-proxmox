/**
 * VMRobot WISECP v5 Server Module JavaScript
 * Complete interactive frontend logic, polling engine, and tab management.
 */

(function (window, document) {
    'use strict';

    // Read synchronous DOM configuration if available
    var cfgEl = document.getElementById('vmrobot-module-config');
    var domData = cfgEl ? cfgEl.dataset : {};

    // Global VMRobot Context initialized from dashboard.php
    var ctx = window.VMRobotContext || {};
    if (domData.areaLink && !ctx.areaLink) ctx.areaLink = domData.areaLink;
    if (domData.csrfToken && !ctx.csrfToken) ctx.csrfToken = domData.csrfToken;
    // Native WISECP can insert the management fragment without executing its
    // inline context script. Read the same server-validated origins from DOM.
    if (domData.consoleOrigins) {
        try { ctx.consoleOrigins = JSON.parse(domData.consoleOrigins); } catch (e) { ctx.consoleOrigins = []; }
    }
    if (domData.osName) ctx.osName = domData.osName;
    if (domData.isProvisioning !== undefined && ctx.isProvisioning === undefined) {
        ctx.isProvisioning = (domData.isProvisioning === '1');
    }
    if (domData.status && !ctx.status) ctx.status = domData.status;
    if (domData.step && !ctx.step) ctx.step = parseInt(domData.step, 10);
    if (ctx.uptimeSeconds === undefined) ctx.uptimeSeconds = domData.uptime === '' ? null : Number(domData.uptime);
    if (domData.lang && !ctx.lang) {
        try { ctx.lang = JSON.parse(domData.lang); } catch (e) {}
    }
    window.VMRobotContext = ctx;

    var lang = ctx.lang || {};

    // Auto-detect and sync Dark Mode from WISECP root / theme
    function syncThemeMode() {
        try {
            var docEl = document.documentElement;
            var isDark = docEl.getAttribute('data-bs-theme') === 'dark' ||
                         docEl.getAttribute('data-theme') === 'dark' ||
                         document.body.classList.contains('dark') ||
                         document.body.classList.contains('dark-mode') ||
                         document.body.classList.contains('theme-dark') ||
                         (document.cookie.indexOf('wcp_theme_mode=dark') !== -1) ||
                         (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches && docEl.getAttribute('data-bs-theme') !== 'light');

            var wrappers = document.querySelectorAll('.vmr-wrapper');
            wrappers.forEach(function (w) {
                if (isDark) {
                    w.classList.add('vmr-dark');
                } else {
                    w.classList.remove('vmr-dark');
                }
            });
        } catch (e) {}
    }

    syncThemeMode();

    if (window.MutationObserver) {
        try {
            var themeObserver = new MutationObserver(function () {
                syncThemeMode();
            });
            themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme', 'data-theme', 'class'] });
            if (document.body) {
                themeObserver.observe(document.body, { attributes: true, attributeFilter: ['class'] });
            }
        } catch (e) {}
    }

    // Robust dynamic token resolver
    function getValidToken() {
        if (ctx.csrfToken && typeof ctx.csrfToken === 'string') {
            var tok = ctx.csrfToken;
            if (tok.indexOf('value=') > -1) {
                var tm = tok.match(/value=["']([^"']+)["']/);
                if (tm) return tm[1];
            } else if (tok.length >= 32) {
                return tok;
            }
        }
        if (typeof window.token === 'function') {
            var wt = window.token();
            if (wt && wt.length >= 32) return wt;
        }
        var pageEl = document.querySelector('[data-txt-mgmt-error]') || document.getElementById('service-detail') || document.body;
        var inp = pageEl ? pageEl.querySelector('input[name="token"]') : null;
        if (inp && inp.value && inp.value.length >= 32) return inp.value;
        var anyInp = document.querySelector('input[name="token"]');
        if (anyInp && anyInp.value && anyInp.value.length >= 32) return anyInp.value;
        return '';
    }

    // Robust controller link resolution (supports both admin and client area)
    // Native service pages expose a shared controller URL without the service ID.
    // The module's rendered URL carries the exact service being managed.
    var areaLink = ctx.areaLink || window.controllerLink || window.location.href.split('#')[0];
    if (typeof areaLink === 'string' && areaLink.indexOf('/hizmet/') > -1) {
        var svcMatch = areaLink.match(/\/hizmet\/(\d+)/);
        if (svcMatch) {
            areaLink = areaLink.replace(/\/hizmet\/\d+.*$/, '/hizmetlerim?id=' + svcMatch[1]);
        }
    }
    var isProvisioning = !!ctx.isProvisioning;
    var isRunning = ctx.status === 'running' || ctx.status === 'active';

    // Stepper State Tracking (Anti-Regression & Sequence Protection)
    var pollActive = isProvisioning;
    var pollErrorCount = 0;
    var pollMaxErrors = 5;
    var vmrMaxStepReached = 1;
    var vmrPollSeq = 0;
    var isPasswordVisible = false;
    // Duration comes from provider runtime, never from the browser's wall clock.
    function createUptimeClock() {
        var seconds = null, measuredAt = 0, status = 'unknown';
        return {
            sync: function (state, value) {
                status = String(state || 'unknown').toLowerCase();
                seconds = value !== null && value !== undefined && value !== '' && typeof value !== 'boolean' && Number.isFinite(Number(value)) && Number(value) >= 0 ? Math.floor(Number(value)) : null;
                measuredAt = performance.now();
            },
            label: function () {
                if (performance.now() - measuredAt > 90000) return 'Ölçüm alınamadı';
                if (['stopped', 'shutdown', 'offline'].indexOf(status) >= 0) return 'Kapalı';
                if (['running', 'active'].indexOf(status) < 0 || seconds === null) return 'Ölçüm alınamadı';
                var value = seconds + Math.max(0, Math.floor((performance.now() - measuredAt) / 1000));
                return Math.floor(value / 86400) + ' gün ' + Math.floor(value % 86400 / 3600) + ' sa ' + Math.floor(value % 3600 / 60) + ' dk ' + value % 60 + ' sn';
            }
        };
    }
    var uptimeClock = createUptimeClock();
    var refreshLiveDetails = function () {};

    var stepTexts = {
        1: { base: lang.step1_base || "Sunucu Yapılandırması Hazırlanıyor...", done: lang.step1_done || "Sunucu Yapılandırması Hazırlandı" },
        2: { base: lang.step2_base || "Disk ve Kaynaklar Ayrılıyor...", done: lang.step2_done || "Disk ve Kaynaklar Ayrıldı" },
        3: { base: lang.step3_base || "Ağ ve IP Adresi Tanımlanıyor...", done: lang.step3_done || "Ağ ve IP Adresi Tanımlandı" },
        4: { base: lang.step4_base || "İşletim Sistemi Kuruluyor & Güvenlik Yapılandırılıyor...", done: lang.step4_done || "İşletim Sistemi Kuruldu" },
        5: { base: lang.step5_base || "Sunucu Başlatılıyor & Doğrulanıyor...", done: lang.step5_done || "Sunucu Başarıyla Başlatıldı" }
    };

    function renderSteps(stepNum) {
        vmrMaxStepReached = Math.max(vmrMaxStepReached, stepNum || 1);
        var activeStep = vmrMaxStepReached;

        for (var i = 1; i <= 5; i++) {
            var row = document.getElementById("vmr-step-" + i);
            if (!row) continue;
            var iconBox = row.querySelector(".vmr-step-icon");
            var title = row.querySelector(".vmr-step-title");

            if (i < activeStep) {
                if (iconBox) iconBox.innerHTML = "<div class='vmr-check-circle'>✓</div>";
                if (title) {
                    title.innerText = stepTexts[i].done;
                    title.style.color = "#ffffff";
                    title.style.opacity = "1";
                }
            } else if (i === activeStep) {
                if (iconBox) iconBox.innerHTML = "<div class='vmr-spin-circle'></div>";
                if (title) {
                    title.innerText = stepTexts[i].base;
                    title.style.color = "#ffffff";
                    title.style.opacity = "1";
                }
            } else {
                if (iconBox) iconBox.innerHTML = "<div class='vmr-circle'></div>";
                if (title) {
                    title.innerText = stepTexts[i].base;
                    title.style.color = "#888888";
                    title.style.opacity = "0.6";
                }
            }
        }
    }

    // Helper: Send WISECP AJAX Module Method Request
    function vmrReadJsonResponse(response) {
        return response.text().then(function (body) {
            if (response.status === 401 || response.status === 403 || response.redirected) {
                throw new Error('Oturum veya işlem yetkisi doğrulanamadı. Sayfayı yenileyip tekrar giriş yapın.');
            }
            if (!response.ok) throw new Error('Sunucu isteği tamamlayamadı (HTTP ' + response.status + ').');
            var value;
            try { value = JSON.parse(body.replace(/^\uFEFF/, '').trim()); }
            catch (error) { throw new Error('Sunucudan geçerli yanıt alınamadı. Oturumunuzu ve hizmet durumunu kontrol etmek için sayfayı yenileyin.'); }
            if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error('Sunucudan geçerli işlem yanıtı alınamadı.');
            return value;
        });
    }

    function callModuleMethod(methodName, params, isPost) {
        var url = areaLink;
        var cleanUrl = url.split('#')[0];
        // WISECP native operation dispatch requires POST for reads as well.
        var formData = new FormData();
        formData.append('operation', 'use_module_method');
        formData.append('method', methodName);
        formData.append('token', getValidToken());

        if (params instanceof FormData) {
            params.forEach(function (val, key) {
                if (key !== 'operation' && key !== 'method' && key !== 'token') {
                    formData.append(key, val);
                }
            });
        } else if (params && typeof params === 'object') {
            for (var key in params) {
                if (params.hasOwnProperty(key)) formData.append(key, params[key]);
            }
        }

        var controller = new AbortController();
        var timer = setTimeout(function () { controller.abort(); }, 65000);
        return fetch(cleanUrl, {
            signal: controller.signal, credentials: 'same-origin', cache: 'no-store',
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData
        }).then(vmrReadJsonResponse).catch(function (error) {
            if (error.name === 'AbortError') throw new Error('Yanıt bekleme süresi doldu. İşlem arka planda devam ediyor olabilir; tekrar göndermeden önce durumu yenileyin.');
            throw error;
        }).finally(function () { clearTimeout(timer); });
    }

    // -------------------------------------------------------------------------
    // Provisioning Polling Engine
    // -------------------------------------------------------------------------
    function runProvisioningPoll() {
        if (!pollActive) return;
        var mySeq = ++vmrPollSeq;

        callModuleMethod('get_status', null, false)
            .then(function (res) {
                if (!pollActive || mySeq !== vmrPollSeq) return;
                if (!res || res.success === false || res.status === 'error' || res.status === 'failed') {
                    throw new Error((res && res.message) || 'Kurulum durumu alınamadı.');
                }
                var data = res.data || res;
                if (!data || typeof data.status !== 'string') throw new Error('Geçersiz kurulum durumu.');
                pollErrorCount = 0;
                var rawAR = data.access_ready !== undefined ? data.access_ready : data.accessReady;
                var accessReady = (rawAR === true || rawAR === 1 || rawAR === "true" || rawAR === "1" || rawAR === "yes");
                var status = (data.status || '').toLowerCase();
                if (status === 'active') status = 'running';
                if (['failed', 'error', 'cancelled'].indexOf(status) !== -1) {
                    pollActive = false;
                    var failureBox = document.getElementById('vmr-setup-error-box');
                    var failureText = document.getElementById('vmr-setup-error-text');
                    if (failureText) failureText.textContent = data.message || 'Kurulum başarısız oldu. Destek ekibiyle iletişime geçin.';
                    if (failureBox) failureBox.style.display = 'block';
                    return;
                }
                var step = parseInt(data.step || 1, 10);

                if (step) renderSteps(step);

                var liveText = document.getElementById("vmr-live-text");
                if (liveText) {
                    var isWinPoll = !!(data.access && data.access.is_windows);
                    if (status === "creating") liveText.innerText = "Disk alanı hazırlanıyor...";
                    else if (status === "cloning") liveText.innerText = "İşletim sistemi şablonu kopyalanıyor...";
                    else if (status === "configuring") liveText.innerText = "Ağ ayarları ve IP adresi yapılandırılıyor...";
                    else if (status === "running" && !accessReady) liveText.innerText = isWinPoll ? "Güvenlik kuralları ve Windows RDP erişimi bekleniyor..." : "Güvenlik kuralları ve SSH erişimi bekleniyor...";
                    else if (status === "running" && accessReady) liveText.innerText = "Sistem doğrulanıyor...";
                }

                // CRITICAL RULE 1: Even if ready: true, access_ready MUST be true
                if (status === "running" && !accessReady) {
                    renderSteps(4);
                    setTimeout(runProvisioningPoll, 2500);
                    return;
                }

                // Terminal Completed Condition
                var isDone = accessReady && (data.ready === true || data.can_manage === true);

                if (isDone) {
                    pollActive = false;
                    renderSteps(5);
                    if (liveText) {
                        liveText.innerHTML = "<span style='color:#10B981;font-weight:700;'>✓ Kurulum %100 tamamlandı! Yönetim paneli açılıyor...</span>";
                    }
                    setTimeout(function () {
                        window.location.reload();
                    }, 1200);
                    return;
                }

                setTimeout(runProvisioningPoll, 3000);
            })
            .catch(function (err) {
                if (!pollActive) return;
                pollErrorCount++;
                if (pollErrorCount >= pollMaxErrors) {
                    pollActive = false;
                    var errBox = document.getElementById("vmr-setup-error-box");
                    var errText = document.getElementById("vmr-setup-error-text");
                    if (errBox && errText) {
                        errText.innerHTML = "<strong>Bağlantı Hatası:</strong> Sunucuya erişilemiyor. Lütfen sayfayı yenileyin.";
                        errBox.style.display = "block";
                    }
                    return;
                }
                setTimeout(runProvisioningPoll, 2000 * pollErrorCount + 1000);
            });
    }

    // -------------------------------------------------------------------------
    // Power Actions (Start, Reboot, Shutdown, Stop)
    // -------------------------------------------------------------------------
    window.vmrSendAction = function (action, confirmMsg, btn) {
        confirmMsg = confirmMsg || ({start: 'Sunucu başlatılsın mı?', reboot: 'Sunucu yeniden başlatılsın mı?', shutdown: 'Sunucu kapatılsın mı?', stop: 'Sunucu zorla durdurulsun mu?'})[action];
        if (!confirmMsg || !confirm(confirmMsg)) return;

        var allBtns = document.querySelectorAll(".btn-ctrl-vibrant");
        allBtns.forEach(function (b) { b.disabled = true; });

        var origHtml = btn ? btn.innerHTML : "";
        if (btn) btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin"></iconify-icon>';

        var statusDot = document.getElementById("vmr_live_status_dot");
        var statusTxt = document.getElementById("vmr_live_status_txt");
        if (statusDot) statusDot.className = "status-dot-pulse amber";

        callModuleMethod('power_action', { action: action }, true)
            .then(function (res) {
                allBtns.forEach(function (b) { b.disabled = false; });
                if (btn) btn.innerHTML = origHtml;

                if (res.status === 'successful' || res.success) {
                    vmrShowGlobalAlert(res.message || "İşlem başarıyla iletildi.", false);

                    uptimeClock.sync('unknown', null);
                    setTimeout(refreshLiveDetails, 1500);

                    if (typeof window.vmrRefreshActivityLogsTable === "function") {
                        setTimeout(window.vmrRefreshActivityLogsTable, 600);
                    }
                } else {
                    vmrShowGlobalAlert(res.message || "İşlem gerçekleştirilemedi.", true);
                    if (statusDot) statusDot.className = "status-dot-pulse " + (isRunning ? "green" : "red");
                }
            })
            .catch(function (err) {
                allBtns.forEach(function (b) { b.disabled = false; });
                if (btn) btn.innerHTML = origHtml;
                vmrShowGlobalAlert("Bağlantı hatası: " + err.message, true);
                if (statusDot) statusDot.className = "status-dot-pulse " + (isRunning ? "green" : "red");
            });
    };

    // -------------------------------------------------------------------------
    // Tab Navigation & Memory
    // -------------------------------------------------------------------------
    window.vmrShowTab = function (tabId, navBtn) {
        document.querySelectorAll(".vmr-tab-content").forEach(function (el) {
            el.style.display = "none";
            el.classList.remove("active");
        });
        document.querySelectorAll(".nav-link-c").forEach(function (el) {
            el.classList.remove("active");
        });

        var target = document.getElementById("vmr-tab-" + tabId);
        if (target) {
            target.style.display = "block";
            target.classList.add("active");
        }
        var btn = navBtn || document.getElementById("vmr-nav-" + tabId);
        if (btn) btn.classList.add("active");

        try {
            if (window.location.hash !== "#" + tabId) {
                history.replaceState(null, null, "#" + tabId);
            }
        } catch (e) {}

        if (tabId === "graphics") {
            setTimeout(vmrInitCharts, 100);
        } else if (tabId === "settings") {
            if (typeof window.vmrEnsureTemplatesLoaded === "function") {
                setTimeout(window.vmrEnsureTemplatesLoaded, 50);
            }
        } else if (tabId === "backups") {
            if (typeof window.vmrRefreshBackupsTable === "function") window.vmrRefreshBackupsTable();
        } else if (tabId === "activity") {
            if (typeof window.vmrRefreshActivityLogsTable === "function") {
                setTimeout(window.vmrRefreshActivityLogsTable, 50);
            }
        }
    };

    // -------------------------------------------------------------------------
    // Alerts & Notifications
    // -------------------------------------------------------------------------
    window.vmrShowGlobalAlert = function (message, isError) {
        var alertBox = document.getElementById("vmr-ajax-alert");
        var alertText = document.getElementById("vmr-ajax-alert-text");
        var alertIcon = document.getElementById("vmr-ajax-alert-icon");
        if (alertBox && alertText) {
            alertBox.className = "alert-box " + (isError ? "error" : "success");
            alertBox.style.display = "flex";
            if (alertIcon) {
                alertIcon.setAttribute("icon", isError ? "solar:danger-triangle-bold-duotone" : "solar:check-circle-bold-duotone");
            }
            alertText.innerText = message;
            alertBox.scrollIntoView({ behavior: "smooth", block: "nearest" });

            if (!isError) {
                setTimeout(function () {
                    alertBox.style.display = "none";
                }, 5000);
            }
        } else {
            alert(message);
        }
    };

    window.vmrShowAlert = function (tab, message, isError) {
        var alertBox = document.getElementById("vmr-" + tab + "-alert");
        var alertText = document.getElementById("vmr-" + tab + "-alert-text");
        if (alertBox && alertText) {
            alertBox.className = "alert-box " + (isError ? "error" : "success") + " mb-3";
            alertBox.style.display = "flex";
            alertText.innerText = message;
            alertBox.scrollIntoView({ behavior: "smooth", block: "nearest" });
        } else {
            vmrShowGlobalAlert(message, isError);
        }
    };

    // -------------------------------------------------------------------------
    // Password Toggle & Copy Clipboard
    // -------------------------------------------------------------------------
    window.vmrTogglePassword = function (realPass) {
        var passEl = document.getElementById("vmr_pass_val");
        var iconEl = document.getElementById("vmr_pass_icon");
        if (!passEl) return;
        var secret = (realPass !== undefined && realPass !== null && realPass !== '') ? realPass : (passEl.getAttribute('data-secret') || '');

        if (isPasswordVisible) {
            passEl.innerText = "••••••••";
            passEl.classList.add("password-mask");
            if (iconEl) iconEl.setAttribute("icon", "solar:eye-bold-duotone");
            isPasswordVisible = false;
        } else {
            passEl.innerText = secret || '(Parola belirtilmedi)';
            passEl.classList.remove("password-mask");
            if (iconEl) iconEl.setAttribute("icon", "solar:eye-closed-bold-duotone");
            isPasswordVisible = true;
        }
    };

    window.vmrCopyPassword = function (btn) {
        var passEl = document.getElementById("vmr_pass_val");
        var secret = passEl ? (passEl.getAttribute('data-secret') || '') : '';
        if (secret) {
            vmrCopy(secret, btn);
        } else if (passEl && passEl.innerText && passEl.innerText !== '••••••••') {
            vmrCopy(passEl.innerText.trim(), btn);
        }
    };

    window.vmrCopy = function (text, btn) {
        if (!text) return;
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function () {
                var origHtml = btn.innerHTML;
                btn.innerHTML = "<span style='color:#10B981;font-weight:bold;font-size:0.75rem;'>Kopyalandı!</span>";
                setTimeout(function () { btn.innerHTML = origHtml; }, 1800);
            });
        }
    };

    // -------------------------------------------------------------------------
    // VNC Web Console
    // -------------------------------------------------------------------------
    function trustedConsoleUrl(raw, serverOrigin) {
        try {
            var candidate = new URL(raw);
            if (candidate.protocol !== 'https:' || candidate.username || candidate.password || candidate.hash ||
                !/^\/console\/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(candidate.pathname) ||
                !/^\?k=[A-Za-z0-9]{48}$/.test(candidate.search)) return null;
            if (typeof serverOrigin === 'string' && serverOrigin !== '' && serverOrigin === candidate.origin) {
                return candidate.href;
            }
            var origins = Array.isArray(ctx.consoleOrigins) ? ctx.consoleOrigins : [];
            return origins.some(function (origin) {
                try { return new URL(origin).origin === candidate.origin && new URL(origin).protocol === 'https:'; }
                catch (e) { return false; }
            }) ? candidate.href : null;
        } catch (e) { return null; }
    }

    window.vmrOpenVnc = function () {
        var btn = document.querySelector('.btn-vnc');
        if (btn) btn.disabled = true;
        callModuleMethod('get_vnc_console', {}, true).then(function (res) {
            if (!res || !(res.status === 'successful' || res.success === true)) throw new Error((res && res.message) || 'Konsol bileti oluşturulamadı.');
            var url = trustedConsoleUrl((res.data && res.data.url) || res.url || '', (res.data && res.data.origin) || res.origin || '');
            if (!url) throw new Error('Konsol adresi güvenilir HTTPS adresleriyle eşleşmiyor.');
            // Also expose a direct link for browsers that cannot surface a separate popup.
            var box = document.getElementById('vmr-ajax-alert');
            var text = document.getElementById('vmr-ajax-alert-text');
            if (box && text) {
                var link = document.createElement('a'); link.textContent = 'VNC konsolunu aç';
                link.href = url; link.target = '_blank'; link.rel = 'noopener noreferrer'; link.referrerPolicy = 'no-referrer';
                text.replaceChildren(link); box.className = 'alert-box success'; box.style.display = 'flex';
            }
            if (!box || !text) throw new Error('Konsol bağlantısı gösterilemedi. Sayfayı yenileyin.');
        }).catch(function (err) {
            vmrShowGlobalAlert(err.message || 'Konsol bağlantısı kurulamadı.', true);
        }).then(function () { if (btn) btn.disabled = false; });
    };

    // -------------------------------------------------------------------------
    // Snapshots: Create, Restore, Delete
    // -------------------------------------------------------------------------
    window.vmrCreateSnapshot = function (e, form) {
        if (e && e.preventDefault) e.preventDefault();
        var btn = form.querySelector("button[type=submit]");
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Oluşturuluyor...';
        }

        var formData = new FormData(form);
        callModuleMethod('create_snapshot', formData, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    form.reset();
                    var box = document.getElementById("vmr-snapshot-create-box");
                    if (box) box.style.display = "none";
                    vmrShowAlert("snapshot", res.message || "Anlık görüntü (Snapshot) başarıyla oluşturuldu.", false);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    vmrShowAlert("snapshot", res.message || "Snapshot oluşturulamadı.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("snapshot", "Bağlantı hatası: " + err.message, true);
            });
        return false;
    };

    window.vmrDeleteSnapshot = function (snapId, btn) {
        if (!confirm("Bu snapshot silinsin mi?")) return;
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin"></iconify-icon>';
        }

        callModuleMethod('delete_snapshot', { snapshot_id: snapId, name: snapId }, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowAlert("snapshot", res.message || "Snapshot başarıyla silindi.", false);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    vmrShowAlert("snapshot", res.message || "Snapshot silinemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("snapshot", "Bağlantı hatası: " + err.message, true);
            });
    };

    window.vmrRollbackSnapshot = function (snapId, btn) {
        if (!confirm("Sunucu bu snapshot durumuna geri döndürülsün mü?")) return;
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Geri Yükleniyor...';
        }

        callModuleMethod('restore_snapshot', { snapshot_id: snapId, name: snapId }, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowAlert("snapshot", res.message || "Sunucu seçilen snapshot'a başarıyla geri yüklendi.", false);
                    setTimeout(function () { window.location.reload(); }, 1500);
                } else {
                    vmrShowAlert("snapshot", res.message || "Snapshot geri yüklenemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("snapshot", "Bağlantı hatası: " + err.message, true);
            });
    };

    // -------------------------------------------------------------------------
    // Backups: Create, Restore, Delete, Schedule Run, Target Refresh
    // -------------------------------------------------------------------------
    function applyBackupStatus(st) {
        var banner = document.getElementById('vmr-backup-status-banner');
        var bannerText = document.getElementById('vmr-backup-status-banner-text');
        var bannerLink = document.getElementById('vmr-backup-status-banner-link');
        var createBtn = document.getElementById('vmr-backup-create-btn');
        var canCreate = st.can_create !== false;
        if (createBtn) createBtn.disabled = !canCreate;
        if (banner && bannerText) {
            if (bannerLink) bannerLink.replaceChildren();
            if (st.state !== 'ok' || (st.message && !canCreate)) {
                bannerText.textContent = st.message || 'Yedekleme işlemi şu anda kullanılamıyor.';
                if (bannerLink && typeof st.purchase_url === 'string' && /^https:\/\/vmrobot\.io(\/|$)/i.test(st.purchase_url)) {
                    var space = document.createTextNode(' ');
                    var a = document.createElement('a');
                    a.href = st.purchase_url;
                    a.target = '_blank';
                    a.rel = 'noopener noreferrer';
                    a.style.fontWeight = '700';
                    a.style.textDecoration = 'underline';
                    a.textContent = st.state === 'addon_expired' ? 'Eklentiyi Yenile' : 'Eklenti Satın Al';
                    bannerLink.appendChild(space);
                    bannerLink.appendChild(a);
                }
                banner.className = 'alert-box ' + (st.state === 'ok' ? 'warning' : 'error') + ' mb-3';
                banner.style.display = 'flex';
            } else {
                banner.style.display = 'none';
            }
        }
        return canCreate;
    }

    var backupRequestActive = false;
    window.vmrRefreshBackupsTable = function () {
        var body = document.getElementById('vmr-backups-tbody');
        var createBtn = document.getElementById('vmr-backup-create-btn');
        if (!body || backupRequestActive) return;
        backupRequestActive = true;
        function message(text) {
            var tr = document.createElement('tr'), td = document.createElement('td');
            td.colSpan = 6; td.textContent = text; td.className = 'text-center py-4 text-secondary';
            tr.appendChild(td); body.replaceChildren(tr);
        }
        message('Yedek listesi yükleniyor…');
        callModuleMethod('get_backups', {}, false).then(function (res) {
            var st = (res && typeof res.backup_status === 'object' && res.backup_status) ? res.backup_status : {state: 'ok', can_create: true, can_manage: true, message: ''};
            applyBackupStatus(st);
            var canManage = st.can_manage !== false;
            if (st.state !== 'ok') {
                message(st.message || 'Yedekleme bilgisi alınamadı.');
                return;
            }
            if (res.status !== 'successful' || !Array.isArray(res.data)) throw new Error(res.message || 'Yedek listesi alınamadı.');
            if (!res.data.length) { message('Bu sunucu için henüz yedek kaydı bulunamadı.'); return; }
            var fragment = document.createDocumentFragment();
            res.data.forEach(function (bk) {
                var tr = document.createElement('tr');
                [bk.target_label, bk.filename, bk.size, bk.created_at, bk.status_label || bk.status].forEach(function (value) {
                    var td = document.createElement('td'); td.textContent = value || '-'; tr.appendChild(td);
                });
                var actions = document.createElement('td');
                if (canManage && bk.manageable && bk.id) {
                    [['backup-restore', 'Geri Yükle'], ['backup-delete', 'Sil']].forEach(function (item) {
                        var button = document.createElement('button'); button.type = 'button';
                        button.className = item[0] === 'backup-restore' ? 'btn-snap-rollback' : 'btn-snap-delete ms-1';
                        button.dataset.vmrAction = item[0]; button.dataset.value = bk.id; button.textContent = item[1]; actions.appendChild(button);
                    });
                }
                tr.appendChild(actions); fragment.appendChild(tr);
            });
            body.replaceChildren(fragment);
        }).catch(function (error) {
            if (createBtn) createBtn.disabled = true;
            message(error.message || 'Yedek listesi alınamadı.');
        })
            .finally(function () { backupRequestActive = false; });
    };
    window.vmrCreateBackup = function (e, form) {
        if (e && e.preventDefault) e.preventDefault();
        var btn = form.querySelector("button[type=submit]");
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Yedek Alınıyor...';
        }

        var formData = new FormData(form);
        callModuleMethod('create_backup', formData, true)
            .then(function (res) {
                var canCreate = true;
                if (res && typeof res.backup_status === 'object' && res.backup_status) {
                    canCreate = applyBackupStatus(res.backup_status);
                }
                if (btn) {
                    btn.disabled = !canCreate;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowAlert("backup", res.message || "Yedek alma işlemi başlatıldı.", false);
                    setTimeout(function () { window.location.reload(); }, 1500);
                } else {
                    vmrShowAlert("backup", res.message || "Yedek alma başlatılamadı.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("backup", "Bağlantı hatası: " + err.message, true);
            });
        return false;
    };

    window.vmrRestoreBackup = function (backupId, btn) {
        if (!confirm("Bu yedek geri yüklensin mi? Tüm mevcut veriler yedek anındaki haline dönecektir.")) return;
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Geri Yükleniyor...';
        }

        callModuleMethod('restore_backup', { backup_id: backupId }, true)
            .then(function (res) {
                if (res && typeof res.backup_status === 'object' && res.backup_status) {
                    applyBackupStatus(res.backup_status);
                }
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowAlert("backup", res.message || "Yedek geri yükleme işlemi başlatıldı.", false);
                    setTimeout(function () { window.location.reload(); }, 2000);
                } else {
                    vmrShowAlert("backup", res.message || "Yedek geri yüklenemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("backup", "Bağlantı hatası: " + err.message, true);
            });
    };

    window.vmrDeleteBackup = function (backupId, btn) {
        if (!confirm("Bu yedek kalıcı olarak silinsin mi?")) return;
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin"></iconify-icon>';
        }

        callModuleMethod('delete_backup', { backup_id: backupId }, true)
            .then(function (res) {
                if (res && typeof res.backup_status === 'object' && res.backup_status) {
                    applyBackupStatus(res.backup_status);
                }
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowAlert("backup", res.message || "Yedek başarıyla silindi.", false);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    vmrShowAlert("backup", res.message || "Yedek silinemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowAlert("backup", "Bağlantı hatası: " + err.message, true);
            });
    };

    window.vmrOpenEditPtr = function (ip, addressId, currentPtr) {
        var ipDisp = document.getElementById("vmr_rdns_ip_display");
        var ptrInput = document.getElementById("vmr_rdns_ptr_input");
        var addrInput = document.getElementById("vmr_rdns_address_input");

        if (ipDisp) ipDisp.value = ip;
        if (ptrInput) ptrInput.value = currentPtr || "";
        if (addrInput) addrInput.value = addressId || ip;

        vmrShowTab('network');
        var form = document.getElementById("vmr-rdns-form");
        if (form) form.scrollIntoView({ behavior: "smooth", block: "center" });
    };

    window.vmrSubmitRdns = function (e, form) {
        if (e && e.preventDefault) e.preventDefault();
        var btn = form.querySelector("button[type=submit]");
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Kaydediliyor...';
        }

        var formData = new FormData(form);
        callModuleMethod('update_rdns', formData, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    vmrShowGlobalAlert(res.message || "Reverse DNS (PTR) kaydı güncellendi.", false);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    vmrShowGlobalAlert(res.message || "PTR kaydı güncellenemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowGlobalAlert("Bağlantı hatası: " + err.message, true);
            });
        return false;
    };

    // -------------------------------------------------------------------------
    // Activity Logs: Live Refresh
    // -------------------------------------------------------------------------
    window.vmrRefreshActivityLogsTable = function () {
        var tbody = document.getElementById("vmr-activity-tbody");
        if (!tbody) return;

        callModuleMethod('get_activity_logs', {}, false)
            .then(function (res) {
                if ((res.status === 'successful' || res.success) && Array.isArray(res.data)) {
                    if (res.data.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-secondary"><iconify-icon icon="solar:history-line-duotone" width="32" height="32" class="d-block mx-auto mb-2 text-muted"></iconify-icon>Henüz kayıtlı bir işlem geçmişi bulunamadı.</td></tr>';
                        return;
                    }
                    var rows = document.createDocumentFragment();
                    res.data.forEach(function (l) {
                        var row = document.createElement('tr');
                        [l.action || 'İşlem', l.details || '-', l.ip || '-', l.date || '-', l.is_success === true || l.is_success === 1 ? 'Başarılı' : 'Başarısız'].forEach(function (value) {
                            var cell = document.createElement('td');
                            cell.textContent = String(value);
                            row.appendChild(cell);
                        });
                        rows.appendChild(row);
                    });
                    tbody.replaceChildren(rows);
                }
            })
            .catch(function () {});
    };

    // -------------------------------------------------------------------------
    // Settings: Password Change & OS Reinstall
    // -------------------------------------------------------------------------
    window.vmrSubmitPasswordChange = function (e, form) {
        if (e && e.preventDefault) e.preventDefault();
        if (!confirm("Root parolası değiştirilsin mi?")) return false;

        var btn = form.querySelector("button[type=submit]");
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Güncelleniyor...';
        }

        var formData = new FormData(form);
        callModuleMethod('reset_password', formData, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    form.reset();
                    vmrShowGlobalAlert(res.message || "Root parolası başarıyla güncellendi.", false);
                } else {
                    vmrShowGlobalAlert(res.message || "Parola güncellenemedi.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowGlobalAlert("Bağlantı hatası: " + err.message, true);
            });
        return false;
    };

    window.vmrSubmitReinstall = function (e, form) {
        if (e && e.preventDefault) e.preventDefault();
        if (!confirm("DİKKAT: Sunucu seçilen işletim sistemi ile sıfırlanacak ve tüm veriler silinecektir! Onaylıyor musunuz?")) return false;

        var btn = form.querySelector("button[type=submit]");
        var origHtml = btn ? btn.innerHTML : "";
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<iconify-icon icon="solar:refresh-bold-duotone" class="spin me-1"></iconify-icon> Kurulum Başlatılıyor...';
        }

        var formData = new FormData(form);
        callModuleMethod('reinstall_os', formData, true)
            .then(function (res) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                if (res.status === 'successful' || res.success) {
                    alert(res.message || "İşletim sistemi yeniden kurulumu başlatıldı.");
                    window.location.reload();
                } else {
                    vmrShowGlobalAlert(res.message || "Yeniden kurulum başlatılamadı.", true);
                }
            })
            .catch(function (err) {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
                vmrShowGlobalAlert("Bağlantı hatası: " + err.message, true);
            });
        return false;
    };

    window.vmrEnsureTemplatesLoaded = function () {
        var sel = document.getElementById("vmr_reinstall_template_id");
        if (!sel) return;
        if (sel.options.length <= 1 && (!sel.value || sel.options[0].value === '')) {
            callModuleMethod('get_templates', {}, false)
                .then(function (res) {
                    var tpls = (res && res.data) ? res.data : [];
                    if (Array.isArray(tpls) && tpls.length > 0) {
                        sel.innerHTML = '';
                        tpls.forEach(function (t) {
                            var opt = document.createElement('option');
                            opt.value = t.id;
                            opt.innerText = t.name;
                            sel.appendChild(opt);
                        });
                    }
                })
                .catch(function () {});
        }
    };

    // -------------------------------------------------------------------------
    // Charts use only API measurements. Missing points are never synthesized.
    var vmrRawMetrics = null;
    var vmrActiveFilter = 'daily';
    function metricTimestamp(point) {
        var raw = point.time !== undefined ? point.time : point.timestamp;
        if (typeof raw === 'number' || (typeof raw === 'string' && /^\d+(?:\.\d+)?$/.test(raw))) {
            var number = Number(raw);
            return number > 1e12 ? number : number * 1000;
        }
        return Date.parse(raw);
    }
    function metricPoints(points, filter, now) {
        var period = ({hourly: 3600000, daily: 86400000, weekly: 604800000})[filter] || 86400000;
        return (Array.isArray(points) ? points : []).filter(function (point) {
            var time = metricTimestamp(point);
            return Number.isFinite(time) && time >= now - period && time <= now;
        }).sort(function (a, b) { return metricTimestamp(a) - metricTimestamp(b); });
    }
    function measuredNumber(point, key, factor) {
        if (point[key] === undefined || point[key] === null || point[key] === '') return null;
        var value = Number(point[key]);
        return Number.isFinite(value) && value >= 0 ? value * (factor || 1) : null;
    }
    function drawMetric(canvasId, points, series, unit) {
        var canvas = document.getElementById(canvasId);
        if (!canvas) return;
        var context = canvas.getContext('2d');
        if (!context) return;
        var width = Math.max(200, canvas.parentElement.clientWidth || 300);
        var height = Math.max(140, canvas.parentElement.clientHeight || 180);
        canvas.width = width;
        canvas.height = height;
        context.clearRect(0, 0, width, height);
        context.font = '12px sans-serif';
        context.fillStyle = '#94a3b8';
        var values = series.map(function (item) { return points.map(function (point) { return measuredNumber(point, item.key, item.factor); }); });
        var measured = [].concat.apply([], values).filter(function (value) { return value !== null; });
        if (!measured.length) {
            context.fillText('Bu aralık için ölçüm geçmişi bulunmuyor.', 12, 45);
            canvas.setAttribute('aria-label', 'Bu aralık için ölçüm geçmişi bulunmuyor.');
            return;
        }
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', points.length + ' gerçek ölçüm; birim: ' + unit);
        var maximum = Math.max.apply(Math, measured) || 1;
        context.fillText(maximum.toFixed(1) + ' ' + unit, 4, 14);
        var first = metricTimestamp(points[0]);
        var last = metricTimestamp(points[points.length - 1]);
        context.fillText(new Date(first).toLocaleString(), 4, height - 4);
        series.forEach(function (item, index) {
            context.strokeStyle = item.color;
            context.fillStyle = item.color;
            context.lineWidth = 2;
            context.beginPath();
            var previous = false;
            values[index].forEach(function (value, i) {
                if (value === null) { previous = false; return; }
                var x = 12 + (last === first ? 0.5 : (metricTimestamp(points[i]) - first) / (last - first)) * (width - 24);
                var y = height - 28 - value / maximum * (height - 55);
                if (previous) context.lineTo(x, y); else context.moveTo(x, y);
                previous = true;
                context.fillRect(x - 2, y - 2, 4, 4);
            });
            context.stroke();
        });
    }
    function vmrApplyMetricsData(data, filter) {
        var points = metricPoints(data.points, filter, Date.now());
        drawMetric('vmrCpuChart', points, [{key: 'cpu_percent', color: '#ff7700'}], '%');
        drawMetric('vmrRamChart', points, [{key: 'memory_percent', color: '#3b82f6'}], '%');
        drawMetric('vmrNetChart', points, [{key: 'net_in_bytes_per_second', factor: 8 / 1000000, color: '#10b981'}, {key: 'net_out_bytes_per_second', factor: 8 / 1000000, color: '#f59e0b'}], 'Mb/s');
        drawMetric('vmrDiskChart', points, [{key: 'disk_io_bytes', factor: 1 / 1024, color: '#64748b'}], 'KiB');
        var runtime = data.runtime || {};
        [['vmr-cpu-badge', 'cpu_percent'], ['vmr-ram-badge', 'memory_percent']].forEach(function (entry) {
            var badge = document.getElementById(entry[0]);
            var value = measuredNumber(runtime, entry[1]);
            if (badge) badge.textContent = value === null ? 'Anlık ölçüm yok' : 'Anlık: %' + value.toFixed(1);
        });
        var netBadge = document.getElementById('vmr-net-badge');
        if (netBadge) netBadge.textContent = 'Ölçülen ağ trafiği (Mb/s)';
        var diskBadge = document.getElementById('vmr-disk-badge');
        if (diskBadge) diskBadge.textContent = 'Ölçülen disk I/O (KiB)';
    }
    function vmrFetchRealMetrics() {
        return callModuleMethod('get_metrics', {}, false).then(function (res) {
            if (!res || !(res.status === 'successful' || res.success === true)) throw new Error((res && res.message) || 'Ölçümler alınamadı.');
            vmrRawMetrics = res.data && (res.data.data || res.data);
            if (!vmrRawMetrics || typeof vmrRawMetrics !== 'object') throw new Error('Geçersiz ölçüm yanıtı.');
            vmrApplyMetricsData(vmrRawMetrics, vmrActiveFilter);
        }).catch(function (err) { vmrShowGlobalAlert(err.message, true); });
    }
    function vmrInitCharts() { vmrFetchRealMetrics(); }
    window.vmrSetFilter = function (type, btn) {
        if (['hourly', 'daily', 'weekly'].indexOf(type) === -1) return;
        document.querySelectorAll('.filter-btn').forEach(function (button) { button.classList.remove('active'); });
        if (btn) btn.classList.add('active');
        vmrActiveFilter = type;
        if (vmrRawMetrics) vmrApplyMetricsData(vmrRawMetrics, type); else vmrFetchRealMetrics();
    };
    window.vmrRefreshCharts = function () { vmrFetchRealMetrics(); };
    window.addEventListener('resize', function () { if (vmrRawMetrics) vmrApplyMetricsData(vmrRawMetrics, vmrActiveFilter); });

    function startLiveMonitors() {
        var uptimeEl = document.getElementById('vmr_uptime_val');
        var busy = false, active = true;
        uptimeClock.sync(ctx.status, ctx.uptimeSeconds);
        function renderUptime() { if (uptimeEl) uptimeEl.textContent = uptimeClock.label(); }
        refreshLiveDetails = function () {
            if (busy || !active || document.hidden) return;
            busy = true;
            callModuleMethod('get_status', null, false).then(function (res) {
                if (res.status !== 'successful' || !res.data) throw new Error('Durum alınamadı');
                var data = res.data, machine = data.machine || {}, runtime = machine.runtime || {};
                var status = String(runtime.status || data.status || 'unknown').toLowerCase();
                var value = Object.prototype.hasOwnProperty.call(runtime, 'uptime_seconds') ? runtime.uptime_seconds : (machine.uptime_seconds !== undefined ? machine.uptime_seconds : machine.uptime);
                uptimeClock.sync(status, value);
                var wasRunning = isRunning;
                isRunning = status === 'running' || status === 'active';
                var stopped = ['stopped','shutdown','offline'].indexOf(status) >= 0;
                var txt = document.getElementById('vmr_live_status_txt'), dot = document.getElementById('vmr_live_status_dot');
                if (txt) { txt.textContent = isRunning ? 'ÇALIŞIYOR' : stopped ? 'KAPALI' : 'DURUM BEKLENİYOR'; txt.className = 'val ' + (isRunning ? 'val-green' : stopped ? 'text-danger' : ''); }
                if (dot) dot.className = 'status-dot-pulse ' + (isRunning ? 'green' : stopped ? 'red' : 'amber');
                if (data.access && data.access.protocol && data.access.port) {
                    var accVal = document.getElementById('vmr_live_access_val');
                    if (accVal) accVal.textContent = data.access.protocol + ' :' + data.access.port;
                    var cp = document.getElementById('vmr_live_custom_port_badge');
                    if (cp) cp.style.display = data.access.is_custom_port ? 'inline-block' : 'none';
                    var cc = document.getElementById('vmr_live_connect_copy');
                    if (cc && data.access.connect_hint) { cc.dataset.copy = data.access.connect_hint; cc.title = data.access.connect_hint; cc.style.display = ''; }
                    var uEl = document.getElementById('vmr_live_info_user');
                    if (uEl && data.access.user) uEl.textContent = data.access.user;
                    var pLbl = document.getElementById('vmr_live_pass_lbl');
                    if (pLbl) pLbl.textContent = data.access.is_windows ? 'Administrator Parolası' : 'Root Parolası';
                }
                if (data.ip) {
                    var ipPillVal = document.getElementById('vmr_live_ip_val');
                    var ipInfoVal = document.getElementById('vmr_live_info_ip');
                    if (ipPillVal) ipPillVal.textContent = data.ip;
                    if (ipInfoVal) ipInfoVal.textContent = data.ip;
                }
                if (wasRunning !== isRunning && (isRunning || stopped)) {
                    var controls = document.getElementById('vmr_live_controls');
                    if (controls) controls.innerHTML = isRunning
                        ? '<button type="button" class="btn-ctrl-vibrant restart" data-vmr-action="power" data-value="reboot" title="Yeniden başlat">↻</button><button type="button" class="btn-ctrl-vibrant shutdown" data-vmr-action="power" data-value="shutdown" title="Kapat">⏻</button><button type="button" class="btn-ctrl-vibrant stop" data-vmr-action="power" data-value="stop" title="Zorla durdur">■</button>'
                        : '<button type="button" class="btn-ctrl-vibrant start" data-vmr-action="power" data-value="start" title="Başlat">▶</button>';
                }
                renderUptime();
            }).catch(function () { uptimeClock.sync('unknown', null); renderUptime(); })
              .finally(function () { busy = false; });
        };
        var timer = setInterval(renderUptime, 1000), pollTimer = setInterval(refreshLiveDetails, 15000);
        window.addEventListener('pagehide', function () { active = false; clearInterval(timer); clearInterval(pollTimer); });
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            active = true;
            clearInterval(timer); clearInterval(pollTimer);
            timer = setInterval(renderUptime, 1000); pollTimer = setInterval(refreshLiveDetails, 15000);
            renderUptime(); refreshLiveDetails();
        });
        document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshLiveDetails(); });
        renderUptime(); refreshLiveDetails();
    }

    // Variable identifiers are data, never executable inline JavaScript.
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-vmr-action]');
        if (!button || !button.closest('.vmr-wrapper')) return;
        var value = button.dataset.value;
        switch (button.dataset.vmrAction) {
            case 'power': window.vmrSendAction(value, '', button); break;
            case 'snapshot-rollback': window.vmrRollbackSnapshot(value, button); break;
            case 'snapshot-delete': window.vmrDeleteSnapshot(value, button); break;
            case 'backup-restore': window.vmrRestoreBackup(value, button); break;
            case 'backup-delete': window.vmrDeleteBackup(value, button); break;
            case 'ptr-edit': window.vmrOpenEditPtr(button.dataset.ip, value, button.dataset.ptr); break;
        }
    });

    // Initialize on DOM Ready
    function init() {
        if (isProvisioning) {
            renderSteps(ctx.step || 1);
            runProvisioningPoll();
        } else {
            startLiveMonitors();
            var hash = (window.location.hash || "").replace("#", "").trim();
            if (hash && document.getElementById("vmr-tab-" + hash)) {
                vmrShowTab(hash);
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})(window, document);
