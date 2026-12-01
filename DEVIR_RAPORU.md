# HiderBlog2 — Devir Analizi ve Yol Haritası

Tarih: 2026-12-01. Bu belge projenin tek aktif planıdır. Önceki planlama dokümanları ve süreç kayıtları (ST95) yok sayılır. Proje, yarım kalmış bir kod tabanı olarak ilk kez ele alınıyor.

---

## 1. Hedef ve kararlar

- **Ürün:** tek bir blog sitesi, paylaşımlı hosting (cPanel/FTP), PHP 8.4+. Veritabanı SQLite ya da MariaDB/MySQL.
- **Tutulacak opsiyonel modüller:** Reklam + Affiliate, Newsletter, WordPress (WXR) içe aktarma.
- **Dondurulacaklar:** AI asistanı, paywall/içerik kilidi, API v1 + token, eklenti sistemi, S3/R2 offload, webhook'lar, otomatik imzalı güncelleyici. Ayrıca OG görsel üretici, Content Decay ve Speculation Rules ekstraları.
  - Dondurmak silmek değil: kod kalır, ama varsayılan olarak kapalıdır, boot'ta yüklenmez, admin menüsünde ve yayın ZIP'inde yer almaz.
- **Güncelleme modeli:** yeni sürüm ZIP olarak yüklenir, ardından panelden veya CLI'dan veritabanı migration'ı çalıştırılır.
- **Süreç:** her aşama = çalışan kod + yeşil testler + commit + `CHANGELOG.md`'de kısa not. Ayrı karar dokümanı yalnızca geri dönüşü zor kararlarda yazılır.

---

## 2. Kod tabanı: ne var?

| Konu | Durum |
|---|---|
| Hacim | ~52.800 satır PHP, framework'süz modüler yapı (`core/`, `modules/`, `themes/`, `public/`) |
| Rotalar | 151 admin + 16 SEO + 11 API + 7 ön yüz |
| Veritabanı | 21 tablo (`core/Database/schema.sql`) + 3 elle uygulanan migration dosyası |
| Testler | 11 büyük test dosyası (~550 kontrol) + `tools/test_runner.php`. Mac'te: lint 181/181 ✓, 11 paketten 8'i yeşil |
| Araçlar | Temiz release ZIP üretici, secret tarayıcı, SBOM, ZIP doğrulayıcı |
| Ortam | ServBay: PHP 8.4.20, MariaDB, nginx, SQLite. MySQL testi artık yerelde yapılabilir. |

### Güçlü yönler (korunacak)
- **Güvenlik katmanı iyi:**
  - sunucu tarafı HTML temizleyici (`HtmlSanitizer`)
  - merkezi yetki kontrolü (`AuthorizationPolicy`) ve yazar → onay → yayın akışı
  - tek içerik erişim politikası (`ContentAccessPolicy`)
  - dış isteklere karşı korumalı HTTP istemcisi (`SafeHttpClient`)
  - şifreli anahtar kasası (`SecretVault`) + TOTP iki adımlı doğrulama
  - nonce/hash tabanlı CSP, kurulum kilidi, audit log
- SQL sorguları parametreli. String birleştirmeli SQL, `eval`, `shell_exec`, `unserialize` yok.
- Üretimde sıfır bağımlılık; `public/` ayrı web kökü.
- Riskli özellikler varsayılan olarak kapalı (`SafetyFlags`).

---

## 3. Sorunlar

