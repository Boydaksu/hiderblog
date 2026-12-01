# Test Kanıtı ve Kabul Matrisi — ST95 R01.05

- **Alt Faz:** `R01.05` — Oturum, 2FA, kurtarma ve secret vault (`SEC-09`, `SEC-12`)
- **Tarih UTC:** 2026-12-01T08:35:20Z
- **Temiz Release Paketi:** `dist/hiderblog-release-clean.zip`
  - **Dosya Sayısı:** 179
  - **Boyut:** 536,890 bayt
  - **SHA-256:** `970cffec3c9566cb0d85437a573f7a0103ea74006748073caa84bcb754e0540c`
  - **Secret Scan:** 0 bulgu (PASS)

---

## 1. Test Koşucu Özet Tablosu (`tools/test_runner.php --json`)

| Süit Adı | Kapsam / Test Sayısı | Sonuç | Süre (ms) |
| :--- | :--- | :--- | :--- |
| `php_lint` | 174 PHP dosyası | **PASS (0 hata)** | 62934 |
| `js_syntax` | 2 JS dosyası | **PASS (0 hata)** | - |
| `sbom_and_assets` | 4 statik varlık manifestosu | **PASS** | 550 |
| `r00_01_acceptance` | 38/38 assertion | **PASS** | 3665 |
| `r00_02_baseline` | 14/14 smoke rotası (0 hata) | **PASS** | 7850 |
| `r00_03_safety_gates` | 63/63 assertion | **PASS** | 4734 |
| `r01_01_content_sanitization` | 69/69 assertion | **PASS** | 2462 |
| `r01_02_centralized_authorization` | 96/96 assertion | **PASS** | 5646 |
| `r01_03_single_access_policy` | 76/76 assertion | **PASS** | 3058 |
| `r01_04_safe_http_client` | 67/67 assertion | **PASS** | 1916 |
| `r01_05_secret_vault_and_auth` | 56/56 assertion | **PASS** | 4386 |

---

## 2. R01.05 Kabul Testi Kapsamı (`tests/r01_05_acceptance_test.php` — 56/56 PASS)

1. **`SecretVault` & Fail-Closed Anahtar Yönetimi (16 assertion):**
   - Boş/zayıf `security.app_key` ile kurulu production `App::boot()` ve `SecretVault::encrypt()` fail-closed hata fırlatır.
   - HKDF amaç ayrımı + AES-256-GCM AAD ile çapraz amaç şifre çözme ve kurcalanmış veri reddedilir.
   - `k1 -> k2` key rotation eski anahtarı kayıpsız okur, yükseltir (`sv:v1:k2:`), kaldırılmış `k1` anahtarını reddeder.
   - `SecretVault::mask` ve `SecretVault::sanitizeForLog` gizli alanları `[REDACTED]` maskeler.
2. **Modül & Çekirdek Entegrasyonu ve Şifreli Yedek (9 assertion):**
   - `AiAssistant`, `NewsletterManager`, `WebhookDispatcher`, `S3StorageClient`, `Updater`, `MaintenanceMode` tümü `sv:v1:k1:` AEAD zarfıyla şifreler.
   - `BackupManager::createEncryptedBackup()` XChaCha20-Poly1305 `.hbenc` üretir, düz ZIP'i siler ve `decryptBackupArchive()` ile kayıpsız geri açılır.
3. **TOTP AEAD, Replay Engeli & Hashlenmiş Kurtarma Kodları (12 assertion):**
   - `users.totp_secret` DB'de şifreli (`sv:v1:`) saklanır; kurulum kodunun veya daha eski adımın hemen tekrar kullanılması (replay) reddedilir.
   - 8 kurtarma kodu yalnızca `$2y$` Bcrypt hashleriyle saklanır; her kod tek kullanımlık tüketilir ve 2. deneme reddedilir.
4. **Şifre Sıfırlama, Oturum İptali & `TransactionalMailer` (7 assertion):**
   - CSPRNG sıfırlama tokenı yalnızca HMAC hash olarak saklanır, yanlış/tekrar kullanım reddedilir, başarılı sıfırlama sonrası tüm aktif kullanıcı oturumları (`auth_epoch` + `sess_*.json`) iptal edilir.
5. **3 Boyutlu Throttle, Trusted Proxy & Paralel Atomik Limiter (6 assertion):**
   - Farklı IP'lerden aynı hesaba, aynı IP'den farklı hesaplara ve global flood eşiğine karşı engelleme çalışır.
   - Trusted proxy sağdan sola IP çözümlemesi sahte `X-Forwarded-For` ve `*` wildcard girişimlerini reddeder.
   - 10 paralel çocuk PHP süreci eşzamanlı `hitRateLimit` çağrısı yaptığında kilit (`flock`) sayesinde 0 sayaç kaybı (`attempts=10`) doğrulanır.
6. **Canlı HTTP Sunucusu — Step-Up Re-Authentication (6 assertion):**
   - Süresi dolmuş `_stepup_at` oturumunda `backups/create`, `api-tokens` oluşturma ve `security/2fa/disable` HTTP `403 step_up_required` ile reddedilir; geçerli kimlik doğrulaması verilince işlem onaylanır (`201 Created`).
