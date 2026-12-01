# R01 — Güvenlik, kimlik ve erişim politikaları

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R01.01 — Güvenilir içerik temizleme ve çıktı güvenliği

**Ön koşul:** R00.03.

**İzlenen gereksinimler:** SEC-01.

**Uygulama:** ContentRenderer, PostController preview, editor.js, import, API, newsletter ve block renderer boyunca ortak allowlist sanitizer uygula. Bakımlı HTML/Markdown bileşenini provenance ile paketle; güvenli embed; context-aware encoding; yönetici raw ad kodu ayrı capability.

**Kabul / test:** OWASP corpus, malformed HTML, SVG/MathML, URL ve attribute olumsuz testleri; tarayıcı preview ve normal makale roundtrip; içerik kaybı raporu.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-01 — [P0/D] HTML temizleyici güvenlik sınırı olamaz

**Kanıt:** `core/Content/ContentRenderer.php:338–357` bloklanan etiketleri ve event attribute'larını regex ile kaldırıyor; yalnız tırnaklı href/src değerlerini `sanitizeUrl()` ile işliyor. Tırnaksız tehlikeli URL örneği yerel testte korunuyor. `PostController::preview()` ve `public/assets/editor.js` sunucu HTML'ini `innerHTML` ile gösteriyor. HTML içeriği, import ve önizleme saldırı yüzeyi. Özel SVG/MathML, farklı öznitelikler, malformed HTML ve tarayıcı parser davranışları ayrı risk.
**Neden böyle olmamalı?** Güvenlik için HTML grameri, birkaç düzenli ifadeyle doğru uygulanamaz. WordPress alternatifi yapmak, HTML purifier yazmak zorunda olmak değil.
**Çözüm:** bakımı yapılan, denetlenmiş allowlist sanitizer'ı sürümü/hash'i sabitlenmiş biçimde dağıt; izinli etiket/attribute/URL protokolü ve güvenli embed blokları; tüm yazı/HTML import/API/preview/newsletter girişlerine ortak politika; CSP ikinci savunma. Reklam kodu gibi bilinçli raw HTML ayrı yönetici yetkisi ve audit altında. **Kabul:** OWASP uyumlu saldırı örnekleriyle unit + tarayıcı testleri; izinli normal HTML bozulmaz, yasak yürütülebilir içerik hiçbir yüzeyde çalışmaz.

## R01.02 — Merkezi yetkilendirme ve durum geçişleri

**Ön koşul:** R01.01.

**İzlenen gereksinimler:** SEC-02.

**Uygulama:** PublicationService + AuthorizationPolicy: actor/resource/action, sahiplik, rol, status geçişi; admin ve API aynı politikayı kullanır. Mevcut token kapsamlarını fail-closed daralt; WRITE ile taslak/lock bypass yapma. Kalıcı token tablosu ve granular scope R02.01 görevinde.

**Kabul / test:** Author publish/schedule reddi, editör ve admin olumlu/olumsuz test, başka kullanıcının taslağı ve ayarları tokenla erişilemez; scope/object matrisi ve revoke mevcut mekanizmada doğrulanır.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-02 — [P0/K] Yazar yayınlama kuralı sunucuda uygulanmıyor

**Kanıt:** `core/Enums/UserRole.php::canPublish()` editör ve yöneticiyi yetkili sayıyor. `core/Admin/AdminRoutes.php` yazı/sayfa store/update rotalarında yalnız auth kullanıyor; `PostController::handleStore()` (287+) ve `update()` (108+) form girdisini depoya geçiriyor. `PostRepository::validateAndPrepare()` (531+) gönderilen status'u alıyor, rol kontrolü yapmıyor. `canModifyPost()` mülkiyeti denetliyor fakat statü geçişini değil.
**Etki:** yazarın kendi içeriğini doğrudan yayımlaması/zamanlaması ve yayın iş akışını atlaması mümkün görünüyor. UI gizlemek çözüm değil. **Çözüm:** actor + capability + resource içeren merkezi `PublicationService` ve explicit durum geçişi; admin ve API aynı servisi kullanmalı. **Kabul:** yazar için draft/review izinli, publish/schedule yasak; editör ve admin sınırları, sahiplik ve silme/geri alma negatif testleri.

## R01.03 — Tek erişim politikası: HTML, Markdown, feed, schema, API

**Ön koşul:** R01.02.

**İzlenen gereksinimler:** SEC-03, SEC-14.

**Uygulama:** ContentAccessPolicy kararını bütün çıktılarda kullan, kilitli özet/TLDR ve preview dahil. Lead form tokenını zorunlu, post/expiry bağlı yap; rıza ayrı, rate-limit. Kişisel çıktı private/no-store; eski cache purge.

