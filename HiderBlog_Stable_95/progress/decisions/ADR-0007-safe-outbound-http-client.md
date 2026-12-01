# ADR-0007: Merkezi SSRF Korumalı Dış Ağ İstemcisi (`SafeHttpClient`)

- **Durum:** Accepted
- **Tarih:** 2026-12-01
- **Bağlam:** ST95 R01.04 (`SEC-04`)
- **İlişkili Görevler:** `R01.04`, `R00.03`, `R02.01`
- **Etkilenen Dosyalar:**
  - `core/Security/SafeHttpClient.php`
  - `core/Security/SafeHttpException.php`
  - `core/Security/SafeHttpResponse.php`
  - `core/App.php`
  - `core/Config.php`
  - `config.example.php`
  - `core/Seo/BrokenLinkChecker.php`
  - `modules/wp_importer/WpWxrImporter.php`
  - `modules/webhooks/WebhookDispatcher.php`
  - `core/Media/S3StorageClient.php`
  - `modules/ai_assistant/AiHttpClient.php`
  - `core/Updater.php`
  - `core/Content/CommentEngine.php`
  - `core/SeoEngine.php`
  - `modules/newsletter/MailTransport.php`
  - `build/release-allowlist.json`
  - `tools/test_runner.php`
  - `tests/r01_04_acceptance_test.php`

---

## 1. Bağlam ve Problem Tanımı

ST95 R00 denetimi ve `ST95_SOURCE_AUDIT_REFERENCE.md` (`SEC-04`) kapsamında dış HTTP çağrısı yapan modüllerin dağınık ve tutarsız SSRF kontrolleri kullandığı tespit edilmiştir:
- `BrokenLinkChecker`: DNS IP sonucu doğrulamıyor ve `CURLOPT_FOLLOWLOCATION => true` ile yönlendirmeleri kontrolsüz takip ediyordu.
- `WpWxrImporter`: Yalnızca ilk IPv4 (`gethostbyname`) kontrolü yapıyor, AAAA (IPv6) kayıtlarını, DNS pinning'i ve yönlendirme hedeflerini doğrulamıyordu.
- `WebhookDispatcher`, `S3StorageClient`, `AiHttpClient`, `MailTransport`, `Updater`, `CommentEngine::verifyTurnstile` ve `SeoEngine::pingIndexNow`: Birbirinden bağımsız cURL veya `file_get_contents` akışları kullanıyor, ortam `HTTP_PROXY` atlatmalarına, DNS rebinding saldırılarına veya yanıt boyutu taşmalarına karşı ortak bir bütçe/koruma sunmuyordu.

---

## 2. Alınan Mimari Kararlar

### 2.1. Tekil `SafeHttpClient::request(array $spec): SafeHttpResponse` Sözleşmesi
- Çekirdek ve opsiyonel modüllerdeki **tüm** dış HTTP istekleri `Core\Security\SafeHttpClient` üzerinden geçirilir. Doğrudan `curl_*` veya HTTP `file_get_contents()` çağrısı başka hiçbir dosyada bırakılmamıştır.
- **Şema & Port & Userinfo Doğrulaması:** Varsayılan şemalar `https`, `http` (`Updater`, `IndexNow`, `Turnstile`, `MailTransport` API için yalnızca `https`); varsayılan portlar `80`, `443`; `user:pass@host` (userinfo SSRF bypass) ve kontrol karakterleri kesin reddedilir.
- **Kapsamlı IPv4 & IPv6 Engeli (`isPublicIp`):**
  - DNS `A` ve `AAAA` kayıtlarının **tamamı** sorgulanır; çözümlenen IP listesinde tek bir özel/yerel adres varsa istek fail-closed reddedilir (karma dual-stack zehirleme engeli).
  - Engellenen IPv4 aralıkları: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10` (CGNAT), `127.0.0.0/8`, `169.254.0.0/16` (Link-local / Cloud Metadata), `172.16.0.0/12`, `192.0.0.0/24`, `192.0.2.0/24`, `192.88.99.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4`, `240.0.0.0/4`.
  - Engellenen IPv6 aralıkları: `::/128`, `::1/128`, `::ffff:0:0/96` (IPv4-mapped), `::/96`, `64:ff9b::/96`, `64:ff9b:1::/48` (NAT64), `100::/64`, `2001:db8::/32`, `fc00::/7` (ULA + `fd00:ec2::254`), `fe80::/10`, `fec0::/10`, `ff00::/8`.
- **DNS Pinning & Proxy Bypass Engeli:**
  - Bağlantı `CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinnedIp}"]` ile doğrulanmış ilk IP'ye sabitlenir (TOCTOU / DNS rebinding engeli).
  - `CURLOPT_PROXY => ''` ile sunucu ortam değişkenlerinden (`HTTP_PROXY`, `HTTPS_PROXY`) kaynaklanabilecek DNS pinning atlatması engellenir.
- **Manuel Hop-by-Hop Yönlendirme Doğrulaması:**
  - `CURLOPT_FOLLOWLOCATION` daima `false` tutulur. Yönlendirmeye izin verildiyse (`max_redirects > 0`) her hop sıfırdan şema/port/host/DNS/IP doğrulamasından geçer ve host değişiminde `Authorization`, `Cookie`, `Proxy-Authorization` başlıkları düşürülür.
- **TLS, Timeout ve Akışlı Boyut Bütçesi:**
  - `verify_tls: false` geçilirse `SafeHttpException` (`ERROR_TLS_REQUIRED`) fırlatılır; TLS doğrulaması kapatılamaz.
  - `CURLOPT_WRITEFUNCTION` akış sırasında `max_bytes` aşımını yakalayarak bağlantıyı anında keser ve `save_to_file` hedefini siler.
- **İç Ağ İstisnası:** Bilerek iç ağ webhook/S3 entegrasyonu gerektiren yönetici kurulumları için `security.allow_private_outbound` (varsayılan `false`) veya açık `allow_private_network: true` bayrağı ayrılmıştır; `SafetyFlags` fail-closed geçitleri (`safety.allow_outbound_http`, `safety.allow_outbound_dispatches`) korunmuştur.

---

## 3. Sonuçlar ve Uyumluluk

- Sıfır dış PHP bağımlılığı (yalnızca PHP 8.4 built-in `ext-curl` ve `inet_pton`).
- Tüm 9 dış ağ istemcisi ortak `SafeHttpClient` politikası altında toplanmıştır.
- `tests/r01_04_acceptance_test.php` (67/67 PASS) ile mock DNS/HTTP, rebinding, IPv6, boyut sınırı ve canlı loopback cURL akışı doğrulanmıştır.
