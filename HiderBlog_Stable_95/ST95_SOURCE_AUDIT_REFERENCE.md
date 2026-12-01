# HiderBlog — Bağımsız teknik denetim ve ürün değerlendirmesi

**Tarih:** 28 Kasım 2026  
**İncelenen paket:** `hiderblog.zip`  
**Kapsam:** mimari, güvenlik, SEO/GEO, performans, yayıncılık, veri, işletim, eklenti/tema, ticari ürün olgunluğu  
**Karar:** Mevcut çekirdeği koruyarak güvenlik ve yayıncılık odaklı stabilizasyon; yeni özellik geliştirmesini geçici olarak durdur.

## 1. Yönetici özeti

HiderBlog, sıradan bir blog prototipinden ileri düzeyde: framework gerektirmeyen PHP çekirdeği, PDO, yönlendirme ve middleware, depolar, event/filter, server-side tema, Markdown/blok editörü, medya optimizasyonu, SEO, çoklu dil, dosya cache, WordPress göçü, yedekleme ve geniş modül seti gerçekten kaynak kodunda mevcut. Proje yeniden yazılmayı gerektirmiyor. Fakat mevcut yapı, geniş özellik listesinin üretim güvenilirliğinin önüne geçtiği bir sürüm. `PROGRESS_TRACKER.json` v1–v3'ün bütün 36 alt fazını tamamlanmış gösteriyor; bunun üretim kabulü olduğuna dair test kanıtı pakette yok.

En önemli sonuç: WordPress'in eklenti sayısı azaltılmalı, fakat karmaşıklığı çekirdek içine kontrolsüz taşınmamalı. Güçlü çekirdek, tüm özellikleri her istekte çalıştıran değil, gerekli kabiliyetleri güvenilir şekilde sunan çekirdektir. Özellikle HTML temizleme, rol/yayın politikası, cache güvenliği, uzak ağ istekleri, güncelleme ve geri yükleme düzeltilmeden gerçek müşteri veya değerli içerik barındırılmamalı.

Öneri: **HiderBlog 1.0 Stable** adında yeni bir kabul hedefi belirle. Bu mevcut sürüm numaralarını otomatik olarak geri almak anlamına gelmez; tüm ileri modüller korunabilir, ancak doğrulanmayanlar varsayılan kapalı/deneysel olmalı. SEO, editör, kullanıcı güvenliği, medya, cache, göç ve geri dönüş ilk öncelik.

## 2. Yöntem ve sınırlar

- Arşiv: 458 kayıt; bunların 229'u `__MACOSX` kopyası/metadata kaydı. Gerçek proje ağacı 229 kayıt (dizinler dahil). 7 Markdown belge, iki SQL şema dosyası, ilerleme JSON'u ve kaynaklar incelendi. `core`, `modules`, `public`, `themes` altındaki PHP/JS toplamı 46.470 satır. Bu bir karmaşıklık ölçüsü değil, kapsam göstergesidir.
- PHP 8.4.24 CLI ile 141 PHP dosyasının tamamına `php -l` çalıştırıldı; hepsi sözdizimi kontrolünden geçti.
- Paketteki SQLite dosyası Python sqlite3 ile salt okunur incelendi: 17 uygulama tablosu; `PRAGMA integrity_check` sonucu `ok`, `foreign_key_check` ihlal sayısı 0. Bu yalnızca verilen DB örneğini doğrular, tüm uygulamanın veri güvenliğini değil.
- HTML temizleyici bağımsız PHP çağrısı ile sınandı: tırnaksız tehlikeli URL şemalı örnek HTML temizleyiciden değişmeden geçti. Tarayıcıda saldırı veya gerçek ağ isteği yürütülmedi.
- Kurulu konfigürasyon, DB, oturum dosyaları ve cache içeren paket incelendi; anahtar ve oturum içeriği rapora kopyalanmadı.
- PHP ortamında PDO MySQL/SQLite sürücüleri, mbstring, cURL, DOM, GD, ZIP gibi gereken uzantılar yok. Bu nedenle tam kurulum, HTTP uçtan uca senaryo, gerçek MySQL/MariaDB, Apache/LiteSpeed/Nginx, tarayıcı, mail, S3, dış ağ ve yük testleri yapılmadı. Kod üzerinden kesin görülen davranışlar ile çevresel test gerektiren riskler ayrı sınıflandırıldı. Uygulama kaynak dosyaları değiştirilmedi.
- Harici SEO ve güvenlik tavsiyeleri, bölüm 13'teki resmi Google/OWASP kaynaklarıyla karşılaştırıldı. SEO sıralaması, güvenlik sertifikası veya performans puanı garanti edilmez.

### Önem ve kanıt sınıfları

P0: canlıya çıkış engeli; P1: temel ürün olgunluğu/güvenilirlik; P2: ölçek ve ürün kalitesi; P3: sonraki sürüm. **K:** statik kodda somut davranış; **D:** yerel deneyle doğrulandı; **R:** koddan görülen risk, ortam/entegrasyon testi gerekli; **Ö:** tasarım/ürün önerisi veya bulunamayan özellik. P0 listesi doğrulanması ve giderilmesi gereken riskleri de kapsar; internetten sömürüldüğü iddia edilmez.

## 3. Korunması gereken doğru kararlar

| Karar | Değerlendirme |
|---|---|
| Framework gerektirmeyen PHP + PDO | Shared hosting için uygun; ağır bağımlılık ve daemon zorunluluğu yok. PDO wrapper ve query builder doğru yön, fakat parametre bağlamayı otomatik güvenlik kanıtı sayma. |
| `public/` web kökü | Özel dosyaları dışarıda tutma yaklaşımı doğru; kurulum ve hosting uyumu tamamlanmalı. |
| Server-side HTML ve Vanilla JS | Blog ön yüzünde çok iyi varsayılan; yönetim paneli aynı yasaklara mahkûm olmak zorunda değil. |
| Depolar, enum, typed DTO, middleware, event | Modülerlik için iyi temel, mevcut kod korunabilir. |
| Argon2id/Bcrypt, oturum rotasyonu, CSRF middleware | Olumlu; rol/nesne politikası, oturum yönetimi ve güvenlik testleri eklenmeli. |
| Canonical, hreflang, parçalı sitemap, JSON-LD | SEO'nun temelini atmış; tüm yüzeylerde tutarlı uygulanmalı. |
| GD/Imagick, WebP/AVIF, srcset | Çok değerli; medya kaynak limitleri, içerik içi responsive görüntüler ve kuyruk gerekli. |
| CLI + pseudo-cron | Shared hosting kısıtlarına uygun; cache bypass ve iş dayanıklılığı çözülmeli. |
| SQLite + MySQL/MariaDB | Gerçek ürün farklılaştırıcısı; iki veritabanı için migration/test matrisi şart. |
| WordPress WXR importer, backup, child themes | Doğru ticari odak; geri yükleme, SEO koruması, uyumluluk ve geri dönüş öncelikli. |

## 4. Güvenlik denetimi

### SEC-01 — [P0/D] HTML temizleyici güvenlik sınırı olamaz
**Kanıt:** `core/Content/ContentRenderer.php:338–357` bloklanan etiketleri ve event attribute'larını regex ile kaldırıyor; yalnız tırnaklı href/src değerlerini `sanitizeUrl()` ile işliyor. Tırnaksız tehlikeli URL örneği yerel testte korunuyor. `PostController::preview()` ve `public/assets/editor.js` sunucu HTML'ini `innerHTML` ile gösteriyor. HTML içeriği, import ve önizleme saldırı yüzeyi. Özel SVG/MathML, farklı öznitelikler, malformed HTML ve tarayıcı parser davranışları ayrı risk.
**Neden böyle olmamalı?** Güvenlik için HTML grameri, birkaç düzenli ifadeyle doğru uygulanamaz. WordPress alternatifi yapmak, HTML purifier yazmak zorunda olmak değil.
**Çözüm:** bakımı yapılan, denetlenmiş allowlist sanitizer'ı sürümü/hash'i sabitlenmiş biçimde dağıt; izinli etiket/attribute/URL protokolü ve güvenli embed blokları; tüm yazı/HTML import/API/preview/newsletter girişlerine ortak politika; CSP ikinci savunma. Reklam kodu gibi bilinçli raw HTML ayrı yönetici yetkisi ve audit altında. **Kabul:** OWASP uyumlu saldırı örnekleriyle unit + tarayıcı testleri; izinli normal HTML bozulmaz, yasak yürütülebilir içerik hiçbir yüzeyde çalışmaz.

