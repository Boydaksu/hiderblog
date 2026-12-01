# SÜRÜM 3.0 (v3.0) YOL HARİTASI: YENİ NESİL HIZ, OTOPİLOT VE KURUMSAL DENETİM

Hedef: Modern tarayıcı teknolojileri, bulut depolama ve geliştirici dostu üretkenlik araçlarıyla rakiplere tur bindirmek.

---

## FAZ 8: Ultra Hız & Altyapı Şovları
- **Alt Faz 8.1: SQLite Sıfır-Konfigürasyon Modu**
  - MySQL sunucusu gerektirmeden tek bir `storage/database.sqlite` dosyasıyla çalışma.
  - WAL (Write-Ahead Logging) modu ile yüksek okuma performansı.
- **Alt Faz 8.2: Speculation Rules API (0ms Sayfa Geçişi)**
  - Link üzerine fare geldiğinde (hover/moderate) arka planda ön yükleme yapan modern `<script type="speculationrules">` entegrasyonu.
- **Alt Faz 8.3: S3 / Cloudflare R2 Medya Aktarımı**
  - AWS Signature V4 (saf PHP ile) üzerinden yüklenen WebP/AVIF dosyalarını doğrudan Cloudflare R2 veya S3'e gönderme.

## FAZ 9: Admin Paneli Üretkenlik & Temizlik Araçları
- **Alt Faz 9.1: `Ctrl + K` Komut Paleti**
  - Spotlight/VS Code tarzı klavye odaklı hızlı arama ve komut çalıştırıcı (Cache temizle, yeni yazı, ayarlar, bakım modu).
- **Alt Faz 9.2: Yetim Medya (Orphan Media) Temizleyici**
  - Veritabanındaki hiçbir yazı veya ayarda referans verilmeyen dosyaları tespit edip tek tıkla silme.
- **Alt Faz 9.3: SEO Dostu Bakım Modu + Gizli Önizleme Linki**
  - Ziyaretçiye bakım sayfası + Google'a `503 Service Unavailable` + `Retry-After` başlığı.
  - Tek kullanımlık / süreli gizli token ile bakımdayken siteyi önizleme.

## FAZ 10: Dağıtım Otopilotu ve Kurumsal Denetim
- **Alt Faz 10.1: Webhook & Sosyal Medya Otopilotu**
  - Yazı yayınlandığında Discord, Telegram, Slack, n8n/Make uç noktalarına asenkron JSON Webhook fırlatma.
- **Alt Faz 10.2: Yazı Serileri (Series / Kılavuz Modu)**
  - Birbirine bağlı eğitim/rehber serileri için yazı üstü ve altı otomatik navigasyon kutuları.
- **Alt Faz 10.3: Kırık Dış Link Avcısı & Modern Feed Motoru**
  - Cron ile yazılardaki dış linkleri (HTTP HEAD) tarayıp 404 verenleri panelde listeleme.
  - Klasik RSS 2.0 yanına `/feed.json` (JSON Feed 1.1) çıktısı.
- **Alt Faz 10.4: Denetim Günlüğü (Audit Log)**
  - Tüm kritik yönetici/editör işlemlerinin (silme, ayar değişikliği, eklenti kurulumu) IP ve zaman damgasıyla kaydı.
