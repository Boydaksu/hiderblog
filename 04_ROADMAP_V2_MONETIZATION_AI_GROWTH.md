# SÜRÜM 2.0 (v2.0) YOL HARİTASI: GELİR MOTORU, YAPAY ZEKA VE KİTLE BÜYÜTME

Hedef: Bloğu profesyonel bir gelir, otomasyon ve dijital yayıncılık makinesine dönüştürmek.

---

## FAZ 5: Gelir & Reklam Motoru (Monetization Core)
- **Alt Faz 5.1: Akıllı Reklam Yöneticisi (`modules/ads`)**
  - Yazıların N. paragrafından sonra otomatik reklam enjeksiyonu (DOM/HTML parser ile bozmadan).
  - Masaüstü ve mobil için ayrı kod slotları.
- **Alt Faz 5.2: Affiliate Link Maskeleme (`modules/affiliate`)**
  - `/go/urun-adi` yönlendiricisi, tıklama sayacı ve otomatik `rel="sponsored nofollow"`.
- **Alt Faz 5.3: İçerik Kilidi (Lead & Paywall)**
  - Yazının belirlenen noktasında e-posta bırakma veya üyelik duvarı kancası.

## FAZ 6: Yapay Zeka Operasyonları ve İçerik Kalitesi
- **Alt Faz 6.1: BYOK AI Asistanı (`modules/ai_assistant`)**
  - Gemini, OpenAI ve Claude API desteği (cURL ile sıfır kütüphane).
  - Tek tıkla SEO Title/Meta, 30 Saniyede Özet (TL;DR), SSS (FAQ) JSON-LD ve çoklu dil çevirisi.
- **Alt Faz 6.2: Dinamik OG (Sosyal Medya) Görsel Üreticisi**
  - PHP GD ile yazı başlığı, kategori ve logoyu 1200x630 şablona otomatik basıp önbellekleme.
- **Alt Faz 6.3: İçerik Tazeliği (Content Decay) Radarı**
  - 6-12 aydır güncellenmeyen ve trafiği düşen yazıları panelde raporlama.

## FAZ 7: E-Bülten, Cron, Headless API ve Kendi Kendini Güncelleme
- **Alt Faz 7.1: Dahili E-Bülten & Partili SMTP Kuyruğu (`modules/newsletter`)**
  - Paylaşımlı hosting mail limitine takılmadan saatlik partiler (batch) halinde gönderim.
  - Kendi SMTP veya Amazon SES / Resend API desteği.
- **Alt Faz 7.2: Hibrit Cron Sistemi**
  - Gerçek sunucu Cron'u (CLI) + Ziyaretçi tetiklemeli hafif Pseudo-Cron (zamanlanmış yazılar ve mail kuyruğu için).
- **Alt Faz 7.3: Çekirdekten Headless REST API (`/api/v1/`)**
  - Bearer Token korumalı `GET/POST` uç noktaları (mobil uygulama ve harici entegrasyonlar için).
- **Alt Faz 7.4: Tek Tıkla Kendi Kendini Güncelleme (GitHub Releases)**
  - Yeni sürüm kontrolü, güncelleme öncesi otomatik yedek alma ve `core/` dizinini güvenle yenileme.
