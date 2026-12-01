# UI/UX Renaissance — uygulama tasarım şartnamesi

**Hedef:** HiderBlog, WordPress'i görsel olarak kopyalamadan premium publishing studio hissi vermeli. Admin bir genel amaçlı panel şablonu değil, yayıncının her gün kullandığı çalışma alanı. Blogun ön yüzünde okunabilirlik ve hız öncelikli. Önerilen önceki dashboard ve menü temsiliydi; metrikleri fixture dışında taklit etme. Brand adı HiderBlog korunur; Studio alt başlığı opsiyonel.

## Tasarım dili
Önerilen başlangıç paleti: açık yüzey #F7F8FC / #FFFFFF, metin #172033, dark background #0D111B / surface #171D2B, vurgu #7161EF, durum renkleri semantic. Bu değerler tasarım varsayımı; kontrast kontrolüyle düzelt. Renk tek başına durum belirtmez. 4/8 px spacing ölçeği; 6–16 px radius kontrollü, tipografi güçlü hiyerarşi, 14–16 px admin metin, blogda 16–19 px body, 65–75 karakter satır genişliği. Yerel lisanslı WOFF2 isteğe bağlı, sistem font fallback. Monospace yalnız kod/veri. SVG ikonlar tutarlı stroke ve boyut. CSS tokens light/dark/system, high contrast, compact/comfortable. Her bileşen loading, empty, error, disabled, hover, focus-visible, selected ve destructive durumlarını kapsar. Cam/neon/3D dekorasyonu zorunlu değil; hareket 120–220ms hedef, reduced-motion devre dışı.

## Ekran düzeni ve navigasyon
Desktop sidebar collapse + topbar, tablet drawer, mobil tek kolon. 320/375/768/1024/1440/1920 viewport'larda overflow kontrolü. Bölümler:
- Genel: Genel Bakış, Analitik.
- Yayıncılık: Yazılar, Sayfalar, Yayın Takvimi, Kategoriler/Etiketler, Medya, Yorumlar, Seriler.
- Büyüme: SEO & GEO, AI Studio, E-bülten, Gelir Yönetimi (yalnız etkin modüller).
- Özelleştirme: Görünüm, Menüler, Modüller.
- Yönetim: Kullanıcılar, Güvenlik, Sistem Sağlığı, Ayarlar, Entegrasyon/API, Yedek/Güncelleme.

Rol ve özellik bayraklarına göre menü; backend route yetkisi aynı politika. Favori ve nested menü, breadcrumb, global search/command Ctrl+K, klavye focus trap/restore. Admin teknik detayları (WAL, PHP, cron, headless API) sağlık/entegrasyon alanına. Bildirimlerde eylem, severity, gerçek timestamp, okunmuş state. Liste ekranlarında filtre, arama, sıralama, saved view, pagination, bulk preview ve sonuç raporu. Destructive action confirmation + gerektiğinde step-up. Kullanıcıyı tek ekranda gereksiz teknik JSON ile boğma.

## Dashboard
Bento grid: üstte başlık + yeni yazı + tarih aralığı; yayınlanan, draft/review, gerçek trafik, yorum, SEO bulguları; ana trafik grafiği + yayın takvimi + yapılacaklar; içerik tazeliği, kırık bağlantılar ve görevler. Widget taşınabilir/resize, keyboard alternatif, persist/reset, rol şablonu. Analytics kapalıysa etkinleştirme açıklaması; veri yoksa empty state. Güvenlik puanı/SEO skoru uydurma; denetim sayısı ve ölçüm zamanı göster. Tablo alternatifli SVG grafik ve tooltip klavye erişimi. Sistem health ayrı ekranda.

## Editör: en önemli ekran
Üst bar: geri, başlık, kaydetme durumu, preview, publish/review; ortada odaklı gerçek içerik alanı, blok ekleme ve outline; sağ panel sekmeleri Yazı, SEO, Kaynaklar, Yayın. Mobilde panel drawer. WYSIWYG blok + bilinçli Markdown/HTML modları; format dönüşümü kayıp riski bildirir. Slash menu, block drag handle + move up/down, floating toolbar, keyboard shortcuts, paste sanitize, accessible block library: paragraph, headings, list, quote, callout, table, image, gallery, code, button, embed, divider, reusable block; TOC semantik. Undo/redo, version history, autosave server+local scoped recovery (private/shared cihaz ayarı; logout temizliği), offline queue, conflict dialog (compare, restore as draft, manual merge; silent overwrite yok). Media picker search/filter/recent/upload, alt/caption/license, responsive preview. SEO panel title/description/canonical/robots, Google snippet approximation, checks and explanations; sources/reviewer/verified date, AI selected text draft suggestion + explicit apply. Publish checklist: role/status, required title/slug, accessibility, missing alt, broken links, SEO conflicts, source review, schedule timezone. Kritik hata engeller, tavsiye bilgilendirir. Preview gerçek tema, desktop/mobile widths, token/private/noindex/no-store. Erişilebilirlik ve içerik kaybı testleri zorunlu.

## Varsayılan ziyaretçi teması
Tek ortak component/template motoru; 4 profil: Minimal (tek kolon uzun yazı), Magazine (featured Bento + kategoriler), Knowledge (TOC, series, kaynakça, related), Modern Tech (dark-first tercih, teknoloji odaklı editorial). Ortak header, footer, post-card, breadcrumb, author, archive, search, pagination, error, maintenance, comments, article and feeds. Tema özelleştirici renk, tipografi, header/footer, homepage sections, sidebar, widget/menu, card layout, logo; versioned settings schema, live preview, draft/publish/rollback, child overrides. Gerçek no-JS article/readability, responsive images, stable ads slots, correct LCP. Public theme CSS/JS budget ve asset manifest. Yeni tema için sıfır HTML rewrite gerekli değil.

## Diğer tüm ekranlar
R00 envanterindeki her admin route için ekran kartı: aktör, hedef, ana CTA, ekran state, destructive action, desktop/mobile/dark/light screenshot ve ilgili test. Media, taxonomy, comments, series, user/profile, SEO Studio, analytics, AI, ads, affiliate, newsletter, lead gate, plugins, theme, API, webhooks, import/export, backup/restore, cron/jobs, updates, security/audit, maintenance, settings, installer/auth/recovery. API/job failure durumları gizlenmez; progress ve cancel/retry yalnız desteklendiğinde. Onboarding ilk yazı, tema, SEO, backup ve cron kontrolü; kurulumda zorunlu olmayan modüller açılmaz.

## Kalite kabulü
WCAG 2.2 AA hedefi: automated + manual keyboard/screen-reader, focus, headings/labels, contrast, reduced motion, touch; gerçek tarayıcı screenshot'ları, visual regression, TR/EN uzun çeviriler. Native CSS Grid/container queries, lazy ES modules, native dialog veya erişilebilir fallback, View Transitions progressive enhancement. Admin JS bütçesi R00 baseline'a göre ADR ile sayısal belirlenir (editör route-split); public kritik sayfada gereksiz admin JS yok. Estetik değerlendirmesi bağımsız review ve kullanıcı göreviyle yapılır; salt CSS satırı veya görsel puan yeterli değil.