### 3a. Hemen düzeltilecekler
| # | Bulgu |
|---|---|
| H1 | `config.php` başka klasördeki veritabanını gösteriyor (`Desktop/hiderblog/storage/database.sqlite`, eski kopya). Uygulama çalışınca oraya yazar. |
| H2 | Eski süreç kalıntıları kodun içine sızmış: test çıktıları `HiderBlog_Stable_95/progress/evidence/` klasörüne yazılıyor; araçlar, `build/release-allowlist.json` ve testler bu yollara bağlı. Bir test de silinmiş eski dokümanları arıyor. |
| H3 | 3 kırık test: (1) eski dokümanları arayan test, (2) Chrome'u Windows yolunda arayan ekran görüntüsü testi, (3) zamana bağlı olduğu için tutarsız sonuç veren cron bütçe testi. |
| H4 | `config.php` içindeki `app_key` ve `indexnow_key` eski arşivlerde paylaşılmış. Canlıya çıkmadan yenilenmeli. |
| H5 | Git: 129 silinmiş doküman commit edilmemiş, kökte `02_DATABASE_SCHEMA.sql` ve `PROGRESS_TRACKER.json` kalıntıları var. |

### 3b. Mimari eksikler
1. **Migration sistemi yok.** Şema kurulumda regex ile MySQL'den SQLite'a çevrilerek oluşturuluyor. Sürüm defteri olmadığı için "ZIP + migration" güncelleme modeli şu an mümkün değil.
2. **`settings` tablosu mini veritabanı gibi kullanılıyor.** JSON alanlarda liste tutuluyor; eşzamanlı yazmada veri kaybı riski var.
3. **Yedek var, geri yükleme yok.**
4. **İş kuyruğu yok.** Newsletter gönderimi, WP içe aktarma ve görsel işleme istek içinde ya da pseudo-cron'da çalışıyor. Tutulan modüllerin ikisi buna doğrudan muhtaç.
5. **Admin HTML'i controller'ların içinde.** `PostController` 1.213 satır ve şablon katmanı yok. Arayüz yenilemesinin ön koşulu bunu ayırmak.
6. **Editör:** HTML ve Markdown karışık; otomatik kayıt, iki sekme çakışma koruması ve tam revizyon geçmişi yok (şu an sabit 5 revizyon).
7. **Klasik blog eksikleri:** menü yönetimi, site içi arama, yazar sayfası. Tek tema var, 4 şablonlu.
8. **Reklam modülü önbelleği bozuyor:** cihaza göre farklı HTML ürettiği için sayfa önbelleğiyle çatışıyor. Reklamlar istemci tarafında yerleşmeli ya da önbellek anahtarına cihaz tipi eklenmeli.
9. **Test altyapısı:** testler modüle göre değil eski iş numaralarına göre bölünmüş (`r01_02_…`). Statik analiz ve CI yok.

### 3c. Dondurmada dikkat edilecek nokta
- **İçerik kilidi:** `ContentLocker`, `ContentAccessPolicy`'ye bağlı ve feed, Markdown ve sitemap yüzeylerinde kullanılıyor. Paywall dondurulurken bu politika kaldırılmamalı. Yalnızca kilit oluşturma arayüzü ve açma uç noktası kapatılmalı, mevcut kilitli içerik varsa korunmalı.

---

## 4. Yol haritası

