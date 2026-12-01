# R04 — Profesyonel içerik ve yayıncılık çekirdeği

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R04.01 — Sürümlü içerik biçimi ve dönüşüm sözleşmesi

**Ön koşul:** R03.07.

**İzlenen gereksinimler:** PUB-02.

**Uygulama:** Versioned block AST önerilen hedef; Markdown ve HTML mevcut içerik kayıpsız okunur, dönüşüm explicit ve kayıp raporlu. JSON schema, sanitizer, CommonMark, fallback unknown block; migration dry-run, ham orijinal snapshot, semantic render.

**Kabul / test:** Markdown/HTML/blocks roundtrip fixture, unsupported block, import paste, çoklu dil ve media ref; dönüştürme hatasında orijinal korunur.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R04.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-02 — [P1/K/Ö] Editör veri modeli üç formatı bir arada tutuyor

`ContentRenderer` markdown/html/blocks, kendi regex Markdown parser'ı, block rendering ve HTML dönüşümü. `public/assets/editor.js` custom block UI + preview. Karmaşıklık: farklı formatların kayıpsız roundtrip'i, yapıştırma, accessibility ve güvenlik. **Çözüm:** versioned block AST ana format veya bilinçli ayrı format modu; Markdown CommonMark uyumlu parser, HTML import sanitization, blocks schema/validation, migration; format dönüşümünde kayıp raporu. Frontend render değişse de veri bozulmamalı.

## R04.02 — Revizyon, autosave, conflict ve preview backend

**Ön koşul:** R04.01.

**İzlenen gereksinimler:** DATA-06.

**Uygulama:** Tam versioned snapshot, meta/slug/taxonomy/media/format/status, retention; autosave ayrık, optimistic version/409, preview token audience/scope/expiry/no-store/noindex. Editor history, block library ve accessibility sözleşmesi R06.04 ile tamamlanır.

**Kabul / test:** İki sekme conflict, offline/reload restore, revision rollback yeni revision üretir, autosave published içeriği değiştirmez; draft preview anonim erişilemez.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R04.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-06 — [P1/K] Revizyon verisi eksik ve sabit 5 kayıt

`PostRepository::recordRevisionSnapshot()` title/content tutuyor; restore slug, taxonomy, featured image, schema, canonical, SEO metadata, status ve format geçmişini tam geri döndürmeyebilir. **Çözüm:** versioned content snapshot, diff, configurable retention, autosave separate drafts, optimistic locking (`version`) ve conflict UX; restore yeni revision oluştursun.

## R04.03 — Kullanıcı yönetimi ve editoryal akış

**Ön koşul:** R04.02.

**İzlenen gereksinimler:** PUB-04.

**Uygulama:** Invite/admin CRUD, profile, password reset, sessions, role capability, draft→review→published/scheduled→trash, reviewer note, timezone/UTC, bulk/trash/restore. Transactional mail ve audit; kullanıcı silmede içerik sahipliğini güvenle aktar.

**Kabul / test:** Author/editor/admin matrisi, expired invite/reset, last admin korunur, scheduled timezone/DST, review ve trash restore, bulk kısmi hata raporu.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R04.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-04 — [P1/Ö] Kullanıcı ve editorial workflow eksik

`UserRole` admin/editor/author; AdminRoutes'ta kullanıcı CRUD, davet, şifre sıfırlama, profil yönetimi gibi ayrı rotalar görünmüyor. **Çözüm:** admin user CRUD/invite, profil, recovery, session revoke, review status, edit/review/publish ayrımı, reviewer note, scheduled publish timezone, trash/restore ve bulk actions.

## R04.04 — Site yönetimi, menü, yorum ve keşif

**Ön koşul:** R04.03.

**İzlenen gereksinimler:** PUB-05, SEO-11.

**Uygulama:** Public search (prepared queries, dil/status/access, bounded terms/pagination; FTS opt-in sürücüye göre), related posts, hierarchical taxonomies, series/date/author archive, menu builder, static front page/home sections/footer/widgets. Comment threading, moderation, spam, bulk, consent.

**Kabul / test:** Arama private içerik sızdırmaz; boş/sonuç sayfası SEO policy; menü cycle ve reserved route; kategori taşıma; comments disabled, spam/rate, mobile view.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R04.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-05 — [P1/Ö] Blog site yönetiminde eksik klasik özellikler

Varsayılan tema sabit üst kategori listesi, public author/search yok. Menü builder, custom homepage/static front page, footer, widget/blocks bölgeleri, related posts, category hierarchy yönetimi ve archive/author/tarih politikaları ürün düzeyinde geliştirilmelidir. Tema kodunu düzenlemek temel ayar haline gelmemeli. Yorum moderasyonu var; reply/threading, abonelik, spam queue, bulk, privacy ve kapatma politikası kontrol edilsin.

#### SEO-11 — [P1/K/Ö] Gerçek blog araması ve keşif eksik

`FrontRoutes.php` genel search rotası yok; `PostRepository::list` admin search title LIKE. **Çözüm:** başlık, özet, sade içerik ve etiketlerden ağırlıklı arama; SQLite FTS5 varsa, MySQL FULLTEXT/uyumlu fallback; Türkçe i/İ ve karakter normalizasyonu, pagination, search page noindex, erişim politikası. İç link önerileri semantik veya terim eşleştirmeli, kullanıcı onayıyla.

## R04.05 — Dil kataloğu ve çok dilli yönetim

**Ön koşul:** R04.04.

**İzlenen gereksinimler:** PUB-06.

**Uygulama:** TR/EN catalog, plural, dates/number locale, BCP47, admin dili içerik dilinden bağımsız; source→translation stale, group+locale unique, localized tax/menu/site metadata, RTL-ready layout.

**Kabul / test:** TR/EN tüm menü/form/validation; locale switch, plural, translation missing/stale ve unique; fallback, UTF-8, no hardcoded yeni UI strings.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R04.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PUB-06 — [P1/K/R] Çoklu dil içerik modeli var, panel i18n tamam değil

`translation_group_id`, hreflang ve dil rotaları olumlu; admin controller heredoc HTML ve çok sayıda hardcoded Türkçe/İngilizce ternary. **Çözüm:** translation catalog, ICU/plural ve locale formatting, BCP47, UI dili içerik dilinden bağımsız, translation workflow (source değişti → stale), localized taxonomy/menu/site metadata; unique group+locale garantisi.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R04.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R04.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
