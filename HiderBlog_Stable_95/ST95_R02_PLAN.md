# R02 — Veri bütünlüğü, migration, yedek ve imzalı sürüm

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R02.01 — Sürüm bazlı şema ve migration ledger

**Ön koşul:** R01.08.

**İzlenen gereksinimler:** DATA-02, DATA-04, SEC-11.

**Uygulama:** Canonical schema/driver-specific migrations, id/checksum/state, preflight, lock ve recovery; eski SQLite/MySQL/MariaDB şemalarını tespit et. Domain tablolarına batch taşı; token, webhook, jobs, media_refs, consents; eski settings verisini doğrulayıp temizle. R01.02 kalıcı token migration burada tamamlanır. Token tablosu hash, per-resource/action scope, expires/revoke/rotate, disabled user revoke, indexed lookup, throttled last_used ve audit. Eski token uyumluluğunu güvenli migration veya açık yeniden düzenleme süreciyle sağla.

**Kabul / test:** Fresh install ve eski şemadan upgrade her sürücüde; data count/hash, unique/FK/index, interrupted migration ve MySQL implicit DDL commit recovery; iki SQL kopyası drift testi. Token oluşturma/okuma/yazma/scope/rotation/revoke negatif testleri.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R02.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-02 — [P0/K] Sürüm bazlı migration defteri yok

`Installer` şema scriptini çalıştırıyor; `Database::translateMysqlDdlToSqlite()` regex ile SQL uyarlıyor. Paket içinde sürümlü core migration seti ve migration ledger görünmüyor; iki SQL dosyası neredeyse aynı (diff yalnız yorum satırı). `Updater` core swap yapıyor, DB migration orchestration görünmüyor. **Çözüm:** canonical schema + explicit migrations, migration id/checksum/state, SQLite/MySQL ayrı gerektiği yerde; preflight, transaction/recovery ve upgrade path testleri. Otomatik DDL çeviriyi güvenlik/uyumluluk garantisi sayma.

#### DATA-04 — [P1/K] settings tablosunda mini veritabanları

API tokenlar, webhook endpoint/loglar ve bazı modül verileri JSON settings içinde. Concurrent read-modify-write kayıp güncellemeye, indekslenememeye ve erişim/audit sorunlarına yol açabilir. **Çözüm:** gerçek domain tabloları (`api_tokens`, `webhook_endpoints`, `webhook_deliveries`, `jobs`, `schema_migrations`, `media_refs`, `consents`) ve unique/index/FK; küçük scalar settings JSON olabilir.

#### SEC-11 — [P1/K/R] API token saklama ve scope modeli kaba

**Kanıt:** `ApiTokenManager` token hash saklıyor (doğru), ancak tüm kayıtları `settings.api_tokens_json` tek JSON alanında tutuyor, kullanımı güncellerken tüm diziyi yazıyor. `ApiScope` read/write/admin geniş haklar; `ApiV1Controller::showPost()` WRITE ile taslak/lock bypass yetkisi ilişkilendiriyor. **Çözüm:** token tablosu, per-resource/action scope, kullanıcı devre dışı kalırsa token iptali, audit, indexed lookup, last_used throttling, rotation. **Kabul:** yalnız içerik oluşturabilen token başka taslakları okuyamaz veya ayar değiştiremez.

## R02.02 — Tutarlı ve taşınabilir yedek / geri yükleme

**Ön koşul:** R02.01.

**İzlenen gereksinimler:** DATA-01.

**Uygulama:** BackupManager ve admin restore wizard: streaming DB snapshot, SQLite WAL tutarlılığı, MySQL consistent snapshot, indexes/triggers, manifest/hash ve şifreleme; config/key recovery ayrı güvenli zarf; local/remote media, sürümler, theme/plugin manifesti. Verify/dry-run/stage/restore/rollback; yedeksiz destructive işlem yok.

**Kabul / test:** Temiz izole instance’a gerçek restore, FK/index/media sayım/hash, eksik/bozuk arşiv reddi, path traversal, quota, remote object yokluğu ve interrupted restore; export test raporu.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R02.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-01 — [P0/K] Backup var, uygulama içi güvenilir restore yok

