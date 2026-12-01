# HiderBlog Stable 9.5 — başlangıç

Bu klasör bir **uygulama ve denetim programıdır**, PHP kaynak kodu güncellemesi değildir. 28 Kasım 2026 tarihli HiderBlog arşivi ve iki değerlendirme temel alınmıştır. Orijinal ZIP veya mevcut MD/SQL/PROGRESS_TRACKER dosyalarını değiştirmez. Repo köküne `HiderBlog_Stable_95/` olarak ekle. Runtime verilerini ve config.php'yi dışarı paylaşma.

## Önce oku
1. `ST95_MASTER_RULES.md` (bağlayıcı çalışma kuralları ve eski talimat çatışmaları)
2. `ST95_ARCHITECTURE_CONTRACTS.md`, `ST95_UI_DESIGN_SPEC.md` (hedef teknik/UX sözleşmeler)
3. `ST95_ROADMAP.md`, `ST95_REQUIREMENT_MATRIX.md`, `ST95_TRACKER.json`
4. `ST95_STATE.md`, `ST95_NEXT_TASK.md`, ilgili `ST95_Rxx_PLAN.md`
5. `ST95_TEST_AND_RELEASE_GATES.md`, `ST95_QUALITY_RUBRIC.md`, `ST95_RECORDKEEPING.md` ve şablonlar
6. `ST95_SOURCE_AUDIT_REFERENCE.md`, `ST95_SOURCE_UI_REFERENCE.md`, eski repo mimari belgeleri ve gerçek kaynak kodu.

## İlk sohbet için kopyala
> HiderBlog kaynak kodu ile birlikte HiderBlog_Stable_95 klasörünü oku. ST95_START_HERE ve ST95_MASTER_RULES bu revizyon programının ana talimatıdır; eski MD'leri tarihi bağlam olarak koru, açık çatışmalarda bu programı uygula. ST95_TRACKER.json içindeki ilk hazır alt faz R00.01 ile başla. Tüm işi tek seferde yazma. Kaynak davranışı doğrula, güvenli çalışma kopyası oluştur, kabul kriterlerine göre test et ve kanıtları kaydet. Her alt fazda task raporu, STATE, NEXT_TASK, tracker ve gerekliyse ADR güncelle. Test edemediğini blocked işaretle, tamamlanmış gibi sunma. Ana faz sonunda faz özeti ve yeni sohbet promptu ver. Mevcut kullanıcı verisine veya canlı sunucuya izinsiz müdahale etme. Hedefimiz 9.5/10 kanıtlanabilir kalite ve bağımsız tekrar denetim; kapsam dışı yeni özellik geliştirme.

İlk durum: 54 alt faz pending; 85 gereksinim pending. Bu paket hiçbir düzeltmenin uygulanmış olduğunu iddia etmez.
