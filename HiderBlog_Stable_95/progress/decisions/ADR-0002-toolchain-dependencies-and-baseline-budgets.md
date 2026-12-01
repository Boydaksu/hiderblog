# ADR-0002 — Sıfır Üretim Kurulum Bağımlılığı, Geliştirme/Build Araç Zinciri ve Sayısal Bütçeler

- **Status:** accepted
- **Tarih, task, requirement, karar sahibi/onay:** 2026-11-29 UTC | `R00.02` | `PUB-01` | Geliştirme & Güvenlik Programı (ST95)
- **Bağlam ve eski kaynak kuralı:**
  - Eski `00_AI_MASTER_INSTRUCTIONS.md`, Composer (`vendor/`), Node.js, npm, Webpack, Vite, React, Vue ve jQuery dahil her türlü bağımlılığı istisnasız yasaklamaktaydı.
  - Eski `PROGRESS_TRACKER.json` 36/36 alt fazı `completed` olarak işaretlemekte, ancak test runner, SBOM, asset manifest veya baseline ölçüm kanıtı bulunmamaktaydı.
  - `02_DATABASE_SCHEMA.sql` ile `core/Database/schema.sql` karşılaştırmasında tüm 17 tablo DDL'sinin özdeş olduğu (yalnız 3. satır yorum farkı) doğrulandı.
- **Alternatifler ve trade-off:**
  1. *Tüm bağımlılıkları tamamen yasaklamak:* HTML temizleyici (`SEC-01`), CommonMark parser (`PUB-02`), TOTP/QR veya SMTP/MIME protokollerini el yapımı regex'lerle sürdürmeyi zorlayarak güvenlik açığı ve bakım maliyeti üretir.
  2. *Paneli ve ön yüzü ağır JS SPA framework'üne (React/Vue) taşımak:* Paylaşımlı hosting / sıfır üretim build hedefini, SSR hızını ve sade monolitik mimariyi bozar.
  3. *Sıfır üretim kurulum bağımlılığı + denetlenmiş küçük bağımlılıklar + dev/build araç zinciri (seçilen):* Hedef sunucuda Composer/Node/Redis/daemon gerektirmeden FTP/ZIP kurulumu korunur; geliştirme/test/build zamanında Composer 2.x, Node 23.x, npm 10.x ve test araçları serbesttir; güvenlik-kritik protokoller için küçük, bakımlı, izinli lisanslı ve SHA-256/SBOM ile izlenen paketler (ör. HTML sanitizer, CommonMark) yalnızca gerektiğinde paketlenerek dağıtılır.
