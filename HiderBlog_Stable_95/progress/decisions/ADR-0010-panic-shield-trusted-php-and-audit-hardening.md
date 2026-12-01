# ADR-0010: Güvenilir PHP Eklenti Modeli, Acil Safe Mode ve Denetim Günlüğü Sertleştirmesi

- **Durum:** Kabul edildi (`R01.07`)
- **Tarih:** 2026-12-01
- **İlişkili Gereksinimler:** `SEC-15`, `DATA-09`

## Bağlam

1. **Eklenti yürütme modeli ve Panic Shield (`SEC-15`):** `PluginManager::bootPlugins()` eklenti giriş dosyalarını aynı PHP sürecinde `require` ile çalıştırıyordu; arayüzde/kodda sandbox benzeri izolasyon algısı oluşabiliyordu. Aktivasyon aşamasında migration veya entry hatasında tam rollback ve bütünlük drift kontrolü bulunmuyordu; fatal hatalarda yalnızca plugin dosya yoluna bakıldığından `core/` içinde tetiklenen plugin kaynaklı fatal/zaman aşımı hataları yakalanamıyordu.
2. **Denetim günlüğü kapsamı, korelasyon ve redaction (`DATA-09`):** `Auth::recordAudit()` gizli veri maskelemesi uygularken `AuditLogger::record()` ve `ApiV1Controller::recordApiAudit()` doğrudan `audit_logs` insert yapıyor ve maskeleme uygulamıyordu; `api_token.revoke`, `api_token.delete`, `plugin.safe_mode_toggled` ve `plugin.panic_dismissed` gibi olaylar eksikti; çapraz istek korelasyon ID'si ve harici append-only JSONL sink yoktu.

## Karar

1. **Güvenilir PHP Modeli & Hata Kurtarma (`PluginManager`, `PluginManifest`):**
   - Eklentilerin aynı süreçte çalışan **güvenilir PHP kodu** olduğu (OS/PHP sandbox olmadığı) kod ve Yönetim Paneli metinlerinde açıkça beyan edildi; `safety.allow_unverified_plugins` varsayılan `false` (R07 imzalı eklenti kontratına kadar kapalı) korundu.
   - `storage/.safe_mode` ve `HIDERBLOG_SAFE_MODE=1` ile `bootPlugins()` öncesi acil Safe Mode kill-switch + Yönetim Paneli toggle (`POST /plugins/safe-mode`) eklendi.
   - `activate()` içine SQLite transaction + `active_plugins`/`plugin_migrated_*`/`plugin_hash_*` telafi rollback'i ve karantina eklendi; `bootPlugins()` içinde SHA-256 drift kontrolü, `security.plugin_boot_timeout_ms` bütçe denetimi ve `currentlyBootingSlug` tabanlı `shutdown` fatal kurtarma mekanizması kuruldu.
2. **Tekil Denetim Yazıcısı, Korelasyon ID ve Sır Maskeleme (`AuditLogger`):**
   - `Auth::recordAudit()` ve `ApiV1Controller::recordApiAudit()` tekil `AuditLogger::record()` üzerine birleştirildi; tüm kayıt ve dışa aktarım (`CSV`/`JSON`) satırlarına `SecretVault::sanitizeForLog()` + satır içi desen maskelemesi (`Bearer`, `sk-`, `ghp_`, `AIza`, `AKIA`, URL parola) uygulandı.
   - `core/Database/schema.sql` ve `r01_07_audit_correlation_id.sql` ile `audit_logs.correlation_id` sütunu eklendi; `Request::$correlationId` (`X-Correlation-ID`) tüm HTTP yanıtlarına ve denetim kayıtlarına bağlandı.
   - `AuditLogger::policyMetadata()` ve Denetim Paneli aracılığıyla veritabanı kayıtlarının WORM olmadığı, uygulama katmanında append-only politika uygulandığı ve opsiyonel `security.audit_sink_path` harici JSONL sink desteği beyan edildi.

## Sonuçlar

- Tam `R01.07` kabul testi (`20/20` PASS) ile acil Safe Mode, migration/entry rollback, hash drift karantinası, slow boot bütçesi, alt-süreç fatal recovery, sır maskeleme, korelasyon izleme ve RBAC kontrolleri doğrulandı.
- Kriptografik eklenti imzalama/dağıtım sözleşmesi planlandığı üzere `R07` kapsamında kalır.

## Referanslar

- `core/PluginManager.php`, `core/Plugins/PluginManifest.php`, `core/Controllers/Admin/PluginAdminController.php`
- `core/Security/AuditLogger.php`, `core/Database/migrations/r01_07_audit_correlation_id.sql`, `core/Controllers/Admin/AuditAdminController.php`
- `tests/r01_07_acceptance_test.php`
