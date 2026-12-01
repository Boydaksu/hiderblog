<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\MaintenanceMode;
use Core\Request;
use Core\Response;
use Core\Session;

/**
 * Admin Panel controller for SEO-Friendly Maintenance Mode (`503` + `Retry-After`)
 * and timed / single-use Secret Preview Links (`v3.0 Faz 9.3`).
 */
final class MaintenanceAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly MaintenanceMode $maintenance,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $status = $this->maintenance->status();

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/maintenance';
        $csrf = $this->session->csrfToken;

        $isEnabled = (bool) $status['enabled'];
        $statusBadge = $isEnabled
            ? '<span class="badge badge-warn">Bakım Modu Aktif (503)</span>'
            : '<span class="badge badge-ok">Site Yayında (200)</span>';
        $enabledChecked = $isEnabled ? ' checked' : '';
        $allowAdminsChecked = !empty($status['allow_admins']) ? ' checked' : '';

        $previewStateBadge = match ($status['preview_state']) {
            'active' => '<span class="badge badge-ok">' . (!empty($status['preview_single_use']) ? 'Tek Kullanımlık Link Hazır' : 'Süreli Link Aktif') . '</span>',
            'consumed' => '<span class="badge badge-warn">Tek Kullanımlık Link Kullanıldı</span>',
            'expired' => '<span class="badge badge-err">Önizleme Süresi Doldu</span>',
            default => '<span class="badge badge-neutral">Aktif Önizleme Linki Yok</span>',
        };

        $previewBoxHtml = '';
        if (!empty($status['preview_active']) && is_string($status['preview_url']) && $status['preview_url'] !== '') {
            $expiresText = gmdate('Y-m-d H:i:s', (int) $status['preview_expires_at']) . ' UTC';
            $previewBoxHtml = <<<HTML
<div class="stack-sm" style="padding:.85rem;border:1px solid var(--border);border-radius:10px;background:var(--bg)">
<strong style="font-size:.86rem">Aktif Gizli Önizleme Linki (Son geçerlilik: {$e($expiresText)})</strong>
<code style="word-break:break-all;padding:.5rem .65rem">{$e((string) $status['preview_url'])}</code>
<div class="row-actions">
<button type="button" class="btn btn-ghost btn-sm" data-copy-preview="{$e((string) $status['preview_url'])}">Linki Kopyala</button>
<a href="{$e((string) $status['preview_url'])}" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Yeni Sekmede Önizle</a>
</div>
</div>
HTML;
        }

        $content = <<<HTML
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">SEO Dostu Bakım Modu (503 Service Unavailable)</h2>
{$statusBadge}
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Bakım modu açıldığında tüm statik sayfa önbelleği temizlenir; ziyaretçilere ve arama motorlarına <code>HTTP 503</code> + <code>Retry-After</code> + <code>X-Robots-Tag: noindex, nofollow</code> döndürülür.</p>

<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item"><input type="checkbox" name="maintenance_enabled" value="1"{$enabledChecked}><span>Bakım modunu etkinleştir (<code>503</code>)</span></label>
<div class="field">
<label for="maint-title">Bakım Sayfası Başlığı</label>
<input id="maint-title" name="maintenance_title" type="text" maxlength="160" value="{$e((string) $status['title'])}" required>
</div>
<div class="field">
<label for="maint-msg">Ziyaretçi Mesajı</label>
<textarea id="maint-msg" name="maintenance_message" rows="3" maxlength="1000" required>{$e((string) $status['message'])}</textarea>
</div>
<div class="field">
<label for="maint-retry"><code>Retry-After</code> Süresi (Saniye — örn. 3600 = 1 saat)</label>
<input id="maint-retry" name="maintenance_retry_after" type="number" min="60" max="604800" value="{$e((string) $status['retry_after'])}" required>
</div>
<label class="checkbox-item"><input type="checkbox" name="maintenance_allow_admins" value="1"{$allowAdminsChecked}><span>Giriş yapmış yöneticiler/editörler siteyi ön yüzünde doğrudan görebilsin</span></label>
<button type="submit" class="btn btn-primary">Bakım Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Gizli Önizleme Linki</h2>
{$previewStateBadge}
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Müşterilerinize veya ekip arkadaşlarınıza giriş yapmadan bakımdayken siteyi gösterebilmek için süreli veya tek kullanımlık gizli bir bağlantı üretin.</p>

