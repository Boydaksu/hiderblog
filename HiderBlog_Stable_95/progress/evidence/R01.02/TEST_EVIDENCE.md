# Test Kanıtı — R01.02: Merkezi Yetkilendirme ve Durum Geçişleri (SEC-02)

- **Tarih UTC:** 2026-11-29T12:15:00Z
- **Baseline Release Hash (SHA-256):** `4ecc066a641fa1992014383bd553fd0c11943f41acb4f05237ee3cec5694cf01` (`dist/hiderblog-release-clean.zip`)
- **Çalışma Ortamı:** Windows, PHP 8.4.24 CLI + `php -S` (`memory_limit=128M`), SQLite 3.53.2 (WAL), Node `v23.11.1`
- **İzole Çalışma Alanı:** Geçici açılan temiz paket + sentetik zero-PII SQLite DB; canlı `config.php` ve `storage/database.sqlite` asla açığa çıkarılmaz.
- **Komutlar ve Çıkış Kodları:**
  - `php tests/r01_02_acceptance_test.php` -> Exit `0`, `96/96` PASS
  - `php tools/test_runner.php --json` -> Exit `0`, Tüm 8 test paketi PASS
  - `php tools/verify_release_zip.php --json` -> Exit `0`, `166` dosya, `0` hata
  - `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` -> Exit `0`, `166` dosya, `0` bulgu
- **Bağımsız Güvenlik İncelemesi Kararı:** `PASS` (`Independent Security Reviewer`, conversation `ef43a117-df36-44fd-acd0-2118d35d1e5b`, Audit 4)

---

## Birim & Entegrasyon Test Senaryoları Matrisi (96/96 PASS)

