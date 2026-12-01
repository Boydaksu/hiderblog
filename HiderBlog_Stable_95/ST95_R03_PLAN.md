# R03 — Dayanıklı iş motoru, cache, medya ve ölçek

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R03.01 — Kalıcı jobs/outbox ve cron orkestrasyonu

**Ön koşul:** R02.05.

**İzlenen gereksinimler:** DATA-05.

**Uygulama:** Transactional outbox + jobs: lease, attempts, backoff/jitter, idempotency, timeout, dead-letter, replay, bounded batch ve checkpoint. Event commit sonrası queue, terminate network yok. CLI cron ve fırsat bazlı PHP tick aynı lease kurallarında.

**Kabul / test:** Worker kill, duplicate, lease expiry, timeout, retry, fail/replay, transaction rollback; iki worker; at-least-once teslimat ve idempotent effect.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-05 — [P1/K/R] Durable queue ve event outbox eksik

`WebhookDispatcher::enqueue()` request-local array; `flushQueue()` terminate sırasında senkron network. Süreç ölürse event kaybolur. `NewsletterManager::processQueueBatch()` retry yapıyor fakat genel lease/idempotent outbox sözleşmesi yok; cron flock aynı filesystem'de yararlı, tüm iş akışlarını garanti etmez. **Çözüm:** DB tabanlı jobs + transactional outbox, lease/attempt/backoff/dead-letter, idempotency, timeout, worker batch ve replay. Exactly-once delivery vaat etme.

## R03.02 — Modül registry ve lazy boot

**Ön koşul:** R03.01.

**İzlenen gereksinimler:** PERF-04.

**Uygulama:** App içindeki eager instantiate/register yerine manifest/providers, feature flag, request-specific lazy resolve, route/setting snapshot, disabled no-op. Core service kontratları; plugin dependency graph; opsiyonel modüller veri silmeden kapatılır.

**Kabul / test:** Her kapalı modül için route/job/network/DB query yok; enabled davranış regresyonu; boot cold/warm query/time/memory önce-sonra.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-04 — [P1/K/R] Bütün modüller boot aşamasında bağlanıyor

`App::boot()` 585+ affiliate, SEO, Ads, ContentLocker, OG, Speculation, Webhook, Cron, Maintenance, Cache, Security, PluginManager vb. instantiate/register ediyor. DI singleton factory yaklaşımı iyi ama lazy avantajı boot sırasında azalıyor; DB settings sorguları ve route registry cache miss için maliyet. **Çözüm:** enabled module registry, route manifest, request-specific lazy service resolution, snapshot settings, no-op adapter. Blog sayfası e-bülten/AI/affiliate kapalıysa bunları boot etmemeli. Ölçmeden rewrite yapma.

## R03.03 — Cache invalidation, native cache ve bakım

**Ön koşul:** R03.02.

**İzlenen gereksinimler:** PERF-02.

**Uygulama:** Versioned namespace, dependency tags/index, atomik payload/meta, single-flight, ETag/Vary, outbox purge, taxonomy/translation/menu/theme/status/media değişikliği. LSCache/CDN purge adapter ve failure retry; native mirror yalnız opt-in ve testli parity.

**Kabul / test:** Concurrency, cache stampede, update/delete/lock/maintenance, CLI purge, failure stale TTL; R01 güvenlik testlerini tekrar çalıştır. Native profil geçmezse kapalı.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-02 — [P1/K/R] Cache katmanında politika ve invalidation tutarsızlığı

`Cache::purgeForPost()` path/home/lang/tag; taxonomy hook lang taglarını her zaman purge etmiyor; tag purge dosya metadata taraması yapıyor. LiteSpeed purge header CLI cron üzerinden gerçek web sunucusuna gitmeyebilir. `Cache::storePage()` ayrı html/meta/mirror atomic write yapıyor ama üç dosya birlikte atomik değil. **Çözüm:** versioned cache namespace, dependency tags/index, invalidation outbox, lock/single-flight; proxy/LSCache purge adapter; cache hit/miss ETag/Vary/headers sözleşmesi.

## R03.04 — Medya güvenliği, kuyruğa taşıma ve responsive içerik

**Ön koşul:** R03.03.

**İzlenen gereksinimler:** PERF-07, PERF-08.

**Uygulama:** Decode öncesi MIME, byte/pixel/frame/memory limit; GD/Imagick policy, safe upload non-executable; ilk güvenli boyut + async variants; media_id, dimensions, srcset/sizes/caption/alt, LCP önceliği.

**Kabul / test:** Image bomb, EXIF orientation/metadata, unsupported format, animated file ve CPU/RAM limit; WebP/AVIF fallback; kapak ve içerik içi picture/CLS test.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-07 — [P1/K/R] Görsel optimizasyonu yükleme isteğini bloke ediyor

`MediaEngine::importFromFile()` 12 MB byte limit var ama decode öncesi piksel/width/height bütçesi görünmüyor; `processWithGd/Imagick` master + çoklu WebP/AVIF üretimini senkron yürütüyor. **Çözüm:** pixel/megapixel, frame, memory, CPU ve timeout limiti; ilk güvenli boyut senkron, diğerleri queue; Imagick policy; SVG default kapalı kalabilir. **Kabul:** büyük sıkıştırılmış görsel ve animated image kaynak limitlerini aşmaz.

