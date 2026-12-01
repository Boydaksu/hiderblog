# Test Kanıtı — R01.06 (`SEC-06`, `SEC-10`)

- **Tarih UTC:** 2026-12-01T09:04:02Z
- **Durum:** `passed` (`accepted`)

## Koşturulan Testler ve Sonuçlar

| Test / Doğrulama | Komut | Sonuç | Özet | Artifact |
| :--- | :--- | :--- | :--- | :--- |
| R01.06 Kabul & Negatif Paketi | `php tests/r01_06_acceptance_test.php` | `0` / PASS | `28/28` kontrol geçti (`standard_public`, `cpanel_sibling`, `env_override`, one-time token, `.installed.lock`, canlı `php -S` probe `403`, cache HIT parity, report-only→enforce, host allowlist, HTTPS admin, localhost spoof reddi) | [acceptance_test_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.06/acceptance_test_output.json) |
| Birleşik ST95 Test Koşucusu | `php tools/test_runner.php --json` | `0` / PASS | `12/12` süit PASS (`php_lint`: `179/179`, `js_syntax`: `2/2`, `sbom_and_assets`: PASS, `r00_01`: `38/38`, `r00_02`: `14/14` smoke, `r00_03`: `63/63`, `r01_01`: `69/69`, `r01_02`: `96/96`, `r01_03`: `76/76`, `r01_04`: `67/67`, `r01_05`: `56/56`, `r01_06`: `28/28`) | [test_runner_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.06/test_runner_output.json) |
| Temiz Release Paketleme & Doğrulama | `php tools/verify_release_zip.php --json` | `0` / PASS | `dist/hiderblog-release-clean.zip` (`187` dosya, `553.269` bayt, `0` hata) | [release_verify.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.06/release_verify.json) |
| Release Secret & Runtime Taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | `0` / PASS | `187` dosya tarandı, `0` bulgu | [release_secret_scan.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.06/release_secret_scan.json) |

## Kapsam Dışı / Blockers (Dürüst Beyan)

- Apache 2.4, LiteSpeed ve Nginx sunucu daemon'ları sandbox içinde çalıştırılamadığından, ürettikleri yönlendirme ve erişim kuralları yapılandırma denetimiyle, çalışma zamanı HTTP davranışları ise izole `php -S` ön kontrolcüsü + çekirdek `InstallProfile` / `SecurityHeadersPolicy` entegrasyon testleriyle doğrulandı. Canlı Apache/LiteSpeed/Nginx daemon doğrulaması `SUPPORT_MATRIX.md` üzerinde takip edilmeye devam etmektedir.