- **Karar ve gerekçe:**
  1. **Üretim ve Build Sınırı:** Hedef paylaşımlı hosting ortamında `composer install` veya `npm run build` çalıştırılmayacaktır. Geliştirme ve paketleme `composer.json`, `package.json`, `tools/generate_sbom_and_assets.php`, `tools/test_runner.php` ve `tools/build_clean_release.php` ile yönetilir; `composer.json`, `package.json`, `node_modules/` ve denetlenmemiş `vendor/` release allowlist dışındadır.
  2. **Üçüncü Taraf Paket Kabul Kriteri:** İzinli lisanslar yalnızca `MIT`, `BSD-2-Clause`, `BSD-3-Clause`, `Apache-2.0`, `ISC` olarak belirlenmiştir. Her yeni paket `build/sbom.json` içinde sürüm, lisans, SHA-256 ve ilgili ADR ile kaydedilir. Ağır SPA framework'leri (React/Vue/Angular) kullanıcı onayı ve ayrı ADR olmadan yasaktır.
  3. **Tarihi Kayıtların Çözümü:** Eski 7 MD, 2 SQL ve `PROGRESS_TRACKER.json` (`36` alt faz) `progress/evidence/R00.02/legacy_subphase_inventory.json` içine haritalanmıştır; eski `completed` statüsü yeni ST95 kabulü sayılmaz.
  4. **Windows PHP 8.4 Taşınabilirlik Düzeltmesi:** R00.02 izole test sunucusu kurulumunda Windows NTFS/AppContainer token'larında `is_readable()` fonksiyonunun okunabilir dosyalarda bile `false` döndürdüğü tespit edildi. `Core\Support\FilesystemProbe::isReadableFile()` ile POSIX'te `is_readable()`, Windows'ta `is_readable()` başarısızsa `@fopen($path, 'rb')` fallback'i eklendi (`Config`, `ThemeManager`, `ThemeManifest`, `Session`, `Cache`, `Cron`, `PluginManager`, `PluginManifest`, `Security`).
  5. **Sayısal Asset, Performans ve Kalite Bütçeleri (R00.02 Baseline Referanslı):**
     - **Mevcut R00.02 Baseline Asset Boyutları (`build/asset-manifest.json`):**
       - `themes/default/assets/style.css`: `14.891 B` (`3.177 B` gzip)
       - `public/assets/admin.css`: `27.171 B` (`5.000 B` gzip)
       - `public/assets/admin.js`: `13.879 B` (`3.557 B` gzip)
       - `public/assets/editor.js`: `29.196 B` (`6.827 B` gzip)
     - **Hedef Asset Bütçeleri (R06+):**
       - Public kritik sayfa CSS: `<= 16 KB` gzip; Public kritik sayfa JS: `<= 5 KB` gzip (okuma için `0 B` zorunlu JS).
       - Admin kabuk (`admin.js`): `<= 25 KB` gzip; Admin CSS: `<= 25 KB` gzip.
       - Editör route-split JS (`editor.js` ve modülleri, yalnız editör rotalarında): `<= 45 KB` gzip; public sayfalarda `0 B` admin/editör JS.
     - **Hedef Sorgu, TTFB ve Bellek Bütçeleri:**
       - Basit public sayfa sorgu sayısı: `< 20` sorgu/istek (R00.02 baseline: ana sayfa `12`, tekil yazı `11`, 100-yazılık uncached ana sayfa `11` sorgu).
       - Cache hit p95 TTFB: `< 200 ms`; uncached basit sayfa `< 500 ms` (R00.02 izole `php -S` opcache=off SQLite baseline: cold `52.94 ms`, warm p95 `45.89 ms`).
       - Paylaşımlı hosting bellek bütçesi: `<= 128 MB` PHP `memory_limit` altında bounded çalışma (R00.02 baseline peak: `6 MB`).
     - **Kalite Puanlama Ağırlıkları (`ST95_QUALITY_RUBRIC.md` teyidi):** Güvenlik & Yetki `%20`, Veri Güvenliği / Restore / Update `%15`, Yayıncılık / Editör `%15`, SEO/GEO `%15`, Performans / Hosting `%15`, Premium UI/UX / Erişilebilirlik `%15`, Modüller / SDK / Portability `%5`; eşik genel `>= 9.5`, her boyut `>= 9.0`, UI/UX `>= 9.5`, açık P0/high sıfır.
- **Backwards compatibility / rollback:** `Core\Support\FilesystemProbe` yalnızca Windows'ta `is_readable()` false döndüğünde ek okuma yoklaması yapar; POSIX davranışı değişmez. Yeni `composer.json`, `package.json`, `build/` ve `tools/` dosyaları üretim uygulamasını değiştirmez.
- **Test ve kabul:** `php tools/test_runner.php --json` (PHP lint, JS syntax check, SBOM/asset manifest doğrulaması, R00.01 38/38 regresyonu ve R00.02 izole sunucu + 14 rota smoke + 100-yazı baseline + 4 tarayıcı ekran görüntüsü).
- **Açık risk ve takip işi:**
  - `Installer`, `Updater`, `MediaEngine`, `OgImageGenerator`, `S3StorageClient`, `SqliteManager` ve `WpWxrImporter` içindeki diğer `is_readable`/`is_writable` çağrıları ilgili fazlarda (`R01.06`, `R02.04`, `R03.04`, `R08.01`) Windows uyumluluğu açısından ele alınacaktır.
  - MariaDB/MySQL canlı sunucu paritesi, Apache/LiteSpeed/Nginx sanal sunucu testleri ve OPcache/APCu profilleri sandbox servisleri başlatıldığında/canlı pilot ortamında tamamlanacaktır (`SUPPORT_MATRIX.md`).
