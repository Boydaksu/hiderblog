# Uygulama yol haritası

**10 ana faz, 54 alt faz, 85 izlenen gereksinim.** R00–R09 kodlanacak sıradır; her alt faz öncekinin kabulüne bağlıdır. Gerekiyorsa ADR ile bağımlılıkları güncelle ve tracker'da döngü olmadığını doğrula. P0 geçici izolasyon R00'da; kalıcı güvenlik R01–R02; önceki riskli modüller kabul kapısından geçene kadar kapalı. R01 token policy R02 kalıcı tablodan bağımsızdır; R04 autosave backend R06 UI'ı beklemeden test edilir. R03 long-job altyapısı R08 WXR özelliklerini beklemez.

| Faz | Amaç | Alt faz | Plan |
|---|---|---:|---|
| R00 | Başlangıç, güvenli çalışma ve envanter | 3 | `ST95_R00_PLAN.md` |
| R01 | Güvenlik, kimlik ve erişim politikaları | 8 | `ST95_R01_PLAN.md` |
| R02 | Veri bütünlüğü, migration, yedek ve imzalı sürüm | 5 | `ST95_R02_PLAN.md` |
| R03 | Dayanıklı iş motoru, cache, medya ve ölçek | 7 | `ST95_R03_PLAN.md` |
| R04 | Profesyonel içerik ve yayıncılık çekirdeği | 5 | `ST95_R04_PLAN.md` |
| R05 | SEO, GEO ve güvenilir yayıncılık | 5 | `ST95_R05_PLAN.md` |
| R06 | UI/UX Renaissance — premium yayıncılık deneyimi | 8 | `ST95_R06_PLAN.md` |
| R07 | İsteğe bağlı dahili modüller ve ekosistem | 7 | `ST95_R07_PLAN.md` |
| R08 | WordPress geçişi, taşınabilirlik ve uyumluluk | 3 | `ST95_R08_PLAN.md` |
| R09 | Bağımsız doğrulama, 9.5 hedefi ve yayın kararı | 3 | `ST95_R09_PLAN.md` |

R00–R09 ilerleme sürecinin her bölümünde işlevsel ve güvenli geri dönüş hedefi vardır; ancak ara faz kabulü üretim izni anlamına gelmez. Üretime geçiş ancak R09 ve ayrı kullanıcı onayıyla. Herhangi bir risk ya da eksiklik çıktığında yeni task ID ver; mevcut 85 gereksinimi silme. Yeni modül geliştirme, bu program dışında ticari e-ticaret veya paid membership geliştirmesi kapsam dışı.
