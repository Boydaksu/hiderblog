# HiderBlog — Canlıya çıkış rehberi

Bu rehber, siteyi paylaşımlı bir hostinge (cPanel/FTP) ilk kez kurmayı, içeriği taşımayı, güncellemeyi ve yedekten dönmeyi adım adım anlatır.

Komutların hepsi sunucuda SSH ya da cPanel "Terminal" ile çalışır. SSH yoksa her adımın panelden yapılan bir karşılığı da var.

---

## 1. Önce kontrol edin

- **PHP 8.4 veya üstü.** cPanel → "Select PHP Version" ekranından seçin.
- **Gerekli eklentiler:** `pdo_sqlite` (ya da MySQL kullanacaksanız `pdo_mysql`), `mbstring`, `openssl`, `sodium`, `zip`, `gd`, `xmlreader`, `curl`.
- **SSL açık olsun.** cPanel → "SSL/TLS Status" → AutoSSL. Site adresi `https://` ile başlamalı. Yeni alan adında sertifikanın çıkması birkaç dakika ile birkaç saat sürebilir; tarayıcıda `https://alanadiniz.com` kilit simgesiyle açılmadan kuruluma başlamayın, sihirbaz HTTPS olmadan çalışmaz.
- **Yerel `config.php` dosyasını sunucuya kopyalamayın.** Kurulum sihirbazı yeni ve gizli anahtarlar üretir. Yerel kopyadaki anahtarlar eski arşivlerde paylaşıldığı için canlıda kullanılmamalı.

## 2. Paketi hazırlayın

Kendi bilgisayarınızda, proje klasöründe:

```bash
php tools/build_clean_release.php
```

```bash
php tools/verify_release_zip.php
```

Sonuç `dist/hiderblog-release-clean.zip` dosyasıdır. İçinde veritabanı, `config.php`, oturum ya da yedek dosyası olmaz; ikinci komut bunu doğrular.

## 3. Dosyaları yerleştirin

**Önerilen yöntem:** uygulama dosyaları web kökünün dışında, yalnızca `public/` içeriği web kökünde durur.

