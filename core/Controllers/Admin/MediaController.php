<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Media\MediaItem;
use Core\Media\OrphanMediaScanner;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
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
        private readonly ?ModuleRegistry $modules = null,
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

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/media';
        $csrf = $this->session->csrfToken;

        $webpBadge = $caps['webp'] ? '<span class="badge badge-ok">WebP Aktif</span>' : '<span class="badge badge-warn">WebP Yok</span>';
        $avifBadge = $caps['avif'] ? '<span class="badge badge-ok">AVIF Aktif</span>' : '<span class="badge badge-neutral">AVIF Desteksiz</span>';
        $driverBadge = '<span class="badge badge-neutral">Motor: ' . $e(strtoupper($caps['driver'])) . '</span>';
        $storageBadge = !empty($storageSummary['is_remote_active'])
            ? '<span class="badge badge-ok">' . $e((string) $storageSummary['driver_label']) . '</span>'
            : '<span class="badge badge-neutral">' . $e((string) $storageSummary['driver_label']) . '</span>';

        $cardsHtml = '';
        if ($listing['items'] === []) {
            $cardsHtml = '<div class="empty-state">Medya kütüphanesi boş. Yukarıdan JPG/PNG/WebP görsel yükleyerek otomatik WebP &amp; srcset üretebilirsiniz.</div>';
        } else {
            $cards = '';
            foreach ($listing['items'] as $item) {
                $thumbHtml = $item->isImage()
                    ? sprintf(
                        '<img src="%s" alt="%s" loading="lazy" decoding="async">',
                        $e($item->path),
                        $e($item->altText ?? $item->filename),
                    )
                    : '<div class="media-doc-icon">PDF</div>';

                $dimsText = ($item->width !== null && $item->height !== null)
                    ? $item->width . '×' . $item->height . ' • '
                    : '';

                $variantBadges = '';
                $variantBadges .= '<span class="badge ' . ($item->storageDriver === 'local' ? 'badge-neutral' : 'badge-ok') . '">' . $e(strtoupper($item->storageDriver)) . '</span>';
                if (!empty($item->variants['webp'])) {
                    $widths = implode('/', array_keys($item->variants['webp']));
                    $variantBadges .= '<span class="badge badge-ok" title="WebP srcset">WebP ' . $e($widths) . 'w</span>';
                }
                if (!empty($item->variants['avif'])) {
                    $variantBadges .= '<span class="badge badge-ok">AVIF</span>';
                }

                $mdSnippet = sprintf('![%s](%s)', $item->altText ?? pathinfo($item->filename, PATHINFO_FILENAME), $item->path);

                $cards .= sprintf(
                    '<article class="media-card">'
                    . '<div class="media-thumb">%s</div>'
                    . '<div class="media-meta">'
                    . '<strong class="media-name" title="%s">%s</strong>'
                    . '<div class="sub-path">%s%s</div>'
                    . '<div class="chip-row">%s</div>'
                    . '<form method="post" action="%s" class="media-alt-form">'
                    . '<input type="hidden" name="_csrf" value="%s">'
                    . '<input type="text" name="alt_text" value="%s" placeholder="SEO alt metni..." aria-label="Alt metni">'
                    . '<button type="submit" class="btn btn-ghost btn-sm">Kaydet</button>'
                    . '</form>'
                    . '<div class="row-actions">'
                    . '<button type="button" class="btn btn-ghost btn-sm" data-copy-text="%s">URL</button>'
                    . '<button type="button" class="btn btn-ghost btn-sm" data-copy-text="%s">Markdown</button>'
                    . '<form method="post" action="%s" style="margin:0;margin-left:auto"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</div>'
                    . '</div></article>',
                    $thumbHtml,
                    $e($item->filename),
                    $e($item->filename),
                    $e($dimsText),
                    $e($item->humanSize()),
                    $variantBadges,
                    $e($baseUrl . '/' . $item->id),
                    $e($csrf),
                    $e($item->altText ?? ''),
                    $e($item->path),
                    $e($mdSnippet),
                    $e($baseUrl . '/' . $item->id . '/delete'),
                    $e($csrf),
                );
            }
            $cardsHtml = '<div class="media-grid">' . $cards . '</div>';
        }

        $paginationHtml = '';
        if ($listing['last_page'] > 1) {
            $links = '';
            for ($p = 1; $p <= $listing['last_page']; $p++) {
                $qs = http_build_query(array_filter(['q' => $search, 'page' => (string) $p], static fn(string $v): bool => $v !== ''));
                $cls = $p === $listing['current_page'] ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
                $links .= '<a href="' . $e($baseUrl . '?' . $qs) . '" class="' . $cls . '">' . $p . '</a>';
            }
            $paginationHtml = '<div class="pagination">' . $links . '</div>';
        }

        $storagePanelHtml = '';
        if ($user->role->canManageSettings() && ($this->modules?->enabled('s3') ?? true)) {
            $drv = (string) $storageSummary['driver'];
            $drvLocalSel = $drv === 'local' ? ' selected' : '';
            $drvR2Sel = $drv === 'r2' ? ' selected' : '';
            $drvS3Sel = $drv === 's3' ? ' selected' : '';
            $pathStyleChecked = !empty($storageSummary['use_path_style']) ? ' checked' : '';
            $deleteLocalChecked = !empty($storageSummary['delete_local']) ? ' checked' : '';
            $secretPlaceholder = !empty($storageSummary['has_secret_key']) ? 'Kayıtlı (değiştirmek için yenisini girin)' : 'Secret Access Key...';
            $offloadDisabled = (!empty($storageSummary['is_remote_active']) && $pendingLocal > 0) ? '' : ' disabled';

            $storagePanelHtml = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Bulut Medya Aktarımı (Cloudflare R2 / Amazon S3)</h2>
<div class="chip-row">{$storageBadge}<span class="badge badge-neutral">{$pendingLocal} yerel dosya bekliyor</span></div>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Sıfır SDK (saf PHP AWS Signature V4) ile yüklenen WebP/AVIF ve responsive <code>srcset</code> dosyalarını doğrudan Cloudflare R2 veya S3 bucket'ınıza aktarır. Secret Key <code>security.app_key</code> ile AES-256-GCM şifreli saklanır.</p>

<form method="post" action="{$e($baseUrl . '/storage/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="grid-2">
<div class="field">
<label for="s3-driver">Depolama Sürücüsü</label>
<select id="s3-driver" name="media_storage_driver">
<option value="local"{$drvLocalSel}>Yerel Disk (public/uploads)</option>
<option value="r2"{$drvR2Sel}>Cloudflare R2 (Sıfır Egress Ücreti)</option>
<option value="s3"{$drvS3Sel}>Amazon S3 / S3-Uyumlu (MinIO, Spaces)</option>
</select>
</div>
<div class="field">
<label for="s3-public-url">Public CDN / R2.dev URL</label>
<input id="s3-public-url" name="media_s3_public_url" type="url" value="{$e((string) $storageSummary['public_url'])}" placeholder="https://cdn.alanadiniz.com">
</div>
<div class="field">
<label for="s3-endpoint">S3 / R2 Endpoint URL</label>
<input id="s3-endpoint" name="media_s3_endpoint" type="url" value="{$e((string) $storageSummary['endpoint'])}" placeholder="https://<account_id>.r2.cloudflarestorage.com">
</div>
<div class="field">
<label for="s3-region">Bölge (Region — R2 için <code>auto</code>)</label>
<input id="s3-region" name="media_s3_region" type="text" value="{$e((string) $storageSummary['region'])}" placeholder="auto">
</div>
<div class="field">
<label for="s3-bucket">Bucket Adı</label>
<input id="s3-bucket" name="media_s3_bucket" type="text" value="{$e((string) $storageSummary['bucket'])}" placeholder="hiderblog-media">
</div>
<div class="field">
<label for="s3-prefix">Nesne Ön Eki (Prefix)</label>
<input id="s3-prefix" name="media_s3_path_prefix" type="text" value="{$e((string) $storageSummary['path_prefix'])}" placeholder="uploads">
</div>
<div class="field">
<label for="s3-access">Access Key ID</label>
<input id="s3-access" name="media_s3_access_key" type="text" value="{$e((string) $storageSummary['access_key'])}" autocomplete="off">
</div>
<div class="field">
<label for="s3-secret">Secret Access Key (AES-256-GCM)</label>
<input id="s3-secret" name="media_s3_secret_key" type="password" value="" placeholder="{$e($secretPlaceholder)}" autocomplete="new-password">
</div>
</div>
<div class="row-actions" style="flex-wrap:wrap;gap:1rem">
<label class="checkbox-item"><input type="checkbox" name="media_s3_use_path_style" value="1"{$pathStyleChecked}><span>Path-Style Endpoint kullan (R2 / MinIO için önerilen)</span></label>
<label class="checkbox-item"><input type="checkbox" name="media_s3_delete_local" value="1"{$deleteLocalChecked}><span>Başarılı aktarım sonrası yerel kopyayı diskten sil</span></label>
</div>
<div class="row-actions">
<button type="submit" class="btn btn-primary">Depolama Ayarlarını Kaydet</button>
</div>
</form>

<div class="row-actions" style="padding-top:.5rem;border-top:1px solid var(--border);flex-wrap:wrap">
<form method="post" action="{$e($baseUrl . '/storage/test')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Bucket Bağlantısını Test Et</button>
</form>
<form method="post" action="{$e($baseUrl . '/storage/offload')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm"{$offloadDisabled}>Mevcut Yerel Medyayı R2/S3'e Aktar ({$pendingLocal})</button>
</form>
</div>
</section>
HTML;
        }

        $orphanLinkHtml = $user->role->canManageSettings()
            ? '<a href="' . $e($baseUrl . '/orphans') . '" class="btn btn-ghost btn-sm">Yetim Medya Temizleyici</a>'
            : '';

        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Görsel Yükle (Otomatik WebP / AVIF &amp; srcset)</h2>
