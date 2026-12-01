# Test Kanıtı ve Kabul Matrisi — ST95 R01.03

- **Alt Faz:** `R01.03` — Tek erişim politikası: HTML, Markdown, feed, schema, API (`SEC-03`, `SEC-14`)
- **Tarih UTC:** 2026-11-29T13:00:00Z
- **Çalışma Ortamı:** Windows / PHP 8.4.24 CLI + Built-in Web Server (`php -S`) / SQLite 3.53.2 (WAL) / Chrome Headless
- **Temiz Release Paketi:** `dist/hiderblog-release-clean.zip`
  - **Dosya Sayısı:** 171
  - **Boyut:** 513,637 bayt
  - **SHA-256:** `78c63e9e78f413283f3fbf82ca303f335fa80dc3618ee0566c59989a3f845199`
  - **Secret Scan Sonucu:** 0 bulgu (PASS)
  - **Dosya İzinleri:** storage: 0750, .htaccess: 0640 (PASS)

---

## 1. Test Koşucu Özet Tablosu (`tools/test_runner.php --json`)

| Süit Adı | Dosya / Modül | Kapsam / Test Sayısı | Sonuç | Süre (ms) |
| :--- | :--- | :--- | :--- | :--- |
| `php_lint` | Tüm çekirdek ve modül dosyaları | 165 dosya sözdizim denetimi | **PASS (0 hata)** | ~48944 |
| `js_syntax` | Admin JS varlıkları | 2 dosya sözdizim denetimi | **PASS (0 hata)** | < 100 |
| `sbom_and_assets` | `tools/generate_sbom_and_assets.php` | 4 statik varlık manifestosu | **PASS** | ~502 |
| `r00_01_acceptance` | `tests/r00_01_acceptance_test.php` | 38/38 assertion | **PASS** | ~2883 |
| `r00_02_baseline` | `tests/r00_02_baseline_suite.php` | 14/14 smoke rotası (0 hata) | **PASS** | ~7749 |
| `r00_03_safety_gates` | `tests/r00_03_acceptance_test.php` | 63/63 assertion | **PASS** | ~4567 |
| `r01_01_content_sanitization`| `tests/r01_01_acceptance_test.php` | 69/69 assertion | **PASS** | ~2332 |
| `r01_02_centralized_authorization`| `tests/r01_02_acceptance_test.php` | 96/96 assertion | **PASS** | ~5333 |
| `r01_03_single_access_policy` | `tests/r01_03_acceptance_test.php` | 76/76 assertion | **PASS** | ~2916 |

---

## 2. R01.03 Kabul Testleri Matrisi (`tests/r01_03_acceptance_test.php`)

