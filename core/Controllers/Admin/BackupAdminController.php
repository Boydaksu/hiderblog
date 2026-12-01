<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Backup\BackupInfo;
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
    ) {}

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
                $rows .= sprintf(
                    '<tr><td><code>%s</code><div class="sub-path">%d tablo &bull; %d medya dosyası</div></td>'
                    . '<td>%s</td><td>%s</td>'
                    . '<td><div class="row-actions">'
                    . '<a href="%s" class="btn btn-primary btn-sm">İndir (.zip)</a>'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</div></td></tr>',
                    $e($item->filename),
                    $item->tableCount,
                    $item->uploadFilesCount,
                    $e($item->humanSize()),
                    $e(substr($item->createdAt, 0, 19)),
                    $e($baseUrl . '/' . $item->filename . '/download'),
                    $e($baseUrl . '/' . $item->filename . '/delete'),
                    $e($csrf),
                );
            }
            $tableHtml = '<div class="table-wrap"><table><thead><tr><th>Arşiv Dosyası</th><th>Boyut</th><th>Tarih (UTC)</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Tek Tıkla Yedekleme (.sql + uploads/ &rarr; .zip)</h2>
{$zipBadge}
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Saf PDO ile tüm veritabanı tabloları (<code>database.sql</code>) ve <code>public/uploads/</code> medya klasörü tek bir <code>.zip</code> arşivinde paketlenir. Yedekler web erişimine kapalı <code>storage/backups/</code> dizininde saklanır.</p>

<form method="post" action="{$e($baseUrl . '/create')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item"><input type="checkbox" name="include_uploads" value="1" checked><span><code>public/uploads/</code> medya dosyalarını yedeğe dahil et</span></label>
<div class="row-actions">
<button type="submit" name="download_now" value="0" class="btn btn-primary"{$disabledAttr}>Sunucuda Yedek Oluştur</button>
<button type="submit" name="download_now" value="1" class="btn btn-ghost"{$disabledAttr}>Oluştur ve Hemen İndir (.zip)</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Mevcut Yedekler ({$e((string) count($items))})</h2>
</div>
{$tableHtml}
</section>
HTML;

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

        try {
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
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Yedek oluşturulamadı: ' . $e->getMessage());
        }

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
