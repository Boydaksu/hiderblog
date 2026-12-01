# Sıradaki görev: R02.01

`R01.08` alt fazı (`SEC-07`, `PERF-01`) ve **R01 ana faz kapanış kapısı** kabul edildi ([progress/tasks/R01.08.md](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/tasks/R01.08.md), [progress/phases/R01.md](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/HiderBlog_Stable_95/progress/phases/R01.md)). Sıradaki hazır alt faz: **R02.01 — Sürüm bazlı şema ve migration ledger (`DATA-02`, `DATA-04`, `SEC-11`)**.

Hedef kapsam: Canonical SQLite/MySQL şema ve sürümlü migration defteri (`schema_migrations`, id/checksum/state, preflight/lock/recovery); `settings` içindeki mini JSON veritabanlarının gerçek domain tablolarına (`api_tokens`, `webhook_endpoints`, `webhook_deliveries`, `jobs`, `media_refs`, `consents`) taşınması; ince taneli resource/action API token scope, devre dışı kullanıcıda iptal, rotation ve SQLite/MySQL fresh + upgrade testleri.

**Yeni sohbet promptu (`R01` kapanışı sonrası önerilir):**
> HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `HiderBlog_Stable_95/progress/phases/R01.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı (`R02.01` — Sürüm bazlı şema ve migration ledger: `DATA-02`, `DATA-04`, `SEC-11`) yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