<div class="chip-row">{$driverBadge}{$webpBadge}{$avifBadge}{$storageBadge}{$orphanLinkHtml}</div>
</div>

<form method="post" action="{$e($baseUrl . '/upload')}" enctype="multipart/form-data" id="media-upload-form" class="dropzone">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="grid-2" style="width:100%">
<div class="field">
<label for="media-file">Görsel veya PDF Seçin (JPG, PNG, WebP, AVIF, GIF, PDF &mdash; maks. 12 MB)</label>
<input id="media-file" name="file" type="file" accept="image/jpeg,image/png,image/webp,image/avif,image/gif,application/pdf" required>
</div>
<div class="field">
<label for="media-alt">Alt Metni (SEO &amp; Erişilebilirlik)</label>
<input id="media-alt" name="alt_text" type="text" maxlength="255" placeholder="Görseli kısaca betimleyin...">
</div>
</div>
<div class="row-actions" style="justify-content:space-between;width:100%">
<span class="sub-path" id="upload-status" aria-live="polite">Mobil (480w), Tablet (800w) ve Masaüstü (1280w) srcset otomatik üretilir.</span>
<button type="submit" class="btn btn-primary">Yükle &amp; Optimize Et</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Medya Kütüphanesi ({$listing['total']})</h2>
<form method="get" action="{$e($baseUrl)}" class="row-actions">
<input type="search" name="q" value="{$e($search)}" placeholder="Dosya veya alt metin ara..." style="width:220px">
<button type="submit" class="btn btn-ghost btn-sm">Ara</button>
</form>
</div>
{$cardsHtml}
{$paginationHtml}
</section>