### SEC-02 — [P0/K] Yazar yayınlama kuralı sunucuda uygulanmıyor
**Kanıt:** `core/Enums/UserRole.php::canPublish()` editör ve yöneticiyi yetkili sayıyor. `core/Admin/AdminRoutes.php` yazı/sayfa store/update rotalarında yalnız auth kullanıyor; `PostController::handleStore()` (287+) ve `update()` (108+) form girdisini depoya geçiriyor. `PostRepository::validateAndPrepare()` (531+) gönderilen status'u alıyor, rol kontrolü yapmıyor. `canModifyPost()` mülkiyeti denetliyor fakat statü geçişini değil.
**Etki:** yazarın kendi içeriğini doğrudan yayımlaması/zamanlaması ve yayın iş akışını atlaması mümkün görünüyor. UI gizlemek çözüm değil. **Çözüm:** actor + capability + resource içeren merkezi `PublicationService` ve explicit durum geçişi; admin ve API aynı servisi kullanmalı. **Kabul:** yazar için draft/review izinli, publish/schedule yasak; editör ve admin sınırları, sahiplik ve silme/geri alma negatif testleri.

### SEC-03 — [P0/K/R] İçerik kilidi ve Markdown cache sızıntısı
**Kanıt:** `ContentLocker::registerHooks()` (645+) erişimi olan isteğe tam Markdown, diğerlerine teaser veriyor. `FrontController::single()` erişimli kilitli Markdown için no-cache kullanıyor; fakat `core/Controllers/SeoController.php::postMarkdown()` ve `postMarkdownDefaultLang()` çıktıyı koşulsuz public cache/LiteSpeed header ile döndürüyor. Bu korumanın ayrı rotalarda unutulması. `SeoEngine::renderPostAsMarkdown()` ayrıca TL;DR alanını hook dışında ekliyor; hassas özet politikası ayrı ele alınmalı.
**Etki:** yetkili içeriğin ortak proxy/LSCache tarafından anonim kullanıcıya sunulma riski; doğrulanmış bir canlı sızıntı değil. **Çözüm:** tüm HTML/Markdown/API/feed/schema/preview yüzeyleri ortak `ContentAccessPolicy` ve `CachePolicy` kullansın; kişiye göre değişen kilitli içerik private/no-store. **Kabul:** A yetkili/B anonim kullanıcı ile her rota ve cache katmanında negatif test; statü/kilit değişiminde purge.

### SEC-04 — [P0/K/R] SSRF: uzak URL isteyen modüller farklı kontroller yapıyor
**Kanıt:** `core/Seo/BrokenLinkChecker.php:304–391` domainleri DNS sonucu açısından kontrol etmiyor, redirect takip ediyor. `modules/wp_importer/WpWxrImporter.php:521–559` ilk IPv4 DNS sonucunu özel/rezerv ağ açısından kontrol ediyor fakat redirect hedefleri aynı politikayla yeniden doğrulanmıyor; DNS pinning yok. `modules/webhooks/WebhookDispatcher.php:218–221,625+` HTTP/HTTPS URL ve TLS kontrolü var, özel ağ adresi politikası yok. S3 endpoint ve diğer HTTP istemcileri de aynı denetime dahil olmalı.
**Etki:** editör tarafından girilen dış linkler, import, yönetici webhook ayarları üzerinden hosting sunucusunun iç ağ kaynaklarına ulaşma riski; canlı ağ testi yapılmadı. **Çözüm:** tek `SafeHttpClient`: protokol/port/host allowlist, A ve AAAA doğrulama, private/link-local/reserved engeli, doğrulanmış IP'ye bağlantı, redirect yeniden doğrulama veya kapatma, max response bytes, timeout ve egress politika. Bilerek iç ağ isteyen yönetici entegrasyonu ayrı izin. **Kabul:** mock DNS + HTTP ile redirect/rebinding/IPv6/özel IP negatif testleri.

### SEC-05 — [P0/K] Dağıtım paketinde canlı çalışma verileri var
**Kanıt:** `config.php` (app key mevcut), `storage/database.sqlite`, `storage/sessions/sess_*.json`, analytics dedup dosyaları, cron state/lock. Paketteki gerçek veriler raporda ifşa edilmedi. **Etki:** kaynak kodunun paylaşılması halinde şifre hash'leri, uygulama anahtarları, kişisel veri ve geçerli olabilecek oturumlar aynı pakette taşınabilir. **Çözüm:** kaynak/dev/production release ayrımı; `config.example.php` ve boş storage dışında hiçbir runtime veri yayınlama. Paylaşılmış üretim anahtarları ve tokenlar varsa döndür, oturumları iptal et. Build allowlist ve secret scan. **Kabul:** temiz ZIP otomatik kontrolü.

### SEC-06 — [P0/K/R] Web kökü ile kurulum akışı çelişiyor
**Kanıt:** `01_ARCHITECTURE_AND_DIRECTORY.md` DocumentRoot=`public/`; `install.php` proje kökünde. `App::dispatch()` (861+) `/install.php` isteğini içeride ele alabiliyor, fakat kurulumun tüm dosya/sunucu senaryolarında erişilebilirliği kanıtlanmamış. Arşiv zaten kurulu; `install.php` config varsa 403 verir. Kökü doğrudan `public_html` yapmak ise `config`, `modules`, `plugins`, docs ve runtime dosyalarını yanlış web kökü altında bırakabilir. `core/.htaccess` ve `storage/.htaccess` Nginx'te çalışmaz; Nginx örneği pakette yok.
**Çözüm:** public-only kurulum profili + cPanel ana domain sabit web kökü için private dizin/bootstrap planı, Apache/LiteSpeed/Nginx tam yapılandırma örneği, dışarıdan erişim probe, setup lock/tek seferlik kurulum tokenı. Upload dizininde PHP/CGI çalıştırmayı açıkça kapat. **Kabul:** hassas dosyalara dışarıdan erişim yok; 3 sunucu türünde temiz kurulum.

### SEC-07 — [P0/K/R] Public cache güvenlik ve TTL politikasını atlıyor
**Kanıt:** `public/.htaccess:40–58` yalnız hb_session/hb_nocache ve Accept markdown koşullarını kontrol ediyor. `Cache::isRequestCacheable()` (228+) paywall/preview cookie, JSON ve config session adını da kontrol ediyor. Rewrite yalnız dosya mevcut mu diye bakıyor; `Cache::servePage()` metadata expiry kontrolü PHP'de kalıyor. `App::boot()` bakım/cache/security middleware sırası; Apache statik dosya PHP'nin tamamını bypass ediyor. Cache mirror doğrudan URL'den de sunulabilir. `Cron::pruneExpiredCachePages()` temizliyor ama cron yok veya gecikirse süre aşımı sunulabilir.
**Çözüm:** v1'de public mirror varsayılan kapalı; PHP cache üzerinden tek politika. Sunucu-native cache ayrı test profili: cookie/authorization/host/Accept vary, expiry, no-store, bakım, güvenlik header, cache purge ve erişim kontrolü tutarlı. **Kabul:** cache hit/miss aynı güvenlik başlıkları, stale içerik, bakım ve private veri testleri.

