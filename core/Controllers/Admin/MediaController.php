<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Jobs\JobQueue;
use Core\Media\MediaItem;
use Core\Media\OrphanMediaScanner;
use Core\Media\S3OffloadJob;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Session;
use Throwable;

/**
 * Admin Media Library controller with instant WebP/AVIF conversion, srcset preview,
 * alt-text management, and Vanilla JS drag-and-drop uploads.
 */
final class MediaController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly MediaEngine $media,
        private readonly Cache $cache,
        private readonly OrphanMediaScanner $orphans,
        private readonly AuthorizationPolicy $authz,
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?JobQueue $jobs = null,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $search = trim((string) ($request->queryParam('q') ?? ''));
        $listing = $this->media->list($page, 24, $search);
        $caps = $this->media->capabilities();
        $s3 = $this->media->storageClient();
        $storageSummary = $s3->settingsSummary();
        $pendingLocal = $this->media->pendingLocalOffloadCount();

        if ($request->wantsJson) {
            return Response::json([
                'items' => array_map(static fn(MediaItem $m): array => $m->toArray(), $listing['items']),
                'total' => $listing['total'],
                'current_page' => $listing['current_page'],
                'last_page' => $listing['last_page'],
                'capabilities' => $caps,
                'storage' => $storageSummary,
                'pending_local_offload' => $pendingLocal,
            ]);
        }

        $baseUrl = $this->config->adminPath . '/media';
        $csrf = $this->session->csrfToken;
        $remoteActive = !empty($storageSummary['is_remote_active']);
        $driverLabel = (string) $storageSummary['driver_label'];

        $pageLinks = [];
        if ($listing['last_page'] > 1) {
            for ($p = 1; $p <= $listing['last_page']; $p++) {
                $pageLinks[$p] = $baseUrl . '?' . http_build_query(array_filter(['q' => $search, 'page' => (string) $p], static fn(string $v): bool => $v !== ''));
            }
        }

        $storagePanelHtml = '';
        if ($this->authz->can($user, 'settings.manage') && ($this->modules?->enabled('s3') ?? true)) {
            $drv = (string) $storageSummary['driver'];
            $drvLocalSel = $drv === 'local' ? ' selected' : '';
            $drvR2Sel = $drv === 'r2' ? ' selected' : '';
            $drvS3Sel = $drv === 's3' ? ' selected' : '';
            $pathStyleChecked = !empty($storageSummary['use_path_style']) ? ' checked' : '';
            $deleteLocalChecked = !empty($storageSummary['delete_local']) ? ' checked' : '';
            $secretPlaceholder = !empty($storageSummary['has_secret_key']) ? 'Kayıtlı (değiştirmek için yenisini girin)' : 'Secret Access Key...';
            $offloadDisabled = (!empty($storageSummary['is_remote_active']) && $pendingLocal > 0) ? '' : ' disabled';

            $storagePanelHtml = $this->view->template('media/index-storage-panel-html', compact('baseUrl', 'csrf', 'deleteLocalChecked', 'driverLabel', 'drvLocalSel', 'drvR2Sel', 'drvS3Sel', 'offloadDisabled', 'pathStyleChecked', 'pendingLocal', 'remoteActive', 'secretPlaceholder', 'storageSummary'));
        }

        $canManage = $this->authz->can($user, 'settings.manage');
        $canEdit = $this->authz->can($user, 'media.manage');
        $content = $this->view->template('media/index', compact('baseUrl', 'canEdit', 'canManage', 'caps', 'csrf', 'driverLabel', 'listing', 'pageLinks', 'remoteActive', 'search', 'storagePanelHtml'));

        return $this->view->render('Medya', $content, $user, [
            'activeNav' => 'media',
        ]);
    }

    public function upload(Request $request): Response
    {
        if ($this->media->storageClient()->isRemoteActive && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                $request->wantsJson,
                'Uzak S3/R2 medya yüklemesi dış ağ koruması nedeniyle duraklatıldı.',
            );
        }

        $file = $request->file('file');
        $altText = trim((string) ($request->input('alt_text') ?? ''));

        if ($file === null) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Yüklenecek dosya gönderilmedi.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Lütfen yüklenecek bir dosya seçin.');
            return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
        }

        try {
            $item = $this->media->handleUpload($file, $altText);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'media.upload', 'media', $item->id, [
                'filename' => $item->filename,
                'mime' => $item->mimeType,
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'media' => $item->toArray()], HttpStatus::CREATED);
            }

            $this->session->flash('success', sprintf('"%s" başarıyla optimize edildi ve yüklendi.', $item->filename));

            return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, $request->wantsJson);
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());

            return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
        }
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        if ($this->media->findById($id) === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Medya kaydı bulunamadı.', $request->wantsJson);
        }

        $altText = (string) ($request->input('alt_text') ?? '');
        $this->media->updateAltText($id, $altText);
        $updated = $this->media->findById($id);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'media' => $updated?->toArray()]);
        }

        $this->session->flash('success', 'Görsel alt metni güncellendi.');

        return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        try {
            $deleted = $this->media->delete($id);
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, $request->wantsJson);
        }

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Medya kaydı bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'media.delete', 'media', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Medya dosyası ve tüm srcset varyantları silindi.');

        return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
    }

    public function saveStorageSettings(Request $request): Response
    {
        $s3 = $this->media->storageClient();

        try {
            $s3->saveSettings($request->allInput());
            $summary = $s3->settingsSummary();
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'media.storage_settings', 'settings', null, $summary, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'storage' => $summary]);
            }

            $this->session->flash('success', 'Bulut medya depolama ayarları güvenle kaydedildi.');
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
    }

    public function testStorage(Request $request): Response
    {
        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                $request->wantsJson,
                'S3 / Cloudflare R2 bağlantı testi dış ağ koruması nedeniyle kapalıdır.',
            );
        }

        $probe = $this->media->storageClient()->testConnection();

        if ($request->wantsJson) {
            return Response::json($probe, $probe['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY);
        }

        if ($probe['ok']) {
            $this->session->flash('success', sprintf('Bucket bağlantısı başarılı (%s / %s).', $probe['driver'], $probe['bucket']));
        } else {
            $this->session->flash('error', 'Bucket bağlantı testi başarısız: ' . (string) ($probe['error'] ?? 'Bilinmeyen hata'));
        }

        return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
    }

    public function offloadLocal(Request $request): Response
    {
        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                $request->wantsJson,
                'Yerel medyayı buluta aktarma dış ağ koruması nedeniyle duraklatıldı.',
            );
        }

        if ((string) ($request->input('async') ?? '0') === '1' && $this->jobs !== null) {
            $batchSize = max(1, min(25, (int) ($request->input('batch_size') ?? 10)));
            $jobId = $this->jobs->enqueue(
                S3OffloadJob::TYPE,
                ['batch_size' => $batchSize],
                idempotencyKey: 's3_offload_active',
            );
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'media.storage_offload_queued', 'job', $jobId, ['batch_size' => $batchSize], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'queued' => true, 'job_id' => $jobId], HttpStatus::ACCEPTED);
            }
            $this->session->flash('success', sprintf('Uzak medya aktarımı arka plan kuyruğuna eklendi (İş #%d).', $jobId));

            return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
        }

        try {
            $report = $this->media->offloadLocalBatch(25);
            if ($report['posts_updated'] > 0) {
                $this->cache->purgeAll();
            }

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'media.storage_offload', 'media', null, $report, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => $report['failed'] === 0, 'report' => $report]);
            }

            if ($report['failed'] > 0) {
                $this->session->flash(
                    'warning',
                    sprintf('%d medya aktarıldı, %d başarısız (%s).', $report['succeeded'], $report['failed'], implode('; ', $report['errors'])),
                );
            } else {
                $this->session->flash(
                    'success',
                    sprintf(
                        '%d yerel medya buluta aktarıldı (%d yazı içeriği güncellendi, kalan: %d).',
                        $report['succeeded'],
                        $report['posts_updated'],
                        $report['remaining_local'],
                    ),
                );
            }
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/media', HttpStatus::SEE_OTHER);
    }

    public function orphans(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $report = $this->orphans->scan();

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'scanned_media_count' => $report['scanned_media_count'],
                'scanned_disk_files' => $report['scanned_disk_files'],
                'total_orphan_count' => $report['total_orphan_count'],
                'reclaimable_bytes' => $report['reclaimable_bytes'],
                'reclaimable_human' => $report['reclaimable_human'],
                'orphan_records' => array_map(static fn(array $entry): array => [
                    'media' => $entry['item']->toArray(),
                    'disk_bytes' => $entry['disk_bytes'],
                    'human_size' => $entry['human_size'],
                    'file_count' => $entry['file_count'],
                ], $report['orphan_records']),
                'dangling_files' => $report['dangling_files'],
            ]);
        }

        $baseUrl = $this->config->adminPath . '/media';
        $csrf = $this->session->csrfToken;

        $hasOrphans = $report['total_orphan_count'] > 0;
        $purgeDisabled = $hasOrphans ? '' : ' disabled';
        $orphanRecordsCount = count($report['orphan_records']);
        $danglingCount = count($report['dangling_files']);

        $content = $this->view->template('media/orphans', compact('baseUrl', 'csrf', 'danglingCount', 'orphanRecordsCount', 'purgeDisabled', 'report'));

        return $this->view->render('Kullanılmayan dosyalar', $content, $user, [
            'activeNav' => 'media',
        ]);
    }

    public function purgeOrphans(Request $request): Response
    {
        $mode = strtolower(trim((string) ($request->input('mode') ?? 'selected')));

        if ($mode === 'all') {
            $result = $this->orphans->purgeAll();
        } else {
            $rawIds = $request->input('orphan_ids', []);
            $ids = is_array($rawIds) ? array_map('intval', $rawIds) : [];

            $rawPaths = $request->input('dangling_paths', []);
            $paths = is_array($rawPaths) ? array_map('strval', $rawPaths) : [];

            $result = $this->orphans->purgeSelected($ids, $paths);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'media.orphans_purged', 'media', null, $result, $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'result' => $result]);
        }

        $totalDeleted = $result['deleted_records'] + $result['deleted_files'];
        if ($totalDeleted === 0) {
            $this->session->flash('warning', 'Silinecek dosya seçilmedi.');
        } else {
            $this->session->flash(
                'success',
                sprintf(
                    '%d medya kaydı ve %d sahipsiz dosya silindi (%s alan kazanıldı).',
                    $result['deleted_records'],
                    $result['deleted_files'],
                    $result['reclaimed_human'],
                ),
            );
        }

        return Response::redirect($this->config->adminPath . '/media/orphans', HttpStatus::SEE_OTHER);
    }
}
