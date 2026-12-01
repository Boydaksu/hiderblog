# Güncel durum

- Program: HiderBlog Stable 9.5; **R00 ana fazı tamamlandı** (`R00.01`, `R00.02`, `R00.03` accepted; `progress/phases/R00.md`); **R01 ana fazı tamamlandı** (`R01.01`..`R01.08` accepted; `progress/phases/R01.md`).
- Kaynak: `hiderblog.zip`, 28 Kasım 2026; SHA-256 tracker içinde (`26d9bef...`); baseline hash envanteri `progress/evidence/R00.01/baseline_hash_inventory.json`.
- Önceki 36 alt fazın completed durumu tarihi kayıt (`progress/evidence/R00.02/legacy_subphase_inventory.json`); yeni programda `11/54` alt faz (`R00.01`..`R00.03`, `R01.01`..`R01.08`) accepted, `43` alt faz pending.
- Ana faz: `R02` (Veri Bütünlüğü, Migration, Yedek ve İmzalı Sürüm); sıradaki hazır alt faz: **`R02.01`** (Sürüm bazlı şema ve migration ledger / `DATA-02`, `DATA-04`, `SEC-11`).
- Gereksinimler: `15` accepted (`SEC-05`, `PUB-01`, `SEC-01`, `SEC-02`, `SEC-03`, `SEC-14`, `SEC-04`, `SEC-09`, `SEC-12`, `SEC-06`, `SEC-10`, `SEC-15`, `DATA-09`, `SEC-07`, `PERF-01`), `70` pending (`51` teknik + `19` UI).
- Çalışma ortamı: Windows, PHP 8.4.24 CLI + `php -S` (`memory_limit=128M`, `opcache=no`, `apcu=no`), SQLite 3.53.2 (WAL), Node `v23.11.1`, Headless Google Chrome.
- Açık engeller / blocked ortamlar: MariaDB/MySQL sunucu daemon'u, Apache/LiteSpeed/Nginx sanal sunucuları, OPcache/APCu PHP-FPM profili ve 10k/100k/50-eşzamanlı yük ortamları sandbox'ta başlatılmadığı için `SUPPORT_MATRIX.md` içinde `BLOCKED`; paylaşılmış eski arşivdeki sırlar için `ROTATION_CHECKLIST.md` kullanıcı onayı bekler.
- Üretim: **`NOT READY`** (R02–R09 tamamlanmadan deploy yasaktır).
- Son kabul: `R01.08` & **R01 Faz Kapanışı** (`2026-12-01T10:46:07Z`).
- Sıradaki: `ST95_NEXT_TASK.md` (`R02.01` — Sürüm bazlı şema ve migration ledger / `DATA-02`, `DATA-04`, `SEC-11`).
- Kararlar: `ADR-0001`..`ADR-0011` (`ADR-0011`: Birleşik PHP `CachePolicy`, `/cache/` mirror engeli ve bounded pseudo-cron sağlığı).
- Güncelleme: Her alt faz sonunda gerçek verilerle güncelle.
