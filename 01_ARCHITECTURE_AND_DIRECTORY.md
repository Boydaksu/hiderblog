# SİSTEM MİMARİSİ VE KLASÖR YAPISI

## 1. Klasör Yapısı
```text
/
├── public/                     # Web sunucusu kök dizini (DocumentRoot)
│   ├── index.php               # Tek giriş noktası (Front Controller)
│   ├── .htaccess               # Apache & LiteSpeed kuralları (Statik Cache + Rewrite)
│   ├── assets/                 # Çekirdek admin CSS/JS (Vanilla)
│   └── uploads/                # Medya dosyaları (WebP/AVIF + srcset)
├── core/                       # Çekirdek Sistem (Güncellemelerde burası yenilenir)
│   ├── Autoloader.php          # 30 satırlık PSR-4 sıfır bağımlılık autoloader
│   ├── App.php                 # Uygulama yaşam döngüsü yöneticisi
│   ├── Router.php              # Hızlı regex/statik rota çözücü
│   ├── Request.php             # HTTP istek soyutlaması
│   ├── Response.php            # HTTP yanıt + LiteSpeed/Cache header yöneticisi
│   ├── Database.php            # PDO Wrapper (MySQL/MariaDB + SQLite sürücüsü)
│   ├── Event.php               # Hook / Event & Filter Dispatcher
│   ├── Cache.php               # Statik HTML Page Cache + Fragment Cache
│   ├── Security.php            # CSRF, Rate Limit, 2FA (TOTP), Integrity Hash
│   ├── SeoEngine.php           # 2026 SEO & GEO (JSON-LD, llms.txt, IndexNow)
│   ├── MediaEngine.php         # GD/Imagick WebP/AVIF dönüştürücü & srcset
│   ├── PluginManager.php       # Eklenti yükleyici + Panic Shield (Safe Mode)
│   ├── ThemeManager.php        # Saf PHP Tema & Child-Theme motoru
│   └── Controllers/            # Çekirdek Admin & Ön Yüz kontrolcüleri
├── modules/                    # Çekirdekle gelen resmi dahili modüller (Aç/Kapat)
│   ├── ads/                    # Akıllı Reklam Slotları (v2)
│   ├── affiliate/              # /go/ Link Maskeleme (v2)
│   ├── ai_assistant/           # BYOK Gemini/OpenAI/Claude (v2)
│   ├── analytics/              # Çerezsiz Dahili Analitik (v1/v2)
│   ├── newsletter/             # E-Bülten & Partili SMTP Kuyruğu (v2)
│   └── wp_importer/            # WordPress WXR (.xml) Göç Motoru (v1)
├── plugins/                    # 3. parti kullanıcı eklentileri
│   └── example-plugin/
│       ├── plugin.json         # Manifesto (ad, sürüm, min_php, kancalar)
│       ├── migrations.sql      # Eklentiye özel tablolar
│       └── bootstrap.php       # Eklenti giriş noktası
├── themes/                     # Temalar
│   ├── default/                # Varsayılan ultra hızlı tema
│   │   ├── theme.json
│   │   ├── layouts/
│   │   ├── partials/
│   │   └── assets/
│   └── default-child/          # Alt tema (Child-Theme) desteği
├── storage/                    # Yazılabilir veri alanı (Web'den erişime kapalı)
│   ├── cache/                  # Statik HTML sayfalar & hız önbelleği
│   ├── logs/                   # Hata, Güvenlik ve Panic Shield logları
│   ├── backups/                # Tek tıkla .zip yedekler
│   └── database.sqlite         # SQLite modu aktifse tek dosya veritabanı
├── config.php                  # Kurulum sihirbazının ürettiği ayar dosyası
└── install.php                 # Kurulum sonrası kendini silen tek tık sihirbaz
```

## 2. Olay Tabanlı Hook (Kanca) ve Filter Motoru (`core/Event.php`)
WordPress'in spagetti global fonksiyonları yerine modern statik/container tabanlı Event & Filter sistemi:
- **Action (Olay):** `Event::listen('post.after_save', fn(array $post) => ... , priority: 10);`
- **Tetikleme:** `Event::dispatch('post.after_save', $post);`
- **Filter (Filtre):** `Event::filter('content.render', fn(string $html) => ... );`
- **Uygulama:** `$html = Event::apply('content.render', $rawHtml);`

## 3. Panic Shield (Güvenli Mod / Eklenti İzolasyonu)
- Her eklenti `try { ... } catch (\Throwable $e)` bloğu içinde yüklenir.
- Kritik bir hata veya Fatal Error (`register_shutdown_function`) bir eklenti dizininden (`/plugins/xyz/`) kaynaklanırsa:
  1. Çekirdek `storage/logs/panic.log` dosyasına hatayı yazar.
  2. Veritabanında veya `storage/disabled_plugins.json` içinde ilgili eklentiyi otomatik `inactive` yapar.
  3. Ziyaretçiye beyaz ekran (WSOD) göstermek yerine sayfa normal şekilde açılmaya devam eder; admin panelinde kırmızı uyarı banner'ı çıkar.