### Aşama 0: Zemin ✅ (2026-12-01)
- `config.php` veritabanı yolunu bu repoya çevir (H1).
- Eski süreç kalıntılarını temizle:
  - silinen dokümanları commit'le
  - kökteki `02_DATABASE_SCHEMA.sql` ve `PROGRESS_TRACKER.json`'ı kaldır
  - test ve araç çıktılarını `storage/test-output/` (gitignore'lu) altına taşı
  - allowlist'ten eski yolları çıkar
  - kod yorumlarındaki ST95 referanslarını sadeleştir
- 3 kırık testi düzelt: Mac'te Chrome'u bul, cron testini deterministik yap, arşiv testini kaldır.
- Kısa bir `CLAUDE.md` (komutlar, dizin haritası, kurallar) ve `CHANGELOG.md` ekle.
- **Bitti kriteri:** `php tools/test_runner.php` yeşil, çalışma ağacı temiz, commit atılmış.

### Aşama 1: Kapsam ve dondurma ✅ (2026-12-01)
- Modül kayıt defteri oluştur (çekirdek / opsiyonel / dondurulmuş), dondurulmuşlar kapalı başlasın.
- Dondurulmuşların servis, rota, cron işi ve admin menüsü yüklenmesin; yayın ZIP'inden çıksınlar.
- İçerik kilidi için 3c'deki gibi davran.
- **Bitti kriteri:** kapalı modüller için sıfır rota/sorgu/ağ maliyeti (testle ölçülmüş), tüm testler yeşil.

### Aşama 2: Veri temeli ✅ (2026-12-01; MariaDB'de gerçek koşu bekliyor)
- `schema_migrations` defteri ve sürücüye özel migration dosyaları (SQLite ve MySQL ayrı). Regex DDL çevirisi kalkar.
- "Güncelle" akışı: bakım modu → yedek → migration → sağlık kontrolü.
- `settings` içindeki JSON listeleri gerçek tablolara taşı (tutulan modüller için).
- Yedek + **gerçek geri yükleme:** dry-run, doğrulama, temiz kuruluma restore testi.
- Tüm testler hem SQLite'ta hem MariaDB'de (ServBay) koşar.

### Aşama 3: İş kuyruğu ✅ (2026-12-01; görsel varyantları senkron bırakıldı)
- Veritabanı tabanlı basit kuyruk (`jobs` tablosu):
  - kiralama (lease), yeniden deneme, başarısız işler kuyruğu
  - CLI cron ve sınırlı pseudo-cron ile çalışır
- Newsletter gönderimi, WP içe aktarma (parçalı, devam ettirilebilir) ve görsel varyantları kuyruğa taşınır.

### Aşama 4: Yayıncılık çekirdeği ✅ (2026-12-01; şablonlara ayırma Aşama 6'ya taşındı)
- Admin HTML'ini şablon dosyalarına ayır.
- Tek içerik formatı kararı, otomatik kayıt, çakışma koruması, tam revizyon geçmişi + geri alma.
- Menü yönetimi, site içi arama, yazar sayfası, zamanlanmış yayının doğrulanması.

### Aşama 5: SEO, performans, reklam ✅ (2026-12-01)
- Canonical ve sitemap tek kaynaktan; sayfalama canonical'ı, robots/noindex, 301 yönlendirme yönetimi.
- Liste sorgularında N+1 temizliği, sayfa önbelleği uyumu.
- Reklam ve affiliate önbellek uyumu (3b-8); affiliate yönlendirmeleri `nofollow sponsored`.

### Aşama 6: Arayüz ve tema 🔶 (ön yüz teması, mobil, tüm admin ekranları şablonda, yazılar/editör/kontrol paneli yeniden tasarlandı ✅ 2026-12-01; diğer admin ekranlarının görsel yenilemesi isteğe bağlı)
- Tasarım tokenları, açık/koyu tema, admin bileşenleri.
- 360 px mobil uyum, klavye ve kontrast erişilebilirliği.
- Ön yüz temasının yenilenmesi ve sınırlı özelleştirici.

### Aşama 7: Canlıya çıkış 🔶 (yerelde hazır ✅ 2026-12-01; gerçek cPanel kurulumu ve MariaDB testi kullanıcıda)
- Hash'li asset sürümleme, temiz ZIP.
- Gerçek cPanel'de kurulum, restore provası ve güncelleme provası.
- Anahtar rotasyonu (H4), canlı kontrol listesi.
- WordPress'ten taşıma varsa: önce kopya üzerinde deneme ve URL karşılaştırması.

---

## 5. Çalışma kuralları
- Ana dal her zaman yeşil. Her aşama ayrı commit dizisi.
- Yeni testler modüle göre `tests/<alan>/` altına yazılır. Eski büyük test dosyaları dokunuldukça bölünür.
- Statik analiz için PHPStan aşama 2 civarında eklenir (yalnızca geliştirme ortamında, üretime girmez).
- Kullanıcı verisine ya da canlı sunucuya izinsiz işlem yapılmaz; secret'lar rapora ve commit'e girmez.
