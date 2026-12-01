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
use InvalidArgumentException;
use Modules\Affiliate\AffiliateLink;
use Modules\Affiliate\AffiliateManager;
use Modules\Affiliate\AffiliateRedirectCode;

/**
 * Admin Panel controller for Affiliate Link Cloaking (`/go/{slug}`), click analytics,
 * automatic `rel="sponsored nofollow"` injection, and settings.
 */
final class AffiliateAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AffiliateManager $affiliate,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $search = trim((string) ($request->queryParam('q') ?? ''));
        $sort = trim((string) ($request->queryParam('sort') ?? 'clicks'));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $editId = max(0, (int) ($request->queryParam('edit') ?? 0));

        $listing = $this->affiliate->list($search !== '' ? $search : null, $sort, $page, 25);
        $editing = $editId > 0 ? $this->affiliate->findById($editId) : null;
        $stats = $this->affiliate->stats();
        $settings = $this->affiliate->settingsSummary();
        $siteUrl = $this->affiliate->siteUrl;

        if ($request->wantsJson) {
            return Response::json([
                'stats' => [
                    'total_links' => $stats['total_links'],
                    'total_clicks' => $stats['total_clicks'],
                    'top_link' => $stats['top_link']?->toArray($siteUrl),
                ],
                'settings' => $settings,
                'links' => array_map(
                    static fn(AffiliateLink $link): array => $link->toArray($siteUrl),
                    $listing['items'],
                ),
                'pagination' => [
                    'total' => $listing['total'],
                    'per_page' => $listing['per_page'],
                    'current_page' => $listing['current_page'],
                    'last_page' => $listing['last_page'],
                ],
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/affiliate';
        $csrf = $this->session->csrfToken;
        $prefix = $settings['affiliate_prefix'];

        $formAction = $editing !== null ? $baseUrl . '/' . $editing->id : $baseUrl;
        $formTitle = $editing !== null ? 'Affiliate Linki Düzenle (#' . $editing->id . ')' : 'Yeni Affiliate Linki Ekle';
        $submitLabel = $editing !== null ? 'Linki Güncelle' : 'Maskelenmiş Link Oluştur';
        $cancelBtn = $editing !== null ? '<a href="' . $e($baseUrl) . '" class="btn btn-ghost btn-sm">Yeni Ekle</a>' : '';

        $slugVal = $editing?->slug ?? '';
        $targetVal = $editing?->targetUrl ?? '';

        $topLinkText = $stats['top_link'] !== null
            ? '/' . $prefix . '/' . $stats['top_link']->slug . ' (' . $stats['top_link']->clicks . ')'
            : 'Henüz tıklama yok';

        $settingsCard = '';
        if ($user->role->canManageSettings()) {
            $enabledChecked = $settings['affiliate_enabled'] ? ' checked' : '';
            $newTabChecked = $settings['affiliate_open_new_tab'] ? ' checked' : '';
            $autoCloakChecked = $settings['affiliate_auto_cloak_urls'] ? ' checked' : '';
            $ignoreBotsChecked = $settings['affiliate_ignore_bots'] ? ' checked' : '';

            $codeOptions = '';
            foreach (AffiliateRedirectCode::cases() as $code) {
                $sel = $code->value === $settings['affiliate_redirect_code'] ? ' selected' : '';
                $codeOptions .= sprintf('<option value="%d"%s>%s</option>', $code->value, $sel, $e($code->label()));
            }

            $settingsCard = <<<HTML
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Maskeleme &amp; SEO Ayarları</h2>
<span class="badge {$e($settings['affiliate_enabled'] ? 'badge-ok' : 'badge-warn')}">{$e($settings['affiliate_enabled'] ? 'Aktif' : 'Duraklatıldı')}</span>
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item">
<input type="checkbox" name="affiliate_enabled" value="1"{$enabledChecked}>
<span>Affiliate yönlendiriciyi ve otomatik <code>rel="sponsored nofollow"</code> filtresini etkinleştir</span>
</label>
<div class="grid-2">
<div class="field">
<label for="aff-prefix">URL Öneki (Varsayılan: <code>go</code>)</label>
<input id="aff-prefix" name="affiliate_prefix" type="text" value="{$e($prefix)}" pattern="[a-z][a-z0-9\-]{1,20}" required>
</div>
<div class="field">
<label for="aff-code">HTTP Yönlendirme Kodu</label>
<select id="aff-code" name="affiliate_redirect_code">{$codeOptions}</select>
</div>
</div>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_open_new_tab" value="1"{$newTabChecked}>
<span>İçerik içindeki affiliate linklerine otomatik <code>target="_blank"</code> ekle</span>
</label>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_auto_cloak_urls" value="1"{$autoCloakChecked}>
<span>Yazılarda geçen ham hedef URL'leri otomatik <code>/{$e($prefix)}/slug</code> adresine maskele</span>
</label>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_ignore_bots" value="1"{$ignoreBotsChecked}>
<span>Arama / AI bot ziyaretlerini tıklama sayacından hariç tut</span>
</label>
<button type="submit" class="btn btn-primary">Affiliate Ayarlarını Kaydet</button>
</form>
</article>
HTML;
        } else {
            $settingsCard = <<<HTML
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kullanım Kılavuzu</h2>
<span class="badge badge-ok">Otomatik rel="sponsored nofollow"</span>
</div>
<p style="margin:0;color:var(--fg-muted)">Yazı editöründe <code>[Ürünü İncele](/{$e($prefix)}/urun-adi)</code> şeklinde eklediğiniz tüm bağlantılar ziyaretçi çıktısında otomatik olarak <code>rel="sponsored nofollow noopener"</code> özniteliğini alır.</p>
<p style="margin:0;color:var(--fg-muted)">Yönlendirme yanıtları arama motorlarına <code>X-Robots-Tag: noindex, nofollow</code> ve <code>Cache-Control: no-store</code> başlıklarıyla döner.</p>
</article>
HTML;
        }

        $tableHtml = $this->renderLinksTable($listing['items'], $baseUrl, $csrf, $siteUrl);
        $paginationHtml = $this->renderPagination($listing, $baseUrl, $search, $sort);

        $inlineScript = str_replace('<script>', '<script' . $this->view->nonceAttr() . '>', <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const slugInput = document.getElementById('aff-slug');
    const previewEl = document.getElementById('aff-slug-preview');
    if (slugInput && previewEl) {
        const prefix = previewEl.dataset.prefix || 'go';
        const sync = () => {
            const val = slugInput.value.trim().toLowerCase().replace(/\s+/g, '-') || 'urun-adi';
            previewEl.textContent = '/' + prefix + '/' + val;
        };
        slugInput.addEventListener('input', sync);
        sync();
    }

    document.querySelectorAll('[data-copy-text]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const text = btn.getAttribute('data-copy-text') || '';
            if (!text) return;
            try {
                await navigator.clipboard.writeText(text);
                const prev = btn.textContent;
                btn.textContent = 'Kopyalandı!';
                setTimeout(() => { btn.textContent = prev; }, 1400);
            } catch (err) {
                window.prompt('Linki kopyalayın:', text);
            }
        });
    });
});
</script>
JS);

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Affiliate Link</span>
<span class="stat-value">{$stats['total_links']}</span>
<span class="stat-sub">Önek: /{$e($prefix)}/</span>
</div>
<div class="stat-card">
<span class="stat-label">Toplam Tıklama</span>
<span class="stat-value">{$stats['total_clicks']}</span>
<span class="stat-sub">{$e($settings['affiliate_ignore_bots'] ? 'Bot korumalı gerçek tıklamalar' : 'Tüm istekler')}</span>
</div>
<div class="stat-card">
<span class="stat-label">En Çok Tıklanan</span>
<span class="stat-value" style="font-size:1.05rem">{$e($topLinkText)}</span>
<span class="stat-sub">En yüksek dönüşüm</span>
</div>
<div class="stat-card">
<span class="stat-label">Yönlendirme &amp; SEO</span>
<span class="stat-value">{$settings['affiliate_redirect_code']}</span>
<span class="stat-sub">sponsored + nofollow + noindex</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">{$e($formTitle)}</h2>
{$cancelBtn}
</div>
<form method="post" action="{$e($formAction)}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="aff-slug">Kısa Yol (Slug) &mdash; Önizleme: <code id="aff-slug-preview" data-prefix="{$e($prefix)}">/{$e($prefix)}/{$e($slugVal !== '' ? $slugVal : 'urun-adi')}</code></label>
<input id="aff-slug" name="slug" type="text" maxlength="120" value="{$e($slugVal)}" placeholder="hosting-kampanya" required>
</div>
<div class="field">
<label for="aff-target">Hedef Affiliate URL (<code>https://...</code>)</label>
<input id="aff-target" name="target_url" type="url" maxlength="500" value="{$e($targetVal)}" placeholder="https://partner.example.com/?ref=hiderblog" required>
</div>
<button type="submit" class="btn btn-primary">{$e($submitLabel)}</button>
</form>
</article>

{$settingsCard}
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Affiliate Linkleri ({$listing['total']})</h2>
<form method="get" action="{$e($baseUrl)}" class="row-actions" style="margin:0">
<input type="search" name="q" value="{$e($search)}" placeholder="Slug veya hedef URL ara..." style="width:210px;padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<select name="sort" aria-label="Sıralama" style="padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<option value="clicks"{$e($sort === 'clicks' ? ' selected' : '')}>En Çok Tıklanan</option>
<option value="newest"{$e($sort === 'newest' ? ' selected' : '')}>En Yeni</option>
<option value="slug"{$e($sort === 'slug' ? ' selected' : '')}>Alfabetik (Slug)</option>
</select>
<button type="submit" class="btn btn-ghost btn-sm">Filtrele</button>
</form>
</div>
{$tableHtml}
{$paginationHtml}
</section>
{$inlineScript}
HTML;

        return $this->view->render('Affiliate Link Maskeleme', $content, $user, [
            'activeNav' => 'affiliate',
        ]);
    }

    public function store(Request $request): Response
    {
        $slug = (string) ($request->input('slug') ?? '');
        $targetUrl = (string) ($request->input('target_url') ?? '');

        try {
            $id = $this->affiliate->create($slug, $targetUrl);
            $link = $this->affiliate->findById($id);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.create', 'affiliate', $id, ['slug' => $slug], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'id' => $id,
                    'link' => $link?->toArray($this->affiliate->siteUrl),
                ], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Affiliate link oluşturuldu: ' . ($link?->cloakedPath ?? ''));
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $slug = (string) ($request->input('slug') ?? '');
        $targetUrl = (string) ($request->input('target_url') ?? '');

        try {
            $ok = $this->affiliate->update($id, $slug, $targetUrl);
            if (!$ok) {
                return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
            }

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.update', 'affiliate', $id, ['slug' => $slug], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'link' => $this->affiliate->findById($id)?->toArray($this->affiliate->siteUrl),
                ]);
            }

            $this->session->flash('success', 'Affiliate link güncellendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());

            return Response::redirect($this->config->adminPath . '/affiliate?edit=' . $id, HttpStatus::SEE_OTHER);
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function resetClicks(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $ok = $this->affiliate->resetClicks($id);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
        }

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'clicks' => 0]);
        }

        $this->session->flash('success', 'Tıklama sayacı sıfırlandı.');

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->affiliate->delete($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'affiliate.delete', 'affiliate', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Affiliate link silindi.');

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->affiliate->saveSettings([
                'affiliate_enabled' => $request->input('affiliate_enabled') ? '1' : '0',
                'affiliate_prefix' => (string) ($request->input('affiliate_prefix') ?? AffiliateManager::DEFAULT_PREFIX),
                'affiliate_redirect_code' => (int) ($request->input('affiliate_redirect_code') ?? 302),
                'affiliate_open_new_tab' => $request->input('affiliate_open_new_tab') ? '1' : '0',
                'affiliate_auto_cloak_urls' => $request->input('affiliate_auto_cloak_urls') ? '1' : '0',
                'affiliate_ignore_bots' => $request->input('affiliate_ignore_bots') ? '1' : '0',
            ]);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.settings', 'settings', null, $this->affiliate->settingsSummary(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->affiliate->settingsSummary()]);
            }

            $this->session->flash('success', 'Affiliate ayarları kaydedildi ve önbellek temizlendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    /**
     * @param list<AffiliateLink> $links
     */
    private function renderLinksTable(array $links, string $baseUrl, string $csrf, string $siteUrl): string
    {
        if ($links === []) {
            return '<div class="empty-state">Henüz maskelenmiş affiliate link yok. Yukarıdaki formdan ilk <code>/go/</code> linkinizi oluşturabilirsiniz.</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $rows = '';

        foreach ($links as $link) {
            $shortTarget = mb_strlen($link->targetUrl) > 65
                ? mb_substr($link->targetUrl, 0, 65) . '…'
                : $link->targetUrl;
            $fullCloaked = $link->fullCloakedUrl($siteUrl);

            $rows .= sprintf(
                '<tr>'
                . '<td><a href="%s" target="_blank" rel="sponsored nofollow noopener"><code>%s</code></a>'
                . '<div class="sub-path"><button type="button" class="btn btn-ghost btn-sm" data-copy-text="%s" style="margin-top:.3rem;padding:.15rem .5rem;font-size:.75rem">URL Kopyala</button></div></td>'
                . '<td title="%s"><strong>%s</strong><div class="sub-path">%s</div></td>'
                . '<td><span class="badge %s">%d</span></td>'
                . '<td><span class="sub-path">%s</span></td>'
                . '<td><div class="row-actions">'
                . '<a href="%s" class="btn btn-ghost btn-sm">Düzenle</a>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">Sıfırla</button></form>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                . '</div></td>'
                . '</tr>',
                $e($link->cloakedPath),
                $e($link->cloakedPath),
                $e($fullCloaked),
                $e($link->targetUrl),
                $e($link->targetHost !== '' ? $link->targetHost : 'Harici Bağlantı'),
                $e($shortTarget),
                $link->clicks > 0 ? 'badge-ok' : 'badge-neutral',
                $link->clicks,
                $e(substr($link->createdAt, 0, 16)),
                $e($baseUrl . '?edit=' . $link->id),
                $e($baseUrl . '/' . $link->id . '/reset'),
                $e($csrf),
                $e($baseUrl . '/' . $link->id . '/delete'),
                $e($csrf),
            );
        }

        return '<div class="table-wrap"><table><thead><tr>'
            . '<th>Maskelenmiş Link</th><th>Hedef URL</th><th>Tıklama</th><th>Oluşturulma</th><th>İşlemler</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * @param array{total: int, per_page: int, current_page: int, last_page: int} $listing
     */
    private function renderPagination(array $listing, string $baseUrl, string $search, string $sort): string
    {
        if ($listing['last_page'] <= 1) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $links = '';
        for ($p = 1; $p <= $listing['last_page']; $p++) {
            $query = http_build_query(array_filter([
                'q' => $search !== '' ? $search : null,
                'sort' => $sort !== 'clicks' ? $sort : null,
                'page' => $p,
            ], static fn(mixed $v): bool => $v !== null));

            $cls = $p === $listing['current_page'] ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
            $links .= sprintf('<a href="%s?%s" class="%s">%d</a>', $e($baseUrl), $e($query), $cls, $p);
        }

        return '<nav class="chip-row" aria-label="Sayfalama">' . $links . '</nav>';
    }
}
