<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Backup\BackupInfo;
use Core\Backup\BackupRestorer;
use Core\BackupManager;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Throwable;

/**
 * Admin panel controller for One-Click Full Backup (.sql + uploads/ -> .zip).
 */
final class BackupAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly BackupManager $backups,
        private readonly ?BackupRestorer $restorer = null,
    ) {}

    /**
     * Verifies an archive and test-loads it into a scratch database. Changes nothing.
     */
    public function verify(Request $request): Response
    {
        $back = $this->config->adminPath . '/backups';
        $path = $this->backups->resolveBackupPath((string) $request->routeParam('file', ''));
        if ($path === null || $this->restorer === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yedek dosyası bulunamadı.', $request->wantsJson);
        }

        $report = $this->restorer->dryRun($path);
        if ($request->wantsJson) {
            return Response::json($report);
        }

        if ($report['ok']) {
            $this->session->flash('success', sprintf('Yedek doğrulandı: %d tablo, %d satır deneme veritabanına sorunsuz yüklendi.', $report['tables'], $report['rows'])
                . ($report['warnings'] !== [] ? ' Uyarı: ' . implode(' ', $report['warnings']) : ''));
        } else {
            $this->session->flash('error', 'Yedek doğrulanamadı: ' . implode(' ', $report['errors']));
        }

        return Response::redirect($back, HttpStatus::SEE_OTHER);
    }

    /**
     * Replaces the site's database (and optionally uploads) with the archive's contents.
     * Requires step-up and typing the confirmation phrase; a safety backup is taken first.
     */
    public function restore(Request $request): Response
    {
        $back = $this->config->adminPath . '/backups';
        if (($blocked = $this->auth->enforceStepUp($request, $back, 'Yedekten geri yükleme')) !== null) {
            return $blocked;
        }

        $file = (string) $request->routeParam('file', '');
        $path = $this->backups->resolveBackupPath($file);
        if ($path === null || $this->restorer === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yedek dosyası bulunamadı.', $request->wantsJson);
        }

        if (trim((string) ($request->input('confirm') ?? '')) !== 'GERİ YÜKLE') {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Onay ifadesi eksik.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Geri yükleme için onay kutusuna "GERİ YÜKLE" yazın.');

            return Response::redirect($back, HttpStatus::SEE_OTHER);
        }

        $actor = $this->auth->user();
        $result = $this->restorer->restore($path, withUploads: $request->input('with_uploads', '1') !== '0');
        // The audit table itself was just replaced, so this entry lands in the restored database.
        $this->auth->recordAudit($actor?->id, 'backup.restore', 'backup', null, ['filename' => $file] + $result, $request->ip);

        if ($request->wantsJson) {
            return Response::json($result, $result['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY);
        }

        if ($result['ok']) {
            $this->session->flash('success', sprintf(
                'Geri yükleme tamamlandı (%d medya dosyası). Önceki durumun yedeği: %s.%s Kullanıcılar yedekteki haline döndüğü için yeniden giriş gerekebilir.',
                $result['uploads_restored'],
                (string) $result['safety_backup'],
                $result['warnings'] !== [] ? ' Uyarı: ' . implode(' ', $result['warnings']) : '',
            ));
        } else {
            $this->session->flash('error', 'Geri yükleme başarısız: ' . implode(' ', $result['errors']));
        }

        return Response::redirect($back, HttpStatus::SEE_OTHER);
    }

    /**
     * Accepts a backup ZIP from another server (e.g. moving hosts) into storage/backups/.
     */
    public function upload(Request $request): Response
    {
        $back = $this->config->adminPath . '/backups';
        if (($blocked = $this->auth->enforceStepUp($request, $back, 'Yedek yükleme')) !== null) {
            return $blocked;
        }

        $file = $request->file('archive');
        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
            $this->session->flash('error', 'Yedek dosyası yüklenemedi.');

            return Response::redirect($back, HttpStatus::SEE_OTHER);
        }

        try {
            $name = $this->backups->importArchive((string) $file['tmp_name']);
            $path = (string) $this->backups->resolveBackupPath($name);
            $check = $this->restorer?->verify($path);
            if ($check !== null && !$check['ok']) {
                $this->backups->delete($name);
                $this->session->flash('error', 'Yüklenen arşiv geçersiz: ' . implode(' ', $check['errors']));

                return Response::redirect($back, HttpStatus::SEE_OTHER);
            }
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'backup.upload', 'backup', null, ['filename' => $name], $request->ip);
            $this->session->flash('success', 'Yedek yüklendi: ' . $name . '. Listeden doğrulayıp geri yükleyebilirsiniz.');
        } catch (Throwable $e) {
            $this->session->flash('error', 'Yedek yüklenemedi: ' . $e->getMessage());
        }

        return Response::redirect($back, HttpStatus::SEE_OTHER);
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $items = $this->backups->list();

        if ($request->wantsJson) {
            return Response::json([
                'zip_supported' => $this->backups->isZipSupported,
                'backups' => array_map(static fn(BackupInfo $b): array => $b->toArray(), $items),
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/backups';
        $csrf = $this->session->csrfToken;

        $zipBadge = $this->backups->isZipSupported
            ? '<span class="badge badge-ok">ZipArchive Aktif</span>'
            : '<span class="badge badge-err">ZipArchive Eksik</span>';

        $disabledAttr = $this->backups->isZipSupported ? '' : ' disabled';

        $tableHtml = '';
        if ($items === []) {
            $tableHtml = '<div class="empty-state">Henüz oluşturulmuş yedek arşivi bulunmuyor.</div>';
        } else {
            $rows = '';
            foreach ($items as $item) {
                if ($item->encrypted) {
                    $metaText = '<span class="badge badge-info">Şifreli (.hbenc)</span>';
                    $actionsHtml = sprintf(
                        '<div class="row-actions">'
                        . '<a href="%s" class="btn btn-primary btn-sm">İndir (.hbenc)</a>'
                        . '<form method="post" action="%s" style="margin:0" data-confirm="Bu şifreli yedeği silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                        . '</div>',
                        $e($baseUrl . '/' . $item->filename . '/download'),
                        $e($baseUrl . '/' . $item->filename . '/delete'),
                        $e($csrf),
                    );
                } else {
                    $metaText = sprintf('%d tablo &bull; %d medya dosyası', $item->tableCount, $item->uploadFilesCount);
                    $actionsHtml = sprintf(
                        '<div class="row-actions">'
                        . '<a href="%s" class="btn btn-primary btn-sm">İndir (.zip)</a>'
                        . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">Doğrula</button></form>'
                        . '<form method="post" action="%s" style="margin:0" data-confirm="Bu yedek arşivini kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                        . '</div>'
                        . '<details style="margin-top:.4rem"><summary style="cursor:pointer;font-size:.85rem">Bu yedeğe geri dön…</summary>'
                        . '<form method="post" action="%s" class="stack-sm" style="margin-top:.4rem"><input type="hidden" name="_csrf" value="%s">'
                        . '<p style="margin:0;font-size:.82rem;color:var(--fg-muted)">Veritabanının tamamı bu yedekle değiştirilir. Önce mevcut durumun yedeği otomatik alınır.</p>'
                        . '<label class="checkbox-item"><input type="checkbox" name="with_uploads" value="1" checked><span>Medya dosyalarını da geri yükle (mevcut dosyalar silinmez)</span></label>'
                        . '<input name="confirm" placeholder="Onay için: GERİ YÜKLE" autocomplete="off" aria-label="Onay ifadesi">'
                        . '<button type="submit" class="btn btn-danger-ghost btn-sm">Geri yükle</button></form></details>',
                        $e($baseUrl . '/' . $item->filename . '/download'),
                        $e($baseUrl . '/' . $item->filename . '/verify'),
                        $e($csrf),
                        $e($baseUrl . '/' . $item->filename . '/delete'),
                        $e($csrf),
                        $e($baseUrl . '/' . $item->filename . '/restore'),
                        $e($csrf),
                    );
                }

                $rows .= sprintf(
                    '<tr><td><code>%s</code><div class="sub-path">%s</div></td>'
                    . '<td>%s</td><td>%s</td>'
                    . '<td>%s</td></tr>',
                    $e($item->filename),
                    $metaText,
                    $e($item->humanSize()),
                    $e(substr($item->createdAt, 0, 19)),
                    $actionsHtml,
                );
            }
            $tableHtml = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Arşiv Dosyası</th><th>Boyut</th><th>Tarih (UTC)</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $schedule = $this->backups->scheduleSettings();
        $stepupBanner = $this->view->stepupBanner($this->auth, $baseUrl, 'Yedek oluşturma, indirme, yükleme, silme ve geri yükleme işlemleri için');
        $content = $this->view->template('backups/index', compact('baseUrl', 'csrf', 'disabledAttr', 'items', 'schedule', 'stepupBanner', 'tableHtml', 'zipBadge'));

        return $this->view->render('Tek Tıkla Yedekleme', $content, $user, [
            'activeNav' => 'backups',
        ]);
    }

    public function create(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/backups', 'Yedek oluşturma')) !== null) {
            return $blocked;
        }

        $includeUploads = $request->input('include_uploads', '1') !== '0';
        $downloadNow = (string) ($request->input('download_now') ?? '0') === '1';
        $encrypt = (string) ($request->input('encrypt') ?? '0') === '1';

        try {
            if ($encrypt) {
                $enc = $this->backups->createEncryptedBackup($includeUploads);
                $encFile = basename($enc['encrypted_path']);
                $user = $this->auth->user();
                $this->auth->recordAudit($user?->id, 'backup.create', 'backup', null, ['filename' => $encFile, 'encrypted' => true, 'bytes' => $enc['bytes']], $request->ip);

                if ($downloadNow) {
                    $download = $this->backups->buildDownloadResponse($encFile);
                    if ($download !== null) {
                        return $download;
                    }
                }
                if ($request->wantsJson) {
                    return Response::json(['ok' => true, 'encrypted' => true, 'filename' => $encFile, 'bytes' => $enc['bytes']], HttpStatus::CREATED);
                }
                $this->session->flash('success', sprintf('Şifreli yedek oluşturuldu: %s (%d B).', $encFile, $enc['bytes']));
            } else {
                $info = $this->backups->createBackup($includeUploads);
                $user = $this->auth->user();
                $this->auth->recordAudit($user?->id, 'backup.create', 'backup', null, $info->toArray(), $request->ip);

                if ($downloadNow) {
                    $download = $this->backups->buildDownloadResponse($info->filename);
                    if ($download !== null) {
                        return $download;
                    }
                }

                if ($request->wantsJson) {
                    return Response::json(['ok' => true, 'backup' => $info->toArray()], HttpStatus::CREATED);
                }

                $this->session->flash(
                    'success',
                    sprintf('Yedek oluşturuldu: %s (%s, %d tablo, %d medya dosyası).', $info->filename, $info->humanSize(), $info->tableCount, $info->uploadFilesCount),
                );
            }
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Yedek oluşturulamadı: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/backups', HttpStatus::SEE_OTHER);
    }

    public function saveSchedule(Request $request): Response
    {
        $this->backups->saveScheduleSettings($request->allInput());
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'backup.schedule', 'settings', null, [], $request->ip);
        $this->session->flash('success', 'Otomatik yedekleme ve saklama politikası kaydedildi.');

        return Response::redirect($this->config->adminPath . '/backups', HttpStatus::SEE_OTHER);
    }

    public function download(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/backups', 'Yedek indirme')) !== null) {
            return $blocked;
        }

        $file = (string) $request->routeParam('file', '');
        $response = $this->backups->buildDownloadResponse($file);

        if ($response === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yedek dosyası bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'backup.download', 'backup', null, ['filename' => $file], $request->ip);

        return $response;
    }

    public function destroy(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/backups', 'Yedek silme')) !== null) {
            return $blocked;
        }

        $file = (string) $request->routeParam('file', '');
        $ok = $this->backups->delete($file);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yedek dosyası bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'backup.delete', 'backup', null, ['filename' => $file], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $file]);
        }

        $this->session->flash('success', 'Yedek arşivi silindi.');

        return Response::redirect($this->config->adminPath . '/backups', HttpStatus::SEE_OTHER);
    }
}
