<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Modules\WpImporter\ImportReport;
use Modules\WpImporter\WpWxrImporter;
use Throwable;

/**
 * Admin panel controller for WordPress WXR (.xml) migration.
 */
final class MigrationAdminController
{
    private const int MAX_XML_BYTES = 32 * 1024 * 1024; // 32 MB

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly WpWxrImporter $importer,
    ) {}

    public function index(Request $request): Response
    {
        return $this->renderPage(null);
    }

    public function importWordpress(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $file = $request->file('wxr_file');
        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = 'Lütfen geçerli bir WordPress dışa aktarım (.xml) dosyası seçin.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $err);
            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = is_file($tmpPath) ? (int) filesize($tmpPath) : 0;
        if ($size <= 0 || $size > self::MAX_XML_BYTES) {
            $err = 'XML dosyası boş veya 32 MB sınırını aşıyor.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $err);
            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }

        $options = [
            'lang' => trim((string) ($request->input('lang') ?? $this->config->defaultLocale)),
            'download_images' => (bool) $request->input('download_images'),
            'create_redirects' => (bool) $request->input('create_redirects'),
            'import_comments' => (bool) $request->input('import_comments'),
        ];

        try {
            $report = $this->importer->importFile($tmpPath, $user->id, $options);
            $this->auth->recordAudit($user->id, 'migration.wordpress_wxr', 'migration', null, $report->toArray(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'report' => $report->toArray()], HttpStatus::CREATED);
            }

            $this->session->flash(
                'success',
                sprintf(
                    'WordPress göçü tamamlandı: %d yazı, %d sayfa, %d kategori/etiket, %d WebP görsel, %d adet 301 yönlendirme aktarıldı.',
                    $report->postsImported,
                    $report->pagesImported,
                    $report->taxonomiesImported,
                    $report->mediaMigrated,
                    $report->redirectsCreated,
                ),
            );

            return $this->renderPage($report);
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Göç sırasında hata oluştu: ' . $e->getMessage());

            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }
    }

    private function renderPage(?ImportReport $report): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/import';
        $csrf = $this->session->csrfToken;

        $locales = array_values(array_filter(
            $this->config->array('app.locales', ['tr', 'en']),
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));
        if ($locales === []) {
            $locales = ['tr', 'en'];
        }

        $langOptions = '';
        foreach ($locales as $loc) {
            $sel = $loc === $this->config->defaultLocale ? ' selected' : '';
            $langOptions .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }

        $reportHtml = '';
        if ($report !== null) {
            $warnList = '';
            if ($report->warnings !== []) {
                $lis = implode('', array_map(static fn(string $w): string => '<li>' . $e($w) . '</li>', array_slice($report->warnings, 0, 20)));
                $warnList = '<div class="alert alert-warn"><div><strong>Uyarılar:</strong><ul style="margin:.4rem 0 0;padding-left:1.2rem">' . $lis . '</ul></div></div>';
            }
            $reportHtml = <<<HTML
<section class="card stack-md">
<h2 class="card-title">Göç Raporu</h2>
<div class="stats-grid">
<div class="stat-card"><span class="stat-label">Yazı</span><span class="stat-value">{$report->postsImported}</span></div>
<div class="stat-card"><span class="stat-label">Sayfa</span><span class="stat-value">{$report->pagesImported}</span></div>
<div class="stat-card"><span class="stat-label">Kategori / Etiket</span><span class="stat-value">{$report->taxonomiesImported}</span></div>
<div class="stat-card"><span class="stat-label">WebP Görsel</span><span class="stat-value">{$report->mediaMigrated}</span></div>
<div class="stat-card"><span class="stat-label">301 Yönlendirme</span><span class="stat-value">{$report->redirectsCreated}</span></div>
<div class="stat-card"><span class="stat-label">Yorum</span><span class="stat-value">{$report->commentsImported}</span></div>
</div>
{$warnList}
</section>
HTML;
        }

        $content = <<<HTML
{$reportHtml}
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">WordPress WXR (.xml) Göç Motoru</h2>
<span class="badge badge-ok">XMLReader Stream &bull; Düşük RAM</span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">WordPress yönetim panelinden (<em>Araçlar &rarr; Dışa Aktar</em>) indirdiğiniz <code>.xml</code> dosyasını yükleyin. Gutenberg blok yorumları temizlenir, <code>[caption]</code>/<code>[gallery]</code> shortcode'ları HTML5'e çevrilir, görseller WebP + srcset'e dönüştürülür ve değişen kalıcı bağlantılar için otomatik 301 yönlendirme oluşturulur.</p>

<form method="post" action="{$e($baseUrl . '/wordpress')}" enctype="multipart/form-data" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="grid-2">
<div class="field">
<label for="wxr-file">WordPress WXR (.xml) Dosyası (maks. 32 MB)</label>
<input id="wxr-file" name="wxr_file" type="file" accept=".xml,application/xml,text/xml" required>
</div>
<div class="field">
<label for="wxr-lang">Hedef İçerik Dili</label>
<select id="wxr-lang" name="lang">{$langOptions}</select>
</div>
</div>

<label class="checkbox-item"><input type="checkbox" name="download_images" value="1" checked><span>Eski domain görsellerini indirip otomatik WebP + srcset'e dönüştür</span></label>
<label class="checkbox-item"><input type="checkbox" name="create_redirects" value="1" checked><span>Değişen eski WordPress URL'leri için otomatik 301 kalıcı yönlendirme oluştur</span></label>
<label class="checkbox-item"><input type="checkbox" name="import_comments" value="1" checked><span>Yorumları aktar</span></label>

<div><button type="submit" class="btn btn-primary">WordPress Göçünü Başlat</button></div>
</form>
</section>
HTML;

        return $this->view->render('WordPress Göç Motoru', $content, $user, [
            'activeNav' => 'import',
        ]);
    }
}
