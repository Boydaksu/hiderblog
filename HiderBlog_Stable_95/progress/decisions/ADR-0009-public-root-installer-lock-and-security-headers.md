# ADR-0009: Güvenli Public Kök, Private Sibling Kurulum Profili ve Tekil Güvenlik Başlığı Mimarisi

- **Durum:** Kabul edildi (`R01.06`)
- **Tarih:** 2026-12-01
- **İlişkili Gereksinimler:** `SEC-06`, `SEC-10`

## Bağlam

1. **Web kökü vs. kurulum akışı (`SEC-06`):** `public/` web kökü tasarlanmasına rağmen `install.php` proje kökündeydi; `public/` altında kurulum giriş noktası bulunmuyordu, `public_html` kökünün sabit olduğu paylaşımlı cPanel ortamları için özel sibling düzeni belgelenip kodlanmamıştı ve `public/uploads/` ile Nginx için açık PHP/CGI çalıştırma engelleri eksikti.
2. **Dağılmış güvenlik başlıkları ve boş CSP (`SEC-10`):** Varsayılan `Config` CSP değeri boştu (`null`); `Response::withSecurityHeaders()` ve `Security::headersMiddleware()` birbiriyle çakışıyor, `Cache::servePage()` önbellek isabetlerinde middleware atlandığı için farklı/eksik başlıklar oluşabiliyordu. Admin ve public arayüz için bağlamsal sıkı CSP ve HSTS sahipliği tekilleştirilmemişti.

## Karar

1. **Public-Only Bootstrap & cPanel Sibling Profili (`InstallProfile`):**
   - `public/bootstrap_profile.php` ve `Core\Security\InstallProfile::resolveBasePath()` ile tek girişten üç profil desteklenir: (1) `HIDERBLOG_PRIVATE_ROOT` ortam değişkeni (`env_override`), (2) standart `<root>/public/` düzeni (`standard_public`), (3) cPanel sabit `public_html/` + `../private/` kardeş dizin düzeni (`cpanel_sibling`).
   - `public/install.php` eklendi; her iki kurulum betiği (`install.php` ve `public/install.php`) hem `config.php` hem de `storage/.installed.lock` (`0600`) kontrolüyle fail-closed kilitlenir ve kurulum tamamlandığında otomatik silinir.
   - `HIDERBLOG_INSTALL_TOKEN` veya `storage/.install_token` (SHA-256 + TTL + tek kullanım) aktifken kurulum sihirbazı ve API'si sabit zamanlı token doğrulaması olmadan `403 Forbidden` döner.
2. **Üç Sunucu Profili ve Upload Script Yasağı:**
   - `public/uploads/.htaccess` ve `public/.htaccess` ile `uploads/` altında PHP/CGI/phtml/phar/py/pl/sh çalıştırma ve dotfiles/internal dizin erişimleri kapatıldı; `public/index.php` PHP built-in sunucu (`cli-server`) yolunda da hassas yolları ve `/uploads/*.php` dosyalarını doğrudan çalıştırmayı reddeder.
   - `deploy/nginx-hiderblog.conf.example`, `deploy/apache-hiderblog.conf.example` ve `deploy/cpanel-sibling-bootstrap.md` temiz dağıtım paketine (`build/release-allowlist.json`) dahil edildi.
3. **Tekil Güvenlik Başlığı Sahibi ve Bağlamsal Sıkı CSP (`SecurityHeadersPolicy`):**
   - `Core\Security\SecurityHeadersPolicy` hem normal dinamik yanıtlar hem `Cache::servePage()` statik cache hit'leri hem hata sayfaları için tekil sahip (`App::finalizeResponse()`) olarak konumlandırıldı; `Security::headersMiddleware()` çakışma üretmemesi için pass-through uyumluluk katmanına dönüştürüldü.
   - **Admin / Installer CSP:** İstek başına kriptografik `Request::$cspNonce` ile `script-src 'self' 'nonce-...'` (sıfır `unsafe-inline` script).
   - **Public CSP:** Önbelleklenebilir sayfalarla %100 uyumlu olması için `AnalyticsEngine::scriptHash()` (`data-post-id` ayrıştırmalı sabit JS) ve `SpeculationRules::scriptHash()` deterministik `'sha256-...'` özetleriyle çalışır.
   - `security.csp_mode` (`enforce` | `report-only` | `off`), `security.allowed_hosts` (wildcard + syntax validation), `security.force_https_admin` (non-loopback production varsayılan zorunlu) ve açık `security.hsts_include_subdomains` (varsayılan `false`) kontrolleri devreye alındı.

## Sonuçlar

- Önbellekli ve dinamik yanıtlar birebir aynı CSP/HSTS/güvenlik başlıklarını üretir.
- Paylaşımlı cPanel (`public_html` + `../private`) ve özel sunucu (`DocumentRoot=public/`) profillerinde hassas dosyalar web kökü dışında izole edilir ve `uploads/` üzerinden RCE yüzeyi kapatılır.
- Açık riskler: Canlı Apache/LiteSpeed/Nginx daemon testleri konteyner dışı prodüksiyon/VPS doğrulama adımı olarak `SUPPORT_MATRIX.md` içinde takip edilir.

## Referanslar

- `core/Security/InstallProfile.php`, `core/Security/SecurityHeadersPolicy.php`, `core/Installer.php`, `core/App.php`
- `public/index.php`, `public/install.php`, `public/uploads/.htaccess`, `deploy/*`
- `tests/r01_06_acceptance_test.php`
