# 2026 SEO/GEO VE GÜVENLİK TEKNİK ŞARTNAMESİ

## 1. 2026 SEO & GEO (Yapay Zeka Arama Optimizasyonu)
1. **Dinamik `/llms.txt`:**
   - Sitenin amacını, ana kategorilerini ve en önemli/güncel yazılarını LLM'lerin (ChatGPT, Gemini, Perplexity) kolayca okuyabileceği temiz Markdown formatında sunar.
2. **AI Botlarına Özel Markdown Çıktısı:**
   - İstek başlığında `Accept: text/markdown` varsa veya `/yazi-slug.md` istenirse, HTML/CSS gürültüsü olmadan saf içerik döner (panelden açılıp kapatılabilir).
3. **Otomatik JSON-LD Grafiği:**
   - Tek bir `@graph` içinde `WebSite`, `Organization`, `BreadcrumbList`, `Person` (E-E-A-T yazar profili) ve yazının tipine göre `Article` / `FAQPage` / `HowTo` şemaları.
4. **IndexNow Protokolü:**
   - Kurulumda otomatik API anahtarı üretilir, `/{key}.txt` sanal rotadan sunulur. Yazı yayınlandığında veya güncellendiğinde `api.indexnow.org` uç noktasına anında bildirim gider.
5. **Core Web Vitals (INP & LCP) Garantisi:**
   - Sıfır jQuery, sıfır render-blocking harici font (sistem font yığını veya yerel WOFF2 preload), ilk görselde `fetchpriority="high"`, diğerlerinde `loading="lazy"`.

## 2. Güvenlik Kalkanı
1. **Gizli Admin Yolu:** `/wp-admin` yok. Kurulumda belirlenen özel yol (örn. `/yonetim-x9k2`).
2. **TOTP 2FA:** RFC 6238 uyumlu saf PHP TOTP doğrulayıcı + QR kod üretici (harici API'ye veri göndermeden yerel SVG QR).
3. **Kademeli Rate Limiting:** Hatalı girişlerde 5 deneme sonrası 15 dk, 10 deneme sonrası 1 saat IP engeli (APCu varsa RAM'de, yoksa `storage/cache/ratelimit/` altında dosya bazlı).
4. **Dosya Bütünlük (Integrity) Monitörü:** `core/` dizinindeki tüm PHP dosyalarının SHA-256 hash listesi saklanır. Günlük kontrol veya panel girişinde yetkisiz değişiklik tespit edilirse kırmızı alarm verilir.