### SEC-08 — [P0/K] Güncelleyici imza ve tam sürüm bütünlüğü eksik
**Kanıt:** `core/Updater.php:510–665` checksum varsa doğruluyor; SHA-256 zorunlu değil ve bağımsız imzalı manifest yok. İndirme yalnız `core/` değiştiriyor; `modules/`, admin JS/CSS, temalar ve diğer dosyalar eski kalıyor. `App.php` açılış etiketinin varlığı gerçek boot testi değil; optional validator kullanılıyor. İki rename arasında kısa pencere var. **Çözüm:** Ed25519 imzalı manifest, hash zorunlu, sabit yayıncı anahtarı, tam sürüm paketleme ve uyumluluk; staged update, bakım/lock, migration/backup, health check, OPcache reset stratejisi, rollback. **Kabul:** bozuk/imzasız/yanlış sürüm reddi; modül+asset değişimi, migration fail, yarım kalma ve otomatik recovery testleri.

### SEC-09 — [P1/K/R] TOTP secret, kurtarma ve kritik eylem doğrulaması
**Kanıt:** `Security::enableUserTotp()` secret'ı DB'de doğrudan saklıyor (222); `verifyUserTotp()` pencere toleransı ile doğruluyor. Kullanıcı yönetimi/şifre kurtarma oturum ekranları için ayrı rotalar bulunmadı. **Çözüm:** secret AEAD encryption, recovery kodları hash, kullanılan TOTP step'in tekrarını önleme, 2FA disable ve backup/update/token işlemlerinde yeniden doğrulama. Giriş IP+hesap+global throttle, paralel file/APCu limiter testi. **Kabul:** eski/replay kodları ve iptal edilmiş session/token reddi.

### SEC-10 — [P1/K/R] CSP varsayılan olarak boş; güvenlik başlıkları katmanlara dağılmış
**Kanıt:** `config.example.php` ve `Config::defaultConfig()` CSP=null, force_https=false. `Response::withSecurityHeaders()` temel başlıklar ve HTTPS'te HSTS ekliyor; `Security::headersMiddleware()` DB ayarlarını ekliyor, cache hit bu middleware'i atlayabilir; statik .htaccess aynı politikayı tam taşımıyor. **Çözüm:** nonce/hash/harici script ile sıkı CSP, admin ve public ayrı politika, HSTS kararının tek sahibi, proxy/TLS/host allowlist. HTTP'de yönetici girişi kapatılmalı; subdomain HSTS bilinçli ayar. **Kabul:** CSP report-only geçişi ve cache dahil test.

### SEC-11 — [P1/K/R] API token saklama ve scope modeli kaba
**Kanıt:** `ApiTokenManager` token hash saklıyor (doğru), ancak tüm kayıtları `settings.api_tokens_json` tek JSON alanında tutuyor, kullanımı güncellerken tüm diziyi yazıyor. `ApiScope` read/write/admin geniş haklar; `ApiV1Controller::showPost()` WRITE ile taslak/lock bypass yetkisi ilişkilendiriyor. **Çözüm:** token tablosu, per-resource/action scope, kullanıcı devre dışı kalırsa token iptali, audit, indexed lookup, last_used throttling, rotation. **Kabul:** yalnız içerik oluşturabilen token başka taslakları okuyamaz veya ayar değiştiremez.

### SEC-12 — [P1/K/R] Uygulama anahtarında güvenli hata davranışı ve secret yönetimi
**Kanıt:** `Config` boş app_key default; `MaintenanceMode::signingKey()` sabit fallback; modüllerde AES-GCM ve ayrı fallback/anahtar türetme yaklaşımı. `AiAssistant`, `NewsletterManager`, `Updater`, `WebhookDispatcher` ayrı şifreleme yardımcılarına sahip. **Çözüm:** boş anahtarda production boot fail, tek SecretVault + HKDF amaç ayrımı + key version, rotation, mask, migration. Config izinleri 0600 mümkünse; backup encryption. **Kabul:** eksik anahtar kabul edilmez, eski anahtar geçişi kayıpsız.

### SEC-13 — [P1/K/R] Public analitik endpoint kötüye kullanıma açık
**Kanıt:** `EngagementController::trackAnalytics()` istemciden path, post_id, seconds/event kabul edip AnalyticsEngine'e iletir. Route üzerinde auth/rate middleware yok. Engine bot/path filtreleri ve süre clamp uygulasa da istemci ölçümü doğrulayan sınır görünmüyor. **Çözüm:** route/post ilişki doğrulama, max payload, allowlisted event/path, rate/quota, signed short-lived page context, batch write; sahte metrikleri ayrı tut. **Kabul:** rastgele path/post ve yoğun beacon veritabanını büyütemez.

### SEC-14 — [P1/K] Lead unlock token boşken zorunlu doğrulama yapılmıyor
**Kanıt:** `ContentLocker::unlockWithEmail()` (358+) token sadece null/boş değilse doğrulanıyor. Ayrıca lead ile e-bülten aboneliği aynı tablodan yönetiliyor. **Çözüm:** form token zorunlu, post-id ve expiry bağlama; lead edinimi/abonelik rızası ayrımı; rate limit başarılı ve başarısız istek bütçesi; e-posta doğrulama ile gerçek üyelik ayrı. **Kabul:** token eksik/yanlışsa red; pazarlama rızası vermeyen kişi kampanyaya girmez.

### SEC-15 — [P1/R] Plugin Panic Shield sandbox değil
**Kanıt:** `PluginManager::bootPlugins()` PHP entry dosyasını aynı süreçte `require` ediyor ve Throwable yakalıyor. Eklenti DB, dosya, ağ ve secret erişimine sahip olabilir; daha önce kaydettiği event handler/yan etkileri catch geri almaz. **Çözüm:** güvenilir PHP eklentisi modeli, API/capability sözleşmesi, imzalı paket, safe mode plugin boot öncesi kontrol, fatal/timeout ve rollback testleri; panelde sandbox iddiası kullanma.

## 5. SEO ve GEO denetimi

### SEO-01 — [P1/K] Ana sayfanın pagination canonical'ı hatalı
`FrontController::renderHome()` (291+) sayfa query parametresini okuyor ama canonical her zaman `/{lang}`. Sayfa 2+ kendisine canonical vermeli; page=1 normalize edilmeli; aralık dışı 404. Google'ın pagination kılavuzu ayrı sayfaya ayrı canonical önerir [S2]. Ana sayfa `/` ve `/tr` için tek URL standardı (301 veya bilinçli canonical) seçilmeli.

### SEO-02 — [P1/K] Kategori/etiket SEO'su yazı SEO'sunun gerisinde
`FrontController::renderTaxonomyArchive()` (340+) headTags yalnız title. Açıklama, canonical, OG, breadcrumbs, robots, hreflang ve pagination politikası eksik. `SeoEngine::generateTaxonomiesSitemap()` tüm taxonomileri, boş olanları da ekliyor. **Çözüm:** yönetilebilir kategori açılış sayfaları, tag index/noindex kuralı, içerik sayısı/kalitesi politikası, canonical ve sitemap senkronizasyonu.

### SEO-03 — [P1/K] Canonical ve sitemap aynı kaynak değildir
`SeoEngine::renderHeadTags()` custom canonical kullanıyor; `generatePostsSitemap()` select alanlarında canonical_url yok, tüm published postların kendi route URL'lerini ekliyor. **Çözüm:** ortak `IndexabilityPolicy`; 200, indexable, canonical URL'ler sitemap'e; redirects/noindex/duplicate hariç. Yayın durumu/çeviri değişince invalidation.

### SEO-04 — [P1/Ö] Sayfa bazlı robots/indexability kontrolü eksik
`SeoEngine::renderHeadTags`, `PostRepository::validateAndPrepare`, schema içinde genel per-post robots directive alanı görünmüyor. **Çözüm:** noindex/follow, max-snippet, noarchive gibi gerçekten desteklenen direktiflerin anlaşılır yönetimi; staging'de site-wide noindex; robots.txt'nin güvenlik sınırı olmadığı açıklaması. robots policy, canonical, sitemap, feed ve Markdown erişim ayrı kavramlar.

