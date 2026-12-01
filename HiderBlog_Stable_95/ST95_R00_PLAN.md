# R00 — Başlangıç, güvenli çalışma ve envanter

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R00.01 — Temiz çalışma alanı ve dağıtım sınırı

**Ön koşul:** Temiz çalışma kopyası ve kullanıcı tarafından bu programın uygulanmasının istenmesi.

**İzlenen gereksinimler:** SEC-05.

**Uygulama:** Mevcut ZIP’i yalnız yerel, özel çalışma alanına aç; config/DB/session/cache/backup/log/uploads içeriğini kaynak kontrolünden ve release paketinden ayır. Önce şifreli mevcut veri yedeği al, kaynak ağacı ve eski takip kayıtlarının hash envanterini oluştur. Kişisel veri kullanmadan sentetik fixture üret.

**Kabul / test:** Paket allowlist ve secret taraması; örnek ZIP’i açıp hassas dosya olmadığını ve boş storage izinlerini doğrula. Gerçek anahtar paylaşılmışsa kullanıcıya rotasyon listesi ver; izinsiz üretim rotasyonu yapma.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R00.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-05 — [P0/K] Dağıtım paketinde canlı çalışma verileri var

**Kanıt:** `config.php` (app key mevcut), `storage/database.sqlite`, `storage/sessions/sess_*.json`, analytics dedup dosyaları, cron state/lock. Paketteki gerçek veriler raporda ifşa edilmedi. **Etki:** kaynak kodunun paylaşılması halinde şifre hash'leri, uygulama anahtarları, kişisel veri ve geçerli olabilecek oturumlar aynı pakette taşınabilir. **Çözüm:** kaynak/dev/production release ayrımı; `config.example.php` ve boş storage dışında hiçbir runtime veri yayınlama. Paylaşılmış üretim anahtarları ve tokenlar varsa döndür, oturumları iptal et. Build allowlist ve secret scan. **Kabul:** temiz ZIP otomatik kontrolü.

## R00.02 — Karar çatışmaları, baseline ve araç zinciri

**Ön koşul:** R00.01.

**İzlenen gereksinimler:** PUB-01.

**Uygulama:** Eski 7 MD, iki SQL, PROGRESS_TRACKER ve güncel kaynakları oku; her eski alt fazın karşılığını envantere yaz. Framework’süz PHP 8.4+, PDO, server-rendered public ve Vanilla JS varsayılanını koru; build/test için Composer/npm ve küçük denetlenmiş paketlere ADR ile izin ver. Bağımlılık sürümü, lisans, hash, SBOM ve derlenmiş asset manifesti tut. İzole test sunucusu ve fixture kur.

**Kabul / test:** PHP lint, mevcut davranış smoke, ekran görüntüleri, sorgu/TTFB/RAM baseline, destek matrisi ve test runner kaydet; eksik ortamları blocked yap. Eski tracker tamamlanmış görünse bile yeni kabul sıfırdan başlar.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R00.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-01 — [P1/Ö] Sıfır bağımlılık kuralı editörü ve güvenliği zayıflatıyor

`00_AI_MASTER_INSTRUCTIONS.md` Composer, framework, Node, npm, React dahil her şeyi yasaklıyor. Üretim sunucusunda Composer/Node gerektirmemek doğru; geliştirme/build ortamını da yasaklamak gereksiz. Vanilla editör korunabilir; ancak güvenli HTML parser, Markdown standardı, QR, SMTP/MIME gibi karmaşık protokoller için bakımlı küçük kütüphaneler kullanmak daha güvenli ve ucuz olabilir. **Öneri:** zero runtime setup, minimal audited dependencies; build'de paketleme, SBOM/license/hash; ağır framework yok.

## R00.03 — Kritik riskleri geçici kapat ve tasarım sözleşmelerini sabitle

**Ön koşul:** R00.02.

**İzlenen gereksinimler:** Program düzeyinde zorunlu teslimat.

**Uygulama:** Public mirror, imzasız updater, şüpheli private çıktı, uzak istek, riskli plugin ve otomatik dış gönderimleri varsayılan kapalı veya güvenli fail-closed yap; veri kaybetme. Her devre dışı özelliğe yeniden açılış koşulu ve kullanıcıya anlaşılır uyarı ver. Sözleşme dosyasındaki policy, domain service, migration, cache, queue ve UI sınırlarını gerçek kaynakla eşleştir.

**Kabul / test:** Anonim/author/admin ve devre dışı özellik smoke testleri; güvenli alternatif yoksa 503/403; riskli feature flag envanteri. R00 sonrası canlıya çıkış yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R00.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R00.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R00.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
