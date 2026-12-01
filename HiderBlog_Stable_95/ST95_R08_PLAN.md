# R08 — WordPress geçişi, taşınabilirlik ve uyumluluk

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R08.01 — WXR geçiş motoru ve dry-run

**Ön koşul:** R07.07.

**İzlenen gereksinimler:** PUB-07.

**Uygulama:** XMLReader secure no external entities, checkpoint/source IDs map, author/taxonomy/comment parents, media alt/caption, dates/URL, Yoast/RankMath supported canonical/noindex, internal link, unsupported Gutenberg/shortcode preserve/report; import batch/outbox, SafeHttpClient; WXR limitations explicit.

**Kabul / test:** Small/large/partial/repeated import fixture, count/hash, parent relationships, SEO crawl, media fail/retry, author mapping, no duplicates, memory bound; unsupported report.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R08.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-07 — [P1/K/R] WXR importer iyi başlangıç, eksiksiz WordPress geçişi değil

`WpWxrImporter::importFile()` XMLReader, kategori/tag, yorum, featured image, bilinen shortcode, Yoast/RankMath title/description, 301 yapıyor; tüm yazılar çağrıdaki `authorId` ile kaydediliyor (301). Tek iş akışında uzak download ve DB write var. **Çözüm:** dry-run, kaynak post ID→target ID kalıcı map, resume/idempotency, author map, taxonomy parent, comment parent, attachments/alt/caption, supported plugin SEO meta/canonical/noindex, date/permalink, internal link rewrite, redirect/media report. Gutenberg unsupported bloklarını silmek yerine sakla/dönüştür; multisite/custom post type/shortcode destek kapsamını açıkça raporla. WXR her WP ayarını içermez; REST/SQL veya kontrollü exporter opsiyonu sonraki faz. **Kabul:** örnek WP fixture seti, tekrar import duplicate üretmez, URL/SEO/meta/media/author sayım eşleşmesi, hata sonrası devam.

## R08.02 — İçerik export ve geri taşınabilirlik

**Ön koşul:** R08.01.

**İzlenen gereksinimler:** PUB-08.

**Uygulama:** Versioned JSON/Markdown+assets+metadata/manifest, optional WXR export, stable IDs/locale/refs; user-authorized export private and encrypted as appropriate. Roundtrip fixture, no secrets/logs in content export.

**Kabul / test:** Export/import roundtrip on clean instance, UTF-8, media checksum, permissions, WordPress-compatible scope/known unsupported, test recovery.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R08.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-08 — [P1/Ö] Export/portability ve WordPress'e geri dönüş yok

Veritabanı yedeği platform bağımsız içerik export değildir. **Çözüm:** JSON/Markdown + assets + metadata ve WXR export opsiyonu, stable IDs, migration manifest, UTF-8 ve versioned format. Ürüne güveni artırır; kilitlenme korkusunu azaltır.

## R08.03 — Hosting uyumluluğu ve gerçek geçiş provası

**Ön koşul:** R08.02.

**İzlenen gereksinimler:** Program düzeyinde zorunlu teslimat.

**Uygulama:** Apache/LiteSpeed/Nginx, cPanel public_html/private sibling, PHP 8.4/8.5, SQLite/MariaDB/MySQL, 128/256 MB, no Node/Composer/root/daemon production. İzole WordPress kopyası ve URL parity crawl, shadow migration, read-only gözlem, rollback.

**Kabul / test:** Her hücre test evidence veya blocked; backup restore + rollback rehearsal; canlı DNS/production değişikliği ancak ayrı kullanıcı onayıyla.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R08.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R08.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R08.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
