# HiderBlog cPanel Sabit `public_html` + `private/` Sibling Kurulum Rehberi

Paylaşımlı cPanel sunucularında ana alan adının web kökü çoğu zaman `/home/<kullanici>/public_html` olarak sabitlenmiştir ve `DocumentRoot` değeri `public/` alt klasörüne çevrilemez. HiderBlog, hassas dosyaları (`config.php`, `storage/`, `core/`, `modules/`, `plugins/`, `themes/`) doğrudan internetten erişilebilen `public_html/` dışına çıkarmak için **Private Sibling** profilini yerleşik olarak destekler.

## Dizin Yerleşimi

```text
/home/<kullanici>/
├── private/                      # Web dışındaki özel uygulama kökü (dışarıdan erişilemez)
│   ├── core/
│   ├── modules/
│   ├── plugins/
│   ├── storage/                  # SQLite DB, log, session, cache, .installed.lock
│   ├── themes/
│   ├── cron.php, migrate.php, backup.php, doctor.php, user.php
│   └── config.php                # Kurulum sihirbazı tarafından 0600 izniyle oluşturulur
└── public_html/                  # Yalnızca public/ içeriği buraya kopyalanır
    ├── .htaccess
    ├── index.php                 # Otomatik olarak ../private veya HIDERBLOG_PRIVATE_ROOT'u bulur
    ├── install.php               # Kurulum bitince silinir ve kilitlenir
    ├── assets/
    └── uploads/
        └── .htaccess             # PHP/CGI çalıştırmayı kapatır
```

## Kurulum Adımları

1. Arşivdeki `core/`, `modules/`, `plugins/`, `storage/`, `themes/`, `config.example.php`, `cron.php`, `migrate.php`, `backup.php`, `doctor.php`, `user.php` dosya ve klasörlerini `/home/<kullanici>/private/` içine taşıyın.
2. Arşivdeki `public/` dizininin **içindekileri** (kendisini değil) `/home/<kullanici>/public_html/` içine yerleştirin.
3. Kurulum anahtarı: sihirbaz ilk açıldığında `/home/<kullanici>/private/storage/kurulum-anahtari.txt` dosyasını oluşturur; Dosya Yöneticisi'nde açıp içindeki anahtarı sihirbaza yapıştırın. Anahtarı kendiniz belirlemek isterseniz `HIDERBLOG_INSTALL_TOKEN` ortam değişkenini kullanabilirsiniz.
4. Tarayıcıdan `https://alanadiniz.com/install.php` adresine gidip kurulumu tamamlayın. Kurulum sonrasında `config.php` ve `storage/.installed.lock` `/home/<kullanici>/private/` içinde oluşturulur ve `install.php` otomatik olarak silinir/kilitlenir.
5. Eğer `private/` yerine farklı bir klasör adı (ör. `/home/<kullanici>/hb_private`) kullanmak isterseniz `.htaccess` veya VirtualHost içine şu satırı ekleyin:

```apache
SetEnv HIDERBLOG_PRIVATE_ROOT /home/<kullanici>/hb_private
```
