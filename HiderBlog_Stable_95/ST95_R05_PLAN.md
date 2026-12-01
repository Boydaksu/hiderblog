# R05 — SEO, GEO ve güvenilir yayıncılık

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R05.01 — Merkezi URL ve indexability

**Ön koşul:** R04.05.

**İzlenen gereksinimler:** SEO-01, SEO-03, SEO-04, SEO-06.

**Uygulama:** UrlPolicy + IndexabilityPolicy: canonical, normalized page, valid range/404, custom canonical, robots directives, sitemap eligible, BCP47, optional default language prefix-free, reserved route. Mevcut URL yapısı değiştirilmez; kullanıcı kontrollü mapping/301 ile geçiş. Robots.txt erişim kontrolü değil.

**Kabul / test:** Crawl fixture 200/301/404/410/503; page=1 normalize/page2 self-canonical; noindex/canonical/sitemap consistency, hreflang reciprocal, staging noindex; migration redirect chain yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R05.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-01 — [P1/K] Ana sayfanın pagination canonical'ı hatalı

`FrontController::renderHome()` (291+) sayfa query parametresini okuyor ama canonical her zaman `/{lang}`. Sayfa 2+ kendisine canonical vermeli; page=1 normalize edilmeli; aralık dışı 404. Google'ın pagination kılavuzu ayrı sayfaya ayrı canonical önerir [S2]. Ana sayfa `/` ve `/tr` için tek URL standardı (301 veya bilinçli canonical) seçilmeli.

#### SEO-03 — [P1/K] Canonical ve sitemap aynı kaynak değildir

`SeoEngine::renderHeadTags()` custom canonical kullanıyor; `generatePostsSitemap()` select alanlarında canonical_url yok, tüm published postların kendi route URL'lerini ekliyor. **Çözüm:** ortak `IndexabilityPolicy`; 200, indexable, canonical URL'ler sitemap'e; redirects/noindex/duplicate hariç. Yayın durumu/çeviri değişince invalidation.

#### SEO-04 — [P1/Ö] Sayfa bazlı robots/indexability kontrolü eksik

`SeoEngine::renderHeadTags`, `PostRepository::validateAndPrepare`, schema içinde genel per-post robots directive alanı görünmüyor. **Çözüm:** noindex/follow, max-snippet, noarchive gibi gerçekten desteklenen direktiflerin anlaşılır yönetimi; staging'de site-wide noindex; robots.txt'nin güvenlik sınırı olmadığı açıklaması. robots policy, canonical, sitemap, feed ve Markdown erişim ayrı kavramlar.

#### SEO-06 — [P1/K/Ö] URL mimarisi dil zorunluluğu ve taşıma maliyeti

`FrontRoutes.php` yazı için `/{lang}/{slug}` zorunlu; tek dil blogda `/tr/` şart değil. 2 harf dil regex'i `pt-BR` gibi locale varyantlarını kapsamaz. **Çözüm:** single-language varsayılan prefix'siz seçenek, çoklu dil prefix politikası, BCP 47 locale, route slug rezervasyonu; mevcut URL'ler otomatik değiştirilmesin, migration + 301 + canonical map ile güvenli geçiş. WordPress permalink'lerini gerektiğinde aynen koru.

## R05.02 — Kategori, etiket ve yazar SEO

**Ön koşul:** R05.01.

**İzlenen gereksinimler:** SEO-02, SEO-07.

**Uygulama:** Taxonomy landing metadata/description/breadcrumb/OG/canonical/noindex/hreflang; boş tag dışarı; public author profile bio/credentials, reviewer, citation/reference, last verified, correction history, editorial policy/about/contact. Kişisel alanlar public consent/allowlist.

**Kabul / test:** Boş/düşük değerli taxonomy, paginated archive, public author profile, private email yok; kaynak ve reviewer görünür içerikte, JSON-LD eşleşir.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R05.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-02 — [P1/K] Kategori/etiket SEO'su yazı SEO'sunun gerisinde

`FrontController::renderTaxonomyArchive()` (340+) headTags yalnız title. Açıklama, canonical, OG, breadcrumbs, robots, hreflang ve pagination politikası eksik. `SeoEngine::generateTaxonomiesSitemap()` tüm taxonomileri, boş olanları da ekliyor. **Çözüm:** yönetilebilir kategori açılış sayfaları, tag index/noindex kuralı, içerik sayısı/kalitesi politikası, canonical ve sitemap senkronizasyonu.

#### SEO-07 — [P1/K/Ö] Gerçek yazar sayfası ve editoryal güven katmanı yok

JSON-LD Person ve DB'de bio/avatar var; `FrontRoutes` yazar profili/arsiv rotası içermiyor. E-E-A-T bir schema anahtarı değil. **Çözüm:** herkese açık yazar profili, uzmanlık/kurumsal bağlantı, yazar sayfası, editör/inceleyen, kaynakça, düzeltme geçmişi, son güncelleme/son doğrulama tarihi, Hakkımızda/iletişim/editoryal politika. Özellikle mevzuat, vergi ve finans blogu için kaynak tarihi ve konu uzmanı alanı yararlı.

## R05.03 — Yapılandırılmış veri ve gerçek GEO

