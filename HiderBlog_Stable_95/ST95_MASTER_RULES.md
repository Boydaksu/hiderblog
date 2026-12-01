# Bağlayıcı revizyon kuralları

## Talimat önceliği
Bu program, kullanıcının iki denetimde önerilen geliştirmeleri uygulamaya alma talebi için hazırlanmıştır. Gerçek kaynak davranışı ve güvenli veri geçişi esas; kullanıcı daha sonra bir kararı değiştirirse ADR ve program güncellenir. Eski `00_AI_MASTER_INSTRUCTIONS.md`, `01_ARCHITECTURE_AND_DIRECTORY.md`, `02_DATABASE_SCHEMA.sql`, `03_ROADMAP_V1_CORE_MVP.md`, `04_ROADMAP_V2_MONETIZATION_AI_GROWTH.md`, `05_ROADMAP_V3_NEXTGEN_SCALE.md`, `06_SEO_2026_AND_SECURITY_SPEC.md`, `07_WP_WXR_MIGRATION_SPEC.md`, `PROGRESS_TRACKER.json` tarihi referanstır. Silme, üzerine yazma, eski completed'i kabul sayma.

| Eski kural | Revizyon kuralı |
|---|---|
| Composer/npm/Node dahil sıfır bağımlılık | Sıfır **üretim kurulum** bağımlılığı. Geliştirme/test/build için izin; paketlenmiş küçük bakımlı bağımlılıklar ve denetim. |
| Tüm modern PHP özelliklerini aktif kullan | Gerektiğinde ve okunabilirliği artırıyorsa; strict types, tipler, PSR uyumlu stil. |
| Her alt faz kodlandıysa completed | implement/review/test/accept ayrı. Test yoksa accepted yok. |
| core-only updater | Tam imzalı release + migration/restore/rollback. |
| PHP'yi atlayan statik mirror varsayılan | Güvenli PHP cache varsayılan; native mirror yalnız doğrulanmış opt-in. |
| 5 revizyon ve sabit format | Sürümlü snapshot, retention, autosave, conflict, kayıpsız göç. |
| 100/100, 0ms, spam'sız, sıralama kaybı yok | Ölçülebilir hedefler; garanti yok. |
| Panic Shield izolasyonu | Trusted code modeli, safe mode ve recovery; sandbox değil. |
| Admin yolu gizliliği | Ek savunma, auth/authorization yerine geçmez. |
| 30 saniye kurulum | Kolay ZIP kurulumu hedefi; süre ölçülür. |

## Değişmez ürün sınırları
Blog-first, framework’süz PHP 8.4+ ve PDO, SQLite + MySQL/MariaDB, Apache/LiteSpeed/Nginx, public-only web root, FTP/ZIP ve web installer; root/SSH/Node/Composer/Redis/daemon üretim zorunluluğu yok. Vanilla CSS/JS ve server-rendered PHP public varsayılan. Güvenlik, erişilebilirlik, veri bütünlüğü ve gerçek yayıncılık önce. Build'de React/Vue gibi büyük framework'ler varsayılan tercih değil; zorunlu gerekçe, maliyet ölçümü ve kullanıcı onayı olmadan paneli baştan framework'e geçirme. Küçük editor/sanitizer/parser/chart kütüphaneleri gerekçe ve lisansla kullanılabilir.

Modüler monolit korunur; yeniden yazma, aynı işi yapan ikinci paralel çekirdek veya büyük big-bang migration yok. Orijinal özellikleri doğrulamadan kaldırma. Opsiyonel modüller paketle gelir, kapalıyken boot/network/job/query maliyeti olmamalı. Paid membership/ecommerce/marketplace yeni kapsam değildir. Eski URL ve içeriği otomatik değiştirme. Kaynak raporundaki bazı bulgular statik risk; önce yeniden üret veya kanıtla yanlış pozitif olduğunu kaydet. Yeni bulgu ekle, eskisini sessiz kapatma.

## Her alt fazda uygulama protokolü
1. Tracker'dan hazır işi seç; bağımlılık, source file ve eski schema/version doğrula; iş kapsamını task raporuna yaz, baseline ve rollback al.
2. Test fixture ve olumsuz testler tanımla. Yalnız bu alt fazın kapsamındaki küçük, geri alınabilir değişiklikleri uygula; gerekirse alt iş oluştur. Kullanıcı verisini destructive migrate etme; dry-run ve recovery zorunlu.
3. Kod review: güvenlik, DB parity, compatibility, performance, UX, license. Lint/testler ve gerektiğinde gerçek tarayıcı/sunucu; exact command, exit, output path, ortam. Mock/live ayrımı. Test çalıştırılamıyorsa blocked, neden ve çözüm.
4. Task acceptance: tüm kriterler ve her requirement evidence; changed files ve schema/API delta; bağımsız review kanıtı; gerekiyorsa başka reviewer bekle. Tracker, STATE, NEXT_TASK, CHANGELOG, ADR ve raporlar güncel. Yeni regresyon önceki acceptance'i reopen eder.
5. Ana faz sonunda phase report, açık risk, sonraki bağımlılık, yeni sohbet promptu. Alt fazlarda da rapor zorunlu, ancak sohbeti kapatma zorunluluğu yok.

## Güvenli varsayılanlar
Secrets/logs/user data rapora girmez. Sentetik fixture, test SMTP sink, mock external endpoints, izole DNS/HTTP; gerçek saldırı veya izinsiz üretim taraması yok. İmza anahtarı dışarıda; secret rotation ve live deploy ayrı onay. Fail closed erişim, idempotent job, parameterized SQL, context escaping. Kapsam dışı kararlar ADR ve gerekiyorsa kullanıcı onayı; hiçbir yüksek riskli karar gizlice alınmaz.