### SEO-05 — [P1/K] Ana sayfa kartları için gerekli veri seçilmiyor
`PostRepository::list()` (40–102) excerpt, tldr_summary, featured_image_id seçmiyor. `FrontController::renderHome` `renderCardPictures` çağırıyor; `themes/default/partials/post-card.php` özet ve görsel bekliyor. Sonuç: varsayılan ana sayfada görseller ve özetler gelmez. Query ayrıca `updated_at DESC`; yayın tarihi değişmeden güncellenen eski yazı yeni yazıların önüne geçiyor. **Çözüm:** public archive projection ile admin list projection ayır; public sıralama published_at/id ve isteğe bağlı sabitlenmiş içerik. **Kabul:** kapak, özet, tarih ve sıralama fixture testi.

### SEO-06 — [P1/K/Ö] URL mimarisi dil zorunluluğu ve taşıma maliyeti
`FrontRoutes.php` yazı için `/{lang}/{slug}` zorunlu; tek dil blogda `/tr/` şart değil. 2 harf dil regex'i `pt-BR` gibi locale varyantlarını kapsamaz. **Çözüm:** single-language varsayılan prefix'siz seçenek, çoklu dil prefix politikası, BCP 47 locale, route slug rezervasyonu; mevcut URL'ler otomatik değiştirilmesin, migration + 301 + canonical map ile güvenli geçiş. WordPress permalink'lerini gerektiğinde aynen koru.

### SEO-07 — [P1/K/Ö] Gerçek yazar sayfası ve editoryal güven katmanı yok
JSON-LD Person ve DB'de bio/avatar var; `FrontRoutes` yazar profili/arsiv rotası içermiyor. E-E-A-T bir schema anahtarı değil. **Çözüm:** herkese açık yazar profili, uzmanlık/kurumsal bağlantı, yazar sayfası, editör/inceleyen, kaynakça, düzeltme geçmişi, son güncelleme/son doğrulama tarihi, Hakkımızda/iletişim/editoryal politika. Özellikle mevzuat, vergi ve finans blogu için kaynak tarihi ve konu uzmanı alanı yararlı.

### SEO-08 — [P1/K/R] FAQ/HowTo otomasyonu anlamı taklit edebilir
`SeoEngine::extractFaqEntities()` schema_data ve block verisinden; `extractHowToSteps()` explicit steps yoksa H2/H3'ten türetiyor. Başlıklar gerçek adım olmayabilir; schema_data kullanıcıya görünen içerikten farklı olabilir. Google Mayıs 2026 FAQ rich result kaldırılışını dokümante ediyor [S3]. **Çözüm:** şema yalnız gerçek, görünür, uygun içerik için; Article/BlogPosting, BreadcrumbList, WebSite ve Organization temel; FAQ/HowTo semantik kullanım isteğe bağlı. Rich-result garantisi yok. JSON-LD doğrulama ve örnek sayfa testi.

### SEO-09 — [P2/K/Ö] llms.txt ve Markdown faydalı özellik, sıralama motoru değil
`SeoRoutes`, `SeoEngine` iki Markdown rota ve llms.txt sunuyor; HTML formatından Markdown üretimi `strip_tags()` ile yapılıyor (`ContentRenderer::toMarkdown`). Bu tablo/link/başlık yapısını kaybedebilir. Google resmi rehberinde özel llms.txt/Markdown dosyalarının Google Search AI özellikleri için gerekmediğini ve Google Search'ün bunları özel sinyal olarak kullanmadığını açıklar [S1]. **Çözüm:** opsiyonel temiz export, gerçek AST dönüşümü, HTTP Link canonical/X-Robots-Tag politikası, Vary: Accept tutarlılığı, paywall ile ortak policy; GEO odağı güvenilir kaynak/alıntı, teknik erişilebilirlik, özgün içerik ve güncellik olmalı.

### SEO-10 — [P1/R] IndexNow teslimatı dayanıklı değil
`SeoEngine::registerHooks()` yayın olayından terminate callback ile ping; hata sonrası kalıcı retry/outbox ve provider başına delivery durumuna dair ayrı tablo yok. IndexNow tüm arama motorlarında indekslenme garantisi değildir. **Çözüm:** durable dedup URL jobs, publish/update/delete/redirect, retry ve panelde durum, Search Console/Bing entegrasyonu opsiyonel; sitemap fallback.

### SEO-11 — [P1/K/Ö] Gerçek blog araması ve keşif eksik
`FrontRoutes.php` genel search rotası yok; `PostRepository::list` admin search title LIKE. **Çözüm:** başlık, özet, sade içerik ve etiketlerden ağırlıklı arama; SQLite FTS5 varsa, MySQL FULLTEXT/uyumlu fallback; Türkçe i/İ ve karakter normalizasyonu, pagination, search page noindex, erişim politikası. İç link önerileri semantik veya terim eşleştirmeli, kullanıcı onayıyla.

### SEO-12 — [P1/Ö] Yönlendirme yönetimi ve URL kalite kontrolü
301/410/404 mekanizması var; importer ve slug change hook iyi. **Geliştir:** eski slug/dil/type geçişi ve redirect chain/loop kontrolü, bulk import/export, URL hedefi geçerliliği, 404 bot filtreleme/retention, rel canonical target doğrulama, external redirect politikası. **Kabul:** A→B→C tek hop, silme 410, bilinmeyen URL gerçek 404; yönlendirme ve sitemap entegrasyonu.

### SEO-13 — [P1/Ö] SEO denetimi yalnız metadata üretmekten ibaret olmamalı
Eksik title/description, yinelenen title/canonical, orphan page, broken internal link, H1/heading, alt, robots, sitemap mismatch, redirect chain, hreflang reciprocity, page status ve title length raporları. Yeşil puan uğruna keyword stuffing yaptırma; tanısal öneri sun. GSC verisi varsa gerçek CTR/pozisyon/impression ile Content Decay geliştirilir; yoksa yerel analytics'in sınırlı olduğu belirtilir.

## 6. Performans ve ölçek

### PERF-01 — [P0/K/R] Statik cache ile pseudo-cron mimarisi birbirine ters
`public/.htaccess` PHP'yi tamamen bypass ediyor; `Cron::registerPseudoCronHook()` yalnız App terminate aşamasında çalışıyor. Cache TTL temizliği de cron'a bağlı. Tamamen cache hit alan düşük değişimli blogda scheduled publish, mail ve cache cleanup gecikebilir. **Çözüm:** gerçek cron önerilen ve panelde heartbeat doğrulanan birincil yöntem. Pseudo cron, bounded ve güvenli dinamik beacon veya ayrı scheduler ile tetiklenebilir; cache bypass ve worker bütçesi düşünülmeli. V1'de PHP cache güvenli default.

### PERF-02 — [P1/K/R] Cache katmanında politika ve invalidation tutarsızlığı
`Cache::purgeForPost()` path/home/lang/tag; taxonomy hook lang taglarını her zaman purge etmiyor; tag purge dosya metadata taraması yapıyor. LiteSpeed purge header CLI cron üzerinden gerçek web sunucusuna gitmeyebilir. `Cache::storePage()` ayrı html/meta/mirror atomic write yapıyor ama üç dosya birlikte atomik değil. **Çözüm:** versioned cache namespace, dependency tags/index, invalidation outbox, lock/single-flight; proxy/LSCache purge adapter; cache hit/miss ETag/Vary/headers sözleşmesi.

### PERF-03 — [P1/K] Yönetim JS/CSS ve tema varlıkları sürümleme
`public/.htaccess` JS/CSS/image için bir yıllık immutable. `public/assets/admin.js`, `editor.js`, `admin.css` sabit adlar. **Çözüm:** içerik hash'li ad veya güvenilir release version query, immutable yalnız hash'li dosyaya; updater asset dahil. **Kabul:** yükseltmede eski JS yeni backend ile kalmaz.

