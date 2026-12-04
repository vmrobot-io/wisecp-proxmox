# VMRobot WISECP 1.1.0

VMRobot paneliniz üzerinden Proxmox sanal sunucuların kurulumu, güç ve parola yönetimi, OS yeniden kurulumu, hizmete ait yedek/snapshot, VNC konsolu, rDNS ve olay kayıtları. Panel `1.6.25-beta` uyumluluğu için güncellenmiştir.

## 1.1.0 Yenilikleri

- **Yedekleme eklentisi ve yetki ayrımı (Panel 1.6.23–24):** `eklenti yok`, `süresi doldu`, `API anahtarı yetkisiz`, `depo erişilemiyor` ve `boş liste` durumları ayrıştırılır; izin yokken yedek düğmeleri kapatılır. Satın alma/yenileme bağlantısı yalnız WISECP yönetici oturumlarına gösterilir; eski lisanslardaki süresiz haklar korunur.
- **Windows RDP ve özel SSH/RDP portları (Panel 1.6.21+):** Gerçek bağlantı yöntemi (SSH/RDP), port, özel port göstergesi ve kopyalanabilir bağlantı komutu gösterilir; eski paneller için SSH 22 ve RDP 3389 geri dönüşü korunur.
- **Çoklu Proxmox kaynak havuzu kurtarma (Panel 1.6.25+):** Kurtarma eşleştirmesi, sınırı kaldırmadan doğrudan `connection_id` veya API üzerinden doğrulanmış `resource_pool_id` üyeliğiyle yapılır ve yerleşilen gerçek bağlantı hizmete kaydedilir.
- **Kesin ön-kontrol retleri:** Yalnız VM/görev oluşturmadan reddedilen doğrulanmış 4xx ön-kontrol kodları düzeltme sonrası tekrar denenebilir; zaman aşımı ve 5xx yanıtlarında ikinci POST gönderilmez.
- **Hazır plan ve uygulama hazırlığı:** Opsiyonel ürün-bazlı `plan_id` seçimi, indirilen/tamamlanmamış şablonların filtrelenmesi, uygulama minimum kaynak ve `app_ready` kapısı, panel origin VNC konsolu doğrulaması eklendi.

## Bağlantı
Her hosting firması kendi VMRobot panel URL ve kendi API tokenını WISECP sunucu kaydına girer. Token Access Hash alanına yazılır. Bölgeler (api-tr, tr-api2, api-de) firmanın VMRobot paneli tarafından kurulum imzasıyla kullanılır; ham bölgesel API URL, WISECP API Adresi değildir. Panel Bearer API sözleşmesi ile bölgesel signed installation API sözleşmesi farklıdır. TLS sertifika doğrulaması zorunludur.

## Ödeme ve otomatik kurulum
Üründe VMRobot modülü, geçerli bağlantı, sunucu kaydı ve Otomatik Kurulum açık olmalıdır. Ürünün varsayılan OS alanı isteğe bağlıdır. Müşterinin seçimi önceliklidir; seçim yoksa bağlantının varsayılan veya ilk kullanılabilir şablonu alınır. Geçersiz açık seçim reddedilir. WISECP ödemeyi onayladıktan sonra kendi kuyruğu create() çağırır. Cron çalışmalıdır. Modül ödeme onayını veya firmanın fraud politikasını atlamaz. 401 hatasında API anahtarı düzeltilmeden kurulum başlayamaz. Asenkron VM kurulumu kayıtlı niyet/parola üzerinden izlenir. API kurulumu kabul edince hizmet active olur ve müşteri kurulum ilerleme ekranını açabilir. Yönetim işlemleri VM erişime hazır olana kadar kapalı kalır. API `ready` alanını sunmuyorsa açık erişim hazırlığı, pozitif VMID ve kararlı VM durumu birlikte aranır. Kayıp yanıt ikinci VM oluşturmaz.

## Kaynak ve yedek politikası
CPU/RAM/disk ürün ayarından ve aktif satın alınmış addon toplamlarından alınır; serbest metin requirements veya ham POST daha yüksek kaynak tahsis ettiremez. memory_mb MB, disk_gb GB kullanır. Ürüne backup_target_id UUID tanımlanmadan müşteri yedek oluşturamaz. Global backup schedule çalıştırma veya depolama yenileme müşteri eylemi değildir.

## Kayıtlar
WISECP Modül Kayıtları, Hizmet Geçmişi ve müşteri İşlem Geçmişi modül eylemlerini gösterir. Parola, API tokenı, console ticket veya request body kaydedilmez. Müşteri yalnız kendi VM/hizmetinin kayıtlarını görür. Başarılı polling çağrıları logları doldurmaz. Müşteri ekranı öncelikle WISECP'in kalıcı hizmet olaylarını okur; eski çekirdeklerde hizmet/kurulum kapsamındaki özel yerel günlük kullanılır.

## Kurulum / güncelleme
Sunucu paketi coremio/modules/Servers/VMRobot altına yerleştirilir. Yönetim companion paketi Tools > Addons ZIP yükleyicisinden yüklenebilir; VMRobot yönetim sayfasındaki güncelleme işlemi, bundled server dosyalarının hashlerini doğrular, özel yedek alır ve uygular. Sunucu tokenları ve hizmet kayıtları DB içinde korunur. Başarısız uygulama yazılan dosyaları geri alır. Eski tahmini VM kimliği kurtarması kaldırılmıştır; kayıp legacy UUID bir yöneticinin kesin eşleştirmesini gerektirir.

## Destek
WISECP v5 / PHP 8.1+ / cURL. Panel API v1: /machines, /connections/{id}/templates, /rdns, machine-scoped backup/snapshot/console/metrics. API v1 ISO rotaları sunmadığı için ISO desteği ilan edilmez. Native chart yalnız gerçek ölçüm gösterir. Console panel dışındaysa sunucu ayarındaki console_origins listesine kesin HTTPS origin girilir.

02.12.2026 tarihinde `1.1.0` paketi için tüm PHP/JavaScript sözdizimi kontrolleri, birim/regresyon testleri ve manifest/varlık bütünlüğü doğrulandı. Önceki 14.10.2026 canlı kontrolüne ek olarak, Panel `1.6.25-beta` üzerinde çoklu Proxmox havuzu, özel portlu Windows/Linux yeniden kurulumu, yedekleme lisans ayrımı ve canlı geçiş kabul testleri canlı panel ortamında ayrıca yürütülmelidir. Firma kendi WISECP resmi cronunu dakikada bir, PHP/ionCube/cURL çalışan site kullanıcısıyla kurmalıdır.