**En kolay yol (Apache/LiteSpeed, cPanel'lerin çoğu):** ZIP'i olduğu gibi `public_html` içine açın. Paketin kökündeki `.htaccess` `/.well-known/` (AutoSSL / ACME doğrulamaları) hariç istekleri `public/` klasörüne yönlendirir; `core/`, `modules/`, `storage/` ve `config.php` web'den erişilemez. Sunucuda `mod_rewrite` kapalıysa site açılmaz ve ne yapılacağını anlatan bir sayfa görünür. Dosya Yöneticisi'nde gizli dosyaları (`.htaccess`) göstermeyi açın; ZIP'i açarken bu dosyanın da gelmesi gerekir.

- **Alan adı ve alt alan adı kuralı:** Kurulum **kök alan adı** (`https://alanadiniz.com`) veya **alt alan adı** (`https://blog.alanadiniz.com`) üzerinde yapılmalıdır. Alt klasör (`/blog`) kurulumları desteklenmez ve kurulum sihirbazı tarafından reddedilir.
- **Alan adının kök klasörünü `public/` olarak seçebiliyorsanız:** ZIP'i bir klasöre açın ve alan adının "Document Root" ayarını o klasördeki `public/` yapın.
- **cPanel'de kök klasör `public_html` olarak sabitse:** `deploy/cpanel-sibling-bootstrap.md` dosyasındaki "private + public_html" yerleşimini uygulayın.
- **Nginx kullanıyorsanız:** `deploy/nginx-hiderblog.conf.example` dosyasındaki kuralları kullanın. Özellikle `uploads/` içinde betik çalıştırmayı kapatan kural önemli.

## 4. Kurulum sihirbazı

1. Tarayıcıdan `https://alanadiniz.com/install.php` adresini açın.
2. **Kurulum anahtarı:** sihirbaz ilk açıldığında `storage/kurulum-anahtari.txt` dosyasını oluşturur. Dosya Yöneticisi'nde bu dosyayı açın, içindeki anahtarı sihirbazdaki alana yapıştırın. Böylece sizden önce siteyi bulan biri kurulumu yapamaz. Anahtar 2 saat geçerlidir; süresi dolarsa sayfayı yenileyin, dosyaya yenisi yazılır. Kurulum bitince dosya silinir.
3. Site adını, adresini (https ile), veritabanını (SQLite önerilir) ve yönetici bilgilerini girin. Kurulum sihirbazı `security.allowed_hosts` ayarını girdiğiniz alan adına göre otomatik doldurur.
4. **Yönetim adresi** için tahmin edilmesi zor bir kelime seçin (`admin` ya da `yonetim` değil).

Kurulum bitince `install.php` kendini kilitler; kurulum tamamlandıktan sonra kök dizindeki `install.php` başarısız güvenli (fail-closed) olarak `503` ve `X-Robots-Tag: noindex, nofollow` döner.

## 5. İlk kontroller

```bash
php migrate.php
php doctor.php
```

- `php migrate.php` ile performans indeksleri (`0013_performance_indexes` dahil) dahil bekleyen veritabanı şema güncellemelerini doğrulayın/uygulayın.
- `✗` ile başlayan satırlar düzeltilmeden siteyi duyurmayın; `!` satırları uyarıdır.
- Doctor, tahmin edilebilir yönetim adresini, eksik cron'u, yedek yokluğunu, arama motorundan gizleme (`seo_hide_from_search = 1`) ve bakım modu (`maintenance_enabled = 1`) açık kaldığında uyarı verir.

Ardından şunları yapın:

- **Lansmana kadar siteyi gizleyin.** Admin → SEO ve yönlendirmeler → "Siteyi arama motorlarından gizle". Açıkken `robots.txt` her şeyi kapatır, sayfalar `X-Robots-Tag: noindex, nofollow` ve meta `noindex` alır, beslemeler/site haritası boşalır, `/llms.txt` kapatılır ve panelin üstünde sarı bir uyarı durur. Yayına çıkarken kapatmayı unutmayın.

- **Ters proxy / Cloudflare arkasındaysanız:** Gerçek ziyaretçi IP'sinin doğru okunması için `config.php` içinde `security.trusted_proxies` tanımlayın veya sunucu ortam değişkeni olarak `HIDERBLOG_TRUSTED_PROXIES` (virgülle ayrılmış IP/CIDR) ayarlayın.

- **Cron'u ekleyin.** cPanel → "Cron Jobs" → her 5 dakikada bir:
  ```text
  /usr/local/bin/php /home/KULLANICI/private/cron.php > /dev/null 2>&1
  ```
  Yol hosting'inize göre değişir; `php doctor.php` size doğru yolu önerir. Cron olmadan zamanlanmış yazılar ve e-bülten yalnızca sitede ziyaretçi varken (`pseudo` cron) ilerler; ayrıca ağır görevler (`scheduled_backup` ve `check_broken_external_links`) `pseudo` cron sırasında atlanır. Harici cron webhook kullanıyorsanız belirteci sorgu parametresi yerine `X-Cron-Token` HTTP başlığıyla gönderin.
- **İki adımlı doğrulamayı (2FA) açın:** admin → Güvenlik.
- **E-postayı açın.** Güvenlik için kurulum e-posta gönderimini kapalı başlatır; kapalıyken şifre sıfırlama, bülten onayı/kampanyası ve iletişim formu bildirimleri **hiç gitmez**. `config.php` içinde:
  ```php
  'safety' => [
      // ...
      'allow_outbound_dispatches' => true,
  ],
  ```
  Sonra admin → E-Bülten'den SMTP (ya da Resend/SES) ayarlarını girip deneme e-postası gönderin. SMTP girilmezse PHP `mail()` kullanılır; paylaşımlı hostingte bu e-postalar çoğu zaman spam'e düşer. `php doctor.php` ve panel ana sayfası e-posta kapalıyken uyarır.
- **Reklam kodu:** admin → Reklamlar'a girdiğiniz AdSense ve slot kodlarının script/iframe adresleri güvenlik politikasına (CSP) otomatik eklenir. Güvenlik ayarlarına kendi CSP'nizi yazdıysanız bu otomatik ekleme yapılmaz.
- **Search Console:** `https://alanadiniz.com/sitemap.xml` adresini ekleyin.

## 6. İçeriği taşıma

**Yerel siteden canlıya:**

1. Kendi bilgisayarınızda:
   ```bash
   php backup.php create
   ```
2. Oluşan `storage/backups/hiderblog-backup-….zip` dosyasını canlı sitede admin → Yedekler → "Başka sunucudan yedek yükle" ile yükleyin.
3. Önce **Doğrula** düğmesine basın, sonra "Bu yedeğe geri dön" → `GERİ YÜKLE` yazıp onaylayın.
4. Geri yüklemeden sonra kullanıcılar yedekteki haline döner; yerel yönetici hesabınızla giriş yaparsınız.

Yerel yedek farklı bir uygulama anahtarıyla alındığı için sistem bir uyarı gösterir. Bu beklenen bir durumdur: içerik eksiksiz gelir, ama 2FA'yı canlıda yeniden kurmanız gerekir.

**WordPress'ten taşıma:**

1. WordPress → Araçlar → Dışa Aktar ile `.xml` dosyası alın.
2. Admin → WP Göç ile yükleyin. Sayfa açık kaldıkça içe aktarma parça parça ilerler.
3. Önce bir deneme kurulumunda deneyin; eski adreslerin 301 yönlendirmeleri otomatik oluşur.

## 7. Güncelleme (yeni sürüm geldiğinde)

1. **Yedek alın ve bilgisayarınıza indirin:** admin → Yedekler → "Oluştur ve hemen indir".
2. **Yeni ZIP'teki dosyaları** sunucudakilerin üzerine kopyalayın. `config.php` ile `storage/` klasörüne dokunmayın.
3. **Veritabanını güncelleyin:**
   ```bash
   php migrate.php
   ```
   SSH yoksa admin → Veritabanı → "Yedek al ve güncelle" düğmesini kullanın. Bu adım siteyi kısa süre bakım moduna alır, kendi yedeğini alır ve sayfa önbelleğini temizler.
4. **Son kontrol:**
   ```bash
   php doctor.php
   ```

## 8. Düzenli yedek

Haftada bir yedek alın ve **sunucu dışına** indirin. Sunucu çökerse, sunucudaki yedek de gider.

Yedek almayı cron'a da bağlayabilirsiniz (her pazartesi 04:00):

```text
0 4 * * 1 /usr/local/bin/php /home/KULLANICI/private/backup.php create > /dev/null 2>&1
```

## 9. Bir şey ters giderse

```bash
php backup.php list
```

```bash
php backup.php verify hiderblog-backup-….zip
```

```bash
php backup.php restore hiderblog-backup-….zip --yes
```

Geri yükleme her zaman önce o anki durumun yedeğini alır; yani geri yükleme de geri alınabilir.

**Yönetici parolasını unuttuysanız:**

```bash
php user.php reset-password KULLANICI_ADI
```

Yeni parola ekranda görünmeden iki kez sorulur, kullanıcının bütün oturumları kapatılır ve işlem denetim günlüğüne yazılır.

## Bilinen sınırlar

- **MySQL/MariaDB:** destekleniyor; migration'lar her push'ta MariaDB 10.11'de test ediliyor. Çalışma zamanı testleri SQLite ile koşuyor, bu yüzden küçük ve orta siteler için SQLite önerilir.
- **Panelden yapılamayanlar:** `doctor.php` sağlık raporu ve unutulan parolanın sıfırlanması terminal ister (e-posta açıksa parola sıfırlama e-postayla da yapılır).
- **Dondurulmuş özellikler:** AI asistanı, REST API, webhook'lar, otomatik güncelleyici, eklentiler, içerik kilidi, S3 kapalı gelir.