### PERF-04 — [P1/K/R] Bütün modüller boot aşamasında bağlanıyor
`App::boot()` 585+ affiliate, SEO, Ads, ContentLocker, OG, Speculation, Webhook, Cron, Maintenance, Cache, Security, PluginManager vb. instantiate/register ediyor. DI singleton factory yaklaşımı iyi ama lazy avantajı boot sırasında azalıyor; DB settings sorguları ve route registry cache miss için maliyet. **Çözüm:** enabled module registry, route manifest, request-specific lazy service resolution, snapshot settings, no-op adapter. Blog sayfası e-bülten/AI/affiliate kapalıysa bunları boot etmemeli. Ölçmeden rewrite yapma.

### PERF-05 — [P1/K] Liste sorguları ve medya N+1
`FrontController::renderCardPictures()` her item için `MediaEngine::renderPictureById()`; ana sayfa projection hatası düzeltilince N+1 görünür. `navCategories()` tüm kategorileri çekip array_slice ile altı alıyor. **Çözüm:** batch media ID lookup, limit DB'de; published archive için composite indexes `(type,status,lang,published_at,id)` ve EXPLAIN. Admin liste ve public liste ayrı.

### PERF-06 — [P1/K] Sitemap/arsiv sayfalama ölçeği
`themes/default/templates/home.php` tüm `last_page` sayıları için link basıyor. Büyük blogda yüzlerce/binlerce link. `paginate()` OFFSET + count maliyetleri ölçülmeli. **Çözüm:** pencere pagination (ilk/son/önce/sonra), canonical URL; büyük listeler cursor; sitemap snapshot + chunk, geçersiz chunk 404.

### PERF-07 — [P1/K/R] Görsel optimizasyonu yükleme isteğini bloke ediyor
`MediaEngine::importFromFile()` 12 MB byte limit var ama decode öncesi piksel/width/height bütçesi görünmüyor; `processWithGd/Imagick` master + çoklu WebP/AVIF üretimini senkron yürütüyor. **Çözüm:** pixel/megapixel, frame, memory, CPU ve timeout limiti; ilk güvenli boyut senkron, diğerleri queue; Imagick policy; SVG default kapalı kalabilir. **Kabul:** büyük sıkıştırılmış görsel ve animated image kaynak limitlerini aşmaz.

### PERF-08 — [P1/K] İçerik içi görseller kapak kadar optimize değil
`ContentRenderer::parseInline/renderImageBlock()` basit `img loading=lazy`, responsive `MediaItem::renderPicture()` yalnız kapak/kart yolunda. **Çözüm:** blokta media_id, canonical asset URL, width/height, srcset/sizes, figure/caption; LCP adayını bilinçli seç. Layout shift için reklam slotlarının boyutu rezerv edilmeli.

### PERF-09 — [P1/K/R] Analitik her ziyaretçide yazma ve dosya üretimi
`AnalyticsEngine::markDailyVisitorIfNew()` ziyaretçi-path-gün için ayrı dosya. `recordPageView()` DB yazıyor; pruning view akışında. Yüksek trafik inode/disk I/O/SQLite writer contention yaratabilir. **Çözüm:** bounded dedup, atomic UPSERT, aggregate/batched event flush, queue/optional storage; retention cron'a; gerçek trafik ölçümü.

### PERF-10 — [P1/K] Uzun işler bellekte ve web request içinde
`BackupManager::dumpDatabaseSql()` tüm INSERT satırlarını array'e biriktiriyor ve implode ediyor. `NewsletterManager::enqueueCampaign()` tüm aboneleri, kişiselleştirilmiş body'leri bellekte topluyor. `OrphanMediaScanner::collectReferences()` tüm içerikleri alıp korpus oluşturuyor. WXR import tek uzun çağrı. **Çözüm:** chunk/cursor, stream dump, checkpoint + progress, quota/time budget, resumable jobs, admin polling; 128/256 MB sınırlı hosting testi.

### PERF-11 — [P2/R] Speculation Rules ve 100/100 vaatleri
`SpeculationRules` modern tarayıcılar için faydalı opsiyon; fazla prefetch/prerender bandwidth/CPU ve analytics/affiliate yan etkisi oluşturabilir. Siteye özel field data olmadan 0ms / 100/100 / garanti demek doğru değil. **Çözüm:** yalnız idempotent public GET allowlist, admin/paywall/logout/newsletter/affiliate dışarıda, Save-Data ve network bütçesi; ölç ve disable toggle. Hedef LCP ≤2.5s, INP ≤200ms, CLS ≤0.1 (75. yüzdelik saha verisi); hosting profiline göre TTFB ve cache hedefleri.

## 7. Veri, yedekleme ve işletim

### DATA-01 — [P0/K] Backup var, uygulama içi güvenilir restore yok
`BackupManager` SQL + uploads + manifest üretir ve indirir; restore metodu/rota görünmüyor. SQLite dump sadece table DDL alıyor; ayrı index/trigger gibi nesneleri geri yükleme kanıtı yok. S3 offload dosyaları local uploads ZIP'inde olmayabilir. `config.php`, aktif tema/eklenti sürüm ve ayar anahtarı restore için kritik. **Çözüm:** consistent snapshot, SQLite native backup/uygun transaction, MySQL snapshot/stream, manifest (schema/app version, checksums, remote objects), encrypted backup, restore wizard dry-run/verify, point-in-time veya versioned storage opsiyonu. **Kabul:** temiz makineye restore, FK/index/medya kontrolü, rollback; yedek olmadan destructive update yok.

### DATA-02 — [P0/K] Sürüm bazlı migration defteri yok
`Installer` şema scriptini çalıştırıyor; `Database::translateMysqlDdlToSqlite()` regex ile SQL uyarlıyor. Paket içinde sürümlü core migration seti ve migration ledger görünmüyor; iki SQL dosyası neredeyse aynı (diff yalnız yorum satırı). `Updater` core swap yapıyor, DB migration orchestration görünmüyor. **Çözüm:** canonical schema + explicit migrations, migration id/checksum/state, SQLite/MySQL ayrı gerektiği yerde; preflight, transaction/recovery ve upgrade path testleri. Otomatik DDL çeviriyi güvenlik/uyumluluk garantisi sayma.

### DATA-03 — [P1/K/R] SQLite varsayılanı doğru ama sınırı belirtilmeli
WAL, busy_timeout, FK ayarları iyi. SQLite eşzamanlı writer sınırı, shared/NFS filesystem ve backup/lock koşulları nedeniyle her kullanımda doğru değil. **Çözüm:** local disk düşük/orta yayıncı için SQLite; yoğun analytics/newsletter veya çok yazarlı site için MariaDB/MySQL profili; migration aracı ve benchmark. İlk kurulumda filesystem/driver teşhisi.

### DATA-04 — [P1/K] settings tablosunda mini veritabanları
API tokenlar, webhook endpoint/loglar ve bazı modül verileri JSON settings içinde. Concurrent read-modify-write kayıp güncellemeye, indekslenememeye ve erişim/audit sorunlarına yol açabilir. **Çözüm:** gerçek domain tabloları (`api_tokens`, `webhook_endpoints`, `webhook_deliveries`, `jobs`, `schema_migrations`, `media_refs`, `consents`) ve unique/index/FK; küçük scalar settings JSON olabilir.

### DATA-05 — [P1/K/R] Durable queue ve event outbox eksik
`WebhookDispatcher::enqueue()` request-local array; `flushQueue()` terminate sırasında senkron network. Süreç ölürse event kaybolur. `NewsletterManager::processQueueBatch()` retry yapıyor fakat genel lease/idempotent outbox sözleşmesi yok; cron flock aynı filesystem'de yararlı, tüm iş akışlarını garanti etmez. **Çözüm:** DB tabanlı jobs + transactional outbox, lease/attempt/backoff/dead-letter, idempotency, timeout, worker batch ve replay. Exactly-once delivery vaat etme.

