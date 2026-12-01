# R09 — Bağımsız doğrulama, 9.5 hedefi ve yayın kararı

Bu fazda aşağıdaki alt fazlar belirtilen sırada tamamlanır. Her alt faz tek iş paketi; gerektiğinde `Rxx.yy.a` biçiminde alt işlere ayrılabilir. Bir alt işin tamamlanması ana kabulü otomatik sağlamaz. Gerçek dosya ve sınıf adlarını önce kaynakta doğrula. Yeni adlar öneridir, gereksiz paralel sınıf yaratma.

## Alt fazlar

## R09.01 — Tam regresyon, güvenlik ve bağımsız review

**Ön koşul:** R08.03.

**İzlenen gereksinimler:** Program düzeyinde zorunlu teslimat.

**Uygulama:** Tüm 66 teknik ve 19 UI gereksinimini traceability matrix ile doğrula. Test matrix, negative security, race/failure, browser screenshots, load and compatibility; dependency scan/SBOM, bağımsız ikinci AI review ve kritik güvenlikte uzman incelemesi.

**Kabul / test:** Her ID accepted veya açık blocked; P0 sıfır, high security açığı sıfır; no fake tests; unknown test cell release blocker. Önceki audit riskleri tekrar kontrol.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R09.01.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

## R09.02 — 9.5 kalite puanı ve pilot gate

**Ön koşul:** R09.01.

**İzlenen gereksinimler:** Program düzeyinde zorunlu teslimat.

**Uygulama:** Quality rubric ile kanıt puanla; kullanıcı görevleri, ölçülen performance, field/lab ayrımı. Pilot isolated, rollback, gözlem, bug triage. 9.5 yalnız kanıtlı hedef; eksik alanda not düşür, puanla güvenlik açığını maskeleme.

**Kabul / test:** Weighted score ≥9.5 ve tüm hard gates; kullanıcı onayı olmadan canlı geçiş yok; version/known limitations/rollback ve sign-off hazır.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R09.02.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

## R09.03 — Temiz release, nihai rapor ve devir

**Ön koşul:** R09.02.

**İzlenen gereksinimler:** Program düzeyinde zorunlu teslimat.

**Uygulama:** Signed release manifest, clean production ZIP, source/dev ZIP ayrı, changelog, migration/restore guide, user/developer docs, all phase reports/ADR/tests/screenshots, old tracker history preserved, final re-audit prompt.

**Kabul / test:** Release hash, archive allowlist, fresh install/upgrade/restore, regression, final evidence; bağımsız denetim raporu ve açık riskler; kullanıcı nihai onayına sun.

**Teslimatlar:** Değişen kaynaklar ve gerekiyorsa versioned migration + fixture + test; `progress/tasks/R09.03.md` raporu, test sonuçları ve ilgili ADR; tracker ve STATE güncellemesi. Önce mevcut davranışı yeniden üret, sonra değiştir. Başarısız/koşturulamayan testler açıkça blocked; hiçbir gerçek kullanıcı verisine/harici servise izinsiz işlem yapma.

## Faz kapanış kapısı

Tüm alt fazlar accepted, ilgili negatif ve regresyon testleri başarılı, kayıtlar tamam; aksi halde faz blocked. `progress/phases/R09.md` raporunu doldur; kalan riskleri, migration/rollback, test ortamı, performans ve screenshot kanıtlarını belirt. STATE ve NEXT_TASK güncelle. Ana faz sonunda yeni sohbet öner ve aşağıdaki promptu ver; alt faz sonunda zorunlu yeni sohbet yok.

**Yeni sohbet promptu:** HiderBlog repo kökündeki `HiderBlog_Stable_95/ST95_START_HERE.md`, `ST95_MASTER_RULES.md`, `ST95_TRACKER.json`, `ST95_STATE.md`, `ST95_NEXT_TASK.md` ve son faz raporu `R09.md` dosyalarını oku. Eski v1–v3 completed durumlarını yeni kabul sayma. Sıradaki hazır alt fazı yalnız bağımlılıkları kabul edildiyse uygula; gerçek kaynakları doğrula, test et, kanıtla ve kayıtları güncelle. P0/güvenlik/geri dönüş kapısını atlama.
