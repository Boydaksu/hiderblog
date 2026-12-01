# R07 — İsteğe bağlı dahili modüller ve ekosistem

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R07.01 — Eklenti SDK ve yaşam döngüsü

**Ön koşul:** R06.08.

**İzlenen gereksinimler:** MOD-01.

**Uygulama:** Versioned manifest, min/max core/API, dependencies/conflicts, capabilities, install/activate/deactivate/update/uninstall, idempotent migrations, namespaced settings/routes/jobs/admin hooks, contract tests, signature/provenance; safe mode R01.

**Kabul / test:** Example plugin full lifecycle, invalid manifest/dependency, rollback, disabled zero boot, uninstall explicit data choice, signed package check.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-01 — [P1/K] Eklenti SDK ve lifecycle sözleşmesi zayıf

`PluginManifest`, example plugin, hook dispatcher ve Panic Shield mevcut. **Eksik/öneri:** manifest API version, min/max core version, dependencies/conflicts, capability declarations, install/activate/deactivate/update/uninstall lifecycle, idempotent migrations, plugin storage/options namespace, admin menu/settings hooks, scheduled jobs, REST namespaces, SDK ve contract tests. PHP plugin sandbox değil; imza ve provenance önemli. Aktivasyon ve update failure rollback.

## R07.02 — Analitik güvenliği, ölçüm ve içerik tazeliği

**Ön koşul:** R07.01.

**İzlenen gereksinimler:** SEC-13, PERF-09, DATA-08, MOD-10.

**Uygulama:** Signed short-lived page context, allowlisted event/path/post, rate/quota, bounded batch/upsert/dedup, retention, correct uniques (site/path/day distinct definitions), privacy/consent/export/delete, redaction. Decay önerileri kaynak doğrulama/GSC impression/CTR/seasonality ayrımı.

**Kabul / test:** Flood ve sahte beacon fixture, no private route, SQLite contention, inode/DB quota, known dataset metric accuracy, consent opt-out; GSC yoksa estimate yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-13 — [P1/K/R] Public analitik endpoint kötüye kullanıma açık

**Kanıt:** `EngagementController::trackAnalytics()` istemciden path, post_id, seconds/event kabul edip AnalyticsEngine'e iletir. Route üzerinde auth/rate middleware yok. Engine bot/path filtreleri ve süre clamp uygulasa da istemci ölçümü doğrulayan sınır görünmüyor. **Çözüm:** route/post ilişki doğrulama, max payload, allowlisted event/path, rate/quota, signed short-lived page context, batch write; sahte metrikleri ayrı tut. **Kabul:** rastgele path/post ve yoğun beacon veritabanını büyütemez.

#### PERF-09 — [P1/K/R] Analitik her ziyaretçide yazma ve dosya üretimi

`AnalyticsEngine::markDailyVisitorIfNew()` ziyaretçi-path-gün için ayrı dosya. `recordPageView()` DB yazıyor; pruning view akışında. Yüksek trafik inode/disk I/O/SQLite writer contention yaratabilir. **Çözüm:** bounded dedup, atomic UPSERT, aggregate/batched event flush, queue/optional storage; retention cron'a; gerçek trafik ölçümü.

#### DATA-08 — [P1/K/R] Analitik ölçüm tanımı ve gizlilik

`AnalyticsEngine` path başına IP+UA günlük hash; summary `SUM(unique_visitors)` tüm yollar ve günler üzerinde toplam alıyor, site-geneli benzersiz insan sayısı değildir. `recordDuration` metrik hesabı ve yarışlar ayrıca test edilmeli. Hash/pseudonymization ve cookie olmaması KVKK/GDPR uyumluluğunu otomatik sağlamaz. Audit/comment/subscriber kayıtları farklı kişisel veri içerir. **Çözüm:** metrik etiketlerini düzelt, privacy/consent ve retention, export/delete, log masking ve amaç ayrımı; mevzuat değerlendirmesi ayrı.

