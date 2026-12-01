# Gereksinim izlenebilirlik matrisi

66 teknik bulgu + 19 UI gereksinimi. Her satırın tek ana sahibi vardır. İlgili başka fazdaki regresyon testleri de kanıt listesine eklenir. Canlı durum için JSON tracker esastır; bu tablo başlangıç snapshotıdır.

| ID | Başlık | Sahip alt faz | Başlangıç |
|---|---|---|---|
| DATA-01 | [P0/K] Backup var, uygulama içi güvenilir restore yok | R02.02 | pending |
| DATA-02 | [P0/K] Sürüm bazlı migration defteri yok | R02.01 | pending |
| DATA-03 | [P1/K/R] SQLite varsayılanı doğru ama sınırı belirtilmeli | R02.05 | pending |
| DATA-04 | [P1/K] settings tablosunda mini veritabanları | R02.01 | pending |
| DATA-05 | [P1/K/R] Durable queue ve event outbox eksik | R03.01 | pending |
| DATA-06 | [P1/K] Revizyon verisi eksik ve sabit 5 kayıt | R04.02 | pending |
| DATA-07 | [P1/K/R] Media silme/offload veri kaybı riski | R03.05 | pending |
| DATA-08 | [P1/K/R] Analitik ölçüm tanımı ve gizlilik | R07.02 | pending |
| DATA-09 | [P1/K/R] Audit log değiştirilemezlik ve saklama politikası | R01.07 | pending |
| MOD-01 | [P1/K] Eklenti SDK ve lifecycle sözleşmesi zayıf | R07.01 | pending |
| MOD-02 | [P1/Ö] Tema motoru ürünleşmeli | R06.06 | pending |
| MOD-03 | [P2/K/R] Reklam motoru cihaz bazlı HTML vary ile cache'i zorluyor | R07.03 | pending |
| MOD-04 | [P2/Ö] Affiliate iyi farklılaştırıcı ama redirect/ölçüm politikası gerek | R07.03 | pending |
| MOD-05 | [P1/K/Ö] Paywall adı mevcut işlevden büyük | R07.04 | pending |
| MOD-06 | [P2/K/Ö] AI asistanı BYOK iyi, otomatik SEO kararları riskli | R07.05 | pending |
| MOD-07 | [P2/K/R] OG görseli ve Türkçe tipografi | R07.05 | pending |
| MOD-08 | [P2/K/Ö] Newsletter ve SMTP tam posta hizmeti değil | R07.06 | pending |
| MOD-09 | [P2/K/Ö] Webhook ve sosyal dağıtım | R07.06 | pending |
| MOD-10 | [P2/Ö] Analytics/Content Decay ürünleşmesi | R07.02 | pending |
| PERF-01 | [P0/K/R] Statik cache ile pseudo-cron mimarisi birbirine ters | R01.08 | pending |
| PERF-02 | [P1/K/R] Cache katmanında politika ve invalidation tutarsızlığı | R03.03 | pending |
| PERF-03 | [P1/K] Yönetim JS/CSS ve tema varlıkları sürümleme | R02.03 | pending |
| PERF-04 | [P1/K/R] Bütün modüller boot aşamasında bağlanıyor | R03.02 | pending |
| PERF-05 | [P1/K] Liste sorguları ve medya N+1 | R03.06 | pending |
| PERF-06 | [P1/K] Sitemap/arsiv sayfalama ölçeği | R03.06 | pending |
| PERF-07 | [P1/K/R] Görsel optimizasyonu yükleme isteğini bloke ediyor | R03.04 | pending |
| PERF-08 | [P1/K] İçerik içi görseller kapak kadar optimize değil | R03.04 | pending |
| PERF-09 | [P1/K/R] Analitik her ziyaretçide yazma ve dosya üretimi | R07.02 | pending |
| PERF-10 | [P1/K] Uzun işler bellekte ve web request içinde | R03.07 | pending |
| PERF-11 | [P2/R] Speculation Rules ve 100/100 vaatleri | R07.07 | pending |
| PUB-01 | [P1/Ö] Sıfır bağımlılık kuralı editörü ve güvenliği zayıflatıyor | R00.02 | pending |
| PUB-02 | [P1/K/Ö] Editör veri modeli üç formatı bir arada tutuyor | R04.01 | pending |
| PUB-03 | [P1/Ö] Profesyonel editör için autosave, undo, conflict ve gerçek önizleme | R06.04 | pending |
| PUB-04 | [P1/Ö] Kullanıcı ve editorial workflow eksik | R04.03 | pending |
| PUB-05 | [P1/Ö] Blog site yönetiminde eksik klasik özellikler | R04.04 | pending |
| PUB-06 | [P1/K/R] Çoklu dil içerik modeli var, panel i18n tamam değil | R04.05 | pending |
| PUB-07 | [P1/K/R] WXR importer iyi başlangıç, eksiksiz WordPress geçişi değil | R08.01 | pending |
| PUB-08 | [P1/Ö] Export/portability ve WordPress'e geri dönüş yok | R08.02 | pending |
| SEC-01 | [P0/D] HTML temizleyici güvenlik sınırı olamaz | R01.01 | pending |
| SEC-02 | [P0/K] Yazar yayınlama kuralı sunucuda uygulanmıyor | R01.02 | pending |
| SEC-03 | [P0/K/R] İçerik kilidi ve Markdown cache sızıntısı | R01.03 | pending |
| SEC-04 | [P0/K/R] SSRF: uzak URL isteyen modüller farklı kontroller yapıyor | R01.04 | pending |
| SEC-05 | [P0/K] Dağıtım paketinde canlı çalışma verileri var | R00.01 | pending |
| SEC-06 | [P0/K/R] Web kökü ile kurulum akışı çelişiyor | R01.06 | pending |
| SEC-07 | [P0/K/R] Public cache güvenlik ve TTL politikasını atlıyor | R01.08 | pending |
| SEC-08 | [P0/K] Güncelleyici imza ve tam sürüm bütünlüğü eksik | R02.04 | pending |
| SEC-09 | [P1/K/R] TOTP secret, kurtarma ve kritik eylem doğrulaması | R01.05 | pending |
| SEC-10 | [P1/K/R] CSP varsayılan olarak boş; güvenlik başlıkları katmanlara dağılmış | R01.06 | pending |
| SEC-11 | [P1/K/R] API token saklama ve scope modeli kaba | R02.01 | pending |
| SEC-12 | [P1/K/R] Uygulama anahtarında güvenli hata davranışı ve secret yönetimi | R01.05 | pending |
| SEC-13 | [P1/K/R] Public analitik endpoint kötüye kullanıma açık | R07.02 | pending |
| SEC-14 | [P1/K] Lead unlock token boşken zorunlu doğrulama yapılmıyor | R01.03 | pending |
| SEC-15 | [P1/R] Plugin Panic Shield sandbox değil | R01.07 | pending |
| SEO-01 | [P1/K] Ana sayfanın pagination canonical'ı hatalı | R05.01 | pending |
| SEO-02 | [P1/K] Kategori/etiket SEO'su yazı SEO'sunun gerisinde | R05.02 | pending |
| SEO-03 | [P1/K] Canonical ve sitemap aynı kaynak değildir | R05.01 | pending |
| SEO-04 | [P1/Ö] Sayfa bazlı robots/indexability kontrolü eksik | R05.01 | pending |
| SEO-05 | [P1/K] Ana sayfa kartları için gerekli veri seçilmiyor | R03.06 | pending |
| SEO-06 | [P1/K/Ö] URL mimarisi dil zorunluluğu ve taşıma maliyeti | R05.01 | pending |
| SEO-07 | [P1/K/Ö] Gerçek yazar sayfası ve editoryal güven katmanı yok | R05.02 | pending |
| SEO-08 | [P1/K/R] FAQ/HowTo otomasyonu anlamı taklit edebilir | R05.03 | pending |
| SEO-09 | [P2/K/Ö] llms.txt ve Markdown faydalı özellik, sıralama motoru değil | R05.03 | pending |
| SEO-10 | [P1/R] IndexNow teslimatı dayanıklı değil | R05.04 | pending |
| SEO-11 | [P1/K/Ö] Gerçek blog araması ve keşif eksik | R04.04 | pending |
| SEO-12 | [P1/Ö] Yönlendirme yönetimi ve URL kalite kontrolü | R05.04 | pending |
| SEO-13 | [P1/Ö] SEO denetimi yalnız metadata üretmekten ibaret olmamalı | R05.05 | pending |
| UI-01 | Özgün ürün kimliği | R06.01 | pending |
| UI-02 | Dark/light/system ve tokenlar | R06.01 | pending |
| UI-03 | Bileşen kütüphanesi | R06.01 | pending |
| UI-04 | Navigasyon | R06.02 | pending |
| UI-05 | Komut paleti ve global arama | R06.02 | pending |
| UI-06 | Bento dashboard | R06.03 | pending |
| UI-07 | Yayıncı odaklı KPI | R06.03 | pending |
| UI-08 | Odaklı WYSIWYG editör | R06.04 | pending |
| UI-09 | Blok ergonomisi | R06.04 | pending |
| UI-10 | Veri kaybı önleme | R06.04 | pending |
| UI-11 | Editör yan paneli | R06.04 | pending |
| UI-12 | Profesyonel yönetim ekranları | R06.05 | pending |
| UI-13 | Medya ve SEO Studio | R06.05 | pending |
| UI-14 | Dört tema profili | R06.06 | pending |
| UI-15 | Tema özelleştirici | R06.06 | pending |
| UI-16 | Installer, login ve sistem sağlığı | R06.07 | pending |
| UI-17 | Kontrollü motion | R06.07 | pending |
| UI-18 | Erişilebilirlik ve responsive | R06.08 | pending |
| UI-19 | Görsel performans ve kalite | R06.08 | pending |