#### PERF-08 — [P1/K] İçerik içi görseller kapak kadar optimize değil

`ContentRenderer::parseInline/renderImageBlock()` basit `img loading=lazy`, responsive `MediaItem::renderPicture()` yalnız kapak/kart yolunda. **Çözüm:** blokta media_id, canonical asset URL, width/height, srcset/sizes, figure/caption; LCP adayını bilinçli seç. Layout shift için reklam slotlarının boyutu rezerv edilmeli.

## R03.05 — Medya referansları ve güvenli offload

**Ön koşul:** R03.04.

**İzlenen gereksinimler:** DATA-07.

**Uygulama:** media_refs içerik/revision/theme/options/plugin contract; orphan dry-run ve trash 30 gün (ayarlanabilir), delayed delete; S3/R2 copy→verify→switch→grace→delete. Object path, checksum, credential scope ve SafeHttpClient.

**Kabul / test:** Aktif/revision referansında silme reddi; concurrent edit ve remote fail; restore ve geri alma; remote erişim yoksa kaynak kaybolmaz.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-07 — [P1/K/R] Media silme/offload veri kaybı riski

`OrphanMediaScanner::collectReferences()` posts, settings vb. tarıyor; revizyon, harici embed, plugin data ve cache referansları tam kapsanmıyor olabilir. `MediaEngine::delete()` remote cleanup best effort, DB kaydı silinebiliyor. **Çözüm:** `media_refs` indeksli ilişki, revision ref, dry run/trash 30 gün, delayed object delete, offload copy→verify→switch→grace→delete; concurrent edit ve restore testleri.

## R03.06 — Liste projeksiyonları ve büyük arşivler

**Ön koşul:** R03.05.

**İzlenen gereksinimler:** SEO-05, PERF-05, PERF-06.

**Uygulama:** Public archive projection featured_image_id/excerpt/TLDR, batch media, limit taxonomy DB’de; published_at/id ve pin; composite indexes; bounded page links, cursor admin ve sitemap chunk/snapshot.

**Kabul / test:** Kapak ve özet fixture, update eski yazıyı taşımıyor; 100/10k/100k yazıda query sayısı, EXPLAIN, sınır sayfalama ve chunk 404.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.06.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEO-05 — [P1/K] Ana sayfa kartları için gerekli veri seçilmiyor

`PostRepository::list()` (40–102) excerpt, tldr_summary, featured_image_id seçmiyor. `FrontController::renderHome` `renderCardPictures` çağırıyor; `themes/default/partials/post-card.php` özet ve görsel bekliyor. Sonuç: varsayılan ana sayfada görseller ve özetler gelmez. Query ayrıca `updated_at DESC`; yayın tarihi değişmeden güncellenen eski yazı yeni yazıların önüne geçiyor. **Çözüm:** public archive projection ile admin list projection ayır; public sıralama published_at/id ve isteğe bağlı sabitlenmiş içerik. **Kabul:** kapak, özet, tarih ve sıralama fixture testi.

#### PERF-05 — [P1/K] Liste sorguları ve medya N+1

`FrontController::renderCardPictures()` her item için `MediaEngine::renderPictureById()`; ana sayfa projection hatası düzeltilince N+1 görünür. `navCategories()` tüm kategorileri çekip array_slice ile altı alıyor. **Çözüm:** batch media ID lookup, limit DB'de; published archive için composite indexes `(type,status,lang,published_at,id)` ve EXPLAIN. Admin liste ve public liste ayrı.

#### PERF-06 — [P1/K] Sitemap/arsiv sayfalama ölçeği

`themes/default/templates/home.php` tüm `last_page` sayıları için link basıyor. Büyük blogda yüzlerce/binlerce link. `paginate()` OFFSET + count maliyetleri ölçülmeli. **Çözüm:** pencere pagination (ilk/son/önce/sonra), canonical URL; büyük listeler cursor; sitemap snapshot + chunk, geçersiz chunk 404.

## R03.07 — Streaming uzun işler ve sistem sağlık altyapısı

**Ön koşul:** R03.06.

**İzlenen gereksinimler:** PERF-10.

**Uygulama:** Backup, WXR, newsletter enqueue, orphan scan ve büyük işler chunk/cursor/stream, bounded memory/time, checkpoint, progress, cancel/resume; admin job status API ve health checks.

**Kabul / test:** 128/256 MB profili, process kill/resume, idempotent progress; büyük fixture bellek raporu, cron yok/queue lag/disk quota health.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R03.07.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-10 — [P1/K] Uzun işler bellekte ve web request içinde

`BackupManager::dumpDatabaseSql()` tüm INSERT satırlarını array'e biriktiriyor ve implode ediyor. `NewsletterManager::enqueueCampaign()` tüm aboneleri, kişiselleştirilmiş body'leri bellekte topluyor. `OrphanMediaScanner::collectReferences()` tüm içerikleri alıp korpus oluşturuyor. WXR import tek uzun çağrı. **Çözüm:** chunk/cursor, stream dump, checkpoint + progress, quota/time budget, resumable jobs, admin polling; 128/256 MB sınırlı hosting testi.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R03.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R03.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
