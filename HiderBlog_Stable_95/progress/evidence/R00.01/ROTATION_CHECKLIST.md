# Gizli Bilgi Rotasyon ve Oturum İptal Listesi — R00.01 (SEC-05)

> [!WARNING]
> Orijinal `hiderblog.zip` arşivi daha önce paylaşılmış veya dış ortamlara taşınmış ise aşağıdaki anahtar, token ve oturumların **tamamı** ele geçirilmiş kabul edilmeli ve kullanıcı/sistem yöneticisi tarafından döndürülmelidir. ST95 kuralları gereği izinsiz üretim rotasyonu yapılmamıştır.

## Tespit Edilen Paylaşılmış Runtime Sırları ve Oturumlar (Değerler Gizlenmiştir)

| Kaynak | Anahtar / Alan | Durum | Önerilen Aksiyon |
|---|---|---|---|
| `config.php` | `security.app_key` (64 karakter) | Mevcut, boş değil | Yeni rastgele 64-hex (256-bit) anahtar üret ve değiştir (`R01.05` SecretVault geçişi öncesi/sırasında) |
| `config.php` | `security.admin_path` (12 karakter) | Mevcut, boş değil | Gerekirse yeni özel admin yolu belirle (ek savunma; auth yerine geçmez) |
| `config.php` | `seo.indexnow_key` (32 karakter) | Mevcut, boş değil | Yeni IndexNow anahtarı üret ve web kökündeki anahtar doğrulama dosyasını güncelle |
| `config.php` | `db.sqlite_path` | Eski ortam mutlak yolu içeriyor | Yerel kurulumda geçerli çalışma dizini veya göreli/doğru yola güncelle |
| `storage/database.sqlite` (`settings`) | `cron_secret_token` | Mevcut | Yeni rastgele token ile değiştir ve crontab/CLI dışındaki kullanımını kaldır |
| `storage/database.sqlite` (`settings`) | `indexnow_key` | Mevcut | `config.php` ile eşzamanlı olarak döndür |
| `storage/database.sqlite` (`users`) | 1 kayıt (`password_hash`) | Mevcut | İlgili yönetici hesabının parolasını değiştir; 2FA (TOTP) etkin değil (`users with totp: 0`), `R01.05` sonrası 2FA etkinleştir |
| `storage/sessions/` | 2 adet aktif/kayıtlı oturum dosyası (`sess_bf6b5b64...`, `sess_f1ab10d1...`) | Mevcut | Tüm oturum dosyalarını silerek mevcut oturumları geçersiz kıl (`storage/sessions/sess_*.json`) |
| `storage/cache/` | `analytics/2026-11-28/*.u`, `cron_state.json`, `cron.lock` | Mevcut | Temiz ortama geçerken önbellek ve lock dosyalarını temizle |

## Şifreli Ön-Stabilizasyon Yedeği
- Yol: `.local-private/backups/r00_01_pre_stabilization_runtime.hbenc` (AEAD XChaCha20-Poly1305, SHA-256: `04308a94fda255a9f321cbe281070f2ac63bd5af18c7fc2e8541f0f7f16743d7`)
- Anahtar: Repo ve ST95 raporları dışında, kullanıcı yerel çalışma ortamında saklanmıştır (`C:/Users/alici/.gemini/antigravity/brain/ce7a01a9-9b7d-46b0-8f00-3b59d77147a7/scratch/r00_01_backup.key`).
- Bu yedek dosyası `.gitignore` ve `build/release-allowlist.json` tarafından kaynak kontrolünden ve üretim release paketinden dışlanmıştır.