{$previewBoxHtml}

<form method="post" action="{$e($baseUrl . '/preview-token')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="prev-ttl">Bağlantı Geçerlilik Süresi</label>
<select id="prev-ttl" name="ttl_seconds">
<option value="3600">1 Saat</option>
<option value="21600">6 Saat</option>
<option value="86400">24 Saat</option>
<option value="604800">7 Gün</option>
</select>
</div>
<label class="checkbox-item"><input type="checkbox" name="single_use" value="1"><span>Tek kullanımlık link (ilk açılışta URL token'ı tüketilir)</span></label>
<button type="submit" class="btn btn-primary">Yeni Gizli Önizleme Linki Üret</button>
</form>

<form method="post" action="{$e($baseUrl . '/revoke-preview')}" style="margin:0;padding-top:.5rem;border-top:1px solid var(--border)">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-danger-ghost btn-sm">Tüm Önizleme Linklerini &amp; Çerezlerini İptal Et</button>
</form>
</article>
</section>

<script{$this->view->nonceAttr()}>
(() => {
  const copyBtn = document.querySelector('[data-copy-preview]');
  if (!copyBtn) return;
  copyBtn.addEventListener('click', async () => {
    const val = copyBtn.getAttribute('data-copy-preview') || '';
    try {
      await navigator.clipboard.writeText(val);
      const orig = copyBtn.textContent;
      copyBtn.textContent = 'Kopyalandı!';
      setTimeout(() => { copyBtn.textContent = orig; }, 1400);
    } catch {}
  });
})();
</script>
HTML;

        return $this->view->render('Bakım Modu (503)', $content, $user, [
            'activeNav' => 'maintenance',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $this->maintenance->saveSettings($request->allInput());
        $status = $this->maintenance->status();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.settings', 'settings', null, [
            'enabled' => $status['enabled'],
            'retry_after' => $status['retry_after'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $this->session->flash(
            $status['enabled'] ? 'warning' : 'success',
            $status['enabled']
                ? 'Bakım modu etkinleştirildi (503 Service Unavailable) ve sayfa önbelleği temizlendi.'
                : 'Bakım modu kapatıldı, site normal yayına döndü.',
        );

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function toggle(Request $request): Response
    {
        $targetRaw = $request->input('enabled');
        $nextState = $targetRaw !== null
            ? ($targetRaw === '1' || $targetRaw === 'true' || $targetRaw === true)
            : !$this->maintenance->isEnabled;

        $this->maintenance->setEnabled($nextState);
        $status = $this->maintenance->status();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.toggle', 'settings', null, [
            'enabled' => $status['enabled'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $this->session->flash(
            $status['enabled'] ? 'warning' : 'success',
            $status['enabled'] ? 'Bakım modu açıldı (503).' : 'Bakım modu kapatıldı (200).',
        );

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function createPreviewToken(Request $request): Response
    {
        $ttl = (int) ($request->input('ttl_seconds') ?? 3600);
        $singleUse = !empty($request->input('single_use')) && (string) $request->input('single_use') !== '0';

        $created = $this->maintenance->createPreviewLink($ttl, $singleUse);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.preview_created', 'settings', null, [
            'expires_at' => $created['expires_at'],
            'single_use' => $created['single_use'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'preview_url' => $created['url'],
                'expires_at' => $created['expires_at'],
                'single_use' => $created['single_use'],
                'maintenance' => $this->maintenance->status(),
            ]);
        }

        $this->session->flash('success', 'Yeni gizli önizleme linki oluşturuldu.');

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function revokePreview(Request $request): Response
    {
        $epoch = $this->maintenance->revokePreviewLinks();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.preview_revoked', 'settings', null, [
            'epoch' => $epoch,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'epoch' => $epoch, 'maintenance' => $this->maintenance->status()]);
        }

        $this->session->flash('success', 'Tüm gizli önizleme linkleri ve aktif önizleme oturumları iptal edildi.');

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }
}