### DATA-06 — [P1/K] Revizyon verisi eksik ve sabit 5 kayıt
`PostRepository::recordRevisionSnapshot()` title/content tutuyor; restore slug, taxonomy, featured image, schema, canonical, SEO metadata, status ve format geçmişini tam geri döndürmeyebilir. **Çözüm:** versioned content snapshot, diff, configurable retention, autosave separate drafts, optimistic locking (`version`) ve conflict UX; restore yeni revision oluştursun.

### DATA-07 — [P1/K/R] Media silme/offload veri kaybı riski
`OrphanMediaScanner::collectReferences()` posts, settings vb. tarıyor; revizyon, harici embed, plugin data ve cache referansları tam kapsanmıyor olabilir. `MediaEngine::delete()` remote cleanup best effort, DB kaydı silinebiliyor. **Çözüm:** `media_refs` indeksli ilişki, revision ref, dry run/trash 30 gün, delayed object delete, offload copy→verify→switch→grace→delete; concurrent edit ve restore testleri.

### DATA-08 — [P1/K/R] Analitik ölçüm tanımı ve gizlilik
`AnalyticsEngine` path başına IP+UA günlük hash; summary `SUM(unique_visitors)` tüm yollar ve günler üzerinde toplam alıyor, site-geneli benzersiz insan sayısı değildir. `recordDuration` metrik hesabı ve yarışlar ayrıca test edilmeli. Hash/pseudonymization ve cookie olmaması KVKK/GDPR uyumluluğunu otomatik sağlamaz. Audit/comment/subscriber kayıtları farklı kişisel veri içerir. **Çözüm:** metrik etiketlerini düzelt, privacy/consent ve retention, export/delete, log masking ve amaç ayrımı; mevzuat değerlendirmesi ayrı.

### DATA-09 — [P1/K/R] Audit log değiştirilemezlik ve saklama politikası
Audit tablosu ve yönetim ekranı değerli; aynı DB yetkisiyle değiştirilebileceği için forensic immutable log değildir. **Çözüm:** event coverage listesi (role/token/2FA/backup/restore/settings/delete/API), correlation id, redaction, append-only politika, retention/export, opsiyonel harici sink; bütünlük zinciri ileri profil.

## 8. Editör, yayıncılık ve WordPress göçü

### PUB-01 — [P1/Ö] Sıfır bağımlılık kuralı editörü ve güvenliği zayıflatıyor
`00_AI_MASTER_INSTRUCTIONS.md` Composer, framework, Node, npm, React dahil her şeyi yasaklıyor. Üretim sunucusunda Composer/Node gerektirmemek doğru; geliştirme/build ortamını da yasaklamak gereksiz. Vanilla editör korunabilir; ancak güvenli HTML parser, Markdown standardı, QR, SMTP/MIME gibi karmaşık protokoller için bakımlı küçük kütüphaneler kullanmak daha güvenli ve ucuz olabilir. **Öneri:** zero runtime setup, minimal audited dependencies; build'de paketleme, SBOM/license/hash; ağır framework yok.

### PUB-02 — [P1/K/Ö] Editör veri modeli üç formatı bir arada tutuyor
`ContentRenderer` markdown/html/blocks, kendi regex Markdown parser'ı, block rendering ve HTML dönüşümü. `public/assets/editor.js` custom block UI + preview. Karmaşıklık: farklı formatların kayıpsız roundtrip'i, yapıştırma, accessibility ve güvenlik. **Çözüm:** versioned block AST ana format veya bilinçli ayrı format modu; Markdown CommonMark uyumlu parser, HTML import sanitization, blocks schema/validation, migration; format dönüşümünde kayıp raporu. Frontend render değişse de veri bozulmamalı.

### PUB-03 — [P1/Ö] Profesyonel editör için autosave, undo, conflict ve gerçek önizleme
Mevcut JS'de sunucu preview ve format araçları var; autosave/undo/redo/local draft, concurrent lock, güvenli taslak preview mekanizmaları bulunamadı. **Çözüm:** autosave, undo/redo, paste temizliği, slash menu, drag/drop erişilebilir alternatif, block library (table, image/gallery, button, quote, code, embed, callout, reusable blocks), keyboard/mobile; canlı preview gerçek tema ile token/noindex/no-cache. Tek yazı kaybolursa tüm AI özellikleri değersizleşir.

### PUB-04 — [P1/Ö] Kullanıcı ve editorial workflow eksik
`UserRole` admin/editor/author; AdminRoutes'ta kullanıcı CRUD, davet, şifre sıfırlama, profil yönetimi gibi ayrı rotalar görünmüyor. **Çözüm:** admin user CRUD/invite, profil, recovery, session revoke, review status, edit/review/publish ayrımı, reviewer note, scheduled publish timezone, trash/restore ve bulk actions.

### PUB-05 — [P1/Ö] Blog site yönetiminde eksik klasik özellikler
Varsayılan tema sabit üst kategori listesi, public author/search yok. Menü builder, custom homepage/static front page, footer, widget/blocks bölgeleri, related posts, category hierarchy yönetimi ve archive/author/tarih politikaları ürün düzeyinde geliştirilmelidir. Tema kodunu düzenlemek temel ayar haline gelmemeli. Yorum moderasyonu var; reply/threading, abonelik, spam queue, bulk, privacy ve kapatma politikası kontrol edilsin.

### PUB-06 — [P1/K/R] Çoklu dil içerik modeli var, panel i18n tamam değil
`translation_group_id`, hreflang ve dil rotaları olumlu; admin controller heredoc HTML ve çok sayıda hardcoded Türkçe/İngilizce ternary. **Çözüm:** translation catalog, ICU/plural ve locale formatting, BCP47, UI dili içerik dilinden bağımsız, translation workflow (source değişti → stale), localized taxonomy/menu/site metadata; unique group+locale garantisi.

### PUB-07 — [P1/K/R] WXR importer iyi başlangıç, eksiksiz WordPress geçişi değil
`WpWxrImporter::importFile()` XMLReader, kategori/tag, yorum, featured image, bilinen shortcode, Yoast/RankMath title/description, 301 yapıyor; tüm yazılar çağrıdaki `authorId` ile kaydediliyor (301). Tek iş akışında uzak download ve DB write var. **Çözüm:** dry-run, kaynak post ID→target ID kalıcı map, resume/idempotency, author map, taxonomy parent, comment parent, attachments/alt/caption, supported plugin SEO meta/canonical/noindex, date/permalink, internal link rewrite, redirect/media report. Gutenberg unsupported bloklarını silmek yerine sakla/dönüştür; multisite/custom post type/shortcode destek kapsamını açıkça raporla. WXR her WP ayarını içermez; REST/SQL veya kontrollü exporter opsiyonu sonraki faz. **Kabul:** örnek WP fixture seti, tekrar import duplicate üretmez, URL/SEO/meta/media/author sayım eşleşmesi, hata sonrası devam.

### PUB-08 — [P1/Ö] Export/portability ve WordPress'e geri dönüş yok
Veritabanı yedeği platform bağımsız içerik export değildir. **Çözüm:** JSON/Markdown + assets + metadata ve WXR export opsiyonu, stable IDs, migration manifest, UTF-8 ve versioned format. Ürüne güveni artırır; kilitlenme korkusunu azaltır.

## 9. Modül ve ticari ürün denetimi

### MOD-01 — [P1/K] Eklenti SDK ve lifecycle sözleşmesi zayıf
`PluginManifest`, example plugin, hook dispatcher ve Panic Shield mevcut. **Eksik/öneri:** manifest API version, min/max core version, dependencies/conflicts, capability declarations, install/activate/deactivate/update/uninstall lifecycle, idempotent migrations, plugin storage/options namespace, admin menu/settings hooks, scheduled jobs, REST namespaces, SDK ve contract tests. PHP plugin sandbox değil; imza ve provenance önemli. Aktivasyon ve update failure rollback.

