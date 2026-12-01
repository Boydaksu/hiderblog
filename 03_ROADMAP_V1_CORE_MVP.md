# SÜRÜM 1.0 (v1.0) YOL HARİTASI: ÇEKİRDEK, 2026 SEO, HIZ, GÜVENLİK VE WP GÖÇÜ

Hedef: WordPress'in yerini tek başına alabilecek, 100/100 PageSpeed skorlu, sıfır bağımlılıklı, taş gibi çalışan ana sürüm.

---

## FAZ 1: Çekirdek İskelet ve Altyapı
- **Alt Faz 1.1: Autoloader, Konfigürasyon ve Yaşam Döngüsü**
  - `core/Autoloader.php` (PSR-4, sıfır Composer).
  - `core/App.php`, `core/Request.php`, `core/Response.php`.
  - `public/index.php` ve Apache/LiteSpeed `.htaccess` kuralları.
- **Alt Faz 1.2: Veritabanı Katmanı (PDO)**
  - `core/Database.php`: Bağlantı havuzu, Prepared Statements, Transaction ve basit Query Builder yardımcıları.
- **Alt Faz 1.3: Router ve Olay (Event/Hook) Motoru**
  - `core/Router.php`: Parametreli URL'ler (`/tr/{slug}`, `/go/{slug}`, özel admin yolu).
  - `core/Event.php`: `listen`, `dispatch`, `filter`, `apply` öncelik sıralamalı kanca sistemi.
- **Alt Faz 1.4: Tek Tık Kurulum Sihirbazı (`install.php`)**
  - Sunucu uyumluluk testi (PHP 8.4+, PDO, GD/Imagick, yazma izinleri).
  - Veritabanı tablolarının kurulumu, özel Admin URL belirleme, ilk yönetici hesabı oluşturma ve `install.php`'yi kendini imha etme.

## FAZ 2: İçerik Yönetimi, Editör ve Medya Motoru
- **Alt Faz 2.1: Admin Paneli Çerçevesi ve Kimlik Doğrulama**
  - Modern, sıfır JS framework'lü, karanlık/aydınlık mod destekli admin arayüzü.
  - Giriş, çıkış, oturum güvenliği (`SameSite=Strict`, `HttpOnly`).
- **Alt Faz 2.2: Yazı, Sayfa, Kategori, Etiket ve Çoklu Dil (i18n)**
  - CRUD işlemleri, `translation_group_id` ile `/tr/` ve `/en/` eşleştirme.
  - Sadece son 5 değişikliği tutan hafif Revizyon (Sürüm Geçmişi) sistemi.
- **Alt Faz 2.3: Hibrit Editör (Markdown + Hafif Blok) ve Sıfır JS TOC**
  - Vanilla JS tabanlı hızlı Markdown/Blok editörü.
  - H2/H3 başlıklarından sunucu tarafında otomatik İçindekiler Tablosu (TOC) üretimi.
- **Alt Faz 2.4: Otomatik WebP/AVIF Medya Motoru**
  - Yüklenen JPG/PNG görselleri GD/Imagick ile anında WebP (ve destekliyorsa AVIF) formatına çevirme.
  - Mobil/tablet/masaüstü için otomatik `srcset` boyutları üretme.

## FAZ 3: Süper Güçler (2026 SEO/GEO, Performans, Güvenlik)
- **Alt Faz 3.1: 2026 SEO & GEO Motoru (`core/SeoEngine.php`)**
  - Otomatik JSON-LD (Article, FAQ, HowTo, Author E-E-A-T, Breadcrumb).
  - Dinamik `/llms.txt` ve AI botlarına özel temiz Markdown uç noktası.
  - Dinamik parçalı XML Sitemap ve yayınlama anında otomatik IndexNow pingi.
  - Otomatik 301/410 yönlendirme ve 404 Avcısı.
  - Akıllı İç Linkleme Asistanı (editörde eski yazılara link önerisi).
- **Alt Faz 3.2: Statik HTML Page Cache & LiteSpeed Entegrasyonu**
  - `storage/cache/` altında statik HTML önbellekleme + `.htaccess` ile PHP'yi uyandırmadan sunum.
  - `X-LiteSpeed-Cache-Control` başlıkları ve yazı güncellenince hedefli cache temizleme.
- **Alt Faz 3.3: Güvenlik Kalkanı (`core/Security.php`)**
  - Özel/rastgele Admin URL, Google Authenticator (TOTP) 2FA.
  - Dosya/APCu tabanlı kademeli Rate Limiting.
  - CSP, HSTS, X-Frame-Options yöneticisi ve Çekirdek Dosya Bütünlük (Hash) Kontrolü.
- **Alt Faz 3.4: Çerezsiz Dahili Analitik & Yorum Koruması**
  - KVKK/GDPR dostu çerezsiz okuma/süre takibi.
  - Honeypot + Zamanlayıcı + Cloudflare Turnstile destekli spam'sız yorum sistemi.

## FAZ 4: Modüler Ekosistem, Yedekleme ve WordPress Göçü
- **Alt Faz 4.1: Eklenti Motoru & Panic Shield (Safe Mode)**
  - `plugin.json` okuyucu, eklenti aç/kapat, hata anında otomatik izole etme.
- **Alt Faz 4.2: Saf PHP Tema & Child-Theme Motoru**
  - Varsayılan ultra hızlı tema (`themes/default`), 100/100 Core Web Vitals (INP) uyumlu.
- **Alt Faz 4.3: WordPress WXR (`.xml`) Göç Motoru (`modules/wp_importer`)**
  - Gutenberg bloklarını ve shortcode'ları temizleme, görselleri çekip WebP yapma, URL eşleme ve otomatik 301.
- **Alt Faz 4.4: Tek Tıkla Yedekleme**
  - Veritabanı (`.sql`) + `uploads/` klasörünü tek `.zip` olarak indirme.
