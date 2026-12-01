# R06 — UI/UX Renaissance — premium yayıncılık deneyimi

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R06.01 — Tasarım sistemi ve prototip

**Ön koşul:** R05.05.

**İzlenen gereksinimler:** UI-01, UI-02, UI-03.

**Uygulama:** Mevcut AdminView/admin.css/theme varsayılanını incele; brand identity, light/dark/system, tokens (semantic color, typography, spacing, radius, elevation, motion, density), SVG icon, yerel lisanslı WOFF2. Design component catalog; görsel referanslar yalnız ilham. Önce desktop/mobile örnek ekranları gerçek tarayıcıda doğrula.

**Kabul / test:** Contrast/keyboard, 320–1440+ px, TR uzun metin, light/dark parity, visual regression; ürün kimliği ve okunabilirlik rubriği.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-01 — Özgün ürün kimliği

Logo kullanım, semantik palet, özgün ikonografi ve tipografi, boşluk/elevation. Logo yeniden tasarımı zorunlu değil; HiderBlog markası korunur.

#### UI-02 — Dark/light/system ve tokenlar

Merkezi CSS custom properties, kontrast, sistem tercihi, kullanıcıya kalıcı ayar; tüm component durumları.

#### UI-03 — Bileşen kütüphanesi

Button/input/select/table/dialog/toast/badge/card/chart, focus/disabled/loading/error/empty; yerel SVG ve lisanslı font.

## R06.02 — Admin shell, navigasyon, komut paleti

**Ön koşul:** R06.01.

**İzlenen gereksinimler:** UI-04, UI-05.

**Uygulama:** Gruplu sidebar, collapse/mobile drawer, favorites, nested groups, breadcrumb, global search/Ctrl+K, role-aware menu, consistent topbar, active state, notifications; geliştirici jargonunu system health’e taşı. Route izinleri backend policy.

**Kabul / test:** Klavyeyle bütün menü/command, focus restore, role negative, mobile drawer, responsive tables; 3 ana iş akışı max gereksiz tıklama olmadan.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-04 — Navigasyon

Genel, Yayıncılık, Büyüme, Özelleştirme, Yönetim; role-aware, nested, collapse, favorite, mobile drawer ve teknik jargon ayrımı.

#### UI-05 — Komut paleti ve global arama

Ctrl+K, klavye, arama ve izinli komutlar; destructive işlerde önizleme/confirm/step-up.

## R06.03 — Dashboard ve analitik görselleştirme

**Ön koşul:** R06.02.

**İzlenen gereksinimler:** UI-06, UI-07.

**Uygulama:** Bento Grid, taşınabilir/yeniden boyutlanabilir widget, role templates, layout reset/persist; tarih aralığı, gerçek trafik, yayın takvimi, draft/review, içerik tazeliği, SEO/broken link, comment, job alerts, site health ayrımı. Native SVG/chart accessible table.

**Kabul / test:** Gerçek fixture data ve empty/loading/error/stale states; metrik tanımı/tarih filtre, widget klavye düzenleme ve reset; uydurma SEO/security score yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-06 — Bento dashboard

Kullanıcı düzeni, taşınabilir widget, rol profili, tarih filtresi, responsive ve keyboard alternatifi.

#### UI-07 — Yayıncı odaklı KPI

Gerçek traffic, publishing calendar, draft/review, SEO issues, decay, broken link, comment, action queue; sistem teşhisi ayrı; fake skor yok.

## R06.04 — Premium editör, odak modu ve içerik bileşenleri

**Ön koşul:** R06.03.

**İzlenen gereksinimler:** UI-08, UI-09, UI-10, UI-11, PUB-03.

**Uygulama:** R04 backend üzerine gerçek WYSIWYG/blocks ve Markdown mode, distraction-free, slash menu, drag/drop + keyboard, floating toolbar, table/gallery/button/quote/code/embed/callout/reusable blocks, undo/redo/paste, autosave indicator/recovery/conflict, media picker, actual theme preview desktop/mobile, live SEO/snippet/AI selected text/source panel ve publish checklist.

**Kabul / test:** Yazma→reload→recover→review→publish, two tabs 409, undo/redo, paste, 20+ blok fixture, keyboard/mobile, preview parity; AI önerisi manuel apply. Veri kaybı P0.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-08 — Odaklı WYSIWYG editör

Ghost sadeliği, Notion blok ergonomisi, Gutenberg kabiliyeti, Rank Math tarzı yan panel; tasarım kopyası değil.

#### UI-09 — Blok ergonomisi

Slash command, floating toolbar, drag/drop + keyboard, paste, undo/redo, rich block library ve reusable blocks.

#### UI-10 — Veri kaybı önleme

Autosave status, offline/local recovery, conflict UX, revisions, gerçek preview desktop/mobile; yayın checklist.

#### UI-11 — Editör yan paneli

SEO title/description/canonical, snippet preview, live checks, source/reviewer, selected-text AI apply, media modal; raw JSON expert-only.

#### PUB-03 — [P1/Ö] Profesyonel editör için autosave, undo, conflict ve gerçek önizleme

