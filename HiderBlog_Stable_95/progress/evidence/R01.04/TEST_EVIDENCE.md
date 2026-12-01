# Test Kanıtı ve Kabul Matrisi — ST95 R01.04

- **Alt Faz:** `R01.04` — Güvenli dış ağ istemcisi (`SEC-04`)
- **Tarih UTC:** 2026-12-01T08:07:46Z
- **Temiz Release Paketi:** `dist/hiderblog-release-clean.zip`
  - **Dosya Sayısı:** 174
  - **Boyut:** 522,499 bayt
  - **SHA-256:** `a4bbfb3e2429fe4ccee54bf18fe6f95af1bb09b99cc428e0fb35a5ec6a700b41`
  - **Secret Scan:** 0 bulgu (PASS)

---

## 1. Test Koşucu Özet Tablosu (`tools/test_runner.php --json`)

| Süit Adı | Kapsam / Test Sayısı | Sonuç | Süre (ms) |
| :--- | :--- | :--- | :--- |
| `php_lint` | 169 PHP dosyası | **PASS (0 hata)** | 59641 |
| `js_syntax` | 2 JS dosyası | **PASS (0 hata)** | - |
| `sbom_and_assets` | 4 statik varlık manifestosu | **PASS** | 513 |
| `r00_01_acceptance` | 38/38 assertion | **PASS** | 3650 |
| `r00_02_baseline` | 14/14 smoke rotası (0 hata) | **PASS** | 7716 |
| `r00_03_safety_gates` | 63/63 assertion | **PASS** | 4534 |
| `r01_01_content_sanitization` | 69/69 assertion | **PASS** | 2437 |
| `r01_02_centralized_authorization` | 96/96 assertion | **PASS** | 5178 |
| `r01_03_single_access_policy` | 76/76 assertion | **PASS** | 2949 |
| `r01_04_safe_http_client` | 67/67 assertion | **PASS** | 1760 |

---

## 2. R01.04 Kabul Testi Kapsamı (`tests/r01_04_acceptance_test.php` — 67/67 PASS)

1. **Güvenlik Kapısı, TLS, Şema, Port, Userinfo & Host Allowlist (14 assertion):**
   - `safety.allow_outbound_http = false` iken `SafetyDisabledException` (fail-closed) fırlatılır.
   - `verify_tls = false` reddedilir (`tls_verification_required`).
   - `https://example.com@127.0.0.1/admin` userinfo hilesi reddedilir (`invalid_url`).
   - `file://`, `gopher://`, `ftp://`, `phar://` reddedilir (`scheme_not_allowed`).
   - `22`, `3306`, `6379`, `8080`, `9200` portları reddedilir (`port_not_allowed`).
   - `allowed_hosts` tam/wildcard (`*.githubusercontent.com`) kısıtı doğrulanır.
2. **IPv4 & IPv6 SSRF Engel Matrisi (31 assertion):**
   - Engellenen IPv4: `127.0.0.1`, `127.255.255.254`, `10.0.0.1`, `172.16.45.2`, `192.168.1.10`, `169.254.169.254`, `100.64.0.1`, `0.0.0.0`, `198.18.0.1`, `224.0.0.1`, `255.255.255.255`.
   - Engellenen IPv6: `::1`, `::`, `fe80::1`, `fc00::1`, `fd00:ec2::254`, `::ffff:127.0.0.1`, `::ffff:169.254.169.254`, `::ffff:10.0.0.5`, `::ffff:93.184.216.34`, `64:ff9b::127.0.0.1`, `ff02::1`.
   - Yasaklı iç hostlar: `localhost`, `api.localhost`, `metadata.google.internal`, `redis.internal`, `nas.local`.
   - Dual-stack A+AAAA zehirleme (`93.184.216.34` + `fe80::1`) fail-closed engellenir.
3. **DNS Pinning, Redirect & Rebinding (9 assertion):**
   - Public -> `302 http://169.254.169.254/...` ikinci hop çağrılmadan engellenir.
   - Aynı host üzerinde zaman kaydırmalı DNS rebinding yönlendirmede engellenir.
   - Cross-host redirect'te `Authorization` ve `Cookie` başlıkları düşürülür ve IP sabitlenir.
   - `max_redirects` aşımı ve `max_bytes` aşımı engellenir.
4. **Canlı Loopback (`php -S`) cURL Akış Testleri (4 assertion):**
   - Varsayılan `allow_private_network = false` iken `127.0.0.1:PORT` engellenir.
   - `allow_private_network = true` + `CURLOPT_RESOLVE` pinning + safe redirect başarılı (`SAFE_HTTP_LIVE_OK`).
   - Akışlı `CURLOPT_WRITEFUNCTION` `max_bytes` aşımında bağlantıyı keser ve yarım dosyayı (`save_to_file`) siler.
5. **Tüm 9 Dış Ağ İstemcisi Entegrasyonu (9 assertion):**
   - `BrokenLinkChecker`, `WpWxrImporter`, `WebhookDispatcher`, `S3StorageClient`, `AiHttpClient`, `Updater`, `CommentEngine`, `SeoEngine::pingIndexNow`, `MailTransport` tümü `SafeHttpClient` üzerinden zehirlenmiş/özel DNS'i reddeder.
