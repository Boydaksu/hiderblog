# Test ve release kabul protokolü

Bu dosyada hedefler test kanıtı değildir. R00 gerçek ortamı kurar; çalıştırılamayan testler blocked. Kullanıcı onayı olmadan canlı ortamda test, e-posta, webhook, DNS değişikliği yok. Test fixtures sentetik; güvenlik testleri izole.

| Test grubu | Zorunlu senaryolar |
|---|---|
| Statik | php -l tüm PHP, JS syntax/lint, dependency/secret/license scan, architecture boundaries, migration checksum, package allowlist |
| Kurulum | Fresh/upgrade/interrupted, Apache/LiteSpeed/Nginx, cPanel fixed root, PHP 8.4/8.5, no root/SSH/Composer/Node on production, extension diagnostics |
| Security | HTML sanitizer corpus/preview, CSRF, auth/role/object/token scope, TOTP/recovery/revoke/replay, SSRF mock, private cache/preview/lock, upload/resource limit, secret/backup exposure, installer lock, security headers |
| Data | SQLite/MariaDB/MySQL fixture parity, FK/index/unique/transactions, migration/interruption, settings conversion, version conflict, export/restore, secret/key recovery |
| Publishing | Author/editor/admin workflow, autosave offline/two tabs, revision full roundtrip, WYSIWYG/Markdown/HTML import, schedule/timezone, taxonomy/menu/search/comments |
| SEO/GEO | Crawl 200/301/404/410/503, canonical/pagination, hreflang, robots/noindex, sitemap eligibility/chunk, visible schema, locked surfaces, feeds, redirect loops, URL parity |
| Cache/cron | Cold/warm, TTL, namespace/tag purge, stampede, header parity, auth/preview/maintenance, LSCache/CDN optional, CLI/pseudo cron, no traffic health warning |
| Queue | Kill/restart, lease expiry, retry/backoff, DLQ/replay, duplicate/idempotency, transaction rollback, timeout, SMTP/provider/webhook test sink |
| Media | MIME/pixel/frames/EXIF, format fallback, variants, srcset/width/height, S3 offload failure, reference/trash/restore, orphan scan dry-run |
| WP migration | WXR small/large, repeat/resume, unsupported Gutenberg/shortcodes, authors/comments/taxonomy/media, URL/SEO fields, checksum and count, no silent loss |
| UX | Chromium/Firefox/WebKit or actual supported browser matrix; desktop/mobile, dark/light/system, TR/EN, keyboard/screen reader, contrast/reduced-motion, screenshots, task tests |
| Release | Complete manifest/signature, invalid ZIP/traversal/hash, staged update/fail/recover, backup verify/restore, fresh production install, secret-free zip, rollback rehearsal |

## Performans matrisi
R00 baseline ve fixture seed: 100 / 10.000 / 100.000 yazı; 1 / 10 / 50 eşzamanlı istemci; cold/warm; local SQLite vs MariaDB/MySQL, shared-hosting 128/256 MB PHP memory_limit. Ölç: p50/p95 TTFB (network koşulu açık), total response, query count, CPU, peak memory, disk/inode, job lag, error rate, JS/CSS transfer, LCP/INP/CLS. Baseline ve sonrası aynı hardware/config/fixture. Cache hit p95 TTFB hedefi <200ms, uncached basit page <500ms, query <20 (sayfa ve profile göre ADR ile kalibrasyon); bounded memory ve no unbounded job. Ölçülemeyen hedefi passed yazma. Field CWV p75: LCP ≤2.5s, INP ≤200ms, CLS ≤0.1; saha verisi yoksa N/A + pilot measurement plan, lab değerini field diye sunma. Ads/third-party ve remote adapter ayrı profiller. Devre dışı modüllerin route/job/network/query maliyetini ölç. Kullanıcıya 100/100 PageSpeed garantisi yok.

## Gate seviyeleri
- Alt faz: kriterlere özel unit/integration/negative ve regresyon; reviewer; kanıt; acceptance. İlgili browser/sunucu eksikse blocked, gerekli minimum ortamı raporla.
- Ana faz: bütün alt faz accepted + faz cross-regression, schema migration & rollback, docs/tracker/phase report. Kullanıcıya yeni sohbet promptu.
- Release: bütün 85 requirement accepted, P0/high security açıkları sıfır, veri kaybı ve private leak sıfır, gerçek restore ve imzalı update/rollback testleri, desteklenen ortamların gerçek testi, UI/UX accessibility + performans kanıtı, bağımsız review, temiz ZIP. Üçüncü taraf/ağ servisleri mock ile başlanır; enabled olarak yayınlanacak entegrasyon gerçek yetkili test hesabıyla doğrulanmadan onaylanmaz. Opsiyonel özellik kapalı/experimental olarak açıklanabilir, ancak kullanıcıya tüm 85 tamamlandı denmez; 9.5 final gate için eksik gereksinim ayrı scope kararı gerektirir.
- Pilot: izole WP kopyası, URL crawl, backup/restore, shadow comparison, rollback; canlı geçiş yalnız kullanıcı açık onayı. Critical security independent human audit önerilir; AI review sertifika değildir.

Kanıtlar `progress/evidence/<task-id>/` altında: command, exit code, environment, output, fixture hash, screenshots, failures, before/after. Secret/user data redacted. Test edilmeyen sonuç = unknown, pass değil.
