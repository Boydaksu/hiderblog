# Değişiklik Günlüğü

## Yayımlanmamış

### Güvenlik ve Canlıya Çıkış Hazırlığı
- **Kurulum ve host doğrulaması**: Kök `install.php` artık kurulum dışında failsafe `503` ve `X-Robots-Tag: noindex, nofollow` döner; `Installer` alt klasör kurulumlarını reddeder, `security.allowed_hosts` değerini otomatik yazar ve SQLite yolunu doğrular. `App` HTTPS yönlendirmesinde pinlenen hostu kullanır; `InstallProfile` `HIDERBLOG_TRUSTED_PROXIES` ortam değişkenini destekler.
- **Sunucu ve proxy uyumu**: `.htaccess` üzerinde `/.well-known/` (AutoSSL / ACME doğrulamaları) kural dışı bırakıldı; `Cache` sayfa/host bölümlemesini sınırlandırır ve `304 Not Modified` yanıtlarına uygun `Cache-Control` ekler.
- **Güvenlik sertleştirmesi**: Controller ve bakım yollarında yerel yol sanitizasyonu (`Request::sanitizeLocalPath()`), yedek geri yüklemede MIME/stream/bütünlük doğrulaması + `finally` FK restorasyonu, `SafeHttpClient` içinde Teredo/6to4/sondan noktalı host bloklaması, `MediaEngine` pre-decode boyut/Imagick kaynak sınırları, `ContentLocker` HMAC çerez doğrulaması, adım doğrulamalı kullanıcı silme, hız sınırlı `X-Cron-Token` webhook tetikleme ve yönlendirme/kanonik döngü engellemesi eklendi.
- **SEO ve gizlilik**: `UtcDate` ile tutarlı UTC tarih ayrıştırma; `seo_hide_from_search` etkinleştirildiğinde `X-Robots-Tag`, boş besleme/site haritası, kapatılan `/llms.txt` ve `robots.txt` engeli; statik sayfalar için `WebPage` JSON-LD ve `og:type=website`; dinamik `lastmod`, `x-default`, `dc:creator` ve mutlak URL'ler eklendi.

### Kod Bağlantıları, Performans ve Arayüz
- **Kancalar ve MariaDB uyumu**: `SearchEngine` silme/durum kancaları ve MariaDB full-text geri dönüşü; `TurkishFold` joker karakter düzeltmesi; `ReactionManager`, `QueryBuilder::exists()`, `CommentEngine`, `PublicationService`, `Translator::forLocale()` ve `UserRepository` şema sınırları hizalandı.
- **Performans ve önbellek**: `0013_performance_indexes.php` migrasyonu, tembel DI/kanca bağlama, fragment önbellekli XML/beslemeler, parçalı toplu işlemler (`OrphanMediaScanner`, `BrokenLinkChecker`, `WpWxrImporter`, `NewsletterManager`), `pseudo` cron için ağır görev atlama, `ThemeManager::serveAsset()` için `304`/`X-LiteSpeed-Cache-Control`, CSP-hash'li erken tema betiği ve `<script defer>` uygulandı.
- **Görsel Tiptap editörü (Markdown çıkışlı):** Yönetim panelinde yazı/sayfa düzenleyicisi için önceden derlenmiş, sıfır çalışma zamanı bağımlılıklı Tiptap görsel editörü (`public/assets/editor-tiptap.js`) eklendi. Görsel ve Markdown Kaynak görünümü arasında anlık geçiş, bağlamsal tablo araç çubuğu, tek tıkla doğrudan medya yükleme/seçim, tüm özel HiderBlog blokları (`:::tip`, `:::warning`, `:::note`, `:::info`, `:::important`, `:::summary`, `:::faq`, `:::steps`, `:::pros`/`:::cons`, `:::embed`, `:::contact-form`, `[paywall]`) ve yapay zeka kopyala-yapıştır HTML/Markdown temizleyicisi desteklenir.
- **Arayüz ve erişilebilirlik**: Yönetim ve tema tarafında atlama bağlantıları (`#admin-main`, `.skip-link`), mobil tablo kartı taşma düzeltmesi (`table.table-cards thead`), ARIA tab/combobox özellikleri, koyu/açık tema vurgu rengi kapsamı ve pano kopyalama yedeği tamamlandı.

