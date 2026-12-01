# Yaşayan kayıt ve AI devir protokolü

## Dosyalar
`ST95_TRACKER.json` makine okunur tek yeni durum kaynağı; `ST95_STATE.md` güncel özet; `ST95_NEXT_TASK.md` ilk hazır iş ve prompt; `ST95_CHANGELOG.md` değişiklikler; `progress/tasks/Rxx.yy.md` alt faz raporları; `progress/phases/Rxx.md` ana faz raporları; `progress/decisions/ADR-xxxx.md`; `progress/evidence/Rxx.yy/` kanıtlar. Template kopyala; dosyaları overwrite ederek eski kanıtı yok etme, gerekirse tarihli ek. Mevcut eski MD/JSON korunur. Runtime secret, config, DB, kişisel veri yok.

## Status state machine
Task `pending → in_progress → implemented → reviewed → tested → accepted`. `blocked` herhangi aşamadan; `reopened` regresyon halinde; blocked reason, remediation, resume point zorunlu. `implementation_status`: not_started/in_progress/implemented; `review_status`: not_started/in_progress/passed/failed; `test_status`: not_run/running/passed/failed/blocked; `acceptance_status`: not_accepted/accepted/reopened. `accepted` yalnız implement=implemented, review=passed, test=passed, evidence ve rapor mevcut, bağımlılıklar accepted, bütün owner requirements accepted. Requirement status pending/in_progress/accepted/blocked/reopened; her ID evidence array. İlgili bulgu yanlış pozitifse source, test ve reviewer kanıtı ile accepted (not_applicable reasoning) — silme. Gerekli test koşturulamadığında accepted yasak. Her state güncellemesinde gerçek tarih UTC, actor/reviewer, environment ve evidence path ekle. Bağımlılık graph döngüsüz; phase order ve next_task ilk hazır. Blocked işi atlayıp bağımlı işe geçme; bağımsız işleri ancak ADR ile dependency graph güncellenerek seç.

## Alt faz kapanış
Task raporu + tracker + state + next + changelog + gerekiyorsa ADR. Tüm dosyaları gözden geçir. Uygulanmış/tested/accepted ayrı göster. Sonraki faza taşınan riskleri kaydet; gerekiyorsa upstream task reopen. Yeni sohbet zorunlu değil.

## Ana faz kapanış
Phase summary, test matrisi ve kanıt linkleri, requirement status, regression/rollback, bağımsız review, açık risk, next task; eski tracker ile bağ. Ana faz tamamlandığında sohbeti bitirmeyi öner ve exact copy-paste prompt ver. Sonraki AI'ya geçmiş sohbet özeti değil, repo kayıtları yeterli olmalı. Yeni asistan ilk olarak state/tracker/last report ve gerçek kaynak diff okuyacak.

## R09 final
`progress/final/ST95_FINAL_REPORT.md` ve `ST95_REAUDIT_PROMPT.md` (şablonlar var): release hash, 85 ID coverage, puan, tüm test çıktıları, bilinmeyenler, user acceptance/rollback, bağımsız re-audit. İki önceki denetimle bulgu bazlı önce/sonra. Kaynak ZIP'i temiz ayır. Final raporda test edilmeyen maddeler veya verilen izinler net.