**Kabul / test:** Yetkili A, anonim B, farklı cookie ve Accept ile tüm rotalarda cold/warm/proxy; eksik token reddi; pazarlama rızası yoksa abonelik oluşmaz.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-03 — [P0/K/R] İçerik kilidi ve Markdown cache sızıntısı

**Kanıt:** `ContentLocker::registerHooks()` (645+) erişimi olan isteğe tam Markdown, diğerlerine teaser veriyor. `FrontController::single()` erişimli kilitli Markdown için no-cache kullanıyor; fakat `core/Controllers/SeoController.php::postMarkdown()` ve `postMarkdownDefaultLang()` çıktıyı koşulsuz public cache/LiteSpeed header ile döndürüyor. Bu korumanın ayrı rotalarda unutulması. `SeoEngine::renderPostAsMarkdown()` ayrıca TL;DR alanını hook dışında ekliyor; hassas özet politikası ayrı ele alınmalı.
**Etki:** yetkili içeriğin ortak proxy/LSCache tarafından anonim kullanıcıya sunulma riski; doğrulanmış bir canlı sızıntı değil. **Çözüm:** tüm HTML/Markdown/API/feed/schema/preview yüzeyleri ortak `ContentAccessPolicy` ve `CachePolicy` kullansın; kişiye göre değişen kilitli içerik private/no-store. **Kabul:** A yetkili/B anonim kullanıcı ile her rota ve cache katmanında negatif test; statü/kilit değişiminde purge.

#### SEC-14 — [P1/K] Lead unlock token boşken zorunlu doğrulama yapılmıyor

**Kanıt:** `ContentLocker::unlockWithEmail()` (358+) token sadece null/boş değilse doğrulanıyor. Ayrıca lead ile e-bülten aboneliği aynı tablodan yönetiliyor. **Çözüm:** form token zorunlu, post-id ve expiry bağlama; lead edinimi/abonelik rızası ayrımı; rate limit başarılı ve başarısız istek bütçesi; e-posta doğrulama ile gerçek üyelik ayrı. **Kabul:** token eksik/yanlışsa red; pazarlama rızası vermeyen kişi kampanyaya girmez.

## R01.04 — Güvenli dış ağ istemcisi

**Ön koşul:** R01.03.

**İzlenen gereksinimler:** SEC-04.

**Uygulama:** SafeHttpClient sözleşmesini link checker, WXR, webhook, AI, S3 ve diğer uzak çağrılarda uygula; IPv4/IPv6, DNS/redirect, pinning, TLS, port, boyut ve timeout bütçesi; iç ağ entegrasyonu ayrı izin.

**Kabul / test:** Mock DNS/HTTP ile özel ve link-local IP, redirect/rebinding, IPv6 ve yanıt boyutu testleri; gerçek iç ağa tarama yapma.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-04 — [P0/K/R] SSRF: uzak URL isteyen modüller farklı kontroller yapıyor

**Kanıt:** `core/Seo/BrokenLinkChecker.php:304–391` domainleri DNS sonucu açısından kontrol etmiyor, redirect takip ediyor. `modules/wp_importer/WpWxrImporter.php:521–559` ilk IPv4 DNS sonucunu özel/rezerv ağ açısından kontrol ediyor fakat redirect hedefleri aynı politikayla yeniden doğrulanmıyor; DNS pinning yok. `modules/webhooks/WebhookDispatcher.php:218–221,625+` HTTP/HTTPS URL ve TLS kontrolü var, özel ağ adresi politikası yok. S3 endpoint ve diğer HTTP istemcileri de aynı denetime dahil olmalı.
**Etki:** editör tarafından girilen dış linkler, import, yönetici webhook ayarları üzerinden hosting sunucusunun iç ağ kaynaklarına ulaşma riski; canlı ağ testi yapılmadı. **Çözüm:** tek `SafeHttpClient`: protokol/port/host allowlist, A ve AAAA doğrulama, private/link-local/reserved engeli, doğrulanmış IP'ye bağlantı, redirect yeniden doğrulama veya kapatma, max response bytes, timeout ve egress politika. Bilerek iç ağ isteyen yönetici entegrasyonu ayrı izin. **Kabul:** mock DNS + HTTP ile redirect/rebinding/IPv6/özel IP negatif testleri.

## R01.05 — Oturum, 2FA, kurtarma ve secret vault

**Ön koşul:** R01.04.

**İzlenen gereksinimler:** SEC-09, SEC-12.

