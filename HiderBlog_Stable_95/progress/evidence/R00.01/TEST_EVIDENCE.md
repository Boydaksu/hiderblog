# Test kanıtı — R00.01 (SEC-05)

- **Date UTC:** 2026-11-29T07:06:00Z
- **Code baseline:** Extracted workspace `hiderblog2` (tracker baseline archive SHA-256 `26d9bef1a183d941c0637d116dfbcc97257741154a097d713828ac45916066c2`); baseline inventory at `HiderBlog_Stable_95/progress/evidence/R00.01/baseline_hash_inventory.json`
- **Fixture hash:** Synthetic dataset `tests/fixtures/synthetic_dataset.json` (zero PII, `@example.invalid` only)
- **Environment:** Windows, PHP 8.4.24 (CLI, NTS VC2022 x64; extensions: `pdo_sqlite`, `pdo_mysql`, `sqlite3`, `sodium`, `zip`, `openssl`, `mbstring`, `gd`, `imagick`, `curl`, `dom`), Python 3.13.15
- **Mock/Live:** Local isolated CLI + isolated SQLite temp DB + local built release ZIP (`dist/hiderblog-release-clean.zip`). No live server, remote network, or production DB mutation.

## Çalıştırılan Komutlar ve Sonuçlar (Final Run)

| Test / Kontrol | Komut | Exit Code | Sonuç | Kanıt Dosyası |
|---|---|---:|---|---|
| Baseline PHP lint (mevcut 141 PHP dosyası) | `php -l` (loop across workspace PHP files) | 0 | PASS (0 syntax errors) | `baseline_hash_inventory.json` |
| Yeni/güncel R00.01 araç/test PHP lint | `php -l tools/lib/ReleaseSupport.php; php -l tools/secret_scan.php; php -l tools/build_clean_release.php; php -l tools/verify_release_zip.php; php -l tests/fixtures/synthetic_seed.php; php -l tests/r00_01_acceptance_test.php` | 0 | PASS (0 syntax errors) | `acceptance_test_output.json` |
| R00.01 Kabul & Negatif Test Paketi (38 assertion) | `php tests/r00_01_acceptance_test.php` | 0 | PASS (38/38 passed, 0 failed) | `acceptance_test_output.json` |
| Temiz Release ZIP Doğrulama (Allowlist + İzinler + Clean Boot) | `php tools/verify_release_zip.php --json` | 0 | PASS (`errors: []`, storage dirs `0750`, standard dirs `0755`, `.htaccess` `0640`, standard files `0644`, clean `Config::fromFile()` uninstalled boot) | `release_verify.json` |
| Temiz Release Secret Taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | 0 | PASS (159 dosya tarandı, 0 bulgu) | `release_secret_scan.json` |
| Çalışma Alanı Kaynak Modu Secret Taraması (Yeniden Üretim Kanıtı) | `php tools/secret_scan.php --target=. --mode=source --json` | 1 | EXPECTED FAIL (runtime maruziyeti bulguları: `config.php`, `storage/database.sqlite*`, `storage/sessions/sess_*`, `storage/cache/*`) | `workspace_secret_scan.json` |
| Tracker Yapısal Doğrulama | `python HiderBlog_Stable_95/ST95_validate_tracker.py` | 0 | PASS (54 tasks, 85 requirements) | CLI output |

## Önceki Başarısız / İnceleme Bulguları Audit Trail
- **İlk deneme (31/34):** `core/Config.php` case-insensitive eşleşme, `.gitignore` üst dizin mirası, ZIP dizin regex'i ve Windows `exec` çift tırnak kaçışı yakalanıp düzeltildi (34/34 PASS).
- **Bağımsız Kod İncelemesi (Verdict: FAIL -> Düzeltildi):**
  1. `[HIGH]` `synthetic_seed.php`: Göreli / `..` yollarıyla `storage/database.sqlite` koruma atlaması riski -> `hb_canonicalize_path()` ve `storage/` önek engeli + 5 negatif yol testi eklendi.
  2. `[MEDIUM]` `verify_release_zip.php`: Yalnız denylist yerine sıkı `ReleaseSupport::isAllowlisted()` ve tüm dosya/dizin izin kontrolleri eklendi.
  3. `[MEDIUM]` `ReleaseSupport.php`: `tests/` muafiyeti kaldırıldı; `storage/sessions/(?!\.gitkeep$)` ve `storage/cache/(?!\.gitkeep$)`, `.env.*`, `desktop.ini`, `\0` ve Windows drive prefix kontrolleri eklendi.
  4. `[LOW]` `r00_01_acceptance_test.php`: `proc_open([PHP_BINARY, ...])` ile Windows-güvenli alt süreç çağrısına geçildi.
- Düzeltmeler sonrasında tüm testler yeniden koşturuldu ve **38/38 PASS** elde edildi.

## Redaction Notu
Hiçbir test kanıtında gerçek `app_key`, `indexnow_key`, `cron_secret_token`, parola hash'i, oturum içeriği veya kişisel veri yer almamaktadır.
