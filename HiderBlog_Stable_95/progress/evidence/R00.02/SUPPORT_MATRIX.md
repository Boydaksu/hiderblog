# Destek Matrisi ve Ortam Sınırları — R00.02

- **Tarih UTC:** 2026-11-29T07:56:03Z
- **Donanım:** Intel Core i7-13700H (20 mantıksal CPU), 29.70 GB RAM, Windows 10/11 (`10.0.26300` x64)
- **Hedef Sınır:** İzole `php -S` ve sentetik SQLite fixture üzerinde canlı ölçüm yapılmıştır; başlatılmamış dış servisler açıkça `blocked` olarak işaretlenmiştir.

| Bileşen / Profil | Durum | Sürüm / Detay | Kanıt / Not |
|---|---|---|---|
| PHP 8.4 CLI & Built-in Server (`php -S`) | **TESTED (PASS)** | PHP 8.4.24 (NTS VC2022 x64, `memory_limit=128M`, `opcache=no`, `apcu=no`) | 151+ PHP dosyası `php -l` PASS; 14 rota HTTP smoke PASS |
| SQLite 3 (WAL) | **TESTED (PASS)** | SQLite 3.53.2 (`pdo_sqlite`, `sqlite3`) | 3-yazı ve 100-yazı sentetik fixture (`PRAGMA integrity_check=ok`, `FK=0`) |
| JS Araç Zinciri (Node) | **TESTED (PASS)** | Node `v23.11.1` | `node --check` (`admin.js`, `editor.js`) PASS |
| Paket Yöneticileri (Composer / npm) | **TESTED (AVAILABLE)** | Composer `2.10.2`, npm `10.9.2` (`C:\ServBay\bin\`) | PowerShell kabuğunda sürümler doğrulandı; PHP `proc_open` alt kabuğunda `.cmd` wrapper'ları `unavailable` döndüğünden `build/sbom.json` içinde `unavailable` olarak kayıtlıdır (ağsız sandbox nedeniyle harici paket indirilmedi) |
| Tarayıcı (Headless Chrome) | **TESTED (PASS)** | Google Chrome (`chrome.exe --headless=new`) | 4 gerçek ekran görüntüsü (desktop `1440x900` & mobil `375x812`) |
| MariaDB / MySQL Sunucu Paritesi | **BLOCKED** | Binary paketi mevcut (`C:\ServBay\packages\mariadb`), ancak sandbox içinde DB servisi çalışmıyor (`pdo_mysql` yüklü) | Canlı MariaDB/MySQL bağlantı & 10k/100k parite testleri R02/R03 ortam kurulumu gerektirir |
| Apache `httpd` / LiteSpeed / Nginx | **BLOCKED** | `httpd.cmd` mevcut ancak web sunucu daemon'u ve `.htaccess`/Nginx vhost profili sandbox'ta başlatılmadı | `.htaccess` rewrite/cache bypass ve Nginx kuralları R01.06/R01.08'de gerçek web sunucusu gerektirir |
| OPcache & APCu PHP-FPM Profili | **BLOCKED** | CLI ortamında `opcache=no`, `apcu=no` | Gerçek PHP-FPM + OPcache/APCu yük benchmarkı ayrı sunucu profili gerektirir |
| 10.000 / 100.000 Yazı & 50 Eşzamanlı Yük | **BLOCKED** | Tek iş parçacıklı `php -S` 50 eşzamanlı worker modeli değildir; R00.02'de 3 ve 100 yazı + 10 eşzamanlı `curl_multi` ölçüldü | Çoklu worker Apache/Nginx/FPM + MariaDB altında R03/R09'da ölçülecek |
| Dış Servisler (SMTP/S3/IndexNow/GitHub) | **DEFERRED (MOCK)** | Ağsız sandbox (`HTTP_PROXY` yerel testlerde bypass edildi) | Kurallara uygun olarak mock/test sink ile sonraki fazlarda test edilecek |