**Uygulama:** Auth/Session/Security/Config merkezi: AEAD secret, anahtar yoksa fail closed, key id/rotation, TOTP replay engeli, hash recovery, step-up, session revoke; IP+hesap+global throttle; güvenilir proxy. Kurtarma e-postası için küçük transactional transport; kullanıcı yönetimi UI R04/R06.

**Kabul / test:** Şifre/2FA reset, token ve session revoke, yanlış/eski/replay kod, key rotation ve invalid key; paralel limiter, güvenli hata ve log masking.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-09 — [P1/K/R] TOTP secret, kurtarma ve kritik eylem doğrulaması

**Kanıt:** `Security::enableUserTotp()` secret'ı DB'de doğrudan saklıyor (222); `verifyUserTotp()` pencere toleransı ile doğruluyor. Kullanıcı yönetimi/şifre kurtarma oturum ekranları için ayrı rotalar bulunmadı. **Çözüm:** secret AEAD encryption, recovery kodları hash, kullanılan TOTP step'in tekrarını önleme, 2FA disable ve backup/update/token işlemlerinde yeniden doğrulama. Giriş IP+hesap+global throttle, paralel file/APCu limiter testi. **Kabul:** eski/replay kodları ve iptal edilmiş session/token reddi.

#### SEC-12 — [P1/K/R] Uygulama anahtarında güvenli hata davranışı ve secret yönetimi

**Kanıt:** `Config` boş app_key default; `MaintenanceMode::signingKey()` sabit fallback; modüllerde AES-GCM ve ayrı fallback/anahtar türetme yaklaşımı. `AiAssistant`, `NewsletterManager`, `Updater`, `WebhookDispatcher` ayrı şifreleme yardımcılarına sahip. **Çözüm:** boş anahtarda production boot fail, tek SecretVault + HKDF amaç ayrımı + key version, rotation, mask, migration. Config izinleri 0600 mümkünse; backup encryption. **Kabul:** eksik anahtar kabul edilmez, eski anahtar geçişi kayıpsız.

## R01.06 — Güvenli public kök ve kurulum

**Ön koşul:** R01.05.

**İzlenen gereksinimler:** SEC-06, SEC-10.

**Uygulama:** Public-only bootstrap; cPanel sabit public_html için private sibling kurulum profili; kurulum kilidi ve tek seferlik token. Apache/LiteSpeed/Nginx deny, upload execution kapalı; CSP report-only sonra enforce, nonce/hash, trusted proxy/host, HTTPS admin, HSTS tek sahibi.

**Kabul / test:** Temiz ve yarım kurulum, hassas yol erişim probe, upload çalıştırmama, cache ve normal yanıtta header eşitliği, kurulum sonrası yeniden giriş reddi; üç sunucu profili.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.06.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-06 — [P0/K/R] Web kökü ile kurulum akışı çelişiyor

**Kanıt:** `01_ARCHITECTURE_AND_DIRECTORY.md` DocumentRoot=`public/`; `install.php` proje kökünde. `App::dispatch()` (861+) `/install.php` isteğini içeride ele alabiliyor, fakat kurulumun tüm dosya/sunucu senaryolarında erişilebilirliği kanıtlanmamış. Arşiv zaten kurulu; `install.php` config varsa 403 verir. Kökü doğrudan `public_html` yapmak ise `config`, `modules`, `plugins`, docs ve runtime dosyalarını yanlış web kökü altında bırakabilir. `core/.htaccess` ve `storage/.htaccess` Nginx'te çalışmaz; Nginx örneği pakette yok.
**Çözüm:** public-only kurulum profili + cPanel ana domain sabit web kökü için private dizin/bootstrap planı, Apache/LiteSpeed/Nginx tam yapılandırma örneği, dışarıdan erişim probe, setup lock/tek seferlik kurulum tokenı. Upload dizininde PHP/CGI çalıştırmayı açıkça kapat. **Kabul:** hassas dosyalara dışarıdan erişim yok; 3 sunucu türünde temiz kurulum.

#### SEC-10 — [P1/K/R] CSP varsayılan olarak boş; güvenlik başlıkları katmanlara dağılmış

**Kanıt:** `config.example.php` ve `Config::defaultConfig()` CSP=null, force_https=false. `Response::withSecurityHeaders()` temel başlıklar ve HTTPS'te HSTS ekliyor; `Security::headersMiddleware()` DB ayarlarını ekliyor, cache hit bu middleware'i atlayabilir; statik .htaccess aynı politikayı tam taşımıyor. **Çözüm:** nonce/hash/harici script ile sıkı CSP, admin ve public ayrı politika, HSTS kararının tek sahibi, proxy/TLS/host allowlist. HTTP'de yönetici girişi kapatılmalı; subdomain HSTS bilinçli ayar. **Kabul:** CSP report-only geçişi ve cache dahil test.

