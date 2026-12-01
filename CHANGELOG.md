# Değişiklik Günlüğü

## Aşama 0: Zemin (2026-12-01)
- Eski planlama süreci (ST95 dokümanları, tracker, kanıt dosyaları, kökteki 00–07 MD'ler, `02_DATABASE_SCHEMA.sql`, `PROGRESS_TRACKER.json`) repodan kaldırıldı. Tek aktif plan artık `DEVIR_RAPORU.md`.
- `public/uploads/.htaccess` (yüklemelerde PHP çalıştırmayı engelleyen kural) `.gitignore` yüzünden repoda yoktu, eklendi.
- Testler Mac'te yeşil:
  - Ekran görüntüsü testi Chrome'u macOS, Linux ve Windows'ta bulur ya da `HB_CHROME_PATH`'i kullanır.
  - Cron zaman bütçesi testi deterministik hale getirildi.
  - Silinen dokümanlara bağlı kontroller kaldırıldı.
- Test çıktıları `storage/test-output/` altına taşındı (gitignore'lu).
- Installer'daki eski kök şema dosyası yedeği ve `tools/generate_legacy_inventory.php` kaldırıldı.
- Kullanıcıya görünen `[PAUSED/R02.01]` cron mesajları `[DURAKLATILDI]` oldu.
- `CLAUDE.md` eklendi.