- **Tutarlılık:** kırık bağlantı onarımı ve denetim kaydı filtreleri `%` ve `_` karakterlerini artık joker saymıyor (`QueryBuilder::whereLiteralLike`, `TurkishFold::escapeLike`). Parametresiz kalan 7 action (`robots.txt`, `ads.txt`, site haritaları, OG önizleme, API sağlık/istatistik) `Request` alıyor; test parametresiz action'a izin vermiyor. Üç ayrı bayt biçimlendirici `Support\Bytes::human()` altında birleşti. Kurulum sihirbazının HTML'i `Installer.php`'den `core/Installer/views/` şablonlarına taşındı (1961 → 1233 satır, çıktı aynı).
- **Ön yüz yenilendi (dergi düzeni):** yapışkan üst çubuk (logo, geniş arama kutusu, dil, açık/koyu) ve altında menü satırı; açık sayfanın menü bağlantısı işaretli. Başlıklar ve kartlar modern sans yazı tipinde, okuma metni serif kaldı.
- **Ana sayfa sağ sütunlu:** solda büyük manşet ve 3:2 görselli kart ızgarası; sağda "Bu hafta çok okunanlar" (istatistik modülünden, numaralı), "Editörün seçimi", konular ve e-bülten. Sağda gösterilecek bir şey yoksa tek sütun.
- **Editörün seçimi:** yazı düzenleyicide yeni onay kutusu (`0012_post_editor_pick`; güncellemeden sonra `php migrate.php`).
- **Yazı sayfası:** paylaşım düğmeleri (X, LinkedIn, WhatsApp, e-posta) başlığın altında ikon olarak; içindekiler geniş ekranda solda yapışkan, okunan bölüm vurgulu, altında "Okundu %" çubuğu. Ara başlıklar yapışkan üst çubuğun altında kalmıyor. "TL;DR" kutusu "Kısa cevap" oldu; yazar satırında ve yazar kutusunda baş harf rozeti.
- **Kategori/etiket sayfaları:** başlıkta tür ve yazı sayısı ("Kategori · 3 yazı"), yazılar üç sütunlu kart ızgarasında.
- **Yeni admin kabuğu, koyu "komuta merkezi":** panel varsayılan olarak koyu açılıyor (açık tema düğmesi duruyor, seçim hatırlanıyor). 35 öğelik sol menü yerine beş ikonlu dar şerit: Panel, İçerik, Kitle, Site, Sistem. Üzerine gelince ya da tıklayınca grubun sayfaları yanda açılıyor, açık sayfanın grubu işaretli; telefonda çekmece içinde açılır liste. Üst çubuğun ortasında arama/komut kutusu (⌘K). Eklentilerin menü öğeleri `group` vermezse bölümüne göre yerleşiyor.
- **Kontrol paneli sadeleşti:** selamlama ve "Yeni yazı"; tek satır durum ışıkları (site yayında/bakımda/gizli, cron, son yedek, e-posta, güvenlik/2FA; her biri ilgili ekrana gidiyor); "Bugün" kartı (görüntülenme, tekil ziyaretçi, düne göre değişim, 7 günlük çizgi); "Sırada" listesi (onay bekleyen yorum, incelemedeki yazı, okunmamış mesaj, zamanlanmış yazı ve sıradakinin saati, taslaklar). Sistem bilgisi ve önbellek temizleme en altta tek satır.
- **Paket `public_html` içine olduğu gibi açılabiliyor:** kökteki yeni `.htaccess` bütün istekleri `public/`'e yönlendiriyor; `core/`, `modules/`, `storage/` ve `config.php` web'den kapalı kalıyor (Apache'de denendi). `mod_rewrite` kapalıysa her şey kilitleniyor ve ne yapılacağını anlatan sayfa çıkıyor; `.htaccess` okumayan sunucuda kökteki `index.php` aynı açıklamayı gösteriyor.
- **Kurulum anahtarı zorunlu ve otomatik:** sihirbaz ilk açıldığında anahtarı `storage/kurulum-anahtari.txt` dosyasına yazıyor ve kurulumda istiyor; siteyi sahibinden önce bulan biri kurulumu yapamıyor. Anahtar 2 saat geçerli, süresi dolunca yenisi yazılıyor, kurulum bitince dosya siliniyor. `HIDERBLOG_INSTALL_TOKEN` ile kendi anahtarınızı vermek hâlâ mümkün.
- **Lansman öncesi "Siteyi arama motorlarından gizle":** SEO ayarlarında. Açıkken `robots.txt` her şeyi kapatıyor, bütün sayfalar `noindex, nofollow`, site haritası boş; panelin üstünde uyarı duruyor. Değiştirince sayfa önbelleği temizleniyor.
- Pakete `CHANGELOG.md` giriyor. Canlıya çıkış rehberi güncellendi (SSL'i bekleme notu, kolay kurulum yolu, kurulum anahtarı, gizleme ayarı, MariaDB durumu); README sürüm rozeti 2.4.0.
- **Cron'suz hostingte bütün görevler çalışıyor:** ziyaretçi tetiklemeli çalıştırma (en fazla 2 görev) her seferinde dakikalık iki görevle doluyordu; yedekleme, önbellek/oturum temizliği ve kırık link taraması hiç çalışmıyordu. Artık en çok gecikmiş görev önce çalışıyor.
- **İş kuyruğu çökmeye dayanıklı:** bellek/süre sınırında ölen bir iş artık deneme hakkından düşüyor (hak bitince "dead"), kilit süresi bütçe + 60 sn (eskiden 5 dk; içe aktarma ekranı bu sürede donuk görünüyordu). Kilidi elinden alınmış eski işçi yeni sahibinin ilerlemesini ezemiyor. Ölü işler 30 gün sonra temizleniyor.
- **Büyük görseller bellek tüketmiyor:** piksel sayısı açılmadan önce bakılıyor; 40 MP'yi ya da kalan belleği aşan görsel anlaşılır bir mesajla reddediliyor (12 MB'lık bir JPEG ~500 MB bellek isteyebiliyordu).
- **WordPress içe aktarma süre sınırını aşmıyor:** bir yazının görselleri tek tek, her indirmeden önce süre kontrolüyle indiriliyor; süre dolunca adım o yazıda duruyor, sonraki adım kaldığı görselden devam ediyor. İndirilemeyen görsel bir daha denenmiyor.
- **Yedekleme bellekte birikmiyor:** SQL dökümü dosyaya akıyor (MySQL'de satır satır okunuyor), şifreli yedek 1 MB'lık parçalarla yazılıyor (`HBSVBK2`; eski `.hbenc` dosyaları okunmaya devam ediyor, yarıda kesilmiş dosya kabul edilmiyor). Yedek, geri yükleme ve migration sekme kapansa ya da `max_execution_time` dolsa da yarıda kesilmiyor (`ignore_user_abort` + `set_time_limit(0)`).
- **Sayfa önbelleği:** `utm_*`, `fbclid`, `gclid` gibi takip parametreli adresler ve `?page=N` sayfaları da önbellekten veriliyor; yazı kaydı listenin bütün sayfalarını düşürüyor. Toplu işlemde önbellek tek seferde temizleniyor (eskiden her yazı için bütün önbellek taranıyordu).
- **Veritabanı:** liste sorguları için `posts (lang, type, status, published_at)` indeksi; SQLite'ta kategori/etiket ve yazar sayfaları için indeksler (`0011_query_indexes`). MySQL bağlantısı 5 sn'de zaman aşımına uğruyor (`db.connect_timeout`). Ölümcül PHP hatasında boş sayfa yerine 500 sayfası.
- **İçindekiler tablonun üstüne binmiyor:** HTML/blok içerikteki ve WordPress'ten gelen tablolar da artık kaydırma kutusunda (`ContentRenderer::wrapTables`); geniş tablo yazı sütununu taşıp yapışkan içindekiler sütununun altına girmiyor. İçindekiler sütununun zemini opak.
- **Güvenlik sıkılaştırmaları:** medya düzenleme/silme editör yetkisi istiyor (`media.manage`; yazarlara düğmeler gizli). E-posta değişikliği mevcut şifre ya da 2FA kodu istiyor. Şifre değişince diğer cihazlardaki oturumlar kapanıyor, mevcut oturum açık kalıyor. Kullanıcı ekleme/düzenleme ve `.sqlite` indirme yeniden doğrulama (step-up) istiyor. Revizyon farkı yalnızca yazıyı düzenleyebilenlere açık. İletişim formu dönüş adresi `//…` ve `/\…` biçimli dış yönlendirmeleri reddediyor.
- **Sınırlı büyüme:** analitik ucu IP başına 10 dakikada 120 istek ve günde en çok 3000 farklı yol kaydediyor; 404 günlüğü 5000 satırda tutuluyor (eski ve tek seferlik kayıtlar düşülüyor).
- **Güvenlik kısıtı mesajları anlaşılır:** kapalı bir özellik kullanılınca çıkan mesaj artık eski iş numaraları yerine neyin kapalı olduğunu ve hangi `config.php` ayarıyla açılacağını söylüyor (ör. "Açmak için config.php içinde safety.allow_outbound_dispatches => true"). Eskimiş "… eklenene kadar kapalı" açıklamaları güncel durumla değiştirildi. JSON yanıtındaki `owner_phase`/`requirements` alanları geriye uyum için aynen duruyor.
- `config.example.php` güvenlik ayarlarının yorumları Türkçe ve ne işe yaradıklarını anlatıyor; kod yorumlarındaki eski süreç etiketleri (`ST95`, `SEC-xx`) temizlendi.
- **Admin aramaları Türkçe harfleri tanıyor:** yazı listesi, medya, seriler, iletişim mesajları, affiliate linkleri, denetim kaydı ve hızlı arama (⌘K) artık büyük/küçük harf ve İ/ı/i, Ş/s, Ö/o gibi farkları yok sayıyor ("istanbul" yazınca "İstanbul" bulunur). SQLite'ın `LIKE`'ı yalnızca ASCII harfleri katladığı için bağlantıya `hb_fold()` fonksiyonu eklendi; aramadaki `%` ve `_` artık joker değil, düz karakter.
- **MariaDB'de site araması tüm yazılarda:** SQLite'ın tam metin indeksi olmayan kurulumlarda (MariaDB/MySQL) arama yalnızca en yeni 500 yazıya bakıyordu; WordPress'ten taşınan eski yazılar bulunmuyordu. Artık her kelime önce SQL'de süzülüyor, Türkçe eşleşme ve kilitli içerik kuralı PHP'de aynen uygulanıyor.
- Admin şablonlarında satır içi stil 120 → 84 (kod kutuları `code-block`, küçük giriş kutuları `input-sm`, `hr` ve hizalama sınıfları).

## 2.4.0 (2026-12-03)

Admin paneli yenilemesi: telefonda kullanılabilir listeler, sade Türkçe ve tutarlı görünüm; kod tarafında admin HTML'i şablonlarda ve `App::boot()` bölündü.

- **Admin HTML'i tamamen şablonlarda:** 28 controller'daki satır içi HTML (tablolar, rozetler, seçenek listeleri, sayfalama, satır içi script'ler) `core/Admin/views/` şablonlarına taşındı; controller'lar yalnızca veri hazırlıyor. Her ekranın çıktısı taşıma öncesiyle birebir karşılaştırıldı (`tools/admin_snapshot.php`, 59 ekran). Kural testi: `tests/admin/no_inline_html_test.php`.
- **Yorum moderasyonu:** durum filtresi (ör. spam) sayfalama bağlantılarında kayboluyordu; düzeltildi ve test eklendi.
- Admin layout'unda `headExtra` (ham HTML) yerine `scripts` seçeneği (sürümlü, `defer`); kullanılmayan `actions` seçeneği kaldırıldı.
- **`App.php` bölündü (1437 → 782 satır):** servis kayıtları `core/Bootstrap/CoreServices` + `ModuleServices`, rotalar `HttpRoutes`, hook/iş/cron kayıtları `ModuleHooks`, middleware `App::registerMiddleware()`. Açılış sonucu (rotalar, hook sırası, middleware, iş işleyicileri, cron işleri, servisler) öncesiyle birebir aynı.
- **Admin telefonda:** bütün liste tabloları telefonda etiketli kart görünümünde (19 tabloda etiketler eksikti, 7 tablo hiç kart olmuyordu; Menü ekranında bağlantı sütunu kesiliyordu). Kart hücresinde birden çok öğe artık doğru hizalanıyor; istatistik kartları telefonda iki sütun; uyarı kutularında başlık ayrı sütuna sıkışmıyor; `type` vermeyen giriş kutuları da ortak stili alıyor.
- **Admin ekranlarında aralıklar:** şablonların kullandığı bazı sınıflar (`stack`, `help`, `inline-form`, `badge-info`…) CSS'te hiç tanımlı değildi; ayarlar, profil ve kullanıcı formlarında etiketler kutulara yapışık, kartlar birbirine bitişikti. Tanımlandı, yanlış adlar düzeltildi; test artık şablondaki her sınıfın CSS'te tanımlı olmasını denetliyor. Açıklama metinleri artık kod yazı tipiyle gösterilmiyor.
- **Yorumlar:** durumlar Türkçe, seçili filtre vurgulu, yalnızca anlamlı işlem düğmeleri (onaylı yorumda "Onayla" yok), yazı adı siteye bağlantı, yorum tarihi görünüyor; spam koruması kartı sade dille.
- **Ayarlar:** bu sürümde yüklü olmayan modüller ayrı, katlanmış bölümde. **Medya:** sade başlık ve açıklama, "Yetim medya" → "Kullanılmayan dosyalar". Kategoriler ekranında da seçili filtre vurgulu (`partials/filters`).
- **Admin menüsü ve başlıklar sade Türkçe:** 19 öğelik "Büyüme & Sistem" bölümü Büyüme / Site / Bakım / Güvenlik olarak ayrıldı; menü, sayfa başlığı ve komut paleti aynı adları kullanıyor ("Hibrit Cron Sistemi" → "Zamanlanmış görevler", "Tek Tıkla Yedekleme" → "Yedekler", "SEO & GEO Motoru" → "SEO ve yönlendirmeler" vb.). Sistem ekranlarındaki kart başlıkları ve açıklamalar sadeleşti.
- Zamanlanmış görevler ve iş kuyruğu durumları Türkçe ("ok/never" → "Başarılı/Çalışmadı"); bülten kuyruğu da öyle. Bültende aktif aboneye "Aktifleştir", çıkmış aboneye "Çıkar" gösterilmiyor. Denetim günlüğü filtresi telefonda tek sütun (`form-grid`). `label.field` biçimindeki form etiketleri de kalın.
- Admin şablonlarındaki satır içi stillerin yarısı (250 → 129) `admin.css` yardımcı sınıflarına taşındı; kural testi `tests/admin/view_markup_test.php`.
- `tools/ui/capture.php` artık açık modüllerin 29 admin ekranını örnek veriyle çekiyor (`--pages=` ile seçilebilir).
- Bülten onay/çıkış sonuç sayfası `Response::notice()` içine taşındı (çıktı aynı).
- `tools/admin_snapshot.php` artık sorgu parametreli ekranları (düzenleme modu, filtreler, içe aktarma işi) ve tablo satırlarını da örnek veriyle kapsıyor; boşluk, saat ve rastgele kimlik farklarını yok sayıyor.

## 2.3.2 (2026-12-02)

Düzeltme sürümü.

- **Kullanıcı düzenleme/güncelleme/silme 500 veriyordu (1.2.0'dan beri):** `UserAdminController` action'ları Router'ın geçirdiği `(Request, App)` yerine `array $params` bekliyordu. Düzeltildi; tüm rotaların action imzasını denetleyen test ve kullanıcı düzenleme akışının uçtan uca testi eklendi (`tests/core/route_handlers_test.php`).
- **Yetki kararları tek yerde:** controller'lardaki satır içi rol kontrolleri `AuthorizationPolicy`'ye taşındı (`content.manage_others`, `post.bypass_lock`, `taxonomy.manage`); davranış aynı. Test, controller'lara yeniden satır içi rol kontrolü girmesini engelliyor.
- **Geliştirme aracı:** `php tools/admin_snapshot.php --out=<klasör> [--compare=<klasör>]` tüm admin ekranlarının normalize HTML'ini kaydeder/karşılaştırır (çıktıyı değiştirmemesi gereken refactor'lar için).

## 2.3.1 (2026-12-02)

Düzeltme sürümü. **MariaDB/MySQL kullanan siteler bu sürüme mutlaka geçmeli** (2.3.0'ın `0010` migration'ı bu veritabanlarında çöküyordu). Güncellemeden sonra `php migrate.php` çalıştırın; canlıda e-posta için `config.php` → `safety.allow_outbound_dispatches = true` adımına bakın (`deploy/CANLIYA-CIKIS.md`).

- **Reklam kodu artık ön yüzde çalışıyor:** ön yüz CSP'si nonce kullanmadığı için AdSense/Auto-Ads ve slot script'leri engelleniyordu. `AdManager::cspSources()` aktif reklam kodlarındaki script/iframe kökenlerini ve satır içi script özetlerini (`sha256`) yeni `security.csp_sources` filtresiyle CSP'ye ekliyor; AdSense algılanırsa Google reklam alan adları da izinleniyor. Yalnızca `https://köken` ve hash kabul edilir. Özel CSP tanımlıysa reklam ekranı uyarır.
- **E-posta kapalıysa artık sessiz değil:** `TransactionalMailer::deliveryStatus()`; `php doctor.php` "E-posta gönderimi" kontrolü, panel ana sayfasında ve iletişim gelen kutusunda uyarı. `deploy/CANLIYA-CIKIS.md` ve `config.example.php` `allow_outbound_dispatches` adımını anlatıyor.
- CLAUDE.md ve README yeni modüllere (contact, reactions, code_embeds, takvim) göre güncellendi.
- **Affiliate kırık hedef taraması kuyrukta:** tarama artık `affiliate_health` işi olarak adım adım (adım başına ≤20 link, süre dolunca durur) ilerliyor; paylaşımlı hostingte zaman aşımı yok. Panel düğmesi süren işi bir adım ilerletir, cron kendiliğinden bitirir; son rapor affiliate ekranında görünür.
- **Takvim saat dilimi:** ay sınırları ve günler sitenin saat dilimine göre (gece 00:00–03:00 yazıları artık önceki güne kaymıyor); saatler yerel gösteriliyor. Takvimdeki durum geçişi editör notunu sürüm kontrolü olmadan değiştiremiyor.
- **Tepki işaretleri:** günlük `cleanup_reaction_flags` cron görevi eski işaret dosyalarını siliyor; işaret klasörü yazılamıyorsa tepki sayılmıyor (önceden sınırsız oy verilebiliyordu).
- **E-posta:** PHP `mail()` yedeğinde Türkçe konu ve gönderen adı RFC 2047 ile kodlanıyor, `MIME-Version` başlığı ekleniyor.
- **MariaDB/MySQL'de `0010` migration'ı çöküyordu** (`Migrator::tableExists()` yoktu): v2.3.0'a güncellenen MariaDB siteleri `php migrate.php`'de hata alıyordu. Metot eklendi; MariaDB 10.11'de tüm migration'lar, ön yüz, arama, admin ekranları ve yedek al/geri yükle denendi.
- **CI:** MariaDB 10.11 servisiyle migration testi ve kaynak secret taraması eklendi.
- **Secret tarama:** kaynak modu `.gitignore`'daki dosyaları (yerel `config.php`, `storage/`, `.DS_Store`) atlıyor; testlerdeki sahte anahtarlar `secret-scan: fixture` ile işaretlendi. `php tools/secret_scan.php --mode=source` artık temiz.
- Eksik sürüm etiketleri eklendi: `v1.2.0` … `v2.3.0`.

## 2.3.0 (2026-12-02)

Gelir Optimizasyonu, Editoryal Takvim & Haftalık E-Bülten Özeti:

- **Migration `0010_affiliate_and_editorial`:** `posts.editorial_note` (dahili yazar/editör inceleme notu) sütunu eklendi ve MySQL üzerinde `affiliate_links.target_url` uzunluk sınırı `2048` karaktere genişletildi.
- **Reklam Yöneticisi (`ads`):** `ads_excluded_slugs` ile belirli yazı ve kategori sayfalarında içerik içi + kenar reklamlarını hariç tutma ve `ads_head_code` ile `theme.head` üzerinden Auto-Ads/doğrulama kodu enjeksiyonu eklendi.
- **Affiliate Tamamlayıcısı (`affiliate`):** Hedef URL sınırı `2000` karaktere çıkarıldı, yazı başı otomatik yasal bilgilendirme kutusu (`affiliate_disclosure_*` + `.hb-affiliate-disclosure`), formül enjeksiyonu korumalı CSV dışa aktarma (`GET /affiliate/export`) ve `SafeHttpClient` tabanlı kırık hedef URL tarayıcısı (`POST /affiliate/check-health`) eklendi.
- **Editoryal Yayın Takvimi (`/calendar`):** `CalendarAdminController` ile aylık zaman çizelgesi, inceleme bekleyen yazılar kuyruğu, tek tıkla yayınlama/taslağa alma (`PublicationService`) ve yalnızca panel içi görünen dahili `editorial_note` desteği eklendi.
- **Haftalık E-Bülten Özeti (`newsletter` Autopilot):** `NewsletterManager::buildWeeklyDigest()` / `enqueueWeeklyDigest()`, `POST /newsletter/digest` ve günlük `weekly_newsletter_digest` cron görevi eklendi (kilitli yazıları hariç tutar, periyot dolmadan mükerrer kuyruğa eklemez).

## 2.2.0 (2026-12-02)

Teknik Blog & Zengin İçerik Paketi (`code_embeds` varsayılan açık modül):

- **`code_embeds` Modülü (`modules/code_embeds/`):** `ModuleRegistry` üzerinden opsiyonel (`TIER_OPTIONAL`) olarak eklendi ve `Modules\CodeEmbeds` PSR-4 ad alanı tanımlandı.
- **Sunucu Tarafı Kod Vurgulama & Kopyalama (`CodeHighlighter`):** PHP (`PhpToken::tokenize()`), JavaScript/TypeScript, JSON, SQL, HTML, CSS, Bash ve Python/YAML için sıfır dış bağımlılıklı, `Response::escape()` korumalı sözdizimi vurgulama ve tek tıkla panoya kopyalama başlığı (`data-code-copy`) eklendi.
- **Güvenli Çoklu Gömü Yönergesi (`EmbedRenderer` & `:::embed`):** YouTube (`watch`, `youtu.be`, `shorts`, `?t=` -> `youtube-nocookie.com`), Vimeo (`?dnt=1`) ve CodePen (`sandbox`) bağlantıları doğrulamalı duyarlı `<iframe>` olarak işlenir; editör araç çubuğuna `Embed` düğmesi, `HtmlSanitizer` ve ön yüz CSP `frame-src` listesine `codepen.io` desteği eklendi.
- **Erişilebilir `<dialog>` Görsel Lightbox (`theme-mode.js` & `style.css`):** `.prose img` görselleri `closedby="any"`, Safari tıklama geri dönüşü ve scroll-zinciri önleme (`overscroll-behavior: contain`) kurallarıyla tam ekran önizlenebilir hale getirildi.

## 2.1.0 (2026-12-02)

Dondurulmuş Modüllerin Üretime Hazırlanması (`TIER_FROZEN` varsayılan kapalı davranışı korunarak 9 modül sertleştirildi ve tam test kapsamına alındı).

- **`og_image` (`OgImageGenerator` & `Cron`):** Windows TrueType font adayları (`segoeui`, `arial`, `calibri`) eklendi, `FilesystemProbe::isReadableFile()` ile okunabilirlik desteği sağlandı, `purgeExpired(int $maxAgeDays = 30)` eklendi ve `og_image` açıkken `cleanup_og_cache` cron görevi kaydedildi.
- **`speculation` (`SpeculationRules`):** `/contact*` yolu spekülatif ön yüklemeden hariç tutuldu ve `saveSettings()` sonrası `speculation_settings.after_save` olayıyla sayfa önbelleğinin otomatik temizlenmesi sağlandı.
- **`decay` (`ContentDecayRadar` & `DecayAdminController`):** Büyük siteler için `max_scan` (50–2000, varsayılan 500) SQL tarama sınırı eklendi ve `analytics` modülü kapalıyken admin raporunda bilgilendirme uyarısı gösterildi.
- **`s3` (`S3OffloadJob` & `MediaController`):** `JobQueue` için çok adımlı `S3OffloadJob` (`s3_offload`) eklendi ve `MediaController::offloadLocal()` üzerine `async=1` kuyruk modu desteği eklendi.
- **`paywall` (`ContentLocker`):** Çerez/form imzalama anahtarı sabit metin yerine `SecretVault::deriveKey('paywall_cookie')` + fail-closed üretim korumasına geçirildi.
- **`webhooks` (`WebhookDispatcher` & `WebhookDeliveryJob`):** `comment.created` ve `contact.submitted` olayları ile `JobQueue` üzerinden retry/dead-letter destekli `WebhookDeliveryJob` (`webhook_deliver`) eklendi.
- **`api` (`ApiV1Controller`):** Yorum oluşturma ucuna hız sınırı (`api_comment`, 15/10dk), `parent_id` çapraz yazı doğrulaması, `comment.created` olayı ve onaylı yorumlarda `post:{id}` önbellek temizliği eklendi.
- **`ai` (`AiAssistant`):** `ai_daily_limit` (varsayılan 100, `0` = sınırsız) kota koruması, `dailyUsage()` ve `consumeDailyQuota()` eklendi.
- **`updater` (`Updater`):** `DEFAULT_REPO` değeri `Boydaksu/hiderblog` olarak güncellendi, `FilesystemProbe::isReadableFile()` entegrasyonu ve güncelleme sonrası otomatik `Migrator` çalıştırma adımı eklendi.

## 2.0.0 (2026-12-02)

Faz 4 — Modüller, Plugin SDK v1, Operasyonel Dayanıklılık, Refactoring ve CI/CD: yeni yerleşik `contact` ve `reactions` modülleri, sertleştirilmiş Plugin SDK v1, zamanlanmış/şifreli yedekleme + saklama politikası + streaming indirme, log rotasyonu + panel log görüntüleyici, `SeoEngine` modülerleştirmesi ve GitHub Actions CI.

### Yeni Yerleşik Modüller (`contact` & `reactions`)
- **İletişim Formu & Gelen Kutusu (`contact`):** `0009_contact_and_reactions` migration'ı (`contact_messages`), `:::contact-form` / `[contact-form]` blok desteği, honeypot + imzalı zamanlayıcı + IP hız sınırlamalı `POST /contact/submit` ve yönetim panelinde `/contact` gelen kutusu + e-posta bildirim ayarları eklendi.
- **Okuyucu Tepkileri & Okuma İlerleme Çubuğu (`reactions`):** Çerezsiz günlük tekilleştirmeli `POST /_hb/react` (`clap`, `helpful`, `insightful`), tek tıkla bağlantı kopyalama düğmesi ve yazı üstü okuma ilerleme çubuğu (sıfır inline JS) eklendi.

### Plugin SDK v1 & Genişletilmiş Hook Yüzeyi
- **Boot Sırası & Aktivasyon Güvenliği:** `PluginManager::bootPlugins()` çağrısı wildcard `FrontRoutes` ve `Cron::registerDefaultJobs()` öncesine alındı; `PluginAdminController::activate()` üzerinden panel aktivasyonlarına anlık dry-run geri alma (rollback) eklendi.
- **Çalışma Zamanı Hook İzolasyonu:** `Event` dinleyici ve filtre kayıtlarına eklenti sahipliği (`owner`) izlemesi eklendi; çalışma zamanı hook istisnaları siteyi 500'e düşürmeden Panic Shield tarafından otomatik karantinaya alınıyor.
- **Yeni Hook Slotları:** `theme.head`, `theme.footer`, `content.before_render`, `admin.dashboard.widgets` ve `seo.sitemap_entries` kancaları eklendi.

### Operasyon, Yedekleme, Refactoring & CI/CD
- **Yedekleme & Log İzleme:** `Response::file()` 64 KB akışlı indirme, SecretVault `.hbenc` AEAD şifreli yedeklerin panel/CLI üzerinden yönetimi, `pruneOldBackups()` saklama politikası (`backup.php create --encrypt` ve `backup.php prune`), `scheduled_backup` cron görevi, `App::log()` gizli alan maskelemesi + 5 MB rotasyonu ve `/logs` günlük görüntüleyici eklendi.
- **`SeoEngine` Modülerleştirmesi & CI/CD:** `Core\Seo\SitemapGenerator` ve `Core\Seo\JsonLdBuilder` sınıfları ayrıştırıldı ve `.github/workflows/ci.yml` iş akışı eklendi.

## 1.3.0 (2026-12-02)

Faz 3 — Tasarım, Tema ve Arama Modernizasyonu: merkezi i18n sözlüğü, Tema Özelleştirici, `page`/`404`/`maintenance` şablonları, Türkçe FTS5 arama, WordPress WXR göç iyileştirmeleri ve admin toplu işlem/diff UX.

### Tema, Çok Dillilik & Özelleştirici
- **Merkezi Sözlük (`Translator`):** `Core\Support\Translator` ve tema sözlükleri (`themes/default/lang/tr.php`, `en.php`) eklendi; tüm tema şablonlarına `$t()` yardımcısı otomatik aktarılıyor.
- **Tema Özelleştirici (`/themes`):** `ThemeManager::appearance()` ile tek önbellekli sorgudan logo URL, favicon URL, vurgu rengi (`--accent`), altbilgi telif metni ve altbilgi linkleri yönetimi eklendi.
- **Yeni Ön Yüz Şablonları & Çeviri Yönlendirme:** Statik sayfalar için `templates/page.php` (yorum/yazar kutusu olmadan), `SeoEngine::handleFallback()` için `templates/404.php`, `MaintenanceMode` için `templates/maintenance.php` eklendi; yazı/sayfa detayında dil seçici çeviri yazının doğrudan URL'sine yönlendiriliyor.

### Türkçe FTS5 / FULLTEXT Arama Motoru
- **Migration `0008_fts_search` & `SearchEngine`:** SQLite FTS5 (`posts_fts`) ve MySQL FULLTEXT (`ft_posts_search`) indeksleme; `İ/I/ı`, `Ç/ç`, `Ğ/ğ`, `Ö/ö`, `Ş/ş`, `Ü/ü` harf katlama, çok kelimeli eşleşme, başlık/özet ağırlıklı BM25 sıralama ve güvenli `<mark>` özet vurgulama (`search_snippet`) eklendi. Kilitli yazı gövdeleri asla indekslenmiyor veya snippet'e sızdırılmıyor.

### WordPress WXR Göç İyileştirmeleri (`WpWxrImporter`)
- Boş satırlı düz metinler için `wpautop` paragraf sarma, `[paywall]` ve `[1]` dipnotlarını koruyan güvenli shortcode filtresi, kategori `parent_id` hiyerarşisi ve 2 geçişli yorum `parent_id` + tarih (`comment_date_gmt`) koruması eklendi.

### Admin UX, Toplu İşlemler & Editör
- **Toplu İşlem & Onaylar:** Yazılar ve Sayfalar için `POST /posts/bulk` ve `POST /pages/bulk` (yayınla, taslak, çöp, geri al, kalıcı sil), merkezi `data-confirm` silme/temizleme onayları ve eski admin tablolarına `.table-cards` responsive düzeni eklendi.
- **Sekmeli `/seo`, Mobil Topbar, Split Önizleme & Revizyon Diff:** `/seo` sayfası 4 sekmeye ayrıldı; mobil üst çubukta tema ve profil avatarı erişilebilir hale getirildi; editöre `Bölünmüş` (yan yana canlı önizleme) modu ile `GET /posts/{id}/revisions/{revId}/diff` modal karşılaştırma ekranı eklendi.

## 1.2.0 (2026-12-02)

Faz 2 — Çekirdek Eksikler: kullanıcı ve rol yönetimi, genel ayarlar/modül yöneticisi, web şifre sıfırlama, birleşik e-posta taşıyıcısı, yorum/e-bülten tamamlayıcıları ve editör medya seçicisi.

### Kullanıcı Yönetimi & Profil
- **Kullanıcı & Rol CRUD (`/users/*`):** `UserRepository` ve `UserAdminController` ile Yönetici, Editör ve Yazar hesapları oluşturma, düzenleme, rol değiştirme, son yönetici koruması ve silinen yazarın yazılarını güvenle devretme eklendi.
- **Kişisel Profil & Oturum Güvenliği (`/profile/*`):** Tüm oturum açmış roller için yazar profili (biyografi, avatar, sosyal bağlantılar, URL kısa adı), şifre değiştirme, self-servis 2FA/kurtarma kodları yönetimi ve `/security` ile `/profile` üzerinden tüm cihazlarda oturum kapatma düğmesi eklendi.

### Genel Site Ayarları & Modül Yöneticisi
- **Genel Ayarlar (`/settings`):** `SettingsAdminController` üzerinden site adı, meta açıklama, site URL, sayfa başına yazı sayısı (`posts_per_page`), yorum açma/kapatma (`comments_enabled`), varsayılan OG görseli (`default_og_image`), ek `robots.txt` kuralları ve `/ads.txt` yönetimi eklendi.
- **Panel Modül Yöneticisi:** `ModuleRegistry` veritabanı geçersiz kılmalarını (`module_enabled_*`) destekleyecek şekilde genişletildi (`config.php` tanımları kilitli kalmaya devam eder).
- **Şema düzeltmesi:** `SeoEngine::extractSocialSameAs()` artık hem düz URL dizilerini hem `{label, url}` sosyal bağlantı nesnelerini destekliyor.

### Web Şifre Sıfırlama & Birleşik Posta Taşıyıcısı
- **Şifremi Unuttum Akışı:** Giriş ekranına bağlantı eklendi; `GET/POST /forgot-password` ve `GET/POST /reset-password` uçları `PasswordResetService` (`?uid=...&token=...`) ile bağlandı.
- **Birleşik `TransactionalMailer`:** Sistem yapılandırılmış SMTP/Resend/SES sürücüsü mevcutsa otomatik olarak `MailTransport` üzerinden gönderim yapar; PHP `mail()` yedeğinde `multipart/alternative` HTML+metin e-postalarını destekler.

### Yorumlar, E-Bülten & Editör
- **Yorumlar:** `CommentEngine::renderCommentForm()` TR/EN yerelleştirmesi ve `?reply_to=` yanıt başlığı kazandı; `single.php` 3 seviyeye kadar özyinelemeli iç içe yanıt ve yanıt bağlantısı render ediyor; admin moderasyonunda sayfalama ve `Bekleyen` durumu düğmesi eklendi.
- **E-Bülten:** `POST /newsletter/unsubscribe/{token}` ve `MailTransport` (SMTP, Resend, Amazon SES v2) üzerinde RFC 8058 `List-Unsubscribe-Post: List-Unsubscribe=One-Click` başlıkları eklendi; abone listesine arama ve sayfalama eklendi.
- **Editör Medya Seçici & Çoklu Sürükle-Bırak:** `<dialog id="media-picker-dialog">`, `#post-content` üzerinde sürükle-bırak/panodan görsel yapıştırma, >50 medya arşivinde seçili öne çıkan görselin korunması + önizleme ve `/media` sayfasında çoklu sürükle-bırak yükleme eklendi.

## 1.1.1 (2026-12-02)

Faz 1 — Acil Stabilizasyon: besleme, kimlik/güvenlik, önbellek, modül sınırları ve editör düzeltmeleri.

### Besleme ve SEO
- **RSS ve JSON Feed düzeltildi:** `FeedGenerator` artık `PostRepository::listForFeed()` üzerinden tam gövde, özet, görsel ve etiketleri (`TaxonomyRepository::forPosts()`) çekiyor; kilitli yazılarda paywall sınırını koruyor.
- `SeoEngine::renderHeadTags()` içindeki feed bağlantıları dil kapsamlı hale getirildi (`/{lang}/feed.xml` ve `/{lang}/feed.json`).

### Güvenlik ve Kimlik Doğrulama
- **2FA hız sınırı atlatma açığı kapatıldı:** `AuthController` artık 2FA beklerken giriş sayacını sıfırlamıyor ve `verifyTwoFactor()` sırasında hem IP hem hesap (`uid:<id>`) limitini birlikte denetliyor.
- **2FA kurtarma kodları kullanılabilir hale getirildi:** `AdminView::renderTwoFactorChallenge()` üzerindeki `maxlength="6"` / `pattern="[0-9]{6}"` kısıtları kaldırıldı; `php user.php disable-2fa <kullanıcı>` CLI komutu ve Windows `stty` koruması eklendi.
- **Step-up yeniden doğrulama arayüzü ve hız sınırı:** `POST /security/step-up` rotası ve Yedekleme, Veritabanı, API Token, Güncelleme ekranları için `partials/stepup-banner.php` eklendi; `Auth::confirmStepUp()` için `admin_stepup` hız sınırı ve eski `_auth_epoch` oturum koruması eklendi.
- **Bakım modu yönetici geçişi:** `MaintenanceMode::isAuthenticatedAdmin()` artık açık sayfalarda oturumu başlatarak `maintenance_allow_admins` ayarının çalışmasını sağlıyor.
- **Varsayılan CSP ve yorum yönlendirmesi:** Ön yüz `frame-src` yönergesine YouTube ve Vimeo gömüleri eklendi; `EngagementController::submitComment()` harici `Referer` yönlendirmelerini engelliyor.
- **Temiz kurulum varsayılanları:** `Installer` üretilen `config.php` içine kapalı `safety` bayraklarını açıkça yazıyor.

### Modül Sınırları, Önbellek, E-Bülten ve Editör
- **Dondurulmuş modül sızıntıları giderildi:** `/seo` sayfası dondurulmuş `og_image` ve `speculation` kartlarını gizliyor; `paywall` kapalıyken 404 dönen `/_hb/unlock` formu basılmıyor; `ads` ve `analytics` kapalıyken kenar reklamları ve beacon yüklenmiyor; `plugins` kapalıyken Panic Shield uyarılarında 404 formu gösterilmiyor; ölü admin şablonları release hariç listesine eklendi.
- **Önbellek aşırı temizleme düzeltildi:** `Cache::purgeForPost()` artık tüm `lang:{lang}` yerine `archive:{lang}` etiketini temizleyerek ilgisiz önbellekli yazıları koruyor.
- **E-Bülten ön yüz formu bağlandı:** `NewsletterManager::renderSubscribeForm()` ana sayfa ve yazı sayfalarına `partials/newsletter-box.php` ile eklendi.
- **Editör ve araçlar:** `editor.js` üzerinde `Ctrl+K` Komut Paleti çakışması giderildi, `blocks -> markdown` dönüşümü eklendi ve AI güncellemeleri `autosave`/`seo-panel` olaylarını tetikleyecek şekilde düzeltildi; `seo-panel.js` blok JSON formatını destekliyor; `seo-panel.js` ve `theme-mode.js` JS lint ve `asset-manifest.json` kapsamına alındı.
- **Windows test taşınabilirliği:** Özellik testlerinde symlink oluşturulamayan Windows ortamları için `paths.themes` geri dönüşü eklendi.

## 1.1.0 (2026-12-02)

Ön yüz yenilemesi, SEO ve WordPress göçü. Proje MIT lisansıyla açık kaynak oldu (`LICENSE`, pakette de var). Güncellemeden sonra `php migrate.php` çalıştırın (yeni migration: `0007_import_source_url`).

### Ön yüz
- **Renk modu:** site artık varsayılan olarak açık temayla açılıyor (eskiden cihaz koyu moddaysa site de koyu oluyordu). Admin → Temalar → Görünüm'den Açık / Koyu / Otomatik seçilebiliyor (`theme_color_mode`); kaydedince sayfa önbelleği temizleniyor. Koyu palet daha yumuşak (`#151412` → `#1d1c1a`).
- **Ana sayfa:** ilk sayfada büyük görselli manşet, altında iki yazılık ızgara, "Son yazılar" listesi ve yazı sayılarıyla "Konular". Kartlarda kategori etiketi ve okunur tarih ("30 Kasım 2026").
- **Görselsiz yazılar:** boş yer yerine yazıya özgü renkte, baş harfli tipografik kapak.
- **Yazı sonu:** önceki/sonraki yazı bağlantıları (`rel="prev/next"`) ve aynı kategori/etiketlerden 3 ilgili yazı (yetmezse en yenilerle tamamlanır).
- **Açık/koyu düğmesi:** başlıkta; seçim tarayıcıda hatırlanıyor (`theme-mode.js`, temanın tek scripti). JavaScript kapalıysa düğme görünmüyor, admin varsayılanı geçerli.
- **Yazı sayfası:** geniş ekranda metin sütunu + sağda yapışkan yan sütun (İçindekiler, paylaş bağlantıları, varsa kenar reklamı); başlık ve kapak görseli iki sütunu kapsıyor. Telefonda tek sütun, paylaş bağlantıları yazı sonunda. Not: kenar reklamı artık dar ekranda gösterilmiyor.
- **Eski sayfa önbelleği düzeltildi:** önbellekteki sayfalar tema dosyalarının parmak iziyle saklanıyor; tema değişince eskiler kendiliğinden yenileniyor (yazı detayının koyu, TR'nin farklı görünmesinin nedeni buydu). HTML artık tarayıcıda 30 dk saklanmıyor, her seferinde doğrulanıyor (`max-age=0, s-maxage=…`).
- EN ana sayfada site açıklaması Türkçe varsayılan yerine İngilizce.
- `tools/ui/capture.php` siteyi otomatik moda alıyor, böylece koyu ekran görüntüleri gerçekten koyu paleti gösteriyor. `tests/ui/theme_test.php` yeni düzeni ve iki koyu paletin eşitliğini denetliyor (40 kontrol).

### SEO
- **Arşiv sayfaları:** ana sayfa, kategori, etiket, yazar, seri ve arama artık tek yerden (`SeoEngine::renderArchiveHeadTags`) başlık alıyor: Open Graph/Twitter etiketleri (ilk yazının görseliyle), `og:locale`, hreflang (dil ana sayfaları arası) ve JSON-LD (WebSite + arama kutusu, CollectionPage/ProfilePage + yazı listesi, BreadcrumbList). Arama sayfası noindex, yapısal verisiz.
- **Eksik açıklamalar:** açıklaması olmayan kategori/etiket/seri/yazar için otomatik meta açıklama; özeti olmayan yazılarda ilk paragraftan ~155 karakter (kelime sınırında).
- **Yazılar:** `og:locale`, `article:published_time`, `article:modified_time`, `article:section`, `article:tag`.
- **Editörde SEO paneli:** Google sonuç önizlemesi, SEO başlığı/açıklaması için karakter sayacı ve canlı kontrol listesi (başlık ve açıklama uzunluğu, kelime sayısı, ara başlıklar, alt metni eksik görseller, iç bağlantı, öne çıkan görsel, kalıcı bağlantı, noindex uyarısı). `public/assets/seo-panel.js`.

### WordPress göçü
- **Türkçe adresler düzeltildi:** WordPress yüzde-kodlu slug'ları (`t%c3%bcrk%c3%a7e`) çözülmeden aktarılıyordu; yazı ve kategori adresleri `t-c3-bcrk-c3-a7e` gibi bozuk çıkıyordu. Ayrıca eski adres yönlendirmeleri kodlu, gelen istekler çözülmüş karşılaştırıldığı için Türkçe adresli eski bağlantıların hiçbiri yönlenmiyordu. Yönlendirme yolları artık çözülmüş saklanıyor; eski kodlu kurallar da eşleşmeye devam ediyor.
- **Ek yönlendirmeler:** kategori (iç içe `/category/ust/alt` dahil) ve etiket arşivleri, `/comments/feed`, eski görsel adresleri (`/wp-content/uploads/...` → yeni dosya) ve `/?p=123`, `/?page_id=123` kısa bağlantıları (yalnızca yayındaki yazılar).
- **İç bağlantılar:** aktarılan yazılar arasındaki bağlantılar (eski alan adı, `www.` ya da göreli) son adımda yeni adreslere yazılıyor; okur ve Google yönlendirme zincirinden geçmiyor.
- **Göç raporu** (Yönetim → İçe aktarma → Göç raporu): her yazının eski adresi, yeni adresi ve durumu (301 hazır / adres aynı / yönlendirme yok / yayında değil / silinmiş), sorunlular önce; CSV indirilebilir. Eski adresler `import_items.source_url`'de (migration `0007`).
- `tests/import/wordpress_migration_test.php` (23 kontrol).

## 1.0.1 (2026-12-01)
- `php user.php list` ve `php user.php reset-password <kullanıcı>` eklendi: yönetim paneline giremeyenler için parola sıfırlama. Parola gizli girişle iki kez sorulur, en az 10 karakter olmalıdır; kullanıcının bütün oturumları kapatılır ve işlem denetim günlüğüne yazılır. Araç pakete dahil.

## 1.0.0 — Aşama 7: Canlıya çıkış hazırlığı (2026-12-01)
- **Önbellek sürümleme:**
  - Tema ve admin CSS/JS adresleri artık içerik özetli (`?v=…`). Eskiden bu dosyalar bir yıllık "immutable" önbellekle ama sabit adresle sunuluyordu; güncellemeden sonra eski ziyaretçiler eski görünümü görmeye devam ederdi.
  - Güncelleme komutu (`php migrate.php` / admin "Yedek al ve güncelle") her çalıştığında sayfa önbelleğini de temizliyor.
- **`php doctor.php`:** canlıya çıkış ve güncelleme sonrası sağlık raporu. Kontrol ettikleri:
  - sunucu gereksinimleri, hata ayıklama ve ortam ayarı, uygulama anahtarı, HTTPS, tahmin edilebilir yönetim adresi
  - web kökü ayrımı, yazma izinleri, yüklemelerde betik engeli
  - veritabanı bağlantısı, bütünlüğü ve şeması
  - son yedeğin yaşı, gerçek cron
- **Release provası (`tests/release/rehearsal_test.php`, 18 kontrol):** gerçek ZIP'ten kurulum ve sunma, `backup.php` ile yedek, bir sürüm geride kalmış kurulumu yeni ZIP + `migrate.php` ile güncelleme, ikinci bir siteye `backup.php restore` ve `doctor.php`. Hepsi pakette gelen araçlarla yapılıyor.
- **Dokümanlar:**
  - `deploy/CANLIYA-CIKIS.md`: kurulum, ilk kontroller, cron, içerik taşıma, güncelleme, yedek ve geri dönüş için Türkçe adım adım rehber.
  - cPanel rehberindeki taşınacak dosyalar listesine yeni CLI araçları eklendi.
- **Sürüm:** 1.0.0.

## Aşama 6 (2. bölüm): Admin şablonları ve kontrol paneli (2026-12-01)
- **Admin şablon altyapısı:**
  - `AdminView::template()` / `page()` eklendi; şablonlar `core/Admin/views/*.php` altında ve `$e` (kaçış) ile `$view` (alt şablon) alıyor.
  - Admin iskeleti (`layout.php`), yazı listesi (`posts/index.php`), editör (`posts/form.php`) ve kontrol paneli (`dashboard.php`) şablona taşındı.
- **Kontrol paneli yazar odaklı oldu:**
  - Hızlı işlemler, tıklanabilir sayaçlar, "Taslaklarım" ve son güncellenenler var; durumlar Türkçe ("Yayında").
  - Güvenlik ve sistem kartları yalnızca yöneticiye görünüyor.
  - Teknik jargon rozetleri (LSCache, Speculation, oturum çerezi ayrıntısı) kaldırıldı.
- **Liste tabloları:**
  - Telefonda etiketli kartlara dönüşüyor (`table-cards`).
  - Tarihler `01.12.2026 18:58` biçiminde gösteriliyor (`partials/date`).
- **Editör:** etiketler sadeleşti ("İçerik", "Önizleme").
- **Bütün admin ekranları şablonda:**
  - 24 controller'daki 35 HTML bloğu `core/Admin/views/` altında 43 şablona taşındı; controller'larda satır içi HTML kalmadı.
  - Görünüm değişmedi; yalnızca yapı değişti.
  - Bu sırada AI ayar sayfası, şablona taşınan bir sınıf referansı yüzünden 500 veriyordu. Yakalandı ve düzeltildi.
- **Testler:** modül testi artık dondurulmuş modüllerin admin sayfalarının da (açıldıklarında) 200 döndüğünü doğruluyor.

## Aşama 6 (1. bölüm): Editoryal tema ve mobil (2026-12-01)
- **Ön yüz teması "sade editoryal" olarak yeniden yazıldı:**
  - Sıcak kâğıt tonlu zemin, tek vurgu rengi (terracotta) ve yaklaşık 68 karakterlik okuma sütunu.
  - Başlık ve yazı gövdesinde sistem serif fontları; harici font yok.
  - Ana sayfa, kategori, arama ve yazar sayfaları kart ızgarası yerine liste görünümünde.
  - `:::` blokları, kod blokları, SSS, yorumlar ve sayfalama yeniden stillendi.
  - Yazı sonunda yazar kutusu var; breadcrumb'da yazı başlığı yerine kategori gösteriliyor.
- **Mobil:**
  - Üst menü JavaScript gerektirmeyen "Menü" düğmesiyle açılıp kapanıyor.
  - Dokunma hedefleri en az 44 px.
  - "İçeriğe geç" bağlantısı ve görünür odak çizgisi eklendi.
- **Admin mobil:**
  - Üst çubuk 360 px'te tek satıra sığıyor.
  - Uzun kod/yol metinleri ve form denetimleri artık sayfayı genişletmiyor.
  - Daha önce 360 px'te 8 admin sayfasının hepsi taşıyordu, artık hiçbiri taşmıyor.
- **Hata düzeltmesi (Aşama 4 regresyonu):** otomatik kayıt durum satırı editör grid'ine eklendiği için ana editör sütunu boş kalıyordu.
- **Araçlar:**
  - `tools/ui/capture.php` + `tools/ui/screenshots.mjs`: Chrome DevTools protokolüyle gerçek 360 px mobil emülasyonu yapıyor; açık/koyu ekran görüntüsü alıyor, taşma ve küçük dokunma hedeflerini raporluyor.
  - Eski baseline'daki "375 px" görüntüleri aslında 500 px genişlikte çekiliyordu.
- **Testler:** `tests/ui/theme_test.php` (24 kontrol). İki temada tüm metin/zemin çiftleri WCAG AA kontrastında (en düşük 5,28:1); atlama bağlantısı, mobil menü, tek H1 ve yazar kutusu kontrol ediliyor.

## Aşama 5: SEO ve performans (2026-12-01)
- **Tek indekslenebilirlik politikası (`core/Seo/IndexabilityPolicy.php`):**
  - Sayfa head'indeki canonical/robots ile sitemap artık aynı kurallardan üretiliyor.
  - Taslaklar ve noindex işaretli yazılar sitemap'e girmiyor.
  - Başka bir adrese canonical veren yazılar taranabilir kalıyor ama sitemap'e girmiyor.
- **Yazı bazında noindex:** editörde "Arama motorlarından gizle" seçeneği eklendi (`posts.robots_noindex`, migration 0006). İşaretli yazı noindex alıyor ve sitemap'e girmiyor.
- **Sayfalı arşivler** (ana sayfa, kategori/etiket, yazar):
  - 2. ve sonraki sayfalar artık kendi `?page=N` adreslerini canonical gösteriyor. Eskiden hepsi 1. sayfayı gösteriyordu ve derindeki yazılar keşfedilemiyordu.
  - Başlıklara "– Sayfa N" ekleniyor; son sayfadan sonrası 404 dönüyor.
- **Kategori/etiket arşivleri:** açıklama meta etiketi ve canonical eklendi; boş arşivler noindex alıyor. Taksonomi sitemap'i yalnızca yazısı olan arşivleri `lastmod` ile listeliyor.
- **Ana sayfa kartları:** artık özet ve kapak görseliyle görünüyor. Eskiden admin listesi sorgusu kullanılıyordu ve bu alanlar hiç seçilmiyordu.
- **Sorgu sayısı:** kart görselleri tek sorguda yükleniyor (`MediaEngine::findByIds`).
  - Ana sayfa 9, kategori arşivi 10 sorguyla çalışıyor; bu sayı yazı sayısına bağlı değil.
  - Testte 3 ve 12 yazıyla ölçüldü.
- **Reklamlar:** varsayılan teslim modu "responsive" (CSS) oldu. Cihaza özel reklam alanları artık sayfaların önbelleğe alınmasını engellemiyor; "server" modu hâlâ seçilebiliyor ve admin ekranında bedeli açıklanıyor.
- **Hata düzeltmesi:** `slug` gönderilmeyen kısmi güncellemeler, yayındaki yazının adresini başlıktan yeniden üretip değiştiriyordu. Artık mevcut slug korunuyor.
- **Testler:** `tests/seo/indexability_test.php` (19 kontrol).

## Aşama 4: Yayıncılık çekirdeği (2026-12-01)
- **Revizyonlar:**
  - Artık tam anlık görüntü tutuluyor: başlık, özet, içerik, format, SEO başlık/açıklama ve kapak görseli.
  - Eskiden en fazla 5 revizyon tutuluyordu; artık son 50 saklanıyor (`content.revisions_keep` ile değiştirilebilir).
  - Geri yükleme bütün alanları geri getiriyor; geri yüklemeden önceki hal de revizyon olarak kalıyor, yani geri yükleme de geri alınabiliyor.
- **Çakışma koruması:**
  - `posts.lock_version` ile iyimser kilit eklendi; iki sekmede düzenlenen bir yazıda eski sürümden yapılan kayıt artık sessizce üzerine yazmıyor.
  - Böyle bir kayıtta 409 dönüyor ve editördeki metin ekranda korunuyor.
  - Bilinçli olarak tekrar kaydetmek mümkün; o durumda diğer kişinin sürümü revizyon geçmişine giriyor.
- **Otomatik kayıt:**
  - Değişiklikler anında tarayıcıya, 20 saniyede bir sunucuya taslak olarak kaydediliyor (`autosaves` tablosu). Yayındaki yazı bu taslakla değişmiyor.
  - Sayfadan kaydetmeden çıkarken uyarı veriliyor; kaydedilmemiş bir taslak varsa "Geri yükle / Yok say" seçeneği sunuluyor (`public/assets/autosave.js`).
- **Markdown özel blokları:**
  - Yeni bloklar: `:::tip`, `:::warning`, `:::info`, `:::important`, `:::summary`, `:::faq` (### soru), `:::steps` (### adım), `:::pros` ve `:::cons`.
  - Bloklar iç içe kullanılabiliyor; bilinmeyen bir tür düz metin olarak kalıyor.
  - Editör araç çubuğuna bu bloklar için düğmeler eklendi; temada stilleri var.
- **Site içi arama:**
  - `/{dil}/ara?q=` (ayrıca `/search`) adresinden çalışıyor; başlıkta arama kutusu var.
  - Kilitli içeriklerin gövdesinde arama yapılmıyor; `%` ve `_` gibi joker karakterler düz metin olarak aranıyor.
  - Arama sayfaları noindex ve önbelleğe alınmıyor.
- **Yazar sayfası:**
  - `/{dil}/author/{slug}` adresinde biyografi, avatar, sosyal bağlantılar ve yazılar gösteriliyor; ProfilePage JSON-LD üretiliyor.
  - Adres giriş kullanıcı adını değil ayrı bir `author_slug`'ı kullanıyor (migration 0005).
  - Yazı sayfasındaki yazar adı bu sayfaya bağlanıyor.
- **Menü yönetimi:** admin → Menü. Dile özel ya da tüm dillere ortak bağlantılar eklenebiliyor; güvensiz bağlantılar (ör. `javascript:`) reddediliyor. Menü boşsa ilk 6 kategori gösteriliyor.
- **Hata düzeltmesi:** kategori ve etiket arşivleri sayfalanıyordu ama sayfa bağlantıları hiç gösterilmiyordu; artık ortak bir sayfalama parçası var.
- **Testler:**
  - `tests/content/publishing_test.php` (32 kontrol).
  - Zamanlanmış yayının cron ile doğru yayınlandığı bu testte doğrulandı.
- **Taşınan iş:** admin HTML'ini şablonlara ayırma işi Aşama 6'ya alındı.

## Aşama 3: İş kuyruğu (2026-12-01)
- **`core/Jobs/JobQueue.php`:** veritabanı tabanlı kalıcı kuyruk (`jobs` tablosu, migration 0003).
  - Kiralama (lease): ölen bir işçinin işi süre dolunca başka bir işçi tarafından alınır.
  - Üstel geri çekilmeyle yeniden deneme; `max_attempts` aşılınca iş "kalıcı hata" (dead) olur.
  - Idempotency anahtarı ve parça parça devam eden işler (`JobQueue::again()`).
  - İşleyicisi kayıtlı olmayan işler, deneme hakkı harcanmadan bekletilir.
- **Cron:** `process_jobs` görevi CLI cron'da 45 sn, trafikle tetiklenen pseudo-cron'da en fazla ~0,9 sn çalışır; biten işleri 7 gün sonra siler.
- **WordPress içe aktarma artık kuyrukta:**
  - XML dosyası `storage/imports/` altına alınır, iş parça parça (25 öğe ya da zaman bütçesi) ilerler.
  - Admin sayfası açıkken ilerleme çubuğuyla otomatik ilerler; sayfa kapanırsa cron devam ettirir.
  - `import_items` eşlemesi sayesinde aynı site tekrar içe aktarılsa ya da bir adım yeniden çalışsa bile mükerrer yazı oluşmaz.
- **Admin → Cron:** kuyruk durumu, son işler ve kalıcı hatalı işler için "Tekrar dene" düğmesi.
- **Testler:** `tests/jobs/job_queue_test.php` (25 kontrol).
- **Değişmeyenler:**
  - E-bülten zaten kendi `mail_queue` tablosuyla zamanlanmış, saatlik limitli ve yeniden denemeli çalışıyor; olduğu gibi bırakıldı.
  - Görsel varyantları yüklemede senkron üretilmeye devam ediyor (tek görselde kısa sürüyor; içe aktarmadaki toplu yük parçalama ile çözüldü).

## Aşama 2: Veri temeli (2026-12-01)
- **Migration defteri:**
  - `core/Database/Migrator.php` ve `schema_migrations` tablosu eklendi; her migration için checksum ve durum tutuluyor.
  - Migration dosyaları sürücüye göre SQL ya da PHP olabilir.
  - Değiştirilmiş ya da yarım kalmış bir migration görülürse işlem durur.
  - Eski kurulumlar otomatik devralınır.
  - `schema.sql`'in yerini `0001_baseline.{mysql,sqlite}.sql` aldı.
- **Güncelleme akışı:**
  - `php migrate.php` ya da admin → Veritabanı → "Yedek al ve güncelle": bakım modu → veritabanı yedeği → migration.
  - Bekleyen güncelleme varsa dashboard'da uyarı çıkar.
- **Geri yükleme:**
  - `core/Backup/BackupRestorer.php` eklendi: arşiv doğrulama, deneme yüklemesi, güvenlik yedeği aldıktan sonra geri yükleme.
  - Admin'de Doğrula / Geri yükle / başka sunucudan yedek yükle; CLI karşılığı `php backup.php`.
- **Yedek içeriği:**
  - SQLite için birebir veritabanı kopyası, index ve trigger'lar, şema sürümü ve anahtar parmak izi artık yedekte.
  - Farklı `app_key` ile alınmış bir yedekte uyarı verilir (2FA sırları çözülemez).
- **Hata düzeltmesi:** SQL bölücü SQLite'ta ters bölüyü kaçış sayıyordu; ters bölü içeren yazılar geri yüklemede bozulurdu.
- **Testler:** `tests/database/migrator_test.php` (19 kontrol; MariaDB'de `HB_TEST_MYSQL_*` ortam değişkenleriyle isteğe bağlı) ve `tests/backup/restore_test.php` (25 kontrol).
- **Bilerek ertelenen:** settings içindeki JSON listeleri (API token, webhook, updater geçmişi) yalnızca dondurulmuş modüllerde; o modüller açılırsa tabloya taşınacak.

## Aşama 1: Modül kapsamı (2026-12-01)
- `core/Modules/ModuleRegistry.php`: hangi özelliğin açık olduğunu belirleyen tek kaynak. `config.php` içinde `'modules' => ['ai' => true]` gibi değerlerle değiştirilebilir.
  - Açık (opsiyonel): reklam, affiliate, e-bülten, WordPress içe aktarma, analitik.
  - Dondurulmuş (varsayılan kapalı): AI asistanı, REST API, webhook'lar, otomatik güncelleyici, eklenti sistemi, içerik kilidi (paywall), S3/R2 offload, dinamik OG görseli, Speculation Rules, içerik tazeliği radarı.
- Kapalı bir modülün rotaları, hook'ları, cron işi, admin menü ve komut paleti girdileri, dashboard rozetleri ve editör kartları yüklenmez.
- AI, API, webhook ve updater kodu ile örnek eklenti artık release ZIP'ine girmiyor (188 → 169 dosya). Bu modüller release kurulumunda açılsa bile çalışmaz.
- İçerik kilidi kapalıyken mevcut kilitli yazılar kilitli kalır; editör yalnızca bilgi notu gösterir ve kaydetmek kilidi silmez.
- S3 kapalıyken yeni yüklemeler yerelde kalır; daha önce aktarılmış dosyalar erişilebilir kalır.
- Testler:
  - Yeni `tests/modules/module_registry_test.php`: varsayılan kurulumda bütün admin sayfaları 200 döner, dondurulmuş sayfalar 404 döner.
  - Eski güvenlik testleri dondurulmuş modülleri `tests/fixtures/` yardımcılarıyla açarak kapsamaya devam eder.
  - `php tools/test_runner.php --only=features` eklendi.

## Aşama 0: Zemin (2026-12-01)
- Eski planlama süreci (ST95 dokümanları, tracker, kanıt dosyaları, kökteki 00–07 MD'ler, `02_DATABASE_SCHEMA.sql`, `PROGRESS_TRACKER.json`) repodan kaldırıldı. Yerine tek bir devir raporu yazıldı (1.1.0 sonrası kaldırıldı).
- `public/uploads/.htaccess` (yüklemelerde PHP çalıştırmayı engelleyen kural) `.gitignore` yüzünden repoda yoktu, eklendi.
- Testler Mac'te yeşil:
  - Ekran görüntüsü testi Chrome'u macOS, Linux ve Windows'ta bulur ya da `HB_CHROME_PATH`'i kullanır.
  - Cron zaman bütçesi testi deterministik hale getirildi.
  - Silinen dokümanlara bağlı kontroller kaldırıldı.
- Test çıktıları `storage/test-output/` altına taşındı (gitignore'lu).
- Installer'daki eski kök şema dosyası yedeği ve `tools/generate_legacy_inventory.php` kaldırıldı.
- Kullanıcıya görünen `[PAUSED/R02.01]` cron mesajları `[DURAKLATILDI]` oldu.
- `CLAUDE.md` eklendi.