## R01.07 — Panic Shield ve denetim güvenliği

**Ön koşul:** R01.06.

**İzlenen gereksinimler:** SEC-15, DATA-09.

**Uygulama:** Plugin PHP güvenilir kod; sandbox iddiasını kaldır. Safe mode boot öncesi, aktivasyon rollback, fatal/timeout recovery; audit event listesi, correlation, redaction, append-only uygulama politikası, retention/export. İmzalı plugin/release kontratı R07.

**Kabul / test:** Hatalı fixture plugin ile recovery; audit yetki, token/role/restore/update ve delete event, secret masking; log değiştirilemezlik iddiası yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.07.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-15 — [P1/R] Plugin Panic Shield sandbox değil

**Kanıt:** `PluginManager::bootPlugins()` PHP entry dosyasını aynı süreçte `require` ediyor ve Throwable yakalıyor. Eklenti DB, dosya, ağ ve secret erişimine sahip olabilir; daha önce kaydettiği event handler/yan etkileri catch geri almaz. **Çözüm:** güvenilir PHP eklentisi modeli, API/capability sözleşmesi, imzalı paket, safe mode plugin boot öncesi kontrol, fatal/timeout ve rollback testleri; panelde sandbox iddiası kullanma.

#### DATA-09 — [P1/K/R] Audit log değiştirilemezlik ve saklama politikası

Audit tablosu ve yönetim ekranı değerli; aynı DB yetkisiyle değiştirilebileceği için forensic immutable log değildir. **Çözüm:** event coverage listesi (role/token/2FA/backup/restore/settings/delete/API), correlation id, redaction, append-only politika, retention/export, opsiyonel harici sink; bütünlük zinciri ileri profil.

## R01.08 — Statik cache ve cron için P0 koruma

**Ön koşul:** R01.07.

**İzlenen gereksinimler:** SEC-07, PERF-01.

**Uygulama:** Public statik mirror varsayılan kapalı; CachePolicy ile PHP cache; auth/preview/lock/maintenance/host/Accept/TLS kontrollü. Pseudo-cron bounded tetikleme, cache hit olsa da PHP yolunda çalışabilir; gerçek CLI cron öner. Eski public mirror dosyalarını erişilmez kıl.

**Kabul / test:** TTL geçmiş dosya servis edilmez; bakım 503, private no-store, hit/miss header parity; gerçek cron yokken aktif trafik altında zamanlanan job; trafik yokken garanti yok ve health uyarısı.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R01.08.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-07 — [P0/K/R] Public cache güvenlik ve TTL politikasını atlıyor

**Kanıt:** `public/.htaccess:40–58` yalnız hb_session/hb_nocache ve Accept markdown koşullarını kontrol ediyor. `Cache::isRequestCacheable()` (228+) paywall/preview cookie, JSON ve config session adını da kontrol ediyor. Rewrite yalnız dosya mevcut mu diye bakıyor; `Cache::servePage()` metadata expiry kontrolü PHP'de kalıyor. `App::boot()` bakım/cache/security middleware sırası; Apache statik dosya PHP'nin tamamını bypass ediyor. Cache mirror doğrudan URL'den de sunulabilir. `Cron::pruneExpiredCachePages()` temizliyor ama cron yok veya gecikirse süre aşımı sunulabilir.
**Çözüm:** v1'de public mirror varsayılan kapalı; PHP cache üzerinden tek politika. Sunucu-native cache ayrı test profili: cookie/authorization/host/Accept vary, expiry, no-store, bakım, güvenlik header, cache purge ve erişim kontrolü tutarlı. **Kabul:** cache hit/miss aynı güvenlik başlıkları, stale içerik, bakım ve private veri testleri.

#### PERF-01 — [P0/K/R] Statik cache ile pseudo-cron mimarisi birbirine ters

`public/.htaccess` PHP'yi tamamen bypass ediyor; `Cron::registerPseudoCronHook()` yalnız App terminate aşamasında çalışıyor. Cache TTL temizliği de cron'a bağlı. Tamamen cache hit alan düşük değişimli blogda scheduled publish, mail ve cache cleanup gecikebilir. **Çözüm:** gerçek cron önerilen ve panelde heartbeat doğrulanan birincil yöntem. Pseudo cron, bounded ve güvenli dinamik beacon veya ayrı scheduler ile tetiklenebilir; cache bypass ve worker bütçesi düşünülmeli. V1'de PHP cache güvenli default.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R01.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R01.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