| No | Assertion ID | Test Senaryosu | Beklenen Davranış | Gerçekleşen Sonuç | Durum |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 1 | `sec02_policy_guest_deny` | Misafir kullanıcı yazı oluşturma | Reddedilmeli (`UNAUTHENTICATED`) | Reddedildi | **PASS** |
| 2 | `sec02_policy_guest_published` | Misafir kullanıcı yayındaki yazıyı görüntüleme | İzin verilmeli | İzin verildi | **PASS** |
| 3 | `sec02_policy_guest_draft_deny` | Misafir kullanıcı taslak yazıyı görüntüleme | Reddedilmeli | Reddedildi | **PASS** |
| 4 | `sec02_policy_author_create_post` | Yazar `post` türünde yazı oluşturma | İzin verilmeli | İzin verildi | **PASS** |
| 5 | `sec02_policy_author_create_page_deny` | Yazar `page` türünde sayfa oluşturma | Reddedilmeli (`AUTHOR_CANNOT_CREATE_PAGE`) | Reddedildi | **PASS** |
| 6 | `sec02_policy_author_create_page_case_insensitive` | Yazar `"PAGE"` (büyük harf) türünde sayfa oluşturma | Normalleştirilip reddedilmeli | Reddedildi | **PASS** |
| 7 | `sec02_policy_author_publish_deny` | Yazar doğrudan yayınlama | Reddedilmeli (`PUBLISH_FORBIDDEN`) | Reddedildi | **PASS** |
| 8 | `sec02_policy_author_schedule_deny` | Yazar doğrudan zamanlama | Reddedilmeli (`SCHEDULE_FORBIDDEN`) | Reddedildi | **PASS** |
| 9 | `sec02_policy_author_delete_deny` | Yazar kalıcı silme | Reddedilmeli (`ADMIN_REQUIRED`) | Reddedildi | **PASS** |
| 10 | `sec02_policy_author_settings_deny` | Yazar sistem ayarlarını yönetme | Reddedilmeli (`ADMIN_REQUIRED`) | Reddedildi | **PASS** |
| 11 | `sec02_policy_author_edit_published_deny` | Yazar yayındaki kendi içeriğini düzenleme | Reddedilmeli (`AUTHOR_EDIT_PUBLISHED_FORBIDDEN`) | Reddedildi | **PASS** |
| 12 | `sec02_policy_author_view_own_draft` | Yazar kendi taslağını görüntüleme | İzin verilmeli | İzin verildi | **PASS** |
| 13 | `sec02_policy_author_view_other_draft_deny` | Yazar başka yazarın taslağını görüntüleme | IDOR engellenmeli (`IDOR_POST_VIEW`) | Reddedildi | **PASS** |
| 14 | `sec02_policy_author_edit_own_draft` | Yazar kendi taslağını düzenleme | İzin verilmeli | İzin verildi | **PASS** |
| 15 | `sec02_policy_author_edit_other_draft_deny` | Yazar başka yazarın taslağını düzenleme | IDOR engellenmeli (`IDOR_POST_EDIT`) | Reddedildi | **PASS** |
| 16 | `sec02_policy_editor_create_page` | Editör `page` türünde sayfa oluşturma | İzin verilmeli | İzin verildi | **PASS** |
| 17 | `sec02_policy_editor_publish` | Editör doğrudan yayınlama | İzin verilmeli | İzin verildi | **PASS** |
| 18 | `sec02_policy_editor_schedule` | Editör doğrudan zamanlama | İzin verilmeli | İzin verildi | **PASS** |
| 19 | `sec02_policy_editor_view_any_draft` | Editör herhangi bir yazarın taslağını görüntüleme | İzin verilmeli | İzin verildi | **PASS** |
| 20 | `sec02_policy_editor_edit_any_draft` | Editör herhangi bir yazarın taslağını düzenleme | İzin verilmeli | İzin verildi | **PASS** |
| 21 | `sec02_policy_editor_delete_deny` | Editör kalıcı silme | Reddedilmeli (`ADMIN_REQUIRED`) | Reddedildi | **PASS** |
| 22 | `sec02_policy_admin_all_actions` | Yönetici tüm yetkiler | Tam yetki tanınmalı | İzin verildi | **PASS** |
| 23 | `sec02_pub_author_create_draft` | Yazar içerik oluştururken `status=draft` | İzin verilmeli | İzin verildi | **PASS** |
| 24 | `sec02_pub_author_create_pending` | Yazar içerik oluştururken `status=pending_review` | İzin verilmeli | İzin verildi | **PASS** |
| 25 | `sec02_pub_author_create_publish_blocked` | Yazar içerik oluştururken `status=published` | Engellenmeli (`PUBLISH_FORBIDDEN`) | Engellendi | **PASS** |
| 26 | `sec02_pub_author_create_schedule_blocked` | Yazar içerik oluştururken `status=scheduled` | Engellenmeli (`SCHEDULE_FORBIDDEN`) | Engellendi | **PASS** |
| 27 | `sec02_pub_author_create_trash_blocked` | Yazar içerik oluştururken `status=trash` | Engellenmeli | Engellendi | **PASS** |
| 28 | `sec02_pub_author_draft_to_pending` | Yazar durum geçişi `draft` -> `pending_review` | İzin verilmeli | İzin verildi | **PASS** |
| 29 | `sec02_pub_author_draft_to_trash` | Yazar durum geçişi `draft` -> `trash` | İzin verilmeli | İzin verildi | **PASS** |
| 30 | `sec02_pub_author_draft_to_published_deny` | Yazar durum geçişi `draft` -> `published` | Engellenmeli | Engellendi | **PASS** |
| 31 | `sec02_pub_author_draft_to_scheduled_deny` | Yazar durum geçişi `draft` -> `scheduled` | Engellenmeli | Engellendi | **PASS** |
| 32 | `sec02_pub_author_pending_to_draft` | Yazar durum geçişi `pending_review` -> `draft` | İzin verilmeli | İzin verildi | **PASS** |
| 33 | `sec02_pub_author_pending_to_published_deny` | Yazar durum geçişi `pending_review` -> `published` | Engellenmeli | Engellendi | **PASS** |
| 34 | `sec02_pub_author_trash_to_draft` | Yazar durum geçişi `trash` -> `draft` | İzin verilmeli | İzin verildi | **PASS** |
| 35 | `sec02_pub_author_trash_to_published_deny` | Yazar durum geçişi `trash` -> `published` | Engellenmeli | Engellendi | **PASS** |
| 36 | `sec02_pub_author_trash_published_deny` | Yazar yayındaki içeriği çöpe taşıma | Engellenmeli | Engellendi | **PASS** |
| 37 | `sec02_pub_author_modify_published_deny` | Yazar yayındaki içeriği güncelleme | Engellenmeli | Engellendi | **PASS** |
| 38 | `sec02_pub_author_unpublish_published_deny` | Yazar yayındaki içeriği yayından çekme | Engellenmeli | Engellendi | **PASS** |
| 39 | `sec02_pub_author_unpublish_scheduled_deny` | Yazar zamanlanmış içeriği taslağa çekme | Engellenmeli | Engellendi | **PASS** |
| 40 | `sec02_pub_author_delete_permanent_deny` | Yazar kalıcı silme | Engellenmeli | Engellendi | **PASS** |
| 41 | `sec02_pub_author_idor_transition_deny` | Yazar başka yazarın içeriğinde durum geçişi | IDOR engellenmeli | Engellendi | **PASS** |
| 42 | `sec02_pub_editor_pending_to_published` | Editör `pending_review` -> `published` geçişi | İzin verilmeli | İzin verildi | **PASS** |
| 43 | `sec02_pub_editor_published_to_scheduled` | Editör `published` -> `scheduled` geçişi | İzin verilmeli | İzin verildi | **PASS** |
| 44 | `sec02_pub_editor_scheduled_to_published` | Editör `scheduled` -> `published` geçişi | İzin verilmeli | İzin verildi | **PASS** |
| 45 | `sec02_pub_editor_published_to_trash` | Editör `published` -> `trash` geçişi | İzin verilmeli | İzin verildi | **PASS** |
| 46 | `sec02_pub_editor_trash_to_published` | Editör `trash` -> `published` geçişi | İzin verilmeli | İzin verildi | **PASS** |
| 47 | `sec02_pub_editor_delete_permanent_deny` | Editör kalıcı silme | Engellenmeli | Engellendi | **PASS** |
| 48 | `sec02_pub_admin_delete_permanent_allowed` | Yönetici kalıcı silme | İzin verilmeli | İzin verildi | **PASS** |
| 49 | `sec02_pub_invalid_status_throws` | Geçersiz durum dizgisi ile geçiş | `InvalidArgumentException` (422) fırlatılmalı | Fırlatıldı | **PASS** |
| 50 | `sec02_pub_contract_param_order_parity` | Çift parametre sırası paritesi | İki sıra da desteklenmeli | Desteklendi | **PASS** |
| 51 | `sec02_pub_concurrency_conflict_caught` | İyimser eşzamanlılık sürüm çakışması | `CONCURRENCY_CONFLICT` fırlatılmalı | Fırlatıldı | **PASS** |
| 52 | `sec02_api_author_create_draft_ok` | API: Yazar `status=draft` yazı oluşturma | HTTP 201 Created | HTTP 201 | **PASS** |
| 53 | `sec02_api_author_create_pending_ok` | API: Yazar `status=pending_review` yazı oluşturma | HTTP 201 Created | HTTP 201 | **PASS** |
| 54 | `sec02_api_author_create_published_forbidden` | API: Yazar `status=published` yazı oluşturma | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 55 | `sec02_api_author_create_page_forbidden` | API: Yazar `type=page` sayfa oluşturma | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 56 | `sec02_api_author_edit_published_forbidden` | API: Yazar yayındaki içeriği güncelleme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 57 | `sec02_api_author_idor_update_forbidden` | API: Yazar başka yazarın taslağını güncelleme | HTTP 403 Forbidden (IDOR) | HTTP 403 | **PASS** |
| 58 | `sec02_api_author_idor_trash_forbidden` | API: Yazar başka yazarın taslağını çöpe taşıma | HTTP 403 Forbidden (IDOR) | HTTP 403 | **PASS** |
| 59 | `sec02_api_author_delete_permanent_forbidden` | API: Yazar kalıcı silme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 60 | `sec02_api_editor_delete_permanent_forbidden` | API: Editör kalıcı silme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 61 | `sec02_api_author_idor_show_draft_404` | API: Yazar başka yazarın taslağını ID ile sorgulama | HTTP 404 Not Found (IDOR) | HTTP 404 | **PASS** |
| 62 | `sec02_api_author_idor_show_draft_by_slug_404` | API: Yazar başka yazarın taslağını slug ile sorgulama | HTTP 404 Not Found (IDOR) | HTTP 404 | **PASS** |
| 63 | `sec02_api_author_list_drafts_scoped_to_self` | API: Yazar taslakları listelerken yalnızca kendi taslaklarını görme | Kendi taslaklarıyla sınırlı | Doğrulandı | **PASS** |
| 64 | `sec02_api_public_list_drafts_returns_published_only` | API: Genel/misafir taslak sorguladığında taslak ifşa edilmemesi | Yalnızca yayındaki içerikler döner | Doğrulandı | **PASS** |
| 65 | `sec02_api_write_token_cannot_bypass_other_locks` | API: Başka kullanıcının kilitli içeriğinde WRITE token bypass denemesi | Teaser döner, tam içerik sızmaz | Doğrulandı | **PASS** |
| 66 | `sec02_api_author_view_own_locked_post_unlocked` | API: Kendi kilitli içeriğini sorgulayan yazar | Tam içerik döner | Doğrulandı | **PASS** |
| 67 | `sec02_api_editor_publish_author_post_ok` | API: Editör yazarın incelemedeki yazısını yayınlama | HTTP 200 OK | HTTP 200 | **PASS** |
| 68 | `sec02_api_admin_delete_permanent_ok` | API: Yönetici `?force=1` ile kalıcı silme | HTTP 200 OK | HTTP 200 | **PASS** |
| 69 | `sec02_api_author_create_page_uppercase_forbidden` | API: Yazar büyük harfli `PAGE` tipi ile sayfa oluşturma | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 70 | `sec02_api_type_immutable_on_update` | API: Güncellemede yazı tipinin sayfa olarak mutasyonu engellenmeli | Tip değiştirilemez | Doğrulandı | **PASS** |
| 71 | `sec02_api_author_cross_translation_blocked` | API: Yazar başka yazarın taslağına `translate_from` ile bağlanma | Bağlantı temizlenir | Doğrulandı | **PASS** |
| 72 | `sec02_api_author_translation_group_injection_blocked` | API: Yazar başka yazarın taslağına `translation_group_id` ile bağlanma | Grup temizlenir | Doğrulandı | **PASS** |
| 73 | `sec02_api_author_mixed_group_draft_leak_blocked` | API: Yazar karma çeviri grubuna bağlanırken taslak sızıntısı | Karma gruba bağlanamaz, taslak sızmaz | Doğrulandı | **PASS** |
| 74 | `sec02_api_readonly_show_draft_404` | API: Read-only token ile taslak sorgulama | HTTP 404 Not Found | HTTP 404 | **PASS** |
| 75 | `sec02_api_author_create_taxonomy_forbidden` | API: Yazar taksonomi oluşturma | HTTP 403 Forbidden (`Editor+` gerekli) | HTTP 403 | **PASS** |
| 76 | `sec02_api_unauthorized_list_draft_comments_404` | API: Taslak yazı yorumlarını listeleme | HTTP 404 Not Found | HTTP 404 | **PASS** |
| 77 | `sec02_api_unauthorized_create_draft_comment_404` | API: Taslak yazıya yorum ekleme | HTTP 404 Not Found | HTTP 404 | **PASS** |
| 78 | `sec02_api_typo_status_returns_422` | API: Durum alanında yazım hatası | HTTP 422 Unprocessable Entity | HTTP 422 | **PASS** |
| 79 | `sec02_admin_author_login_ok` | Admin: Yazar oturum açma ve CSRF alma | Başarılı giriş | Doğrulandı | **PASS** |
| 80 | `sec02_admin_author_form_status_options` | Admin: Yazar oluşturma formunda durum seçenekleri | Yalnızca `draft` ve `pending_review` | Doğrulandı | **PASS** |
| 81 | `sec02_admin_author_store_publish_forbidden` | Admin: Yazar formdan `status=published` gönderme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 82 | `sec02_admin_author_store_draft_redirect` | Admin: Yazar formdan `status=draft` gönderme | HTTP 302/303 Redirect | HTTP 303 | **PASS** |
| 83 | `sec02_admin_author_idor_edit_forbidden` | Admin: Yazar başka yazarın düzenleme formuna erişim | HTTP 403 Forbidden (IDOR) | HTTP 403 | **PASS** |
| 84 | `sec02_admin_author_idor_update_forbidden` | Admin: Yazar başka yazarın yazısını güncelleme | HTTP 403 Forbidden (IDOR) | HTTP 403 | **PASS** |
| 85 | `sec02_admin_author_trash_published_forbidden` | Admin: Yazar yayındaki yazıyı çöpe atma | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 86 | `sec02_admin_author_delete_permanent_forbidden` | Admin: Yazar kalıcı silme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 87 | `sec02_admin_editor_login_ok` | Admin: Editör oturum açma | Başarılı giriş | Doğrulandı | **PASS** |
| 88 | `sec02_admin_editor_publish_redirect` | Admin: Editör incelemedeki yazıyı yayınlama | HTTP 302/303 Redirect | HTTP 303 | **PASS** |
| 89 | `sec02_admin_editor_trash_redirect` | Admin: Editör yazıyı çöpe taşıma | HTTP 302/303 Redirect | HTTP 303 | **PASS** |
| 90 | `sec02_admin_admin_login_ok` | Admin: Yönetici oturum açma | Başarılı giriş | Doğrulandı | **PASS** |
| 91 | `sec02_admin_admin_delete_permanent_redirect` | Admin: Yönetici kalıcı silme | HTTP 302/303 Redirect | HTTP 303 | **PASS** |
| 92 | `sec02_admin_author_update_published_forbidden` | Admin: Yazar yayındaki yazıyı güncelleme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 93 | `sec02_admin_author_restore_revision_published_forbidden` | Admin: Yazar yayındaki yazıda revizyon geri yükleme | HTTP 403 Forbidden | HTTP 403 | **PASS** |
| 94 | `sec02_admin_author_cross_translate_leak_prevented` | Admin: Yazar `?translate_from=5` formunda başlık sızmaması | Başlık sızmaz | Doğrulandı | **PASS** |
| 95 | `sec02_admin_author_translation_group_leak_blocked` | Admin: Yazar `translation_group_id=5` zerk ettiğinde sızıntı engeli | Kardeş taslak sızmaz | Doğrulandı | **PASS** |
| 96 | `sec02_admin_author_translate_null_does_not_mutate_source` | Admin: Yazar NULL gruplu admin yazısını çevirmeye kalktığında kaynak tahrif engeli | Kaynak satır tahrif edilmez | Doğrulandı | **PASS** |

---

## Birleşik Test Koşucusu Sonucu (`tools/test_runner.php --json`)

- `php_lint`: `159/159` dosya kontrol edildi, `0` hata (`duration_ms=51468.76`)
- `js_syntax`: `2/2` dosya (`public/assets/admin.js`, `public/assets/editor.js`), `0` hata
- `sbom_and_assets`: PASS (`4` varlık doğrulandı, dış paket `0`)
- `r00_01_acceptance`: `38/38` PASS
- `r00_02_baseline`: `14/14` rota smoke PASS, `home_cold_ttfb_ms=75.163`, `home_warm_p95_ttfb_ms=48.087`, `4/4` ekran görüntüsü
- `r00_03_safety_gates`: `63/63` PASS
- `r01_01_content_sanitization`: `69/69` PASS
- `r01_02_centralized_authorization`: `96/96` PASS
- **Sonuç:** `ok: true`, Çıkış kodu `0`.
