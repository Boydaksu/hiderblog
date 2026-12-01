# 9.5/10 kalite hedefi — kanıta dayalı değerlendirme

İlk değerlendirmedeki puanlar öznel kaynak kodu gözlemidir; yeni puanlarla doğrudan benchmark karşılaştırması değildir. 9.5 bir hedef, garanti veya hazır skor değil. Önerilen ağırlıklar bu plan için seçildi; R00'da kullanıcı hedefini değiştirmeden ADR ile netleştir.

| Boyut | Ağırlık | 9.5 seviyesi için kanıt |
|---|---:|---|
| Güvenlik ve yetki | 20% | Negatif testler, SSRF/XSS/lock/role, imza, bağımsız review |
| Veri güvenliği / restore / update | 15% | Gerçek üç DB migration, clean restore, failure rollback |
| Yayıncılık / editör | 15% | Veri kaybı yok, görev testleri, revizyon ve workflow |
| SEO/GEO | 15% | Crawl, canonical/sitemap/robots/schema, kaynak güvenilirliği |
| Performans / hosting | 15% | Ölçülmüş p95, query, RAM, cron, server matrix, bounded queue |
| Premium UI/UX / erişilebilirlik | 15% | Tüm ekranlar, responsive/dark/light, gerçek screenshot ve kullanıcı görevi |
| Modüller / SDK / portability | 5% | Disabled zero work, lifecycle, WXR/export, contract evidence |

Puanlama: Her boyutta testli kabul kriteri listesi oluştur; her kriter critical/major/minor ağırlığı 3/2/1, pass=1, fail/unknown=0. Boyut puanı = 10 × kabul edilen ağırlık / toplam ağırlık. N/A yalnız gerekçeli, kullanıcı tarafından kapsam dışı kabul edilmiş kriterler; sonucu gizleme. Genel = ağırlıklı toplam, 1 ondalık raporla fakat eşiği yuvarlamadan kontrol et. UI estetik kriterleri (tipografi, görsel hiyerarşi, özgün kimlik, boşluk, etkileşim, tema) iki bağımsız değerlendirici 0–10 rubric ile notlar; 9.5 UI hedefi hem işlevsel test hem estetik değerlendirme gerektirir. Görsel beğeni öznel olduğundan kullanıcı onayı ayrı.

**Hard gates:** Açık P0 veya high güvenlik, erişim ihlali, veri kaybı, başarısız restore/rollback, sahte kanıt, eksik release imzası, kritik accessibility hatası, doğrulanmamış destek matrisi veya 85 gereksinimden kabul edilmemiş olanlar varsa release NOT READY. Weighted 9.5 bunu geçersiz kılamaz. Genel hedef ≥9.5, ayrıca her boyut ≥9.0 ve UI/UX ≥9.5; güvenlik/data hard gates eksiksiz. Kriterleri sonradan sırf skoru yükseltmek için silme. Nihai bağımsız denetçi skorları yeniden hesaplar, farklı görüşü kayda alır.

UI görevleri: yeni yazı oluştur/biçimlendir/medya ekle/SEO kontrol et/önizle/yayın onayı, iki sekme conflict, revizyon geri al, kategori/menü/tema düzenle, backup restore, hata recovery ve mobil yönetim. Task completion, hata, süre, kullanıcı yorumu. Önerilen hedef: kritik görevlerde başarı ≥95% (katılımcı sayısı ve yöntem açıklanır), kritik UX blocker yok; yeterli katılımcı yoksa pilot sınırlılığı olarak kaydet. Dashboard görseli tek başına skor değildir.