{$storagePanelHtml}

<script{$this->view->nonceAttr()}>
(() => {
  document.querySelectorAll('[data-copy-text]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const val = btn.getAttribute('data-copy-text') || '';
      try {
        await navigator.clipboard.writeText(val);
        const orig = btn.textContent;
        btn.textContent = 'Kopyalandı!';
        setTimeout(() => { btn.textContent = orig; }, 1200);
      } catch {}
    });
  });
})();
</script>
HTML;

        return $this->view->render('Medya Kütüphanesi', $content, $user, [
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

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/media';
        $csrf = $this->session->csrfToken;

        $orphanRows = '';
        if ($report['orphan_records'] === []) {
            $orphanRows = '<div class="empty-state">Veritabanında referanssız yetim medya kaydı bulunmadı.</div>';
        } else {
            $tr = '';
            foreach ($report['orphan_records'] as $entry) {
                $item = $entry['item'];
                $thumb = $item->isImage()
                    ? '<img src="' . $e($item->path) . '" alt="" width="48" height="32" style="object-fit:cover;border-radius:6px">'
                    : '<span class="badge badge-neutral">PDF</span>';
                $tr .= sprintf(
                    '<tr>'
                    . '<td><input type="checkbox" name="orphan_ids[]" value="%d" checked aria-label="%s seç"></td>'
                    . '<td><div class="row-actions">%s<div><strong>%s</strong><div class="sub-path">%s</div></div></div></td>'
                    . '<td><span class="badge badge-neutral">%s</span></td>'
                    . '<td>%d dosya &bull; %s</td>'
                    . '</tr>',
                    $item->id,
                    $e($item->filename),
                    $thumb,
                    $e($item->filename),
                    $e($item->path),
                    $e(strtoupper($item->storageDriver)),
                    $entry['file_count'],
                    $e($entry['human_size']),
                );
            }
            $orphanRows = '<div class="table-wrap"><table><thead><tr><th style="width:36px">Seç</th><th>Medya Kaydı</th><th>Depo</th><th>Boyut</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $danglingRows = '';
        if ($report['dangling_files'] === []) {
            $danglingRows = '<div class="empty-state"><code>public/uploads/</code> dizininde veritabanı dışı sahipsiz dosya bulunmadı.</div>';
        } else {
            $tr = '';
            foreach ($report['dangling_files'] as $file) {
                $tr .= sprintf(
                    '<tr>'
                    . '<td><input type="checkbox" name="dangling_paths[]" value="%s" checked aria-label="%s seç"></td>'
                    . '<td><code>%s</code></td>'
                    . '<td>%s</td>'
                    . '<td>%s</td>'
                    . '</tr>',
                    $e($file['relative_path']),
                    $e($file['relative_path']),
                    $e($file['public_path']),
                    $e($file['human_size']),
                    $e($file['modified_at']),
                );
            }
            $danglingRows = '<div class="table-wrap"><table><thead><tr><th style="width:36px">Seç</th><th>Disk Dosyası</th><th>Boyut</th><th>Değiştirilme (UTC)</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $hasOrphans = $report['total_orphan_count'] > 0;
        $purgeDisabled = $hasOrphans ? '' : ' disabled';
        $orphanRecordsCount = count($report['orphan_records']);
        $danglingCount = count($report['dangling_files']);

        $content = <<<HTML
<section class="stats-grid" aria-label="Yetim Medya Özeti">
<div class="stat-card">
<span class="stat-label">Taranan Medya</span>
<span class="stat-value">{$report['scanned_media_count']}</span>
<span class="stat-sub">{$report['scanned_disk_files']} disk dosyası tarandı</span>
</div>
<div class="stat-card">
<span class="stat-label">Yetim DB Kaydı</span>
<span class="stat-value">{$orphanRecordsCount}</span>
<span class="stat-sub">Yazı, ayar veya reklamda kullanılmayan</span>
</div>
<div class="stat-card">
<span class="stat-label">Sahipsiz Disk Dosyası</span>
<span class="stat-value">{$danglingCount}</span>
<span class="stat-sub">Veritabanı kaydı olmayan artıklar</span>
</div>
<div class="stat-card">
<span class="stat-label">Kazanılacak Alan</span>
<span class="stat-value">{$e($report['reclaimable_human'])}</span>
<span class="stat-sub">Tek tıkla temizlenebilir</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yetim Medya (Orphan Media) Temizleyici</h2>
<div class="row-actions">
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">&larr; Medya Kütüphanesi</a>
<form method="post" action="{$e($baseUrl . '/orphans/purge')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<input type="hidden" name="mode" value="all">
<button type="submit" class="btn btn-danger-ghost btn-sm"{$purgeDisabled}>Tüm Yetim Medyayı Temizle ({$report['total_orphan_count']})</button>
</form>
</div>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Öne çıkan görseller, yazı içerikleri, kullanıcı avatarları, OG logosu, reklam slotları ve sistem ayarları taranarak hiçbir yerde referans verilmeyen medya dosyaları tespit edilir.</p>

<form method="post" action="{$e($baseUrl . '/orphans/purge')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<input type="hidden" name="mode" value="selected">

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">1. Referanssız Veritabanı Kayıtları ({$orphanRecordsCount})</h3>
{$orphanRows}
</div>

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">2. Sahipsiz Disk Dosyaları ({$danglingCount})</h3>
{$danglingRows}
</div>

<div class="row-actions">
<button type="submit" class="btn btn-primary"{$purgeDisabled}>Seçilen Yetim Medyayı Sil</button>
</div>
</form>
</section>
HTML;

        return $this->view->render('Yetim Medya Temizleyici', $content, $user, [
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
            $this->session->flash('warning', 'Silinecek yetim medya öğesi seçilmedi veya kalmadı.');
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
