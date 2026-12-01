# ADR-0006: Tek İçerik Erişim Politikası ve Önbellek Sınırları (Single Content Access Policy & Cache Boundaries)

- **Durum:** Accepted
- **Tarih:** 2026-11-29
- **Bağlam:** ST95 R01.03 (`SEC-03`, `SEC-14`)
- **İlişkili Görevler:** `R01.03`, `R01.02`, `R00.03`
- **Etkilenen Dosyalar:**
  - `core/Content/ContentRepresentation.php`
  - `core/Content/ContentAccessLevel.php`
  - `core/Content/CacheScope.php`
  - `core/Content/ContentAccessDecision.php`
  - `core/Content/ContentAccessPolicy.php`
  - `core/Content/ContentLocker.php`
  - `core/Controllers/PaywallController.php`
  - `core/SeoEngine.php`
  - `core/Controllers/SeoController.php`
  - `core/Controllers/FrontController.php`
  - `core/Controllers/Api/ApiV1Controller.php`
  - `core/Seo/FeedGenerator.php`
  - `tests/r01_03_acceptance_test.php`

---

## 1. Bağlam ve Problem Tanımı

HiderBlog mimarisinde yayınlanan içerikler çoklu yüzeyler üzerinden tüketilir:
1. Web tarayıcısı üzerinden sunucu-taraflı HTML (`FrontController::single`),
2. 2026 GEO (Generative Engine Optimization) yapay zeka botlarına yönelik Markdown (`FrontController` `Accept: text/markdown` veya `SeoController` `/{lang}/{slug}.md`),
3. Standart RSS 2.0 XML ve JSON Feed 1.1 syndication beslemeleri (`FeedGenerator`),
4. Yapısal arama motoru verisi (Schema.org JSON-LD `@graph`),
5. Headless mobil ve dış entegrasyonlar için REST API v1 (`ApiV1Controller::showPost`).

Kaynak denetimi ve güvenlik analizlerinde iki kritik zafiyet tespit edilmiştir:
- **SEC-03 (P0/K/R):** Kilitli yazılar için `FrontController` kısmi koruma sağlarken, `SeoController` `.md` rotasında kilitli çıktılara koşulsuz `Cache-Control: max-age=3600` ve `X-LiteSpeed-Cache-Control` başlıkları verilmekteydi. Bu durum yetkili bir isteğin veya teaser içeriğin ortak ters proxy / LSCache katmanında önbelleğe alınıp diğer kullanıcılara sızması riskini doğuruyordu. Ayrıca `SeoEngine::renderPostAsMarkdown()` hassas `TL;DR` özetini yetkisiz kilitli çıktılara doğrudan ekliyordu.
- **SEC-14 (P1/K):** `ContentLocker::unlockWithEmail()` fonksiyonunda form güvenlik belirteci (`_lock_token`) yalnızca gönderildiğinde doğrulanıyor, token boş veya eksik bırakıldığında kontrol atlanıyordu. Ek olarak, lead formuna e-posta giren her kullanıcı doğrudan `newsletter_subscribers` tablosunda `active` yapılarak pazarlama bültenine ekleniyor, lead edinimi ile açık pazarlama rızası ayrılmıyordu.

---

## 2. Alınan Mimari Kararlar

### 2.1. Tekil İçerik Erişim Politikası (`ContentAccessPolicy`)
`ST95_ARCHITECTURE_CONTRACTS.md` sözleşmesi uyarınca tüm içerik temsilleri tek merkezden çözümlenir:
```
ContentAccessPolicy::resolve(?User $actor, array $post, ContentRepresentation $repr, array $context): ContentAccessDecision
```
- **Temsil Tipleri (`ContentRepresentation`):** `HTML`, `MARKDOWN`, `FEED`, `SCHEMA`, `API_DETAIL`, `API_LIST`.
- **Erişim Seviyeleri (`ContentAccessLevel`):** `FULL` (tam gövde), `TEASER` (kısıtlı özet/teaser), `DENY` (403/404 fail-closed).
- **Önbellek Sınırları (`CacheScope`):** `PUBLIC` (ortak önbelleklenebilir), `PRIVATE_NO_STORE` (yetkili/kilitli, kesinlikle önbelleklenemez), `NONE` (hata/red).

