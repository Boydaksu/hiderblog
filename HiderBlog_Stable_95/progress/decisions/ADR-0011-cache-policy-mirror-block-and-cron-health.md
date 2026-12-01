# ADR-0011: Birleşik PHP CachePolicy, Mirror Engeli ve Bounded Pseudo-Cron Sağlığı (R01.08)

- **Durum:** Kabul edildi (`2026-12-01`)
- **İlişkili Gereksinimler:** `SEC-07`, `PERF-01`
- **Alt Faz:** `R01.08` — Statik cache ve cron için P0 koruma

## Bağlam

`R00.03` geçici güvenlik kapısında `cache.public_mirror` bayrağı fail-closed `false` yapılmıştı ancak iki yapısal P0 açığı kalıcı çözüm bekliyordu:
1. `SEC-07`: `public/.htaccess` ve `deploy/nginx-hiderblog.conf.example` üzerindeki olası disk-bypass kuralları ve kalıntı `/cache/` dosyaları PHP güvenlik sınırlarını (bakım `503`, `ContentAccessPolicy`, `Authorization` başlığı, preview/paywall çerezleri, HTTP/HTTPS ve `Host` izolasyonu, `Vary` başlıkları, TTL son kullanma tarihi ve `SecurityHeadersPolicy`) atlayabiliyordu.
2. `PERF-01`: Ziyaretçiye bağlı Pseudo-Cron, trafik olmayan sitelerde zamanlanmış yazıları ve TTL cache temizliğini garanti edemiyordu; ayrıca bütçesiz pseudo-cron koşuları tek bir HTTP isteğinin `terminate()` süresini uzatabiliyordu.

## Kararlar

1. **Public Disk-Bypass Kapatıldı, Tüm Sayfa Önbelleği PHP `CachePolicy` Üzerinden Sunulur (`SEC-07`):**
   - `cache.public_mirror` varsayılan `false` olarak korunur (`config.example.php`, `Config`, `SafetyFlags`).
   - `public/.htaccess`, `deploy/nginx-hiderblog.conf.example` ve `core/Security/InstallProfile.php::isSensitiveProbePath()` `/cache` ve `/cache/*` isteklerini doğrudan `403 Forbidden` ile reddeder; Apache `.htaccess` içindeki statik `cache/pages/` rewrite bypass kuralları kalıcı olarak kaldırılmıştır.
   - `App::boot()` ve `Cache::storePage()` bayrak kapalıyken kalıntı `public/cache/pages/` dosyalarını otomatik siler.
2. **Host + Scheme İzolasyonlu ve Çok Katmanlı `Cache::evaluateRequestPolicy()` / `servePage()`:**
   - `evaluateRequestPolicy()` yalnızca `GET`, sorgu parametresi olmayan, `Authorization` başlığı taşımayan, oturum/önizleme/kilit-açma (`hb_session`, `hb_nocache`, `hb_lead_unlock`, `hb_member_unlock`, `hb_maintenance_preview`) çerezleri olmayan, `Accept` başlığı HTML müzakeresine izin veren (`wantsMarkdown` / `wantsJson` hariç), admin/API/cron/özel rotalar dışındaki istekleri önbelleğe uygun sayar.
   - Önbellek anahtarları `storage/cache/pages/_hosts/{sha256(host|scheme)[0..16]}/...` altında host ve şema (`http` / `https`) bazlı ayrıştırılır; `.meta.json` içindeki `host` ve `scheme` alanları eksik veya uyumsuzsa fail-closed MISS + temizlik uygulanır.
   - `isResponseCacheable()` `Vary` başlığında `Cookie`, `Authorization`, `User-Agent`, `Sec-CH-UA-Mobile` bulunan veya `no-store`/`no-cache`/`private`/non-200/cookie içeren yanıtları asla saklamaz; izinli `Vary` (ör. `Vary: Accept`) `.meta.json` içinde saklanarak HIT/304 yanıtlarında korunur.
   - `App::boot()` middleware sırası `MaintenanceMode` (`503`) → `Cache::pageCacheMiddleware()` → `Security::headersMiddleware()` ve ardından `App::finalizeResponse()` (`SecurityHeadersPolicy`) şeklindedir; böylece cache HIT yanıtlarında da bakım `503` önceliği ve birebir aynı güvenlik başlıkları garantilenir.
3. **Gerçek CLI/Webhook Birincil, Sınırlı (Bounded) Pseudo-Cron İkincil (`PERF-01`):**
   - `Cron::runDue()` `trigger === 'pseudo'` için varsayılan `maxJobs = 2` ve `timeBudgetMs = 1500.0` sınırı uygular; aşan görevleri `deferred_budget` olarak erteler ve `bounded_stopped = true` raporlar (`flock()` kilidi altında).
   - `Cron::registerPseudoCronHook()` aktif trafik altında `X-Cache: HIT` yanıtlarından sonra da `App::terminate()` içinde çalışır; ancak sıfır trafikte garanti vermediği için `last_cli_tick_at`, `last_webhook_tick_at` ve `last_pseudo_tick_at` ayrı izlenir.
   - `Cron::healthStatus()` ve `CronAdminController::index()` gerçek CLI/Webhook sinyali (`<= 7200 sn`) yokken veya gecikmiş `scheduled` yazı varken Yönetim Panelinde açık `Cron Sağlık Uyarısı (Trafiksiz Garanti Yok)` uyarısı gösterir.

## Sonuçlar

- **Pozitif:** Cache zehirlenmesi, şema/host sızıntısı, stale/locked içerik servisi ve `/cache/` baypası tek merkezden kapatıldı; pseudo-cron aktif trafikte HTTP yanıtını kilitlemeden çalışır ve gerçek `cron.php` ihtiyacı şeffaf raporlanır.
- **Bilinen Sınır:** `public/.htaccess` ve Nginx kurallarının canlı sunucu üzerinde yük altındaki davranışı sandbox dışında (`SUPPORT_MATRIX.md`) doğrulanacaktır. Pseudo-cron sabit kayıt sırasında maksimum 2 iş koşturduğundan, aşırı yüksek `cron_pseudo_interval >= 300` yapılandırmasında gerçek CLI cron kullanılmalıdır.
