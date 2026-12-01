# Test Kanıtı — R01.07 (`SEC-15`, `DATA-09`)

- **Tarih UTC:** 2026-12-01T10:07:19Z
- **Durum:** `passed` (`accepted`)

## Koşturulan Testler ve Sonuçlar

| Test / Doğrulama | Komut | Sonuç | Özet | Artifact |
| :--- | :--- | :--- | :--- | :--- |
| R01.07 Kabul & Negatif Paketi | `php tests/r01_07_acceptance_test.php` | `0` / PASS | `22/22` kontrol geçti (trusted-PHP beyanı, acil `.safe_mode` boot öncesi engeli, migration/entry rollback, çift SHA-256 disk/DB drift karantinası, süre bütçesi, alt-süreç fatal kurtarma, append-only/non-WORM politika, korelasyon ID, genişletilmiş sır maskeleme, sink path hardening + UTF-8 yerine koyma, token create/revoke/delete denetimi, RBAC `403`, retention temizliği) | [acceptance_test_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.07/acceptance_test_output.json) |
| Birleşik ST95 Test Koşucusu | `php tools/test_runner.php --json` | `0` / PASS | `13/13` süit PASS (`php_lint`: `180/180`, `js_syntax`: `2/2`, `sbom_and_assets`: `4` varlık, `r00_01`: `38/38`, `r00_02`: `14/14` smoke, `r00_03`: `63/63`, `r01_01`: `69/69`, `r01_02`: `96/96`, `r01_03`: `76/76`, `r01_04`: `67/67`, `r01_05`: `56/56`, `r01_06`: `28/28`, `r01_07`: `22/22`) | [test_runner_output.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.07/test_runner_output.json) |
| Temiz Release Paketleme & Doğrulama | `php tools/verify_release_zip.php --json` | `0` / PASS | `dist/hiderblog-release-clean.zip` (`188` dosya, `559.258` bayt, `0` hata) | [release_verify.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.07/release_verify.json) |
| Release Secret & Runtime Taraması | `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` | `0` / PASS | `188` dosya tarandı, `0` bulgu | [release_secret_scan.json](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R01.07/release_secret_scan.json) |

## Kapsam Dışı / Blockers

- Kriptografik eklenti paket imzalama sözleşmesi planlandığı üzere `R07` kapsamında kalır; o tarihe kadar `safety.allow_unverified_plugins = false` varsayılanı korunur.
