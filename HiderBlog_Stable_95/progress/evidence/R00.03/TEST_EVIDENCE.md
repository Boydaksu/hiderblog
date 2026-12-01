# Test kanıtı — R00.03

- **Date UTC:** 2026-11-29T08:34:52Z
- **Code baseline:** Yerel çalışma kopyası (`hiderblog2`, `R00.03` fail-closed güvenlik geçitleri + inceleme bulguları düzeltmesi sonrası; temiz release ZIP SHA-256 `d13be4b521cbd84a83116a7857faa16bc992efffff1ec94b8edc7a6e6704b2ba`, `162` dosya)
- **Fixture hash:** `tests/fixtures/synthetic_dataset.json` + izole temp SQLite üzerinde sentetik kilitli yazı (`kilitli-ozel-yazi`, `is_locked=1`, `excerpt=''`, `tldr_summary=''`), `read`/`write` API token'ları, `active_plugins=["example-plugin"]`, `webhooks_endpoints`, `mail_queue` (`status='pending', attempts=0`) ve `media_storage_driver='s3'`
- **Environment:** Windows 10/11, PHP 8.4.24 (CLI + `php -S`, `opcache=no`, `apcu=no`), SQLite 3.53.2, Node `v23.11.1`, Headless Google Chrome
- **Mock/Live:** Gerçek HTTP uç noktaları izole `php -S 127.0.0.1:<port>` üzerinde Anonim, Yazar (`fixture_author`), Yönetici (`fixture_admin`) oturumları ve Bearer token'larla test edildi; dış ağ çağrıları (GitHub, OpenAI/Gemini, S3, Webhook, IndexNow, Turnstile, SMTP) bloklu doğrulandı. MariaDB/MySQL, Apache/LiteSpeed/Nginx ve OPcache/APCu ortamları `SUPPORT_MATRIX.md` içinde `BLOCKED` işaretlidir.

## Çalıştırılan Komutlar ve Sonuçlar (Final Run)

| Test / Kontrol | Komut | Exit Code | Sonuç | Kanıt Dosyası |
|---|---|---:|---|---|
| R00.03 Güvenlik Geçitleri, Rol Smoke ve Veri Koruma Paketi | `php tests/r00_03_acceptance_test.php` | 0 | PASS (`63/63`: `7` bayrak envanteri, public mirror kapalı/temizlik, imzasız updater `503`, Safe Mode eklenti `403` + canlı `bootstrap.php` kanarya pozitif kontrolü, SSRF/dış HTTP/S3 upload `503`, WXR uyarı + veri koruma, webhook/IndexNow/newsletter `503` + `mail_queue` `pending` korunumu, kilitli `.md`/`Accept: text/markdown`/feed/API sızıntısız `403`/`no-store`, anonim/yazar/admin HTTP smoke) | `acceptance_test_output.json` |
| Birleşik Test Koşucusu (Full Cross-Regression) | `php tools/test_runner.php --json` | 0 | PASS (`php_lint`: `154/154`, `js_syntax`: `2/2`, `sbom_and_assets`: `4` asset PASS, `r00_01_acceptance`: `38/38`, `r00_02_baseline`: `14/14` smoke rota / `home_cold_ttfb_ms=54.326` / `home_warm_p95_ttfb_ms=48.944` / `peak_memory_mb=6` / `4` PNG, `r00_03_safety_gates`: `63/63`) | `test_runner_output.json` |
| Release ZIP Bütünlük ve İzin Kontrolü | `php tools/verify_release_zip.php --json` | 0 | PASS (`0` hata; POSIX `0750`/`0640`/`0755`/`0644`) | `release_secret_scan.json` |
| Temiz Release ZIP Secret Taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | 0 | PASS (`162` dosya, `0` bulgu) | `release_secret_scan.json` |

## Audit Trail (Bulunan ve Giderilen Hatalar)
1. **R00.03 ilk çalıştırmada tespit edilenler:**
   - `modules/wp_importer/WpWxrImporter.php` ve `core/MediaEngine.php` içinde `is_readable()` Windows PHP 8.4 AppContainer token'larında `false` döndürüyordu; `Core\Support\FilesystemProbe::isReadableFile()` ile giderildi.
   - `AiAdminController::testConnection()` / `generate()` outbound HTTP blok kontrolü eksik API anahtarı (`422`) hatasının önüne alındı; yapılandırılmamış durumda da tutarlı `503` dönüyor.
2. **Bağımsız Kod İncelemesi (Audit 1 FAIL -> Düzeltme -> Audit 2 PASS):**
   - **HIGH:** `MediaController::upload()` ve `destroy()` artık aktif S3/R2 modunda `SafetyDisabledException` / ön-kontrol yakalayıp `503` + `no-store` döndürüyor.
   - **MEDIUM:** `FeedGenerator::fetchPublishedPosts()` kilitli yazılarda `tldr_summary`/`excerpt` boşken ham gövde (`mb_substr(..., 0, 200)`) sızdırmayı bıraktı.
   - **MEDIUM:** Eklenti kanarya testi gerçek giriş noktası `plugins/example-plugin/bootstrap.php` üzerinden pozitif kontrolle doğrulandı.
   - **LOW:** `SafetyFlags::responseForException()` ile 4 admin controller'daki tekrarlanan `[Güvenlik Kısıtı` öneki kaldırıldı; `Cache::purgePublicMirror()` hem `App::boot()` hem `Cache::storePage()` başında çalıştırıldı; `RISKY_FLAGS_INVENTORY.md` ve `CONTRACT_MAPPING.md` 9 domain sözleşmesi + gerçek dosya adlarıyla güncellendi.

## Redaction Notu
Üretim `config.php`, canlı `storage/database.sqlite` ve canlı oturum dosyaları okunmamış/açığa çıkarılmamıştır; test token'ları ve oturum çerezleri izole geçici ortamdadır ve kanıtlarda sızdırılmamıştır.
