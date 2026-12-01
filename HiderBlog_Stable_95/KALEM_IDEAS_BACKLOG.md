# Kalem'den taşınacak fikirler (backlog)

**Durum:** Tracker'a henüz eklenmedi. İlgili faza gelindiğinde ADR + yeni gereksinim ID'si ile `ST95_TRACKER.json`'a alınır. R09'dan önce kapsam genişletme gerekçesi olarak kullanılmaz.

**Karar (2026-12-01):** Ürün hedefi tek site / paylaşımlı hosting. HiderBlog2 ana ürün; Kalem (`Desktop/kalem-baslangic-paketi/kalem-kit`) donduruldu, silinmedi. Kalem kodu kopyalanmaz; yalnız şartname fikirleri sıfır-bağımlılık kuralına uyarlanır.

| Fikir | Kalem kaynağı | Hedef ST95 alt fazı |
|---|---|---|
| Akıllı yapıştırma: ChatGPT/Gemini/Claude çıktısı, Markdown algılama, başlık düzeltme, AI kalıntı temizliği | `docs/sartname/07-blok-editor.md`, görevler F2-09..F2-11 (yapıştırma test seti önce) | R04.01, R06.04 |
| Özel bloklar: SSS, uyarı/bilgi kutuları, özet kutusu, adım adım, artı/eksi, kod grubu + Kopyala | `07-blok-editor.md`, `modules/editor/schema/` | R04.01, R06.04 |
| Türkçe SEO kural motoru: kök bulucu, Ateşman okunabilirlik | `08-seo-motoru.md`, görev F3-05 | R05.05 |
| AI köprü modu: prompt kopyala → abonelik arayüzü → sonucu yapıştır + diff (OAuth/cookie kazıma yok) | `12-yapay-zeka-entegrasyonu.md` §2.1, görev F5-06 | R07.05 |
| Canlı test kapıları: faz sonunda gerçek cPanel'de kullanıcı test listesi | `LIVE_TEST.md` | R02 sonu (ilk), R08.03, R09.02 |
| Mobil 360 px kabul kriteri, komut paleti geri al toast'ı | `13-admin-paneli.md`, F1-10 | R06.02, R06.08 |