Mevcut JS'de sunucu preview ve format araçları var; autosave/undo/redo/local draft, concurrent lock, güvenli taslak preview mekanizmaları bulunamadı. **Çözüm:** autosave, undo/redo, paste temizliği, slash menu, drag/drop erişilebilir alternatif, block library (table, image/gallery, button, quote, code, embed, callout, reusable blocks), keyboard/mobile; canlı preview gerçek tema ile token/noindex/no-cache. Tek yazı kaybolursa tüm AI özellikleri değersizleşir.

## R06.05 — İçerik listeleri, medya, SEO ve yönetim ekranları

**Ön koşul:** R06.04.

**İzlenen gereksinimler:** UI-12, UI-13.

**Uygulama:** Tüm admin controller ekranlarını ortak bileşenlere taşı: list/filter/saved view, bulk preview/confirm/result, tables/pagination, accessible dialog/toast/form errors, media grid/list/alt/caption/upload progress, job timeline; SEO Studio/AI/analytics/ads/newsletter/backup/update/plugin yönetiminde aynı pattern. Disabled modüller menüyü şişirmez.

**Kabul / test:** Ekran envanterinde her route için screenshot + states, form error focus, retry, permission, mobile ve keyboard; raw JSON yalnız expert opt-in.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-12 — Profesyonel yönetim ekranları

Tüm admin route ve controller envanteri, filters/bulk, loading/empty/error/retry, form validation, responsive tables, consistent navigation.

#### UI-13 — Medya ve SEO Studio

Grid/list, upload progress/variants/alt/caption/ref/trash; actionable SEO audit, chart and accessible table.

## R06.06 — Tema özelleştirici ve dört yayın profili

**Ön koşul:** R06.05.

**İzlenen gereksinimler:** MOD-02, UI-14, UI-15.

**Uygulama:** Ortak PHP template/component motorundan Minimal, Magazine, Knowledge, Modern Tech profilleri; renk/font/header/footer/cards/home/sidebar/menu/widget; safe schema settings, live preview, draft/publish/rollback, child theme overrides, asset/version contract, RTL/accessibility. Frontend server-rendered ve hızlı.

**Kabul / test:** Dört profil home/single/archive/search/author/mobile/light-dark; theme setting rollback, child theme update, no-JS readability, responsive images ve layout stability.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.06.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### MOD-02 — [P1/Ö] Tema motoru ürünleşmeli

`ThemeManager`, theme.json ve child theme örneği iyi. Tema layout, assets, template parts ve overrides için açık versioned contract; theme settings/schema, preview/rollback, navigation/widget areas, safe asset routing, RTL/accessibility; core update default theme assets ile uyumlu. Theme PHP de güvenilir kod sayılır.

#### UI-14 — Dört tema profili

Minimal, Magazine, Knowledge, Modern Tech; ortak bileşen ve şablonlar; ayrı dört fork yok.

#### UI-15 — Tema özelleştirici

Header/footer/home/sidebar/typography/colors/cards/menu/widgets; preview/publish/revert, child theme, accessibility.

## R06.07 — Kurulum, giriş, sağlık ve etkileşim kalitesi

**Ön koşul:** R06.06.

**İzlenen gereksinimler:** UI-16, UI-17.

**Uygulama:** Premium installer/auth/recovery/2FA ekranları, setup progress ve actionable environment diagnostics; central health: PHP/DB/WAL/cache/cron/disk/queue/security/update/backup. Micro-interactions, View Transitions progressive, reduced-motion, native dialog; hiçbir animasyon güvenlik/iş akışını bloke etmez.

**Kabul / test:** Clean install, error recovery, no motion mode, keyboard/screen reader, network slow/offline, visual regression; form ve destructive action confirmation.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.07.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-16 — Installer, login ve sistem sağlığı

Onboarding, recovery, MFA, health/cron/DB/disk/security/backup; anlaşılır hata ve yardım.

#### UI-17 — Kontrollü motion

CSS microinteraction, progressive View Transitions, native dialog, reduced-motion; ağır 3D/neon zorunlu değil.

## R06.08 — Tüm deneyim için erişilebilirlik ve performans geçidi

**Ön koşul:** R06.07.

**İzlenen gereksinimler:** UI-18, UI-19.

**Uygulama:** WCAG 2.2 AA hedefi, semantic structure, focus visible, contrast, alt, touch, reduced motion, accessible charts/tables; CSS grid/container queries, lazy JS, local assets, budget; gerçek kullanıcı görev testi ve bağımsız tasarım incelemesi.

**Kabul / test:** Desktop/mobile browser matrix, automated + manual a11y, before/after screenshot, task completion; p95 and CWV lab/field ayrımı; bloklayıcı erişilebilirlik sorunu yok.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R06.08.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### UI-18 — Erişilebilirlik ve responsive

WCAG 2.2 AA hedefi, keyboard/screen reader, contrast, focus, 320–1440+ px, TR/EN, long text, touch and RTL readiness.

#### UI-19 — Görsel performans ve kalite

Grid/container queries, lazy JS, local SVG/WOFF2, budget, no JS requirement for reading, measured visual regression and task testing.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R06.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R06.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