### MOD-02 — [P1/Ö] Tema motoru ürünleşmeli
`ThemeManager`, theme.json ve child theme örneği iyi. Tema layout, assets, template parts ve overrides için açık versioned contract; theme settings/schema, preview/rollback, navigation/widget areas, safe asset routing, RTL/accessibility; core update default theme assets ile uyumlu. Theme PHP de güvenilir kod sayılır.

### MOD-03 — [P2/K/R] Reklam motoru cihaz bazlı HTML vary ile cache'i zorluyor
`AdManager` ve frontend vary User-Agent/CH kullanıyor; `Cache::isResponseCacheable()` bu durumda public mirror cache'i reddediyor. **Çözüm:** responsive CSS/slot ve tek HTML, consent-aware lazy third-party script, reserved space, per-slot frequency ve ad policy; yalnız gerçekten gerekli ise sınırlı device cache key. Raw ad kodu super-admin privilege, CSP ve audit. Reklam devre dışıysa boot etmeme.

### MOD-04 — [P2/Ö] Affiliate iyi farklılaştırıcı ama redirect/ölçüm politikası gerek
`AffiliateManager`, /go ve rel sponsored/no-follow iyi. Redirect target allowlist/scheme, open redirect ve yanlışlıkla internal route collision, noindex, bot/preload dışlama, sponsor disclosure, click aggregation/retention. Ürün satış/satın alma takibi ayrı entegrasyon; sayıyı gelir zannetme.

### MOD-05 — [P1/K/Ö] Paywall adı mevcut işlevden büyük
`ContentLocker` e-posta lead ve member cookie/hook modeline sahip. Tam ücretli abonelik için plan, entitlement, ödeme, müşteri hesabı, fatura/iptal/iade ve ödeme webhooku ayrı gereklilik. Bunlar bu blog çekirdeğinin zorunlu parçası değil. **Çözüm:** mevcut özelliği lead/member gate olarak konumlandır; gerçek paywall premium modül olarak, ortak access policy ile. Rıza ayrımı şart.

### MOD-06 — [P2/K/Ö] AI asistanı BYOK iyi, otomatik SEO kararları riskli
`AiAssistant` Gemini/OpenAI/Claude, SEO/TLDR/FAQ/translation; encrypted key yaklaşımı var. **Öneri:** provider/model config, timeouts/token limits/cost estimate, prompt versioning, output JSON schema, no auto-publish, factual validation ve human review, kaynak/prompt injection sınırı, hassas içerik dışa aktarımı için açık ayar. AI önerisi görünür içerik/metadata ile doğrulanmadan yayınlanmasın. Google scaled low-value content abuse uyarısı [S4].

### MOD-07 — [P2/K/R] OG görseli ve Türkçe tipografi
`OgImageGenerator` GD dinamik 1200x630 yaklaşımı iyi. Font ve Türkçe karakter/uzun başlık/contrast/line-wrap, cache versioning, default fallback, rate limit ve variant generation test edilmeli. Üretim fontu dağıtım lisansı doğrulanmalı; görsel üretimi public request üzerinde ağır iş olmamalı.

### MOD-08 — [P2/K/Ö] Newsletter ve SMTP tam posta hizmeti değil
`NewsletterManager` double opt-in ve queue, `MailTransport` SMTP/provider taşıması iyi başlangıç. Liste hijyeni, bounce/complaint webhookları, unsubscribe ve suppression, SPF/DKIM/DMARC teşhis, campaign segmentation, delivery status, quota/retry/idempotency, consent records. Mail queue'yu çekirdeğin ağır zorunlu modülü yapma; transactional mail ayrı küçük servis. Büyük yayıncı harici servis kullanabilmeli.

### MOD-09 — [P2/K/Ö] Webhook ve sosyal dağıtım
`WebhookDispatcher` generic/Telegram/Discord vb. sağlayıcılar mevcut, ama durable queue yok (DATA-05). Payload version, event id, HMAC signature + timestamp, secret rotation, retries, rate/budget, replay, delivery log retention ve status. Dış servise kilitli içerik veya taslak sızıntısı olmamalı. Telegram/Discord paylaşımı v1 gate değil.

### MOD-10 — [P2/Ö] Analytics/Content Decay ürünleşmesi
Yerel view/süre ve stale içerik analizi faydalı. Trafik düşüşünün sebebi sıralama düşüşü değildir; seasonality, içerik yaşı, kaynaklar ve GSC impression/CTR ayrımı. Kullanıcıya müdahale edilebilir öneri: kaynak doğrulama, 404 iç link, outdated fact, refresh date. Sahte metrik ve privacy kontrolü önce.

## 10. Mimari yeniden düzenleme (rewrite değil)

### Çekirdek ürün sınırı

**Zorunlu çekirdek:** bootstrap/config/install, HTTP/router/middleware, auth/authorization/secret vault, database/migrations, content/blocks/editor/revisions, taxonomies/menus/search, media/storage adapter, themes, SEO/indexability/redirect/sitemap/feed, comments (kapatılabilir), cache, jobs/events, backup/restore/update, plugin contracts ve sağlık kontrolü.

**Birinci taraf opsiyonel modüller:** analytics, IndexNow/llms.txt/Markdown export, link checker, content decay, AI assistant, ads, affiliate, newsletter, lead/member gate, dynamic OG, S3/R2 adapter, webhook, speculation rules. Bunlar dağıtımla birlikte gelebilir; kullanıcı eklenti aramak zorunda kalmaz ama devre dışıyken işlem/DB/scheduler maliyeti oluşturmaz. Core API sözleşmesinden ayrılmalı.

**Sonraki ürünler:** ücretli membership, advanced marketing automation, marketplace, headless advanced SDK, harici servisler. Genel amaçlı e-ticaret veya WordPress'in bütün plugin çeşitlerini kopyalamaya çalışma.

### Önerilen uygulama akışı

1. Request → host/TLS/proxy validation → route classification → auth/CSRF/authorization → cache policy → controller → application service → repository/transaction → domain event/outbox → response/security headers.
2. Public content için render model ayrı; published/visibility/canonical/robots/access policy aynı nesne/servisten beslenir. HTML, API, Markdown, RSS, JSON Feed, sitemap, JSON-LD birbirinden bağımsız karar vermez.
3. Her mutasyon tek uygulama servisi üzerinden gerçekleşir; transaction ile outbox birlikte commit olur; cache invalidation, IndexNow, webhook gibi yan etkiler job olarak yürür.
4. Admin HTML/JS ve module route registry bağımsız modüller; `App` şişen DI kayıt dosyasından enabled module providers modeline kademeli geçer. Repo-local ADR ile bağımlılık sınırları ve veri sahipliği belgelenir.
5. Üretim ZIP'inde her şey derlenmiş/kilitlenmiş. PHP/Node/Composer geliştirme ortamında serbest ama production'da gerekli değil. Küçük güvenlik-kritik kütüphaneler lisans ve sürüm izlenerek vendor olarak paketlenebilir.

### Neden bu kadar özel kod yazılmış?

Kendi router/query builder/theme/event motorunu yazmak HiderBlog için anlaşılır. Ancak kendi güvenlik sanitizer'ını, Markdown parser'ını, QR/S3 signing/SMTP protokollerini bakımlı alternatiflerin varlığında sırf sıfır bağımlılık sloganı nedeniyle yeniden yazmak uzun dönem bakım maliyetini artırır. Modül API ve ürün UX farklılaşması sana ait olmalı; standart protokol ve güvenlik altyapısı güvenilir bileşenlerden yararlanmalı. Heavy framework kullanma zorunluluğu yok.

PHP 8.4 minimumunu korumak temiz bir teknik karar, ancak pazarı daraltabilir. Property hooks/asymmetric visibility'yi her yerde kullanma talimatı performans garantisi değil; gerçekten ihtiyaç olduğunda kullan. PHP 8.3 desteği istenirse ayrı ticari uyumluluk kararı ve refactor gerekir, otomatik önerim değil.