**Ön koşul:** R05.02.

**İzlenen gereksinimler:** SEO-08, SEO-09.

**Uygulama:** Article/Breadcrumb/Organization/Person gerçek görünür veri; FAQ/HowTo yalnız gerçek explicit içerik, sahte schema veya auto publish yok. llms.txt/Markdown isteğe bağlı, erişim policy, içerik canonical/robots tutarlı; semantic HTML ve reference-first.

**Kabul / test:** Schema fixture/validator; görünmeyen FAQ yok, paywall/preview/Markdown/feed negative tests; özel AI dosyası için ranking garantisi yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R05.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-08 — [P1/K/R] FAQ/HowTo otomasyonu anlamı taklit edebilir

`SeoEngine::extractFaqEntities()` schema_data ve block verisinden; `extractHowToSteps()` explicit steps yoksa H2/H3'ten türetiyor. Başlıklar gerçek adım olmayabilir; schema_data kullanıcıya görünen içerikten farklı olabilir. Google Mayıs 2026 FAQ rich result kaldırılışını dokümante ediyor [S3]. **Çözüm:** şema yalnız gerçek, görünür, uygun içerik için; Article/BlogPosting, BreadcrumbList, WebSite ve Organization temel; FAQ/HowTo semantik kullanım isteğe bağlı. Rich-result garantisi yok. JSON-LD doğrulama ve örnek sayfa testi.

#### SEO-09 — [P2/K/Ö] llms.txt ve Markdown faydalı özellik, sıralama motoru değil

`SeoRoutes`, `SeoEngine` iki Markdown rota ve llms.txt sunuyor; HTML formatından Markdown üretimi `strip_tags()` ile yapılıyor (`ContentRenderer::toMarkdown`). Bu tablo/link/başlık yapısını kaybedebilir. Google resmi rehberinde özel llms.txt/Markdown dosyalarının Google Search AI özellikleri için gerekmediğini ve Google Search'ün bunları özel sinyal olarak kullanmadığını açıklar [S1]. **Çözüm:** opsiyonel temiz export, gerçek AST dönüşümü, HTTP Link canonical/X-Robots-Tag politikası, Vary: Accept tutarlılığı, paywall ile ortak policy; GEO odağı güvenilir kaynak/alıntı, teknik erişilebilirlik, özgün içerik ve güncellik olmalı.

## R05.04 — IndexNow ve yönlendirme kalitesi

**Ön koşul:** R05.03.

**İzlenen gereksinimler:** SEO-10, SEO-12.

**Uygulama:** IndexNow durable jobs/outbox, dedupe/retry/backoff/log, published canonical değişikliği/410; redirect manager loop/chain/collision prevention, 404 report, import map, 301/302/410 policy.

**Kabul / test:** Provider mock success/429/timeout, duplicate, redirect loop/collision, 404/410/503, URL encode/trailing slash; no external open redirect.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R05.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-10 — [P1/R] IndexNow teslimatı dayanıklı değil

`SeoEngine::registerHooks()` yayın olayından terminate callback ile ping; hata sonrası kalıcı retry/outbox ve provider başına delivery durumuna dair ayrı tablo yok. IndexNow tüm arama motorlarında indekslenme garantisi değildir. **Çözüm:** durable dedup URL jobs, publish/update/delete/redirect, retry ve panelde durum, Search Console/Bing entegrasyonu opsiyonel; sitemap fallback.

#### SEO-12 — [P1/Ö] Yönlendirme yönetimi ve URL kalite kontrolü

301/410/404 mekanizması var; importer ve slug change hook iyi. **Geliştir:** eski slug/dil/type geçişi ve redirect chain/loop kontrolü, bulk import/export, URL hedefi geçerliliği, 404 bot filtreleme/retention, rel canonical target doğrulama, external redirect politikası. **Kabul:** A→B→C tek hop, silme 410, bilinmeyen URL gerçek 404; yönlendirme ve sitemap entegrasyonu.

## R05.05 — SEO Studio: denetim ve editör entegrasyonu

**Ön koşul:** R05.04.

**İzlenen gereksinimler:** SEO-13.

**Uygulama:** Teknik crawl/check engine ve actionable findings: indexability, internal links, heading, alt, metadata, sitemap/hreflang/canonical, schema, broken links, duplicate hints; Search Console isteğe bağlı read-only OAuth/consent. Editör snippet preview, SEO side panel; skor açıklanabilir ve garanti değil.

**Kabul / test:** Fixture gerçek hata ve false-positive test, öneri linkleri, data missing açık, crawl budget ve SafeHttpClient; Search Console bağlı değilse sahte metrik yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R05.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-13 — [P1/Ö] SEO denetimi yalnız metadata üretmekten ibaret olmamalı

Eksik title/description, yinelenen title/canonical, orphan page, broken internal link, H1/heading, alt, robots, sitemap mismatch, redirect chain, hreflang reciprocity, page status ve title length raporları. Yeşil puan uğruna keyword stuffing yaptırma; tanısal öneri sun. GSC verisi varsa gerçek CTR/pozisyon/impression ile Content Decay geliştirilir; yoksa yerel analytics'in sınırlı olduğu belirtilir.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R05.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R05.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
