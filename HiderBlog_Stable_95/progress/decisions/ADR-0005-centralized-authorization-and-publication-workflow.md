# ADR-0005: Merkezi Yetkilendirme Politikası ve Yayın Akışı Durum Geçişleri (SEC-02)

- **Durum:** Accepted
- **Tarih:** 2026-11-29
- **İlişkili Alt Faz:** `R01.02`
- **İlişkili Gereksinimler:** `SEC-02` ([P0/D] Dağınık ve eksik yetkilendirme mimarisi)
- **Karar Sahibi / Onay:** ST95 Güvenlik ve Mimari Programı / Bağımsız Kod İncelemesi (Reviewer `ef43a117-df36-44fd-acd0-2118d35d1e5b` - PASS)

## Bağlam ve Problem

ST95 Güvenlik Denetimi Referans Dokümanı (`ST95_SOURCE_AUDIT_REFERENCE.md`) ve R00 kapanış denetiminde tespit edildiği üzere:
1. **Dağınık Yetkilendirme:** Yetki kontrolleri `AdminRoutes.php`, `PostController.php`, `AdminView.php` ve `ApiV1Controller.php` arasında tutarsız şekilde dağılmıştı.
2. **Yazarların Yayındaki İçerikleri Bozabilmesi:** Yazarlar (Author rolü), kendi yayındaki (`published`) veya zamanlanmış (`scheduled`) yazılarını düzenleyip sessizce taslağa çekebiliyor veya canlı içeriği editör onayı olmaksızın tahrif edebiliyordu.
3. **Eksik Durum Makinesi:** `pending_review` (inceleme bekliyor) durumu veritabanı enum'ında ve arayüzde eksikti. Durum geçişleri sıkı bir durum makinesine (state machine) bağlı olmaksızın serbestçe mutasyona uğratılabiliyordu.
4. **Çapraz Çeviri ve IDOR Zafiyetleri:** `translate_from` veya `translation_group_id` girdileri üzerinden başka yazarların taslak içeriklerinin başlık, slug ve kimlik bilgileri ifşa edilebiliyordu. Ayrıca kaynak postun `translation_group_id` değeri boş olduğunda yetkisiz yazarın yazma işlemi kaynak satırı tahrif edebiliyordu.
5. **API Tutarsızlıkları:** API uç noktalarında `PostType` değiştirilebiliyor (yazı sayfaya çevrilebiliyordu), yazarlar taksonomi oluşturabiliyor ve taslak yazılara ait yorumlar yetkisiz aktörlere sızabiliyordu.

## Karar

1. **Merkezi `AuthorizationPolicy` (`Core\Security\AuthorizationPolicy`):**
   - Tüm rol tabanlı (`admin`, `editor`, `author`) ve kaynak sahipliği tabanlı (IDOR korumalı) erişim kararları tek bir sınıfta toplandı.
   - Kararlar `AuthorizationResult` (`allowed`, `reason`, `code`) nesnesi döndürür.
   - Yazar (`AUTHOR`) sınırları:
     - Yalnızca `post` türü oluşturabilir (`page` oluşturamaz; büyük harfli `"PAGE"` dahil `PostType::fromString` ile normalleştirilir).
     - Doğrudan `published` veya `scheduled` durumuna içerik alamaz (`PUBLISH_FORBIDDEN`, `SCHEDULE_FORBIDDEN`).
     - Yayındaki veya zamanlanmış kendi içeriğini doğrudan düzenleyemez veya revizyon geri yükleyemez (`AUTHOR_EDIT_PUBLISHED_FORBIDDEN`); değişiklik için editör onayı gerekir.
     - Yayındaki veya zamanlanmış içeriği çöpe taşıyamaz (`TRASH_PUBLISHED_FORBIDDEN`).
     - Kalıcı silme (`post.delete`) ve sistem ayarlarını yönetme (`settings.manage`) yetkisine sahip değildir (`ADMIN_REQUIRED`).
     - Başka yazarların taslaklarını görüntüleyemez veya düzenleyemez (`IDOR_POST_VIEW`, `IDOR_POST_EDIT`).

2. **Yayın Akışı ve Durum Geçiş Servisi (`Core\Content\PublicationService`):**
   - Açık durum geçiş matrisi:
     - `draft` <-> `pending_review` <-> `trash` -> `draft` (Yazarlar ve Editörler).
     - `pending_review` -> `published` / `scheduled` (Yalnızca Editör ve Yönetici).
     - `published` <-> `scheduled` (Yalnızca Editör ve Yönetici).
     - `published` / `scheduled` -> `draft` / `trash` (Yalnızca Editör ve Yönetici).
   - Bilinmeyen/yazım hatalı durum dizgileri için `PostStatus::tryFromString()` ile doğrulama yapılır; geçersiz dizgiler sessiz düşürme yapılmaksızın `422 Unprocessable Entity` fırlatır.
   - İyimser eşzamanlılık (optimistic concurrency) koruması: Çakışan sürüm güncellemelerinde `CONCURRENCY_CONFLICT` denetimi yapılır; çift parametre sırası `($actor, $id, $target, $expectedVersion)` ve `($actor, $id, $expectedVersion, $target)` desteklenir.

3. **Çoklu Dil ve Çeviri Bağlantısı Güvenliği (Defense-in-Depth):**
   - Yazarların `translation_group_id` değerini doğrudan zerk etmesi Admin ve API katmanlarında engellenmiştir.
   - `translate_from` ile bir çeviri grubuna bağlanırken `PostRepository::findTranslationGroupSiblings()` ile gruptaki tüm kardeş yazılar sorgulanır. Grupta aktörün `post.view` yetkisi olmayan herhangi bir taslak varsa bağlantı tamamen reddedilir.
   - Kaynak yazının `translation_group_id` değeri boş ise, kaynak yazıyı mutasyona uğratmak `post.edit` yetkisi gerektirir; yetkisiz yazarlar için kaynak satır tahrif edilemez.
   - Admin ve API çıktı serileştirmesinde (`PostController::renderIndex`, `renderForm`, `handleStore`, `update`, `restoreRevision`, `ApiV1Controller::serializePostDetail`, `PostRepository::findBySlug`) yayınlanmamış kardeş çeviriler aktörün `post.view` yetkisi yoksa çıktılardan süzülür.

4. **Veritabanı Şeması ve Geriye Dönük Uyumluluk:**
   - MySQL/MariaDB için `core/Database/migrations/r01_02_posts_pending_review.sql` oluşturuldu ve `build/release-allowlist.json` içine kaydedildi.
   - SQLite şemasında `pending_review` durumu desteklendi.

## Alternatifler ve Neden Reddedildi

- **Controller İçinde Ad-Hoc `if ($user->role === 'author')` Kontrolleri:** Bakımı imkansızdır, yeni uç noktalar eklendiğinde unutulur ve IDOR açıklarına zemin hazırlar; kesinlikle reddedildi.
- **Harici Yetkilendirme Paketi Eklemek:** Sıfır dış bağımlılık ilkesini ihlal eder; yerleşik PHP 8.4 enum ve tip güvenliği ile merkezi politika sınıfı geliştirildi.

## Doğrulama

- `php tests/r01_02_acceptance_test.php` (96/96 PASS).
- `php tools/test_runner.php --json` (tüm 8 test paketi PASS).
- `php tools/verify_release_zip.php --json` (166 dosya, 0 hata).
- `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` (0 bulgu).
- Bağımsız Kod İncelemesi: `Independent Security Reviewer` tarafından denetlendi ve `PASS` kararı verildi.