### 2.2. Katı Önbellek Sınırları ve No-Store Kuralı
Kilitli veya kişiye özel çözümlenen herhangi bir yanıt (`hasAccess = true` olan yetkili istekler, kilitli markdown çıktıları, kilitli API detayları) için `applyToResponse` metodu üzerinden:
- `Cache-Control: no-store, no-cache, must-revalidate, private`
- `Pragma: no-cache`
- `X-LiteSpeed-Cache-Control: no-cache`
başlıkları uygulanır. Bu yanıtlar `Cache::storePage()` tarafından statik dosya önbelleğine ASLA yazılmaz.

### 2.3. TL;DR Özeti ve Gövde Koruması
`SeoEngine::renderPostAsMarkdown()` metodu `ContentAccessDecision` alır. Yetkisiz isteklere hassas TL;DR özeti KESİNLİKLE verilmez. Gövde `ContentLocker::extractMarkdownTeaser()` ile kesilip paywall uyarısı eklenir; yetkili isteklere ise temizlenmiş tam içerik sunulur.

### 2.4. Feed ve Schema İzolasyonu
- `FeedGenerator`: Feed'ler anonim ve genel olduğundan kilitli yazılar için daima `ContentRepresentation::FEED` (`TEASER`, `PUBLIC`) uygulanır; excerpt/teaser kullanılır, gizli tam metin ve TL;DR asla sızmaz.
- `SeoEngine`: JSON-LD çıktısında Google Paywall spesifikasyonuna uygun `isAccessibleForFree: false` ve `hasPart` (`.hb-paywall-locked`) etiketleri basılır.

### 2.5. SEC-14: Zorunlu Token ve Rıza Ayrımı
- `ContentLocker::unlockWithEmail()`: `_lock_token` artık zorunludur. Null, boş veya geçersiz tokenlar doğrudan HTTP 422 (`missing_token` / `invalid_token`) ile reddedilir. Başarısız denemeler `Security::hitRateLimit` ile sınırlanır.
- **Pazarlama Rızası (Consent) Ayrımı:** Form üzerinden açık rıza (`marketing_consent=1`) verilirse `newsletter_subscribers` tablosuna `active` olarak kaydedilir. Rıza verilmezse `pending` (salt lead) olarak kaydedilir. `ContentLocker::isActiveSubscriberToken()` `pending` durumdaki kullanıcının yazıyı okumasına izin verir; ancak `NewsletterManager` toplu kampanya gönderirken yalnızca `where status = 'active'` sorguladığından, bu kullanıcılara rızasız pazarlama e-postası GİTMEZ.

---

## 3. Sonuçlar ve Uyumluluk

- **Güvenlik Güvencesi:** Ortak CDN, ters proxy veya sunucu LiteSpeed önbellekleri üzerinden yetkili içeriklerin anonim kullanıcılara sızması riski tamamen ortadan kaldırılmıştır.
- **Fail-Closed:** `safety.allow_locked_private_exports` bayrağı kapalıyken kilitli markdown ve API dışa aktarımları `403 Forbidden` + `no-store` ile korunur; açıldığında ise güvenli teaser ve no-store ile sınırlandırılır.
- **KVKK / GDPR / İYS Uyumu:** E-posta ile içerik kilidi açan kullanıcılar rızaları olmaksızın e-bülten listelerine otomatik dahil edilmez.
- **Regresyon:** 73/73 kabul testi, sıfır dış bağımlılık (PHP 8.4 built-in) ile doğrulanmıştır.