`BackupManager` SQL + uploads + manifest üretir ve indirir; restore metodu/rota görünmüyor. SQLite dump sadece table DDL alıyor; ayrı index/trigger gibi nesneleri geri yükleme kanıtı yok. S3 offload dosyaları local uploads ZIP'inde olmayabilir. `config.php`, aktif tema/eklenti sürüm ve ayar anahtarı restore için kritik. **Çözüm:** consistent snapshot, SQLite native backup/uygun transaction, MySQL snapshot/stream, manifest (schema/app version, checksums, remote objects), encrypted backup, restore wizard dry-run/verify, point-in-time veya versioned storage opsiyonu. **Kabul:** temiz makineye restore, FK/index/medya kontrolü, rollback; yedek olmadan destructive update yok.

## R02.03 — Asset sürümleme ve release builder

**Ön koşul:** R02.02.

**İzlenen gereksinimler:** PERF-03.

**Uygulama:** Admin CSS/JS ve theme assets için content hash, manifest, eski asset grace ve güvenilir fallback; immutable yalnız hashli. Build allowlist, secret scan ve SBOM; release/dev paket ayrımı.

**Kabul / test:** Eski tarayıcı cache ile yeni backend uyumu, fresh install ZIP; sabit adlar immutable değil; release manifest her dosyayı kapsar.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R02.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### PERF-03 — [P1/K] Yönetim JS/CSS ve tema varlıkları sürümleme

`public/.htaccess` JS/CSS/image için bir yıllık immutable. `public/assets/admin.js`, `editor.js`, `admin.css` sabit adlar. **Çözüm:** içerik hash'li ad veya güvenilir release version query, immutable yalnız hash'li dosyaya; updater asset dahil. **Kabul:** yükseltmede eski JS yeni backend ile kalmaz.

## R02.04 — Tam sürüm güncellemesi ve rollback

**Ön koşul:** R02.03.

**İzlenen gereksinimler:** SEC-08.

**Uygulama:** Updater core-only değişimini kaldır; imzalı Ed25519 manifest ve sabit publisher public key, tüm release hashleri, safe extraction, version compatibility, maintenance/lock, staged deploy, migration, health, OPcache stratejisi ve rollback journal. Kullanıcı verisi/theme override korunur; private signing key kaynakta yok.

**Kabul / test:** İmzasız/yanlış hash/sürüm/path traversal reddi; core+module+asset+theme güncellemesi, yarım commit ve migration fail recovery. İmzalama altyapısı yoksa otomatik update kapalı ve blocked.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R02.04.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### SEC-08 — [P0/K] Güncelleyici imza ve tam sürüm bütünlüğü eksik

**Kanıt:** `core/Updater.php:510–665` checksum varsa doğruluyor; SHA-256 zorunlu değil ve bağımsız imzalı manifest yok. İndirme yalnız `core/` değiştiriyor; `modules/`, admin JS/CSS, temalar ve diğer dosyalar eski kalıyor. `App.php` açılış etiketinin varlığı gerçek boot testi değil; optional validator kullanılıyor. İki rename arasında kısa pencere var. **Çözüm:** Ed25519 imzalı manifest, hash zorunlu, sabit yayıncı anahtarı, tam sürüm paketleme ve uyumluluk; staged update, bakım/lock, migration/backup, health check, OPcache reset stratejisi, rollback. **Kabul:** bozuk/imzasız/yanlış sürüm reddi; modül+asset değişimi, migration fail, yarım kalma ve otomatik recovery testleri.

## R02.05 — DB seçim ve taşıma profilleri

**Ön koşul:** R02.04.

**İzlenen gereksinimler:** DATA-03.

**Uygulama:** SQLite local disk WAL, busy_timeout, writer contention ve filesystem health; yoğun yazma için MariaDB/MySQL; driver capability matrix; kaynak→hedef doğrulanmış copy ve kesinti/rollback planı. Orijinal MySQL 8+/MariaDB 10.6+/SQLite destek hedefini koru, gerçek sürüm matrisi kaydet.

**Kabul / test:** Üç DB üzerinde fixture, transaction/concurrency, EXPLAIN ve consistent backup; NFS risk uyarısı; taşıma sayım/hash ve rollback.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R02.05.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

### Bağlayıcı kaynak bulguları (denetimden / UI değerlendirmesinden)

#### DATA-03 — [P1/K/R] SQLite varsayılanı doğru ama sınırı belirtilmeli

WAL, busy_timeout, FK ayarları iyi. SQLite eşzamanlı writer sınırı, shared/NFS filesystem ve backup/lock koşulları nedeniyle her kullanımda doğru değil. **Çözüm:** local disk düşük/orta yayıncı için SQLite; yoğun analytics/newsletter veya çok yazarlı site için MariaDB/MySQL profili; migration aracı ve benchmark. İlk kurulumda filesystem/driver teşhisi.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R02.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R02.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
