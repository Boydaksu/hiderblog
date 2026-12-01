# Test kanıtı — R00.02 (PUB-01)

- **Date UTC:** 2026-11-29T08:00:39Z
- **Code baseline:** Yerel çalışma kopyası (`hiderblog2`, `R00.01` accepted sonrası + `Core\Support\FilesystemProbe` Windows taşınabilirlik yaması)
- **Fixture hash:** `tests/fixtures/synthetic_dataset.json` + 100-yazılık sentetik ölçek fixture'ı (`storage/fixture_100.sqlite`, izole temp dizin içinde)
- **Environment:** Windows 10/11 (`10.0.26300`), PHP 8.4.24 (CLI + built-in `php -S`, `memory_limit=128M`, `opcache=no`, `apcu=no`), SQLite 3.53.2, Node `v23.11.1`, Headless Google Chrome
- **Mock/Live:** İzole geçici sunucu (`php -S 127.0.0.1:<port>`), izole SQLite DB'ler, gerçek tarayıcı ekran görüntüleri (`chrome.exe --headless=new`); canlı dış ağ / MariaDB / Apache / Nginx testi yok (`SUPPORT_MATRIX.md` içinde `BLOCKED` işaretli).

## Çalıştırılan Komutlar ve Sonuçlar (Final Run)

| Test / Kontrol | Komut | Exit Code | Sonuç | Kanıt Dosyası |
|---|---|---:|---|---|
| Eski 36 alt faz envanteri üretimi & çapraz kontrol | `php tools/generate_legacy_inventory.php` | 0 | PASS (36 alt faz ve tüm dosya/task/req ID eşleşmeleri doğrulandı) | `legacy_subphase_inventory.json` |
| SBOM ve asset manifest üretimi | `php tools/generate_sbom_and_assets.php --json` | 0 | PASS (4 asset SHA-256 + gzip boyutları, 0 harici runtime paket) | `sbom_assets_generation.json`, `build/sbom.json`, `build/asset-manifest.json` |
| Birleşik Test Koşucusu (`php_lint`, `js_syntax`, `sbom_and_assets`, `r00_01_acceptance`, `r00_02_baseline`) | `php tools/test_runner.php --json` | 0 | PASS (`php_lint`: 151/151, `js_syntax`: 2/2, `sbom_and_assets`: PASS, `r00_01`: 38/38, `r00_02`: 14/14 smoke rota, `home_cold_ttfb_ms=47.858`, `home_warm_p95_ttfb_ms=47.328`, `peak_memory_mb=6`, 4/4 ekran görüntüsü) | `test_runner_output.json`, `baseline_metrics.json`, `screenshots/*.png` |
| Güncel temiz release ZIP secret taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | 0 | PASS (0 bulgu) | `release_secret_scan.json` |
| Tracker yapısal doğrulama | `python HiderBlog_Stable_95/ST95_validate_tracker.py` | 0 | PASS (54 tasks, 85 requirements) | CLI output |

## Önceki Başarısız / İnceleme Bulguları Audit Trail
1. **İlk `r00_02_baseline_suite.php` çalıştırması:**
   - Sandbox `HTTP_PROXY` ortam değişkeni `127.0.0.1` isteklerini yakalayıp `400` döndürüyordu (`CURLOPT_NOPROXY => '*'` ve `--no-proxy-server` ile izole loopback test edildi).
   - Windows PHP 8.4'te `is_readable()` fonksiyonunun okunabilir dosyalarda `false` döndürdüğü ve `Config::fromFile()`/`ThemeManager` zincirini `/install.php`'ye düşürdüğü keşfedildi (`Core\Support\FilesystemProbe` ile çözüldü).
   - `php -S` stderr pipe buffer deadlock'ı log dosyası yönlendirmesi ile, PHP 8.4 curl cookie jar flush gecikmesi `unset($chLoginGet)` ile çözüldü.
2. **Bağımsız Kod İncelemesi (Verdict: FAIL -> Düzeltildi -> Re-Review PASS):**
   - `tests/r00_02_baseline_suite.php` içinde `try` bloğunda `exit()` çağrısının `finally` temizliğini atladığı (`php -S` süreç ve temp dizin sızıntısı) tespit edilip düzeltildi (`$exitCode` + `try/finally` sonrası `exit`).
   - `generate_sbom_and_assets.php --verify`, `generate_legacy_inventory.php` çapraz kontrol ve `test_runner.php --only` doğrulaması sıkılaştırıldı.

## Redaction Notu
Hiçbir kanıt dosyasında üretim `config.php` sırrı, gerçek parola hash'i, oturum verisi veya kişisel veri bulunmamaktadır; test oturumu çerez değerleri `cookie_names` olarak anonimleştirilmiştir.
