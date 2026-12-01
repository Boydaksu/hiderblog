# Test Kanıtı — R01.08 (`SEC-07`, `PERF-01`)

- **Tarih UTC:** 2026-12-01T10:46:07Z
- **Durum:** `passed` (`accepted`)

## Koşturulan Testler ve Sonuçlar

| Test / Doğrulama | Komut | Sonuç | Özet | Artifact |
| :--- | :--- | :--- | :--- | :--- |
| R01.08 Kabul & Negatif Paketi | `php tests/r01_08_acceptance_test.php` | `0` / PASS | `22/22` kontrol geçti (`cache.public_mirror=false` varsayılanı, `/cache/` doğrudan HTTP `403`, `.htaccess` & Nginx disk-bypass yasağı, boot'ta kalıntı mirror temizliği, birleşik `CachePolicy`, host/şema izolasyonu, `Vary: Cookie` & `no-store` koruması, TTL expiry, bakım `503` önceliği, HIT/MISS güvenlik başlığı paritesi, bounded pseudo-cron `maxJobs=2` & süre bütçesi, `HIT + terminate` pseudo-cron tetiklemesi, sıfır trafik health uyarısı + yönetim paneli afişi, gerçek CLI `cron.php` çalıştırması) | [acceptance_test_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.08/acceptance_test_output.json) |
| Birleşik ST95 Test Koşucusu | `php tools/test_runner.php --json` | `0` / PASS | `14/14` süit PASS (`php_lint`: `181/181`, `js_syntax`: `2/2`, `sbom_and_assets`: `4` varlık, `r00_01`: `38/38`, `r00_02`: `14/14` smoke + 4 Chrome ekran görüntüsü, `r00_03`: `63/63`, `r01_01`: `69/69`, `r01_02`: `96/96`, `r01_03`: `76/76`, `r01_04`: `67/67`, `r01_05`: `56/56`, `r01_06`: `28/28`, `r01_07`: `22/22`, `r01_08`: `22/22`) | [test_runner_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.08/test_runner_output.json) |
| Temiz Release Paketleme & Doğrulama | `php tools/verify_release_zip.php --json` | `0` / PASS | `dist/hiderblog-release-clean.zip` (`188` dosya, `561.337` bayt, SHA-256 `c3c9a445803d64cdeecb9378481acfa41e90ef403b1cbe1da4e38e39f94908b5`, `0` hata) | [release_verify.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.08/release_verify.json) |
| Release Secret & Runtime Taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | `0` / PASS | `188` dosya tarandı, `0` bulgu | [release_secret_scan.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.08/release_secret_scan.json) |

## Kapsam Dışı / Blockers

- Apache/LiteSpeed ve Nginx canlı sunucu sanal konak kuralları sandbox içinde daemon başlatılmadığı için `SUPPORT_MATRIX.md` içinde `BLOCKED` olarak korunur; üretim öncesinde staging/vhost profilinde doğrulanmalıdır.