### Bölüm 1: `ContentAccessPolicy` Birim Kararları (16 Assertion)
| Assertion ID | Senaryo / Açıklama | Beklenen Düzey & Önbellek | Sonuç |
| :--- | :--- | :--- | :--- |
| `cap_unlocked_published_resolves_full_public` | Kilitsiz yayınlanan yazı | `FULL` + `CacheScope::PUBLIC` | **PASS** |
| `cap_draft_anonymous_resolves_deny` | Anonim kullanıcı taslak görüntüleme | `DENY` + `CacheScope::NONE` | **PASS** |
| `cap_draft_author_resolves_full_private_no_store` | Yazarın kendi taslağını önizlemesi | `FULL` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_draft_other_author_resolves_deny` | Yazarın başkasının taslağına erişim girişimi | `DENY` + `CacheScope::NONE` | **PASS** |
| `cap_draft_admin_resolves_full_private_no_store` | Yöneticinin taslak önizlemesi | `FULL` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_anonymous_html_resolves_teaser_public` | Kilitli yazı anonim HTML | `TEASER` + `CacheScope::PUBLIC` | **PASS** |
| `cap_locked_anonymous_feed_resolves_teaser_public` | Kilitli yazı feed (RSS/JSON) | `TEASER` + `CacheScope::PUBLIC` | **PASS** |
| `cap_locked_anonymous_schema_resolves_teaser_public` | Kilitli yazı Schema.org JSON-LD | `TEASER` + `CacheScope::PUBLIC` | **PASS** |
| `cap_locked_anonymous_markdown_default_resolves_deny` | Kilitli yazı anonim Markdown (safety=false) | `DENY` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_anonymous_api_default_resolves_deny` | Kilitli yazı anonim API detail (safety=false) | `DENY` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_admin_resolves_full_private_no_store` | Kilitli yazı admin erişimi | `FULL` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_post_author_resolves_full_private_no_store`| Kilitli yazı yazar erişimi | `FULL` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_non_owner_editor_resolves_deny` | Kilitli yazı editör (sahip olmayan) markdown | `DENY` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_api_when_safety_disabled_resolves_deny` | Kilitli yazı API detayı (safety=false) | `DENY` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_api_author_when_safety_allowed_resolves_full`| Kilitli yazı API detayı (safety=true, yazar) | `FULL` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_locked_api_editor_when_safety_allowed_resolves_teaser`| Kilitli yazı API detayı (safety=true, editör) | `TEASER` + `CacheScope::PRIVATE_NO_STORE` | **PASS** |
| `cap_apply_to_response_sets_no_store_and_lscache_no_cache` | `applyToResponse` başlık sözleşmesi | `private, no-store` + LS `no-cache` | **PASS** |

### Bölüm 2: SEC-14 Form Token ve Rıza Ayrımı (17 Assertion)
| Assertion ID | Senaryo / Açıklama | Beklenen Davranış | Sonuç |
| :--- | :--- | :--- | :--- |
| `sec14_null_token_rejected_fail_closed` | Token null gönderildiğinde red | `ok=false, error_code=missing_token` | **PASS** |
| `sec14_empty_whitespace_token_rejected` | Token boş/boşluklu gönderildiğinde red | `ok=false, error_code=missing_token` | **PASS** |
| `sec14_forged_token_rejected` | Sahte imzalı token gönderildiğinde red | `ok=false, error_code=invalid_token` | **PASS** |
| `sec14_mismatched_post_id_token_rejected` | Başka yazıya ait token gönderildiğinde red | `ok=false, error_code=invalid_token` | **PASS** |
| `sec14_expired_token_rejected` | Süresi dolmuş token (>24 saat) red | `ok=false, error_code=invalid_token` | **PASS** |
| `sec14_valid_token_without_consent_unlocks` | Geçerli token + rızasız kilit açma | `ok=true, cookie düzenlendi` | **PASS** |
| `sec14_without_consent_recorded_as_pending_lead`| Rızasız giriş aboneye dönüşmez | DB kaydı `status = pending` | **PASS** |
| `sec14_lead_cookie_grants_access_to_post` | Düzenlenen çerez yazıyı açar | `canAccess = true` | **PASS** |
| `sec14_valid_token_with_consent_unlocks` | Geçerli token + rızalı kilit açma | `ok=true, cookie düzenlendi` | **PASS** |
| `sec14_with_consent_recorded_as_active_subscriber` | Rızalı giriş aktif aboneye dönüşür | DB kaydı `status = active` | **PASS** |
| `sec14_marketing_consent_filter_excludes_pending_leads` | Bülten toplu gönderim sorgusu | Yalnızca `active` seçilir | **PASS** |
| `sec14_gate_card_contains_marketing_consent_checkbox` | Gate card HTML içinde rıza kutusu | `name="marketing_consent"` mevcut | **PASS** |
| `sec14_gate_card_contains_lock_token_hidden_input` | Gate card HTML içinde gizli token | `name="_lock_token"` mevcut | **PASS** |
| `sec14_failed_unlock_hits_rate_limiter` | Başarısız kilit açma denemeleri rate limit | Rate limit sayacı artar | **PASS** |
| `sec14_rate_limit_lockout_blocks_ip` | Eşik aşımında IP kilitlenmesi | `ok=false, error_code=rate_limited` | **PASS** |

### Bölüm 3: Çıktı Güvenliği, GEO ve Özet Ayrımı (15 Assertion)
| Assertion ID | Senaryo / Açıklama | Beklenen Davranış | Sonuç |
| :--- | :--- | :--- | :--- |
| `seo_tldr_summary_stripped_for_locked_teaser` | Kilitli yazıda TL;DR yetkisiz gizleme | TL;DR özeti çıktıda yok | **PASS** |
| `seo_tldr_summary_preserved_for_authorized` | Yetkili kullanıcıya TL;DR sunumu | TL;DR özeti eksiksiz var | **PASS** |
| `seo_tldr_summary_preserved_for_open_post` | Açık yazıda TL;DR herkese sunumu | TL;DR özeti eksiksiz var | **PASS** |
| `seo_markdown_teaser_has_paywall_marker` | Kilitli Markdown özetinde paywall notu | `İçeriğin devamı kilitlidir` | **PASS** |
| `feed_rss_locked_contains_teaser_no_secret` | Kilitli yazının RSS XML özeti | Gizli gövde sızmaz | **PASS** |
| `feed_json_locked_contains_teaser_no_secret` | Kilitli yazının JSON Feed özeti | Gizli gövde sızmaz | **PASS** |
| `schema_jsonld_locked_marks_paywall_metadata`| Schema.org paywall etiketleri | `isAccessibleForFree: false` | **PASS** |

### Bölüm 4: HTTP Canlı Sunucu ve Ters Proxy/Önbellek Sızıntı Testleri (28 Assertion)
| Assertion ID | Senaryo / Açıklama | HTTP Status & Başlıklar | Sonuç |
| :--- | :--- | :--- | :--- |
| `http_open_html_status_200` | Açık yazı HTML isteği | 200 OK | **PASS** |
| `http_open_html_public_cacheable` | Açık yazı önbellek başlığı | `public` / `no-store` yok | **PASS** |
| `http_open_markdown_status_200` | Açık yazı `Accept: text/markdown` | 200 OK | **PASS** |
| `http_open_markdown_public_cacheable` | Açık yazı Markdown önbellek | `no-store` yok | **PASS** |
| `http_locked_html_anon_status_200` | Kilitli yazı anonim HTML | 200 OK (teaser) | **PASS** |
| `http_locked_html_anon_no_secret_body` | Kilitli yazı anonim HTML gizli gövde yok | Sızıntı yok | **PASS** |
| `http_locked_html_anon_has_gate_card` | Kilitli yazı anonim HTML paywall kartı | `hb-paywall-gate` mevcut | **PASS** |
| `http_locked_html_anon_has_mandatory_lock_token_field` | HTML formunda zorunlu token input | `name="_lock_token"` | **PASS** |
| `http_locked_html_anon_has_consent_checkbox` | HTML formunda rıza kutusu | `name="marketing_consent"` | **PASS** |
| `http_locked_html_has_no_store` | Kilitli yazı HTML önbellek başlığı | `no-store, private` | **PASS** |
| `http_locked_markdown_anon_safety_off_returns_403` | Kilitli Markdown anonim (safety off) | 403 Forbidden | **PASS** |
| `http_locked_markdown_anon_safety_off_has_no_store`| Kilitli Markdown önbellek başlığı | `no-store, private` | **PASS** |
| `http_locked_seo_markdown_route_safety_off_returns_403` | `/{lang}/{slug}.md` rotası (safety off)| 403 Forbidden | **PASS** |
| `http_unlock_missing_token_returns_422` | Token eksik POST isteği | 422 Unprocessable Entity | **PASS** |
| `http_unlock_missing_token_error_code` | Hata zarfı kodu | `error_code: missing_token` | **PASS** |
| `http_unlock_empty_token_returns_422` | Token boşluklu POST isteği | 422 Unprocessable Entity | **PASS** |
| `http_unlock_forged_token_returns_422` | Sahte token POST isteği | 422 Unprocessable Entity | **PASS** |
| `http_unlock_valid_token_returns_200` | Geçerli kilit açma POST isteği | 200 OK + `unlocked: true` | **PASS** |
| `http_unlock_valid_token_issues_cookie` | Yanıtta `hb_lead_unlock` çerezi | `HttpOnly; SameSite=Lax` | **PASS** |
| `http_unlock_cookie_value_extracted` | Çerez değeri parse edildi | Geçerli token | **PASS** |
| `http_unlocked_html_status_200` | Yetkili çerezle kilitli HTML | 200 OK | **PASS** |
| `http_unlocked_html_contains_full_secret_body` | Yetkili çerezle tam gizli gövde | Tam içerik erişilebilir | **PASS** |
| `http_unlocked_html_has_private_no_store` | Yetkili HTML önbellek başlığı | `no-store, private` | **PASS** |
| `http_unlocked_html_has_litespeed_no_cache` | LiteSpeed önbellek bypass başlığı | `no-cache` | **PASS** |
| `http_unlocked_markdown_status_200` | Yetkili çerezle kilitli Markdown | 200 OK | **PASS** |
| `http_unlocked_markdown_contains_full_secret_body` | Yetkili çerezle tam gizli Markdown | Tam içerik erişilebilir | **PASS** |
| `http_unlocked_markdown_has_private_no_store` | Yetkili Markdown önbellek başlığı | `no-store, private` | **PASS** |
| `http_unlocked_markdown_does_not_have_public_lscache` | Ortak LSCache başlığı yok | LSCache public yok | **PASS** |
| `http_cross_user_b_does_not_see_secret_body` | Yetkisiz Kullanıcı B hemen arkasından ziyaret | **Sıfır önbellek zehirlenmesi** | **PASS** |
| `http_cross_user_b_sees_gate_card` | Kullanıcı B paywall kartı görür | Teaser + Gate card | **PASS** |
| `http_api_locked_anon_returns_401_or_403` | Anonim REST API kilitli yazı isteği | 401 / 403 Forbidden | **PASS** |
| `http_api_locked_author_blocked_by_safety_403` | Yazar REST API isteği (safety=false) | 403 Forbidden | **PASS** |
| `http_api_locked_author_no_leak` | REST API yanıtında sızıntı yok | Gizli içerik yok | **PASS** |
| `http_api_locked_author_returns_no_store` | REST API önbellek başlığı | `no-store, private` | **PASS** |
| `http_api_locked_editor_not_owner_blocked_403` | Editör REST API isteği (safety=false) | 403 Forbidden | **PASS** |
