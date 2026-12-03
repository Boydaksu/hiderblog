# HiderBlog

**Türkçe** · [English](README.en.md)

**Paylaşımlı hostingde çalışan, eklentiye ihtiyaç duymayan, hızlı ve güvenli bir blog motoru.**

WordPress'te onlarca eklentiyle kurulan SEO, önbellek, yedek, güvenlik ve göç araçları HiderBlog'da yerleşik gelir. Kurmak için ZIP'i yüklemek yeterli: Composer, Node, root erişimi ya da özel sunucu gerekmez. Bir veritabanı dosyası (SQLite) ya da MySQL/MariaDB ile çalışır.

![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777bb4)
![Bağımlılık yok](https://img.shields.io/badge/%C3%BCretim%20ba%C4%9F%C4%B1ml%C4%B1l%C4%B1%C4%9F%C4%B1-yok-2f6b3a)
![Veritabanı](https://img.shields.io/badge/veritaban%C4%B1-SQLite%20%7C%20MariaDB-a8361a)
![Sürüm](https://img.shields.io/badge/s%C3%BCr%C3%BCm-2.4.0-1c1b19)
![Lisans: MIT](https://img.shields.io/badge/lisans-MIT-5f5b54)

<p>
  <img src="docs/screenshots/ana-sayfa.png" alt="HiderBlog ana sayfası: büyük görselli manşet, sağ sütunda çok okunanlar ve editörün seçimi" width="74%">
  <img src="docs/screenshots/mobil.png" alt="HiderBlog ana sayfasının telefondaki görünümü" width="24%">
</p>

---

## İçindekiler

- [Neden HiderBlog?](#neden-hiderblog)
- [Özellikler](#özellikler)
- [Ekran görüntüleri](#ekran-görüntüleri)
- [Gereksinimler](#gereksinimler)
- [Hızlı başlangıç (bilgisayarınızda)](#hızlı-başlangıç-bilgisayarınızda)
- [Canlıya kurulum](#canlıya-kurulum)
- [Yapılandırma](#yapılandırma)
- [WordPress'ten taşıma](#wordpressten-taşıma)
- [Güncelleme ve yedek](#güncelleme-ve-yedek)
- [Komut satırı araçları](#komut-satırı-araçları)
- [Geliştirme](#geliştirme)
- [Proje yapısı](#proje-yapısı)
- [Lisans](#lisans)

---

## Neden HiderBlog?

| İhtiyaç | WordPress'te genellikle | HiderBlog'da |
|---|---|---|
| SEO etiketleri, yapısal veri, site haritası | Yoast / Rank Math eklentisi | Yerleşik, her sayfa türü için |
| Sayfa önbelleği | WP Rocket, W3 Total Cache | Yerleşik statik sayfa önbelleği + LiteSpeed etiketleri |
| WebP/AVIF görseller | Ayrı optimizasyon eklentisi | Yüklemede otomatik, `srcset` ile |
| Yedek ve geri yükleme | UpdraftPlus vb. | `backup.php` + panel, geri yükleme öncesi güvenlik yedeği |
| 301 yönlendirme, 404 kaydı | Redirection eklentisi | Yerleşik |
| İki adımlı giriş, denetim günlüğü | Güvenlik eklentileri | Yerleşik |
| Ziyaretçi istatistiği | Google Analytics + çerez bandı | Çerezsiz, IP saklamayan yerleşik analitik |
| WordPress'ten taşıma | — | Adresleri koruyan göç aracı + göç raporu |

Bunlara ek olarak:
- **Üretimde sıfır bağımlılık:** dışarıdan indirilen kütüphane yok, güncellenmesi unutulan eklenti yok.
- **Az saldırı yüzeyi:** ön yüzde tek bir küçük script var (açık/koyu düğmesi, kod kopyalama, içindekiler); mobil menü JavaScript'siz çalışır. Kullanıcıdan gelen HTML sunucuda temizlenir.
- **Paylaşımlı hostinge göre tasarlandı:** cron yoksa uzun işler panelden adım adım ilerletilebilir; paket `public_html` içine olduğu gibi açılabilir.

## Özellikler

### Yazarlık
- Markdown editörü: araç çubuğu, düzenle / bölünmüş / önizleme görünümü, otomatik kayıt.
- Özel bloklar: ipucu, uyarı, bilgi, önemli, özet, SSS, adım adım, artılar/eksiler (`:::tip Başlık` … `:::`).
- **Çakışma koruması:** aynı yazı iki sekmede düzenlenirse sessizce üzerine yazılmaz.
- Tam revizyon geçmişi ve geri alma, zamanlanmış yayın.
- Yazı serileri, kategoriler, etiketler, menü yönetimi.
- Çok dilli içerik (TR/EN) ve çeviri bağlantıları.
- Yazar → editör onayı → yayın akışı; aylık **yayın takvimi** ve dahili editör notu.
- **Editörün seçimi:** yazı düzenleyicideki onay kutusuyla ana sayfanın sağ sütununa çıkar.
- **Editörde SEO paneli:** Google önizlemesi, karakter sayaçları ve canlı kontrol listesi (başlık/açıklama uzunluğu, ara başlıklar, alt metni eksik görseller, iç bağlantı, öne çıkan görsel).

### Ön yüz tasarımı
- **Dergi düzeni:** yapışkan üst çubuk (logo, geniş arama kutusu, dil, açık/koyu düğmesi) ve altında menü satırı; açık sayfanın menü bağlantısı işaretli. Başlıklar modern sans, okuma metni serif.
- **Sağ sütunlu ana sayfa:** solda büyük manşet ve kart ızgarası; sağda "Bu hafta çok okunanlar" (istatistik modülünden), "Editörün seçimi", konular ve e-bülten kutusu. Sağda gösterilecek bir şey yoksa sayfa tek sütuna döner.
- **Yazı sayfası:**
  - başlığın altında paylaşım düğmeleri (X, LinkedIn, WhatsApp, e-posta)
  - geniş ekranda solda yapışkan içindekiler; okunan bölüm vurgulu, altında "Okundu %" çubuğu
  - "Kısa cevap" kutusu, yazar baş harf rozeti
  - yazı sonunda ilgili yazılar ile önceki/sonraki bağlantıları
- **Kategori ve etiket sayfaları:** başlıkta tür ve yazı sayısı, yazılar kart ızgarasında.
- **Renk modu:** panelden Açık / Koyu / Otomatik; ziyaretçinin seçimini hatırlayan düğme.
- **Mobil ve erişilebilirlik:**
  - 360 px telefonda taşmasız
  - klavye ile gezilebilir
  - renk kontrastı WCAG AA (testle denetlenir)

### Yönetim paneli
- **Koyu "komuta merkezi":** panel varsayılan olarak koyu açılır; açık tema düğmesi durur, seçim hatırlanır.
- **Beş gruplu ikon şeridi:** Panel, İçerik, Kitle, Site, Sistem. Bir gruba gelince ya da tıklayınca sayfaları yanda açılır; telefonda çekmece içinde liste olur. Eklentilerin menü öğeleri bölümlerine göre kendiliğinden yerleşir.
- **Komut kutusu (⌘K / Ctrl+K):** ekranlara git, yazı ara, komut çalıştır.
- **Kontrol paneli:**
  - durum ışıkları: site yayında/bakımda/gizli, cron, son yedek, e-posta, güvenlik/2FA; her biri ilgili ekrana götürür
  - "Bugün" kartı: görüntülenme, tekil ziyaretçi, düne göre değişim, 7 günlük çizgi
  - "Sırada" listesi: onay bekleyen yorum, incelemedeki yazı, okunmamış mesaj, zamanlanmış yazı, taslaklar
- Listeler telefonda kart görünümüne geçer.

### SEO ve görünürlük
- Canonical, robots ve site haritası kararları tek bir politikadan verilir.
- **Her sayfa türü için yapısal veri:**
  - yazı: Article, BreadcrumbList, FAQPage, HowTo
  - ana sayfa: WebSite + site içi arama kutusu
  - kategori ve seri: CollectionPage
  - yazar: ProfilePage
- Open Graph ve Twitter kartları, `hreflang`.
- Açıklaması girilmemiş sayfalar için otomatik açıklama.
- **Beslemeler ve bildirim:** RSS ve JSON Feed, IndexNow ile anında bildirim.
- **Yapay zekâ arama motorları için:** `llms.txt` ve `Accept: text/markdown` isteklerine temiz Markdown çıktısı.
- **Lansman öncesi gizleme:** SEO ayarlarındaki "Siteyi arama motorlarından gizle" açıkken `robots.txt` her şeyi kapatır, sayfalar `noindex`, site haritası boş olur; panelin üstünde uyarı durur.
- **Bağlantı sağlığı:**
  - 301/410 yönlendirme yönetimi ve 404 kaydı (tek tıkla yönlendirmeye çevirme)
  - kırık bağlantı tarayıcısı ve toplu onarım
  - iç bağlantı önerileri

### Performans
- **Statik sayfa önbelleği:**
  - ilgili sayfalar yazı kaydedilince kendiliğinden yenilenir
  - tema dosyaları değişince eski sayfalar kendiliğinden düşer
  - LiteSpeed Cache etiketleriyle uyumlu
- Görseller WebP/AVIF, `srcset`, açık `width`/`height`; en büyük görsele `fetchpriority`.
- Sürümlü CSS/JS adresleri: güncellemeden sonra ziyaretçi eski dosyayı görmez.
- SQLite WAL kipinde; sık kullanılan sorgular için indeksler.

### Güvenlik
- **İçerik ve yetki:**
  - sunucu tarafı HTML temizleyici
  - merkezi yetki ve içerik erişim politikaları
  - tüm SQL sorguları parametreli; aramalarda `%`/`_` kaçışı
- **Tarayıcı ve ağ:**
  - CSP: panelde nonce, önbellekli ön yüzde köken ve SHA-256 özeti
  - dış isteklerde SSRF korumalı HTTP istemcisi
  - açık yönlendirme koruması
- **Hesaplar ve sırlar:**
  - şifreli anahtar kasası
  - TOTP iki adımlı doğrulama, hassas işlemlerde yeniden doğrulama
  - denetim günlüğü
  - tahmin edilemeyen yönetim adresi
- **Kurulum:** sihirbaz yalnızca sunucuya yazılan kurulum anahtarıyla çalışır, bitince kendini kilitler.
- **Kapalı başlayan riskli özellikler:** dış ağ erişimi ve e-posta gönderimi gibi (bkz. [Yapılandırma](#yapılandırma); `php doctor.php` hatırlatır).

### İsteğe bağlı modüller
Panelden açılıp kapanır; kapalı modülün rotası, menüsü ve sorgusu yüklenmez.

| Modül | Ne yapar |
|---|---|
| Reklam | Yazı içi ve kenar reklam alanları, AdSense/Auto-Ads `<head>` kodu, yazı/kategori hariç tutma; kod kaynakları CSP'ye otomatik eklenir, sayfa önbelleğiyle uyumlu |
| Affiliate | `/go/` kısa bağlantıları, tıklama sayımı, `nofollow sponsored`, yasal bilgilendirme kutusu, CSV dışa aktarma, kırık hedef taraması |
| E-bülten | Abone listesi, çift onay, kuyrukla gönderim (SMTP/Resend/SES), haftalık otomatik özet |
| İletişim | `:::contact-form` bloğu, spam korumalı form, panelde gelen kutusu ve e-posta bildirimi |
| Tepkiler | Yazı altında çerezsiz tepki düğmeleri, bağlantı kopyalama, okuma ilerleme çubuğu |
| Kod ve gömüler | Sunucu tarafı kod vurgulama + kopyalama, YouTube/Vimeo/CodePen `:::embed`, görsel lightbox |
| WordPress içe aktarma | WXR dosyasından yazı, sayfa, görsel, yorum ve yönlendirme |
| Çerezsiz analitik | Sayfa görüntüleme ve okuma süresi; çerez ve ham IP yok. Ana sayfadaki "çok okunanlar" listesini besler |

Yapay zekâ asistanı, REST API, webhook'lar, tek tık güncelleyici gibi **dondurulmuş** özelliklerin kodu depoda durur ama varsayılan olarak kapalıdır; bir kısmı sürüm paketine hiç girmez.

## Ekran görüntüleri

**Yazı sayfası (koyu mod):** solda yapışkan içindekiler ve okuma ilerlemesi, sağda metin.

![Koyu modda yazı sayfası](docs/screenshots/yazi-koyu.png)

**Kontrol paneli:** durum ışıkları, bugünün trafiği ve sıradaki işler.

![Yönetim paneli](docs/screenshots/panel.png)

**Menü:** beş gruplu ikon şeridi, açılmış "Kitle" grubu.

![Yönetim menüsü](docs/screenshots/menu.png)

**Editör**

![Yazı editörü](docs/screenshots/editor.png)

## Gereksinimler

- **PHP 8.4 veya üstü**
- **PHP eklentileri:**
  - `pdo_sqlite` (ya da `pdo_mysql`)
  - `mbstring`, `openssl`, `fileinfo`, `json`
  - önerilenler: `gd`, `zip`, `xmlreader`, `curl`, `sodium`
- **Veritabanı:** SQLite (önerilen, ayrı sunucu gerekmez) ya da MySQL / MariaDB (CI'da MariaDB 10.11 ile test edilir)
- **Web sunucusu:** Apache/LiteSpeed (`.htaccess` hazır) ya da Nginx (`deploy/nginx-hiderblog.conf.example`)

## Hızlı başlangıç (bilgisayarınızda)

1. Depoyu indirin:
   ```bash
   git clone git@github.com:Boydaksu/hiderblog.git
   ```
2. Klasöre girin:
   ```bash
   cd hiderblog
   ```
3. Yerleşik PHP sunucusunu başlatın:
   ```bash
   php -S 127.0.0.1:8080 -t public public/index.php
   ```
4. Tarayıcıda `http://127.0.0.1:8080/install.php` adresini açın. İstenen kurulum anahtarı `storage/kurulum-anahtari.txt` dosyasındadır. Sihirbaz gereksinimleri kontrol eder, veritabanını kurar, `config.php`'yi yazar ve yönetici hesabını oluşturur. Bitince kendini kilitler.

## Canlıya kurulum

Adım adım Türkçe rehber: **[deploy/CANLIYA-CIKIS.md](deploy/CANLIYA-CIKIS.md)**

Kısaca:
1. **Temiz paketi üretin:** `php tools/build_clean_release.php`. Paket `dist/hiderblog-release-clean.zip` olarak çıkar; içinde veritabanı, `config.php`, yedek ya da dondurulmuş modül kodu olmaz.
2. **Dosyaları yükleyin:**
   - En kolayı: ZIP'i olduğu gibi `public_html` içine açın (Apache/LiteSpeed). Kökteki `.htaccess` bütün istekleri `public/`'e yönlendirir; `core/`, `modules/`, `storage/` ve `config.php` web'den kapalı kalır. `mod_rewrite` kapalıysa site kilitlenir ve ne yapılacağını anlatan sayfa çıkar.
   - Daha sıkı yerleşim: yalnızca `public/` web kökünde durur, gerisi bir üst klasörde: [deploy/cpanel-sibling-bootstrap.md](deploy/cpanel-sibling-bootstrap.md).
3. **Kurulumu yapın:** `https://alanadiniz.com/install.php` adresini açın. Kurulum anahtarı `storage/kurulum-anahtari.txt` dosyasındadır (2 saat geçerli; kurulum bitince silinir). Kendi anahtarınızı `HIDERBLOG_INSTALL_TOKEN` ortam değişkeniyle de verebilirsiniz.
4. **İsterseniz siteyi gizleyin:** içerik hazır olana kadar **SEO → Siteyi arama motorlarından gizle** seçeneğini açık tutun.
5. **Sağlık kontrolü:** `php doctor.php` çalıştırın. Rapordaki ✗ satırları düzeltmeden siteyi duyurmayın.
6. **Cron'u kurun:** her 5 dakikada bir `php cron.php`. Cron yoksa zamanlanmış işler yalnızca siteye ziyaretçi geldikçe ilerler; uzun işler panelden de adım adım ilerletilebilir.

## Yapılandırma

Ayarların çoğu yönetim panelinden yapılır. Sunucuya bağlı olanlar, kurulumun yazdığı `config.php` dosyasındadır (şablonu: [config.example.php](config.example.php)). Bu dosya git'e ve sürüm paketine girmez.

| Anahtar | Ne işe yarar |
|---|---|
| `app.url`, `app.timezone`, `app.locales` | Site adresi, saat dilimi (veritabanında tarihler UTC), diller (`tr`, `en`) |
| `db.driver` | `sqlite` (varsayılan, WAL kipinde tek dosya) ya da `mysql` |
| `cache.enabled`, `cache.page_ttl` | Sayfa önbelleği ve süresi; `litespeed_enabled` LiteSpeed etiketlerini açar |
| `security.admin_path` | Yönetim panelinin adresi; kurulum tahmin edilemeyen bir değer üretir |
| `security.app_key` | Şifreli anahtar kasası ve imzalar için ana anahtar; değiştirirken eskisi `previous_app_keys`'e taşınır |
| `modules.<id>` | Modülü kilitler (`true`/`false`); yazılmazsa panel ayarı geçerlidir |

**Güvenlik bayrakları (`safety`)** riskli özellikleri kapalı başlatır. Canlıya çıkışta genellikle yalnızca ilk ikisini açmanız gerekir:

| Bayrak | Açılınca |
|---|---|
| `allow_outbound_dispatches` | E-posta (şifre sıfırlama, bülten, iletişim bildirimi) ve IndexNow bildirimi gider. Kapalıyken **hiçbir e-posta gönderilmez**; panel uyarı gösterir |
| `allow_outbound_http` | Dış HTTP istekleri (kırık bağlantı taraması, uzak medya) |
| `allow_raw_html_preview` | Panelde ham HTML önizlemesi (yine temizleyiciden geçer) |
| `allow_locked_private_exports` | Kilitli içerikler için Markdown/API çıktısı |
| `allow_unverified_plugins` | Üçüncü parti eklentiler çalışır (yalnızca güvendiğiniz kod) |
| `allow_unsigned_updates` | İmzasız tek tık güncelleme (önerilmez) |

**Modül açık/kapalı sırası:** `config.php` `modules.<id>` > panel ayarı > varsayılan.

## WordPress'ten taşıma

WordPress'te **Araçlar → Dışa Aktar** ile alınan `.xml` dosyasını **Yönetim → WP Göç** ekranından yükleyin. İçe aktarma parça parça ilerler, yarıda kalırsa kaldığı yerden devam eder. Aynı dosyayı tekrar yüklemek kopya oluşturmaz.

**Taşınanlar:** yazılar, sayfalar, kategoriler, etiketler, yorumlar, öne çıkan ve yazı içi görseller (WebP'ye çevrilerek), Yoast / Rank Math SEO başlık ve açıklamaları.

**Eski adreslerin hepsi çalışmaya devam eder:**
- Yazı adresleri (Türkçe karakterli olanlar dahil) → 301 ile yeni adrese
- `/category/...` ve `/tag/...` arşivleri, iç içe kategoriler dahil
- `/wp-content/uploads/...` görsel adresleri → yeni dosyaya
- `/?p=123` ve `/?page_id=123` kısa bağlantıları
- Yazılar arasındaki bağlantılar doğrudan yeni adreslere yazılır; yönlendirme zincirine girilmez.

İçe aktarma bitince **göç raporu**, her eski adresin yeni sitede doğru sayfaya gidip gitmediğini gösterir. Rapor CSV olarak da indirilebilir.

## Güncelleme ve yedek

1. **Yedek alın:**
   ```bash
   php backup.php create
   ```
   Panelden de alınabilir: **Sistem → Yedekler**.
2. **Yeni sürümü yükleyin:** yeni ZIP'teki dosyaları sunucudakilerin üzerine kopyalayın. `config.php` ve `storage/` klasörüne dokunmayın.
3. **Veritabanını güncelleyin:**
   ```bash
   php migrate.php
   ```
   SSH yoksa panelden **Veritabanı → Yedek al ve güncelle** düğmesini kullanın. Bu adım önce kendi yedeğini alır, ardından sayfa önbelleğini temizler.
4. **Kontrol edin:** `php doctor.php`.

**Geri yükleme:**
```bash
php backup.php restore <dosya> --yes
```
Geri yüklemeden önce mevcut sitenin bir güvenlik yedeği otomatik olarak alınır.

## Komut satırı araçları

| Komut | Ne yapar |
|---|---|
| `php migrate.php` | Bekleyen veritabanı güncellemelerini uygular (önce yedek alır) |
| `php migrate.php --status` | Uygulanmış ve bekleyen güncellemeleri gösterir |
| `php backup.php create` | Yeni yedek (veritabanı + yüklenen dosyalar) |
| `php backup.php list` | Yedekleri listeler |
| `php backup.php verify <dosya>` | Yedeği geçici bir veritabanına açarak dener; siteye dokunmaz |
| `php backup.php restore <dosya> --yes` | Önce güvenlik yedeği alır, sonra geri yükler |
| `php doctor.php` | Kurulum ve güncelleme sonrası sağlık raporu |
| `php user.php reset-password <kullanıcı>` | Yönetici parolasını sıfırlar (parola gizli girişle sorulur) |
| `php cron.php` | Zamanlanmış işler ve iş kuyruğu (cron ile çalıştırılır) |

## Geliştirme

**Tüm testleri çalıştırın:**
```bash
php tools/test_runner.php
```
Testler; güvenlik, içerik, SEO, yedek/geri yükleme, iş kuyruğu, WordPress göçü, tema, yönetim paneli ve sürüm paketini kapsar. Commit öncesi hepsi yeşil olmalı. MariaDB migration testleri CI'da her push'ta çalışır.

**Arayüz kontrolü** (masaüstü ve 360 px mobil, açık ve koyu; ekran görüntüleri ve taşma raporu `storage/test-output/ui/` altına yazılır; Chrome ya da Edge gerekir):
```bash
php tools/ui/capture.php
```

**Sürüm paketi:**
1. Üretin:
   ```bash
   php tools/build_clean_release.php
   ```
2. Doğrulayın:
   ```bash
   php tools/verify_release_zip.php
   ```

**Kurallar:**
- **Kod:**
  - üretim kodunda dış bağımlılık yok
  - SQL her zaman QueryBuilder ya da parametreli sorgu ile
  - HTML çıktısı her zaman kaçışlı
  - dış HTTP isteği yalnızca `SafeHttpClient` ile, e-posta yalnızca `TransactionalMailer` ile
- **Yönetim ekranları:** şablonla yazılır (`core/Admin/views/`); controller'da HTML yok.
- **Veritabanı şeması:** yalnızca `core/Database/migrations/` altındaki numaralı dosyalarla değişir. Uygulanmış bir dosya değiştirilmez, yeni dosya eklenir.
- **Sürüm paketi:** pakete girecek her yeni kök dosya `build/release-allowlist.json`'a eklenmelidir.
- **Değişiklik kaydı:** değişiklikler [CHANGELOG.md](CHANGELOG.md)'ye yazılır.

Ayrıntılı geliştirici notları: [CLAUDE.md](CLAUDE.md).

## Proje yapısı

```text
core/                  Çekirdek: yönlendirici, veritabanı, kimlik ve yetki, içerik, SEO, önbellek, medya, iş kuyruğu
  Admin/views/         Yönetim paneli şablonları
  Bootstrap/           Servis, rota ve hook kayıtları
  Database/migrations/ Numaralı şema güncellemeleri (SQLite + MySQL)
  Installer/views/     Kurulum sihirbazı şablonları
modules/               İsteğe bağlı modüller (reklam, affiliate, e-bülten, iletişim, analitik, WordPress içe aktarma…)
themes/default/        Ön yüz teması (şablonlar, tek CSS ve tek JS dosyası)
public/                Web kökü: index.php, install.php, yönetim CSS/JS, yüklenen dosyalar
storage/               Çalışma verisi: veritabanı, önbellek, oturum, log, yedek (git'e girmez)
deploy/                Canlıya kurulum rehberleri ve sunucu örnekleri
build/                 Sürüm paketi izin listesi ve manifestler
tests/                 Kabul ve özellik testleri
tools/                 Test çalıştırıcı, sürüm paketi, gizli anahtar taraması, arayüz kontrolü
```

## Lisans

HiderBlog [MIT lisansı](LICENSE) ile dağıtılır. Kodu kişisel ya da ticari amaçla kullanabilir, değiştirebilir ve dağıtabilirsiniz; tek koşul, telif ve lisans notunun kopyalarda korunmasıdır. Yazılım "olduğu gibi" sunulur, herhangi bir garanti verilmez.

Copyright © 2026 Boydaksu

---

Sürüm notları için [CHANGELOG.md](CHANGELOG.md) dosyasına bakın.
