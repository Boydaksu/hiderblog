# ADR-0001 — Kaynak Kontrolü, Özel Çalışma Alanı ve Üretim Dağıtım Paketi Sınırı

- **Status:** accepted
- **Tarih, task, requirement, karar sahibi/onay:** 2026-11-29 UTC | `R00.01` | `SEC-05` | Geliştirme & Güvenlik Programı (ST95)
- **Bağlam ve eski kaynak kuralı:** Orijinal `hiderblog.zip` arşivi canlı `config.php`, `storage/database.sqlite`, `storage/sessions/sess_*.json`, analitik dedup dosyaları ve cron durum dosyalarını doğrudan proje kökü içinde taşımaktaydı. Eski talimatlarda kaynak kontrolü (`.gitignore`) ve temiz üretim paketi üretim sınırı (`allowlist` + `secret scan`) tanımlanmamıştı.
- **Alternatifler ve trade-off:**
  1. *Yerel `config.php` ve `storage/` dosyalarını çalışma alanından tamamen silmek:* Yerel geliştirme/test devamlılığını bozar ve mevcut kullanıcı verisinin kaybı riskini doğurur.
  2. *Yerel özel çalışma alanını koruyup `.gitignore` + `build/release-allowlist.json` + otomatik `secret_scan` ile kaynak kontrolü ve release sınırını sertleştirmek (seçilen):* Mevcut veriyi korur (önce AEAD şifreli yedek alınır), kaynak kontrolünün ve üretilen release ZIP'lerin hiçbir runtime veri/sır içermemesini makine doğrulamalı olarak garanti eder.
- **Karar ve gerekçe:**
  - `.gitignore` ile `config.php`, `storage/*` (`.htaccess` ve alt dizin `.gitkeep` dosyaları hariç), `public/uploads/*` (`.gitkeep` hariç), `public/cache/`, `.local-private/`, `dist/` ve `*.sqlite`/`*.hbenc`/`*.key` dosyaları kaynak kontrolünden ayrılmıştır.
  - `build/release-allowlist.json` yalnızca üretimde çalışması gereken kod ve iskelet dosyalarını (`core/`, `modules/`, `plugins/example-plugin/`, `themes/`, `public/` varlıkları, boş `storage/` iskeleti, `config.example.php`, `cron.php`, `install.php`) izinli sayar; `HiderBlog_Stable_95/`, eski `00..07_*.md` / `PROGRESS_TRACKER.json`, `tools/`, `tests/`, `build/`, `dist/`, `.local-private/` ve tüm runtime dosyaları dışlar.
  - Üretim kurulum bağımlılığı sıfır korunur; `tools/` altındaki paketleme ve tarama araçları yalnızca geliştirme/CI/release oluşturma zamanında çalışır (`ST95_MASTER_RULES.md` ile uyumlu).
  - Mevcut runtime verilerinin ön-stabilizasyon yedeği `.local-private/backups/r00_01_pre_stabilization_runtime.hbenc` içine XChaCha20-Poly1305 ile şifrelenerek alınır; anahtar repo dışında saklanır.
- **Backwards compatibility / rollback:** Mevcut çalışma ortamındaki `config.php` ve `storage/database.sqlite` yerinde korunduğu için uygulama yerel davranışında kırılma olmaz; geri dönüş gerekirse eklenen `.gitignore`, `build/`, `tools/`, `tests/` kaldırılabilir ve şifreli yedekten birebir geri yükleme yapılabilir.
- **Test ve kabul:** `php tests/r00_01_acceptance_test.php` (34/34), `php tools/verify_release_zip.php --json`, `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` ile doğrulandı.
- **Açık risk ve takip işi:**
  - Paylaşılmış eski arşivdeki sırların (`app_key`, `indexnow_key`, `cron_secret_token`, kullanıcı parolası, oturumlar) döndürülmesi kullanıcı onayına bağlıdır (`ROTATION_CHECKLIST.md`).
  - `public/uploads/` ve `public/` altında PHP çalıştırma engeli / web kökü izolasyonu `R01.06` (`SEC-06`) kapsamında ele alınacaktır.
  - Tam sürüm SHA-256 manifest + Ed25519 imza doğrulaması `R02.03` ve `R02.04` (`SEC-08`) kapsamındadır.