#### MOD-10 — [P2/Ö] Analytics/Content Decay ürünleşmesi

Yerel view/süre ve stale içerik analizi faydalı. Trafik düşüşünün sebebi sıralama düşüşü değildir; seasonality, içerik yaşı, kaynaklar ve GSC impression/CTR ayrımı. Kullanıcıya müdahale edilebilir öneri: kaynak doğrulama, 404 iç link, outdated fact, refresh date. Sahte metrik ve privacy kontrolü önce.

## R07.03 — Reklam ve affiliate

**Ön koşul:** R07.02.

**İzlenen gereksinimler:** MOD-03, MOD-04.

**Uygulama:** Responsive CSS slot, one HTML, consent aware lazy script, reserved dimensions, super-admin raw code + audit/CSP; affiliate target URL/route policy, sponsored/nofollow, bot/prefetch exclusion, noindex and disclosure.

**Kabul / test:** Ad disabled zero boot, mobile/desktop same cache safety, CLS, sponsor labels; unsafe redirect scheme rejected, click count not revenue.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-03 — [P2/K/R] Reklam motoru cihaz bazlı HTML vary ile cache'i zorluyor

`AdManager` ve frontend vary User-Agent/CH kullanıyor; `Cache::isResponseCacheable()` bu durumda public mirror cache'i reddediyor. **Çözüm:** responsive CSS/slot ve tek HTML, consent-aware lazy third-party script, reserved space, per-slot frequency ve ad policy; yalnız gerçekten gerekli ise sınırlı device cache key. Raw ad kodu super-admin privilege, CSP ve audit. Reklam devre dışıysa boot etmeme.

#### MOD-04 — [P2/Ö] Affiliate iyi farklılaştırıcı ama redirect/ölçüm politikası gerek

`AffiliateManager`, /go ve rel sponsored/no-follow iyi. Redirect target allowlist/scheme, open redirect ve yanlışlıkla internal route collision, noindex, bot/preload dışlama, sponsor disclosure, click aggregation/retention. Ürün satış/satın alma takibi ayrı entegrasyon; sayıyı gelir zannetme.

## R07.04 — Lead/member gate ve rıza

**Ön koşul:** R07.03.

**İzlenen gereksinimler:** MOD-05.

**Uygulama:** R01 access/token ve R02 consent üzerine lead/member gate ismini doğru kullan; paid subscription/billing kapsam dışı ve ileride premium; rıza ayrı, unsubscribe/suppression, no private feed leak.

**Kabul / test:** Lead unlock/expired/revoke and consent no-campaign; cache all surfaces test; ücretli üyelik varmış gibi UI/marketing yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-05 — [P1/K/Ö] Paywall adı mevcut işlevden büyük

`ContentLocker` e-posta lead ve member cookie/hook modeline sahip. Tam ücretli abonelik için plan, entitlement, ödeme, müşteri hesabı, fatura/iptal/iade ve ödeme webhooku ayrı gereklilik. Bunlar bu blog çekirdeğinin zorunlu parçası değil. **Çözüm:** mevcut özelliği lead/member gate olarak konumlandır; gerçek paywall premium modül olarak, ortak access policy ile. Rıza ayrımı şart.

## R07.05 — AI Studio ve dinamik OG

**Ön koşul:** R07.04.

**İzlenen gereksinimler:** MOD-06, MOD-07.

**Uygulama:** BYOK providers, encrypted secret, per-request limits/cost estimate, schema outputs, prompt version, explicit selected text apply, translation review, no auto publish; sensitive content opt-in; OG queue/fallback Turkish typography/licensed font/cache.

**Kabul / test:** Mock providers invalid JSON/timeout/cost, prompt injection treated as data, no secret leakage; long TR title, contrast, 1200x630, fallback, rate limit.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-06 — [P2/K/Ö] AI asistanı BYOK iyi, otomatik SEO kararları riskli

