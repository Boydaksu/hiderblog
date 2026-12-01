# WORDPRESS'TEN ACISIZ GÖÇ (WXR IMPORTER) ŞARTNAMESİ

## Amaç
WordPress kullanıcılarının `.xml` (WXR) dışa aktarım dosyasını yükleyerek veri ve SEO sıralaması kaybetmeden sisteme geçmesini sağlamak.

## İşlem Adımları
1. **Stream XML Okuma:** Paylaşımlı hosting RAM limitine takılmamak için `SimpleXML` yerine `XMLReader` ile satır satır/düğüm bazlı bellek dostu okuma.
2. **İçerik Temizleme:**
   - Gutenberg blok yorumlarını (`<!-- wp:paragraph -->`, `<!-- /wp:heading -->` vb.) temizleme.
   - Bilinen shortcode'ları (`[caption]`, `[gallery]`) standart HTML5 `<figure>` yapısına dönüştürme.
3. **Görsel Göçü ve Optimizasyon:**
   - Yazı içindeki eski domain'e ait `<img>` etiketlerini tarama.
   - Görselleri cURL ile indirip `MediaEngine` üzerinden anında **WebP** formatına çevirme ve `src` yollarını güncelleme.
4. **URL ve 301 Koruması:**
   - Eski `<wp:post_name>` (slug) yapısını birebir koruma.
   - Eski permalink yapısı farklıysa (örn. `/2024/05/yazi-adi/`), `redirects` tablosuna otomatik **301 Kalıcı Yönlendirme** kaydı ekleme.
