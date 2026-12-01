# AI KODLAMA ASİSTANI İÇİN ANA TALİMATLAR (MASTER PROMPT)

Bu klasördeki belgeler, **WordPress bağımlılığını bitirecek**, hemen hemen her **paylaşımlı hosting (shared hosting)** ortamında sıfır ek kurulumla çalışacak, **PHP 8.4+** tabanlı, modüler ve ultra hızlı yeni nesil blog & yayıncılık motorunun tam teknik planıdır.

## 1. KESİN TEKNİK KURALLAR (ASLA İHLAL ETME)
1. **PHP Sürümü:** Minimum **PHP 8.4+**. Her PHP dosyasının ilk satırı `declare(strict_types=1);` olmalıdır.
2. **Modern PHP 8.4+ Özellikleri:**
   - Property Hooks, Asymmetric Visibility (`public private(set)`), `readonly` sınıflar, Enum'lar, Match ifadeleri ve güçlü tip tanımlamaları (typed properties/returns) aktif olarak kullanılmalıdır.
3. **Sıfır Bağımlılık (Zero-Dependency):**
   - **Composer (`vendor/`), Laravel, Symfony, Slim vb. framework'ler KESİNLİKLE YASAKTIR.**
   - **Node.js, npm, Webpack, Vite, React, Vue, jQuery KESİNLİKLE YASAKTIR.**
   - Frontend ve Admin Paneli **Saf (Vanilla) HTML5 + Modern CSS3 (CSS Variables) + Saf (Vanilla) ES6+ JavaScript** ile yazılacaktır.
4. **Paylaşımlı Hosting Önceliği:**
   - SSH erişimi, root yetkisi, Redis veya Supervisor gerektirmez.
   - FTP ile dosyaları atıp tarayıcıdan kurulum sihirbazıyla 30 saniyede kurulabilmelidir.
   - Apache (`.htaccess`), LiteSpeed (LSCache header'ları dahil) ve Nginx ile tam uyumlu olmalıdır.
5. **Veritabanı Güvenliği ve Taşınabilirliği:**
   - Sadece saf **PDO** ve **Prepared Statements** kullanılacaktır. Ham SQL birleştirme kesinlikle yasaktır.
   - Hem **MySQL 8+ / MariaDB 10.6+** hem de **SQLite 3** (v3'te aktifleşecek, ancak sorgular baştan standart SQL uyumlu yazılacak) desteklenmelidir.
6. **Güvenlik Varsayılanları:**
   - Tüm formlarda CSRF token zorunludur.
   - Çıktılarda XSS koruması (`htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`) zorunludur.
   - Şifreler `password_hash($pass, PASSWORD_ARGON2ID)` (desteklemiyorsa `PASSWORD_BCRYPT`) ile saklanır.

## 2. ÇALIŞMA PROTOKOLÜ (ADIM ADIM İLERLEME)
1. Geliştirmeye başlamadan önce `01_ARCHITECTURE_AND_DIRECTORY.md` ve `02_DATABASE_SCHEMA.sql` dosyalarını oku.
2. `PROGRESS_TRACKER.json` dosyasını kontrol et ve sıradaki `"pending"` durumundaki alt fazı seç.
3. İlgili sürümün yol haritasını (`03_ROADMAP_V1_...`, `04_ROADMAP_V2_...`, `05_ROADMAP_V3_...`) okuyarak o alt fazın tüm dosyalarını eksiksiz, placeholder (`// TODO`) bırakmadan yaz.
4. Alt faz bittiğinde `PROGRESS_TRACKER.json` içinde ilgili alt fazı `"completed"` olarak işaretle ve bir sonraki alt faza geç.
