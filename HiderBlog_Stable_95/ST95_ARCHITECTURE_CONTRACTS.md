# Teknik hedef sözleşmeleri (kademeli refactor)

Adlar önerilen domain sözleşmeleridir; var olan karşılıkları genişletmek tercih edilir. Önce gerçek schema/router/DI envanterini çıkar. Sözleşme değişikliklerini version ve ADR ile tut; bu dosya doğrudan SQL veya çalışan kod değildir.

## Katmanlar ve sahiplik
HTTP/Router → route classification + trusted host/proxy/TLS → auth + CSRF + authorization → CachePolicy → Controller → Application Service → Repository/transaction → outbox → response headers. Public renderer ve admin presentation ayrıdır. Mutasyonlarda actor/resource/action/context zorunlu; controller'da SQL/policy kopyalama yok. Event/filter read model ile dış etki farklı; transactional outbox yalnız commit edilmiş olayları işler.

| Domain | Sorumluluk | Önerilen sözleşme |
|---|---|---|
| Security | Auth, sessions, roles, secrets, audit, safe HTTP | AuthorizationPolicy::decide(actor, action, resource, context) → allow/deny/reason; SafeHttpClient::request(spec) → bounded response/error; SecretVault key id + AEAD |
| Content | Post, page, taxonomy, comments, editorial workflow | PublicationService::transition(actor,id,expectedVersion,target); ContentAccessPolicy::resolve(actor,content,representation) → full/teaser/deny + cache scope; versioned AST + source snapshot |
| SEO | URL, canonical, robots, sitemap, schema | IndexabilityPolicy::evaluate(content,route) → canonical, robots, sitemapEligible, status; UrlPolicy normalize/map/reserve; visible metadata only |
| Data | migrations, backup/restore | driver capability, migration id/checksum/state; verified backup manifest, restore journal, preflight/rollback |
| Jobs | durable queue, outbox, cron | enqueue(type,version,payload,idempotencyKey,availableAt); lease/ack/fail/dead-letter; at-least-once delivery |
| Cache | request eligibility, response policy, invalidation | evaluateRequest + evaluateResponse; representation, host, locale, content/version, policy scope; invalidate(tag/version), bounded TTL, private no-store |
| Media | upload, image variants, references, offload | MediaStorage adapter; checksum, safe MIME, media_refs, state machine for variants/offload/trash |
| Themes/modules | manifests, settings schema, capabilities | registry + route/job provider, lazy initialization; trusted PHP plugin lifecycle, opt-in modules |
| UI | component library, editor, admin workflows | design tokens + semantic components; state contracts; server authorization, progress job API |

## Sürüm ve veri modeli
Var olan tabloları ve içerik formatını koru; ek şema yalnız migration ile. Her migration ID, checksum, engine, dependency, state, started/finished UTC ve failure/recovery. MySQL DDL implicit commit; SQLite FK/index/trigger ve WAL; downgrade her zaman mümkün kabul edilmez, doğrulanmış restore stratejisi şart. Yeni domain tabloları öneri: schema_migrations, api_tokens, jobs, event_outbox, webhook_endpoints/deliveries, consents, media_refs, autosaves, full revisions, import_runs/import_map, menu structures, theme settings revisions. Gerçek tablo/kolon isimleri mevcut şemayla uyumlu seçilir. PK, FK, unique, index, UTC, optimistic version; kişisel veri retention. Public query published_at/id, admin farklı projection. ID map ve slug/permalink redirect değişiklikleri idempotent.

## HTTP/API sözleşmesi
Mevcut `/api/v1/` uyumluluğunu koru; yeni API capability scopes, object auth, bounded pagination/filter, validation, rate limits, structured errors + correlation ID. Mutasyon version uyuşmazlığı 409; unauthorized 401, forbidden 403 (nesne gizleme için gerektiğinde 404), invalid 422, quota 429, maintenance 503 Retry-After. HTTP cache başlıkları policy üzerinden; auth/preview/private no-store, public eligible 200; route status ve representation tutarlı. API token hash lookup, expires/revoke. Browser cookie CSRF; bearer token scope ve audit. OpenAPI ve contract fixtures tut. Dış bağlantılarda TLS doğrulaması ve özel IP engeli; yönlendirme ve DNS sonuçlarını tekrar değerlendir.

## İçerik durumları
Draft → review → published veya scheduled; scheduled yayın UTC job + authorization provenance, trash/restore yetkili işlem. Author own draft/review, editör review/publish, admin capability; API aynı. Autosave published'i değiştirmez. Restore snapshot yeni revision; conflict kullanıcı seçimi, silent overwrite yok. HTML/Markdown/feeds/search/sitemap/JSON-LD tümü tek visibility policy; noindex güvenlik değildir. Custom canonical ile sitemap uyumu, locale BCP47 ve karşılıklı hreflang.

## Opsiyonel modül sınırı
Core: auth/security, DB/migrations, content/editor/revisions, taxonomy/menu/search, media/themes, SEO/indexability/redirect/feed/sitemap, comments (kapatılabilir), cache/jobs/backup/restore/update/plugin contracts/health. Dahili opsiyonel: analytics/decay, IndexNow/llms.txt/Markdown, link checker, ads/affiliate, AI, newsletter, lead/member gate, OG, S3/R2, webhook, speculation. WordPress göçü isteğe bağlı araç. Kapalı modül veri silmez, route/job/network yüklemez; güvenli disable ve retry. Ödeme duvarı premium gelecekte, bu programda ücret tahsilatı yok.

## Paket ve hosting
Private source/config/storage web kökü dışında, public/assets content-hash; upload execution yasak. Build allowlist ve SBOM, manifest tüm executable/assets/modules/default theme, imza doğrulama. User uploads, config ve custom plugin/theme ayrı; güncelleme maintenance/lock + backup + stage + migration + health + rollback. Native cache ve remote object adapter opt-in, doğrulanmadan production'da açma. Her DB/sunucu profili gerçek test gerektirir.