## 11. Önceliklendirilmiş düzeltme yol haritası

| Aşama | Teslimatlar | Geçiş şartı |
|---|---|---|
| A — Release hygiene / güvenlik | SEC-01–08, SEC-14, DATA-01–02; public mirror/update/paywall riskli yüzeyleri kapat; temiz kaynak ZIP | Güvenlik negatif testleri, restore, imzalı release, güvenli kurulum |
| B — Güçlü yayıncılık | PUB-02–07, SEO-01–07, SEO-11–12, role ve gerçek editor workflow | WordPress fixture migration, ana sayfa görsel/özet, edit/review/publish, autosave, canonical/sitemap |
| C — Operasyon ve performans | PERF-01–10, DATA-03–09, modül registry/outbox | Shared hosting 128/256 MB, Apache/LiteSpeed/Nginx + SQLite/MariaDB/MySQL, cron/queue/backup testi |
| D — Ürün farklılaşması | SEO-08–10/13, MOD-01–10, optional AI/reklam/affiliate/bülten/OG, accessibility | Feature-disabled profilleri, API contract, lisans/provenance, veri koruma ve kalite testi |
| E — Kontrollü pilot | Gerçek blog kopyası, shadow migration, read-only gözlem, URL karşılaştırma, yedek/geri dönüş | Bağımsız security review + test kanıtı; hata durumunda eski siteye dönüş |

Geliştirme agent'ına tek seferde tüm raporu düzelttirme. Her aşama küçük PR/task, evidence ve acceptance kriteriyle ilerlesin. Tracker'da `implemented`, `reviewed`, `tested`, `accepted` ayrı olsun. Şu anki completed kayıtlarını otomatik kabul sayma.

## 12. Zorunlu test matrisi ve kabul kriterleri

| Alan | Test |
|---|---|
| Kurulum | Temiz release, mevcut config, yarıda kesilen kurulum, public-only, Apache/LiteSpeed/Nginx, PHP 8.4/8.5 uygun ortam |
| Güvenlik | XSS/HTML sanitizer corpus, CSRF, role/ownership + API scope, TOTP/recovery, SSRF mock, upload bomb, public cache/private content, secrets/backup erişimi |
| İçerik | Draft/review/publish/schedule/trash, author/editör ayrımı, revisions/meta/format roundtrip, autosave, parallel edit |
| SEO | Crawl tüm rotalar; 200/301/404/410/503; canonical/pagination/hreflang; sitemap eligibility; robots; JSON-LD görünür içerik; Markdown/feed/paywall tutarlılığı |
| Veritabanı | SQLite ve MariaDB/MySQL aynı fixture, FK/unique, migration upgrade/downgrade policy, transaction, concurrency, EXPLAIN |
| Cache | Header parity, TTL, path/tag purge, Vary Accept/device, auth ve preview, post delete/update, cron, LSCache/CDN purge, cache stampede |
| Migration | WXR küçük ve büyük fixture, tekrar import, resume, URL mapping, title/canonical/noindex, media/author/comment count, unsupported block report |
| Backup | Local ve remote medya dahil; temiz makineye restore; eksik/bozuk dosya, encrypted backup, SQLite snapshot, migration failure recovery |
| Ölçek | 100/10.000/100.000 yazı sentetik fixture; 1/10/50 eşzamanlı kullanıcı; cold/warm cache; p50/p95 TTFB, DB query count, CPU/RAM, inode/disk |
| Medya | Büyük resim, unsupported format, EXIF, AVIF/WebP yokluğu, resize limits, srcset, S3 upload/delete failure, orphan dry-run |
| Queue | Process kill, timeout, duplicate, retry, dead-letter, stale lease, idempotency; SMTP/provider/webhook failure mock |
| UX | Mobil/masaüstü, klavye, WCAG 2.2 AA hedefi, editörde veri kaybı, ekran okuyucu, TR/EN ve locale |
| Yayın | İmzalı paket, SBOM/license scan, release hash, asset version, update rollback, secret-free ZIP, independent review |

Önerilen ilk performans hedefleri ölçüm içindir: shared hosting referans profili tanımlandıktan sonra sıcak cache p95 TTFB <200 ms (network hariç uygun laboratuvar ortamında), uncached basit sayfa p95 <500 ms, query bütçesi <20 ve bounded memory. Bunlar mevcut ölçüm değil; hosting/iş yüküne göre kalibre edilmeli. Field CWV 75. yüzdelik hedefleri LCP ≤2.5s, INP ≤200ms, CLS ≤0.1. Reklam/harici script ayrı profil.

### AI geliştirme talimatı (kopyalanabilir)

> HiderBlog mevcut kodunu yeniden yazma. Bu denetim raporundaki P0 bulgularından tek bir iş seç. Önce ilgili kaynakları ve mevcut davranışı incele, test fixture yaz, düzelt, regresyon testini çalıştır ve kanıtını `docs/audit/` altında kaydet. Güvenlik kararlarını controller başına tekrar etmek yerine ortak policy/application service geliştir. PHP 8.4+ ve shared hosting production runtime gereklilikleri korunmalı; geliştirme/test bağımlılıkları üretim zorunluluğu olmamalı. Kaynak pakette config, DB, oturum veya anahtar bırakma. Test edilmemiş işi accepted işaretleme. Uygulanmayan veya farklı çıkan rapor bulgularını kanıtla ve ADR kaydına ekle. Her görev sonunda değişen dosyalar, test komutları/sonuçları, rollback etkisi ve sonraki bağımlılıklar belirt. Yeni özellik ekleme; stabilizasyon öncelikli.

## 13. Harici referanslar (resmi kaynaklar)

- [S1] Google Search Central, AI optimization guide — https://developers.google.com/search/docs/fundamentals/ai-optimization-guide (özel AI dosyaları ve GEO taktikleri yerine teknik/özgün içerik odağı).
- [S2] Google Search Central, Pagination — https://developers.google.com/search/docs/specialty/ecommerce/pagination-and-incremental-page-loading (her sayfaya uygun canonical).
- [S3] Google Search documentation updates — https://developers.google.com/search/updates (Mayıs 2026 FAQ rich result değişikliği ve llms.txt açıklamaları).
- [S4] Google Search Central, Generative AI content — https://developers.google.com/search/docs/fundamentals/using-gen-ai-content (düşük değerli ölçekli üretim riski).
- [S5] Google Search Central, Paywalled content — https://developers.google.com/search/docs/appearance/structured-data/paywalled-content (görünürlük ve schema tutarlılığı).
- [S6] OWASP XSS Prevention Cheat Sheet — https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html (bağlama göre encoding, bakımlı HTML sanitizer).
- [S7] OWASP SSRF Prevention Cheat Sheet — https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html (redirect ve adres doğrulama).

## 14. Son karar

HiderBlog'un WordPress'ten daha az operasyon isteyen, blog-first, güçlü SEO ve çok iyi performansa sahip bir alternatif olma potansiyeli var. Ancak şu an en değerli iş yeni modül yazmak değil, mevcut özellikleri güvenli ve doğru hale getirmek. WordPress'in ekosistem büyüklüğünü taklit etme; yayıncının temel işlerini daha az kurulum, daha az bakım, daha az riskle tamamla. Bir gerçek blogun yazılarını yıllarca güvenle barındırmak, 36 alt fazın tamamlanmış görünmesinden daha değerli.

**Canlıya çıkış kararı: P0 düzeltmeleri ve entegrasyon/kurtarma testleri tamamlanana kadar hayır.** Bu bir kaynak kodu denetimi, sızma testi veya production sertifikası değildir. Mevcut kodun korunması, modüllerin varsayılan kapalı profillere ayrılması, öncelik ve performans hedefleri raporun önerileridir; kullanıcı tarafından daha önce kesinleştirilmiş yeni kararlar olarak sunulmamıştır.
