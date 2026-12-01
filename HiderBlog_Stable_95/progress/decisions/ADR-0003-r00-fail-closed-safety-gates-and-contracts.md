# ADR-0003: R00 Fail-Closed Güvenlik Geçitleri ve Mimari Sözleşme Eşlemesi

- **Durum:** Accepted
- **Tarih:** 2026-11-29
- **İlişkili Alt Faz:** `R00.03`
- **İlişkili Gereksinimler:** `SEC-01`, `SEC-03`, `SEC-08`, `SEC-12`, `SEC-13`, `SEC-15`

## Bağlam ve Problem

Önceki kaynak kod ve güvenlik denetiminde (`ST95_SOURCE_AUDIT_REFERENCE.md`), kalıcı mimari refactor (`R01`–`R03`) tamamlanmadan önce veri sızıntısı, kod yürütme veya SSRF riski taşıyan altı yüzeyin geçici olarak durdurulması gerekmektedir:

1. `public/cache/pages/` statik HTML aynasının `.htaccess` ile PHP/paywall/oturum katmanını baypas etmesi.
2. Ed25519 imzası olmayan tek tık çekirdek güncelleyicisi (`core/` üzerine ZIP açma).
3. Kilitli/özel içeriklerin `.md` uç noktası, `Accept: text/markdown` başlığı, REST API `WRITE` token baypası ve ham HTML önizleme üzerinden sızdırılması/önbelleklenmesi.
4. Doğrudan `curl_init` / `file_get_contents` / `stream_socket_client` üzerinden çıkan korumasız dış ağ istekleri (SSRF, bulut metadata veya istenmeyen dış erişim riski).
5. İzin sınırı ve yetki kontrolü olmayan üçüncü parti eklentilerin (`plugins/`) çalıştırılması.
6. Otomatik arka plan dış bildirimleri (Webhook `onTerminate`, IndexNow ping, cron e-bülten gönderimi).

Bu yüzeylerin kaldırılması veya veritabanı ayarlarının silinmesi veri kaybına yol açacağından kabul edilemez; buna karşın açık bırakılması stabilizasyon riski oluşturur.

## Karar

1. **Merkezi `Core\Security\SafetyFlags` + `Core\Security\SafetyDisabledException` Katmanı:**
   - Tüm yüksek riskli yetenekler [SafetyFlags.php](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/core/Security/SafetyFlags.php) içinde tanımlanan 7 boolean özellik bayrağı (`cache.public_mirror`, `safety.allow_unsigned_updates`, `safety.allow_locked_private_exports`, `safety.allow_raw_html_preview`, `safety.allow_outbound_http`, `safety.allow_unverified_plugins`, `safety.allow_outbound_dispatches`) ile yönetilir.
   - Tüm bayraklar varsayılan olarak **`false` (fail-closed)** değerdedir; `config.php` güncellenmese dahi güvenli kalır. [Config.php](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/core/Config.php) ve [config.example.php](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/config.example.php) varsayılan şablonlarına da işlenmiştir.
2. **Standart Uyarı ve HTTP `403` / `503` Sözleşmesi:**
   - Güvenli alternatifin bulunmadığı eylemlerde (`updater/apply`, `updater/check`, `plugins/activate`, kilitli `.md`/API detayı, ham HTML önizleme, `seo/broken-links/scan`, `media/storage/test|offload`, `ai/test|generate`, `webhooks/*/test`, `newsletter/process|send-test`), `SafetyFlags::blockedResponse()` kullanılarak `Cache-Control: no-store` ile HTTP **`403`** veya **`503`**, sorumlu faz kimliği (`R01.01`..`R02.04`) ve yeniden açma koşulu döndürülür.
   - Testler için enjekte edilmiş sahte taşımacılar (`httpTransport`, `httpProbe`, `customSender`, `$downloader`, `$httpClient`) varsa birim test izolatörlüğü korunur; gerçek üretim kablolamasında tüm transport'lar `null` olduğundan ağ trafiği kapalı kalır.
3. **Veri Kaybı Olmadan Duraklatma (Zero Data Loss):**
   - `PluginManager::bootPlugins()` eklenti PHP yüklemesini atlar ancak DB'deki `active_plugins`, migration bayrakları ve `plugins/` dizinini silmez.
   - `NewsletterManager::processQueueBatch()` kuyruktan satır çekmeden önce durduğu için `mail_queue` satırları `attempts` artışı veya `failed` işareti yaşamadan `pending` kalır.
   - `WpWxrImporter` `download_images=true` durumunda yalnızca uzak görsel çekimini atlayıp uyarı kaydeder; yazı/taksonomi/yorum içeriğini kaybetmez.
   - `BrokenLinkChecker` ve `Cron` mevcut kayıtlı raporları ezmeden temiz duraklatma özeti döner.
4. **Sözleşme Sınırı Sabitlemesi:**
   - `ST95_ARCHITECTURE_CONTRACTS.md` içindeki altı katman (`HTTP/Controllers`, `Policy`, `Domain/Services`, `Data/Migrations`, `Infra`, `UI/Themes`) mevcut dosya/sınıf/rota envanterine [CONTRACT_MAPPING.md](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/evidence/R00.03/CONTRACT_MAPPING.md) üzerinden bağlanmıştır.

## Alternatifler ve Neden Reddedildi

- **Özellikleri tamamen veya geçici olarak koddan silmek:** `R01`–`R03` fazlarında kalıcı iyileştirme yapılacak çalışan altyapıyı kırar ve müşteri/test verilerini bozar; reddedildi.
- **Yalnızca UI butonlarını gizlemek:** Doğrudan POST/API/CLI/cron uç noktalarına gelen istekleri durdurmaz; sunucu tarafı fail-closed kontrol zorunlu seçildi.

## Doğrulama ve Geri Alma (Rollback)

- Doğrulama: `php tests/r00_03_acceptance_test.php` + `php tools/test_runner.php --json` + bağımsız kod incelemesi.
- Geri alma: İlgili kalıcı güvenlik kontrolü (`R01.01`..`R02.04`) tamamlanıp testlerden geçtiğinde yalnızca ilgili `safety.*` bayrağı veya `cache.public_mirror` kaldırılır/açılır. Geçici olarak test/yerel doğrulama için bayrakların tek tek yapılandırılması tek satırlık `config.php` ayarıyla mümkündür.
