# HiderBlog2

Framework'süz PHP 8.4+ blog motoru. Hedef: **tek site, paylaşımlı hosting** (cPanel/FTP, root/SSH/Composer/Node gerekmez). Değişiklik geçmişi: `CHANGELOG.md`.

## Komutlar
- Tüm testler: `php tools/test_runner.php` (JSON için `--json`, tek paket için `--only=lint|r00.01|…|r01.08|features`)
  - `r00.01` temiz release ZIP'ini (`dist/`) üretir; `r00.02` bu ZIP'i kullanır. Tek başına `r00.02` koşacaksan önce `r00.01`'i çalıştır.
  - Ekran görüntüleri için Chrome/Edge otomatik bulunur (`HB_CHROME_PATH` ile değiştirilebilir); tarayıcı yoksa atlanır.
- Veritabanı güncellemesi: `php migrate.php` (önce yedek alır), `--status` yalnızca durumu gösterir
- Yedek: `php backup.php create|list|verify <dosya>|restore <dosya> --yes`
- MariaDB testi (CI'da MariaDB 10.11 ile her push'ta koşar): `HB_TEST_MYSQL_DSN="mysql:host=127.0.0.1;port=3306" HB_TEST_MYSQL_USER=… HB_TEST_MYSQL_PASS=… php tests/database/migrator_test.php`
- Admin HTML anlık görüntüsü: `php tools/admin_snapshot.php --out=<klasör> [--compare=<klasör>]` (refactor öncesi/sonrası tüm admin ekranlarını örnek veriyle birebir karşılaştırır)
- Arayüz kontrolü: `php tools/ui/capture.php [--only=front|admin] [--pages=admin-menus,…]` → `storage/test-output/ui/*.png` + `report.json` (360 px gerçek mobil, açık/koyu, taşma raporu). Arayüz değişikliğinden sonra çalıştır ve görüntülere bak.
- Sağlık raporu: `php doctor.php` (canlıya çıkış / güncelleme sonrası)
- Parola sıfırlama: `php user.php reset-password <kullanıcı>` (gizli giriş; parolayı asla komut argümanı yapma)
- Sürüm etiketleri `vX.Y.Z` (açıklamalı), `App::VERSION` ile aynı commit'e konur.
- Release: `php tools/build_clean_release.php` → `php tools/verify_release_zip.php`; uçtan uca prova `tests/release/rehearsal_test.php`
- Canlıya çıkış ve güncelleme prosedürü: `deploy/CANLIYA-CIKIS.md`. Pakete giren her kök dosya `build/release-allowlist.json` içinde olmalı.
- `public/assets/*` dosyası değişince `php tools/generate_sbom_and_assets.php` (asset manifest'i; test denetler).
- CSS/JS adresleri her zaman sürümlü: admin `$view->asset('/assets/x.css')`, tema `$asset('style.css')`.
- Secret tarama: `php tools/secret_scan.php --target=. --mode=source` (`.gitignore`'daki dosyaları atlar; testlerdeki sahte anahtar satırı `// secret-scan: fixture` ile işaretlenir, yalnızca `tests/` altında geçerli)
- Yerel sunucu: `php -S 127.0.0.1:8080 -t public public/index.php` (config: `config.php`, gitignore'lu)
- Ortam: ServBay (PHP 8.4, MariaDB, nginx), SQLite `storage/database.sqlite`

## Dizinler
- `core/`: çekirdek (App/DI, Router, Database + QueryBuilder, Auth, Security/*, Content/*, Cache, Cron, Media, SEO, Admin controller'ları)
- `modules/`: opsiyonel modül kodu (ads, affiliate, newsletter, wp_importer, analytics, contact, reactions, code_embeds; dondurulmuş: ai_assistant, webhooks)
- `core/Bootstrap/`: açılış kayıtları — `CoreServices`/`ModuleServices` (servis kapsayıcısı), `HttpRoutes` (eklentilerden önce eklenen rotalar), `ModuleHooks` (hook, iş işleyicisi, cron). `App::boot()` yalnızca sırayı yönetir: rotalar → eklentiler → `FrontRoutes` → hook'lar → middleware.
- `core/Installer.php` kurulum sihirbazı; HTML'i `core/Installer/views/` altında (wizard, success).
- `core/Modules/ModuleRegistry.php`: modül açık/kapalı kararlarının tek kaynağı. Yeni bir özellik eklerken rotasını, hook'unu ve menüsünü buradaki `enabled()` ile koşullandır.
- `themes/default`: ön yüz teması; `public/`: tek web kökü (index.php, assets, uploads)
- `storage/`: çalışma verisi (DB, cache, session, log, `test-output/`); hiçbiri commit edilmez
- `tests/`: kabul testleri (`rXX_YY_*.php`, eski iş numaralarıyla adlandırılmış); yeni testler `tests/<alan>/*_test.php` (JSON `{ok,passed,failed,total}` basar, runner otomatik bulur)
- `tools/`: test runner, release builder, secret scan, SBOM; `build/`: release allowlist + manifestler

## Modüller
- Açık: ads, affiliate, newsletter, wp_import, analytics, contact (iletişim formu + gelen kutusu), reactions (tepkiler + okuma çubuğu), code_embeds (kod vurgulama, `:::embed`, lightbox). Dondurulmuş: ai, api, webhooks, updater, plugins, paywall, s3, og_image, speculation, decay.
- Modül açık/kapalı: `config.php` `modules.<id>` (kilitler) > panel ayarı `module_enabled_<id>` > tier varsayılanı.
- Dondurulmuş modülün kodu repoda kalır. `release_excluded` olanlar ZIP'e girmez (`build/release-allowlist.json`).
- Güvenlik testleri dondurulmuş modülleri `tests/fixtures/modules_all_on.php` + `frozen_modules_overlay.php` ile açarak test eder.

## Veritabanı şeması
- Şema yalnızca `core/Database/migrations/` altındaki numaralı dosyalarla değişir (`NNNN_ad.sql`, `.sqlite.sql`+`.mysql.sql` ya da `.php`). Uygulanmış bir dosya asla değiştirilmez; yeni dosya eklenir.
- `0001_baseline.*` iki sürücü için aynı tablo/kolonları tanımlar; `tests/database/migrator_test.php` bunu denetler.
- Baseline sonrası migration'lar idempotent olmalı: kolon/index eklemeden önce kontrol et (`Migrator::columnExists`/`indexExists`, PHP migration) ya da `IF NOT EXISTS` kullan.
- Yedek/geri yükleme: `BackupManager` (oluşturma), `Backup/BackupRestorer` (doğrulama, geri yükleme). Geri yükleme her zaman önce güvenlik yedeği alır.

## İçerik
- Yeni yazıların formatı Markdown; özel bloklar `:::tür Başlık` … `:::` (tip, warning, info, important, summary, faq, steps, pros, cons) — `ContentRenderer::renderDirective`.
- Yazı kaydı `PostRepository::update(..., $expectedVersion)` ile; sürüm uyuşmazsa `PostVersionConflict` (409). Sessiz üzerine yazma yok.
- Yazar URL'leri `users.author_slug` kullanır; giriş kullanıcı adı ön yüzde asla gösterilmez.
- Canonical / robots / sitemap kararları yalnızca `Seo\IndexabilityPolicy` üzerinden verilir (yazılar için `forPost`, sayfalı arşivler için `forArchive`).
- `<head>` etiketleri: yazılar `SeoEngine::renderHeadTags`, liste sayfaları `SeoEngine::renderArchiveHeadTags`; controller'da elle `<meta>` yazma.
- Yeni `public/assets/*` dosyası `build/release-allowlist.json`'a eklenmezse pakete girmez.

## Tema
- Varsayılan tema "sade editoryal": renkler `themes/default/assets/style.css` başındaki token'larda; kontrastı `tests/ui/theme_test.php` denetler (AA ≥ 4.5:1).
- Renk modu admin ayarı (`theme_color_mode`: light/dark/auto, varsayılan light) → `<html data-theme>`. Koyu palet CSS'te iki kopya (`[data-theme="dark"]` ve auto + `prefers-color-scheme`); ikisi aynı kalmalı, test denetler.
- Ön yüzde tek script `themes/default/assets/theme-mode.js` (açık/koyu düğmesi, kod kopyalama, lightbox, tepkiler); başka JS dosyası yok (mobil menü checkbox ile). Satır içi `<script>` yalnızca JSON-LD ve analitik beacon.
- Ön yüz CSP'sinde nonce yok (sayfalar önbellekli): script'lere köken ya da SHA-256 özetiyle izin verilir. Bir modül dış kaynak gerektiriyorsa `security.csp_sources` filtresine ekler (`AdManager::cspSources` örneği); yalnızca `https://köken` ve `'sha256-…'` kabul edilir.
- Sayfa önbelleği tema dosyalarının parmak izini saklar (`Cache::themeFingerprint`); tema değişince eski sayfalar kendiliğinden düşer. Herkese açık HTML tarayıcıda her seferinde doğrulanır (`max-age=0, s-maxage=…`).

## Arka plan işleri
- Uzun süren iş `JobQueue::enqueue(type, payload)` ile kuyruğa alınır; işleyici `core/Bootstrap/ModuleHooks.php` içinde `registerHandler()` ile kaydedilir (modül açıksa).
- İşleyiciler idempotent olmalı (teslim en az bir kez). Uzun işler `JobContext::shouldYield()` / deadline'a bakıp `JobQueue::again($payload, $progress)` döner.
- Paylaşımlı hostingte CLI cron olmayabilir: admin sayfası `runOne()` ile adım adım ilerletebilir (`[data-job-runner]`, `public/assets/admin.js`).
- Örnek çok adımlı iş: `Modules\Affiliate\AffiliateHealthJob` (id imleciyle devam eder, sonucu ayarlara yazar; panel ucu süren işi `JobQueue::activeOfType()` ile bulup bir adım ilerletir).
- Tarihler veritabanında UTC; panelde gün/saat gösterirken `Config::timezone`'a çevir (örnek: `CalendarAdminController`).

## Kurallar
- Üretimde sıfır bağımlılık. Geliştirme araçları serbest, ama release ZIP'ine girmez.
- Metin araması (kullanıcının yazdığı terim) `LIKE` ile elle yazılmaz: `QueryBuilder::whereContainsAny([kolonlar], $terim)` ya da ham SQL'de `Database::containsAnySql()` (Türkçe harf katlama, `%`/`_` kaçışı).
- Birebir parça eşleşmesi (URL, IP, eylem öneki): `QueryBuilder::whereLiteralLike($kolon, $metin, 'contains'|'prefix')`; ham SQL'de `LIKE ? ESCAPE '!'` + `TurkishFold::escapeLike()`.
- Bayt boyutu gösterimi yalnızca `Support\Bytes::human()`.
- SQL her zaman QueryBuilder ya da parametreli sorgu ile. HTML çıktısı escape edilir, kullanıcı HTML'i `HtmlSanitizer`'dan geçer.
- Yetki kontrolü `AuthorizationPolicy`'de, içerik görünürlüğü `ContentAccessPolicy`'de; controller'larda kopyalanmaz.
- Dış HTTP isteği yalnızca `SafeHttpClient` ile. Riskli özellikler `SafetyFlags` ile kapalı başlar.
- E-posta yalnızca `TransactionalMailer` ile (bülten toplu gönderimi `MailTransport` ile, aynı bayrağa bakar); `safety.allow_outbound_dispatches` kapalıyken hiçbir e-posta gitmez. Durum `TransactionalMailer::deliveryStatus()` ile okunur (doctor + panel uyarısı buna bakar).
- Commit öncesi `php tools/test_runner.php` yeşil olmalı. Commit mesajları Türkçe, kısa.
- Eski süreç etiketleri (`ST95`, `SEC-xx`) koddan temizlendi; yenisini ekleme. `rXX_YY` test adları ve `--only=r01.01` anahtarları ile SafetyFlags JSON'undaki `owner_phase`/`requirements` (geriye uyum) kalıyor.

## Admin
- Yeni ya da değiştirilen admin ekranları şablonla yazılır: `$this->view->page($başlık, 'klasör/ad', $veri, $user, ['activeNav' => …])`, şablon `core/Admin/views/klasör/ad.php` (`$e` kaçış, `$view->template('partials/date', …)`).
- Listeler `table.table-cards` + her `<td data-label="…">` ile yazılır (telefonda kart görünümü); anahtar-değer tabloları thead'siz yazılır. Uyarı: `<div class="alert …"><span><strong>Başlık:</strong> metin</span>[düğme]</div>`, alt alta için `alert-stack`.
- Satır içi `style=""` yerine `admin.css` yardımcıları: `hint`, `hint-sm`, `text-muted`, `w-full`, `grow`, `nowrap`, `break-anywhere`, `span-all`, `split-row`, `code-block`. Satır içi stil sayısı yalnızca azalabilir (`tests/admin/view_markup_test.php`).
- Controller action imzası her zaman `(Request $request)` ya da `(Request $request, App $app)` (parametresiz action yok); rota parametresi `$request->routeParam('id')` ile okunur (test denetler).
- Bütün admin ekranları `core/Admin/views/<ekran>/` altında; controller'larda HTML string'i ya da heredoc yok (`tests/admin/no_inline_html_test.php` denetler). Controller düz veri (dizi/değer) hazırlar, işaretlemeyi şablon üretir. Şablonda sınıf adı kullanma (controller'ın `use` satırları şablona geçmez); enum seçeneklerini controller'da `değer => etiket` dizisine çevir.
- Ekrana özel script: `render(..., ['scripts' => ['/assets/x.js']])` (layout sürümlü ve `defer` ekler); satır içi `<script>` gerekiyorsa şablonda `<script<?= $view->nonceAttr() ?>>`.
- Çıktıyı değiştirmemesi gereken admin refactor'larında önce/sonra `tools/admin_snapshot.php` ile karşılaştır (59 ekran, örnek veriyle).
- Panel varsayılan koyu (`:root` token'ları koyu, `[data-theme="light"]` açık). Menü beş gruplu ikon şeridi: `AdminView::buildMenuItems()` her öğeye `group` (panel/icerik/kitle/site/sistem) ve isteğe bağlı alt başlık `section` verir; ikonlar `partials/icon`.
- Görünüm olarak yeniden tasarlanan ekranlar: layout, dashboard, posts/index, posts/form. Diğerleri birebir taşındı, tasarımları eski.
- `tools/ui/capture.php` sayfa adresine `|seçici` eklenirse yüklemeden sonra o öğeye tıklar (ör. menü açık görüntü: `admin-nav`).

## Bilinen açıklar (sıradaki aşamalar)
- Admin ekranlarının çoğunun görsel tasarımı eski (yapı şablonda, tasarım yenilenmedi).
- MariaDB'de CI yalnızca migration'ları test eder; çalışma zamanı testleri SQLite ile koşar.
