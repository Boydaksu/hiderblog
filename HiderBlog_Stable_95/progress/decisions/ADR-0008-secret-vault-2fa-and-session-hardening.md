# ADR-0008: Merkezi AEAD `SecretVault`, 2FA Replay Engeli ve Step-Up Doğrulaması

- **Durum:** Accepted
- **Tarih:** 2026-12-01
- **Bağlam:** ST95 R01.05 (`SEC-09`, `SEC-12`)
- **İlişkili Görevler:** `R01.05`, `R01.04`, `R01.02`
- **Etkilenen Dosyalar:**
  - `core/Security/SecretVault.php`
  - `core/Security/SecretVaultException.php`
  - `core/Security/TransactionalMailer.php`
  - `core/Auth/PasswordResetService.php`
  - `core/Security/Totp.php`
  - `core/Security.php`
  - `core/Auth.php`
  - `core/Request.php`
  - `core/App.php`
  - `core/Config.php`
  - `config.example.php`
  - `core/Installer.php`
  - `core/BackupManager.php`
  - `core/MaintenanceMode.php`
  - `core/Media/S3StorageClient.php`
  - `core/Updater.php`
  - `core/Controllers/Admin/{AuthController,SecurityAdminController,BackupAdminController,UpdaterAdminController,ApiAdminController}.php`
  - `core/Admin/AdminRoutes.php`
  - `modules/ai_assistant/AiAssistant.php`
  - `modules/newsletter/NewsletterManager.php`
  - `modules/webhooks/WebhookDispatcher.php`
  - `core/Database/schema.sql` & `core/Database/migrations/r01_05_totp_secret_column.sql`

---

## 1. Bağlam ve Problem Tanımı

ST95 kaynak denetimi iki ilişkili güvenlik eksiğini ortaya koymuştur:
1. **SEC-12 (Anahtar & Secret Yönetimi):** `Config` içinde boş `app_key` varsayılanı kurulmuş production sistemlerde boot'u durdurmuyordu; `MaintenanceMode`, `AiAssistant`, `NewsletterManager`, `WebhookDispatcher`, `S3StorageClient` ve `Updater` ayrı şifreleme yardımcılarına ve sabit fallback anahtar dizgilerine sahipti. Key ID/rotasyon desteği, log/audit maskelemesi ve fail-closed AEAD hata davranışı eksikti.
2. **SEC-09 (Oturum, 2FA, Kurtarma & Step-Up):** `Security::enableUserTotp()` TOTP gizli anahtarını DB'de düz metin (`VARCHAR(64)`) saklıyor, `verifyUserTotp()` aynı 30s zaman adımındaki kod tekrarlarını (replay) engellemiyordu. Hashlenmiş tek kullanımlık kurtarma kodları, şifre sıfırlama/oturum iptali (`auth_epoch`), kritik eylemler için yeniden doğrulama (step-up), 3 boyutlu (IP+hesap+global) kademeli kilitleme ve paralel süreçlerde kilitli (`flock`) atomik sayaç güncellemeleri eksikti.

---

## 2. Alınan Mimari Kararlar

### 2.1. Tekil `SecretVault` ve Fail-Closed Üretim Boot Kuralı
- `Core\Security\SecretVault` tüm gizli anahtar şifrelemelerinin tek sahibidir:
  - **HKDF Amaç İzolasyonu:** `hash_hkdf('sha256', $masterKey, 32, "hiderblog:sv:v1:{$purpose}:{$keyId}")` ile her domain (`totp_secret`, `ai_api_key`, `newsletter_secret`, `webhook_secret`, `s3_secret_key`, `updater_github_token`, `maintenance_preview`, `backup_archive`) kriptografik olarak ayrılmış alt anahtar kullanır.
  - **Sürümlü AEAD Zarfı (`sv:v1:{keyId}:{b64}`):** AES-256-GCM ve `"{$purpose}|{$keyId}"` AAD bağlamasıyla kurcalamaya ve çapraz amaç kullanımına karşı korumalıdır.
  - **Kayıpsız Anahtar Rotasyonu:** `security.app_key_id` + `security.previous_app_keys` üzerinden eski anahtarla çözülen veriler `rotate()` ile aktif `keyId`'ye kayıpsız yükseltilir; kaldırılmış `keyId` fail-closed reddedilir.
  - **Üretim Boot & Eksik Anahtar Engeli:** Kurulu production ortamda (`app.env === 'production'` && `config->loadedFromFile`) `security.app_key` boş/zayıfsa `App::boot()` `SecretVaultException` fırlatarak sistemi başlatmaz. Sabit fallback anahtarları tüm modüllerden kaldırılmıştır.
  - **Maskeleme & Config İzinleri & Şifreli Yedek:** `SecretVault::sanitizeForLog()` `Auth::recordAudit()` içine bağlandı; `Installer::writeConfigFile()` `0600` izin uygular; `BackupManager::createEncryptedBackup()` `SecretVault::encryptBinary()` (XChaCha20-Poly1305) ile yedekleri şifreler.

### 2.2. TOTP AEAD, Replay Engeli & Hashlenmiş Kurtarma Kodları
- `users.totp_secret` sütunu MySQL uyumu için `VARCHAR(512)` olarak genişletildi (`schema.sql` + `r01_05_totp_secret_column.sql`).
- `Security::enableUserTotp()` gizli anahtarı `SecretVault::encrypt(..., 'totp_secret')` ile şifreler ve doğrulama adımını kaydeder.
- `Totp::verifyCodeWithStep()` + `Security::verifyUserTotp()` son kullanılan zaman adımından küçük veya eşit (`$step <= $lastUsedStep`) kodları replay olarak reddeder.
- `Security::generateTotpRecoveryCodes()` 8 adet tek kullanımlık kod üretir ve yalnızca `password_hash` (Bcrypt) özetlerini saklar; kullanım sonrası atomik olarak tüketir.

### 2.3. Oturum İptali, Kurtarma, Step-Up & Paralel Atomik Limiter
- `Auth::revokeAllUserSessions()` `auth_epoch_u_{id}` nesil sayacını artırır ve diskteki aktif `sess_*.json` dosyalarını siler; `PasswordResetService` başarılı sıfırlama sonrası tüm oturumları anında düşürür.
- `Auth::enforceStepUp()` (`hasRecentStepUp` + `confirmStepUp`): 2FA kapatma, kurtarma kodu yenileme, yedekleme, çekirdek güncelleme ve API token işlemlerinde son 10 dakika içinde doğrulanmış şifre/TOTP gerektirir (yoksa `403 step_up_required`).
- `Security::hitLoginThrottle()` / `checkLoginThrottle()` IP + hesap + global 3 boyutlu kilitleme uygular ve `mutateRateState()` içinde `flock($fp, LOCK_EX)` kullanarak paralel isteklerde sayaç kaybını engeller.
- `Request::ip` trusted proxy çözümlemesi sağdan sola tarama yapar ve güvensiz `*` wildcard'ı reddeder.