`AiAssistant` Gemini/OpenAI/Claude, SEO/TLDR/FAQ/translation; encrypted key yaklaşımı var. **Öneri:** provider/model config, timeouts/token limits/cost estimate, prompt versioning, output JSON schema, no auto-publish, factual validation ve human review, kaynak/prompt injection sınırı, hassas içerik dışa aktarımı için açık ayar. AI önerisi görünür içerik/metadata ile doğrulanmadan yayınlanmasın. Google scaled low-value content abuse uyarısı [S4].

#### MOD-07 — [P2/K/R] OG görseli ve Türkçe tipografi

`OgImageGenerator` GD dinamik 1200x630 yaklaşımı iyi. Font ve Türkçe karakter/uzun başlık/contrast/line-wrap, cache versioning, default fallback, rate limit ve variant generation test edilmeli. Üretim fontu dağıtım lisansı doğrulanmalı; görsel üretimi public request üzerinde ağır iş olmamalı.

## R07.06 — E-bülten ve dağıtım

**Ön koşul:** R07.05.

**İzlenen gereksinimler:** MOD-08, MOD-09.

**Uygulama:** Transactional mail ayrı; newsletter batch/suppression/double opt-in, bounce/complaint, delivery, DKIM/SPF/DMARC diagnostics, segment/quota. Webhook outbox, version/id, HMAC/timestamp, rotate, retry/replay, logs/retention, SafeHttpClient, sanitized payload.

**Kabul / test:** Provider mock and test sink only, duplicate campaign no double send, unsubscribe/rıza, bounce; signed webhook, retry/replay, no draft/locked leak, disabled zero work.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.06.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-08 — [P2/K/Ö] Newsletter ve SMTP tam posta hizmeti değil

`NewsletterManager` double opt-in ve queue, `MailTransport` SMTP/provider taşıması iyi başlangıç. Liste hijyeni, bounce/complaint webhookları, unsubscribe ve suppression, SPF/DKIM/DMARC teşhis, campaign segmentation, delivery status, quota/retry/idempotency, consent records. Mail queue'yu çekirdeğin ağır zorunlu modülü yapma; transactional mail ayrı küçük servis. Büyük yayıncı harici servis kullanabilmeli.

#### MOD-09 — [P2/K/Ö] Webhook ve sosyal dağıtım

`WebhookDispatcher` generic/Telegram/Discord vb. sağlayıcılar mevcut, ama durable queue yok (DATA-05). Payload version, event id, HMAC signature + timestamp, secret rotation, retries, rate/budget, replay, delivery log retention ve status. Dış servise kilitli içerik veya taslak sızıntısı olmamalı. Telegram/Discord paylaşımı v1 gate değil.

## R07.07 — Speculation Rules ve performans bütçesi

**Ön koşul:** R07.06.

**İzlenen gereksinimler:** PERF-11.

**Uygulama:** Opt-in safe idempotent GET, no admin/affiliate/logout/preview/locked, Save-Data/network/budget, exclude analytics prefetch. 0ms/100/100 garanti iddialarını doküman/arayüzden çıkar.

**Kabul / test:** Unsupported browser fallback, prefetch no side effects, real lab metrics, on/off traffic budget; field data missing label.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R07.07.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-11 — [P2/R] Speculation Rules ve 100/100 vaatleri

`SpeculationRules` modern tarayıcılar için faydalı opsiyon; fazla prefetch/prerender bandwidth/CPU ve analytics/affiliate yan etkisi oluşturabilir. Siteye özel field data olmadan 0ms / 100/100 / garanti demek doğru değil. **Çözüm:** yalnız idempotent public GET allowlist, admin/paywall/logout/newsletter/affiliate dışarıda, Save-Data ve network bütçesi; ölç ve disable toggle. Hedef LCP ≤2.5s, INP ≤200ms, CLS ≤0.1 (75. yüzdelik saha verisi); hosting profiline göre TTFB ve cache hedefleri.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R07.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R07.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
