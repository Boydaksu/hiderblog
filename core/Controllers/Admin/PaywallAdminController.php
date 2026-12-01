<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\ContentLocker;
use Core\Enums\HttpStatus;
use Core\Enums\LockType;
use Core\Request;
use Core\Response;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin Panel controller for Content Lock (Lead Capture & Paywall) settings,
 * locked posts overview, and captured email leads.
 */
final class PaywallAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ContentLocker $locker,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $stats = $this->locker->stats();
        $settings = $this->locker->settingsSummary();
        $lockedPosts = $this->locker->listLockedPosts(50);
        $leads = $this->locker->listLeads(50);

        if ($request->wantsJson) {
            return Response::json([
                'stats' => $stats,
                'settings' => $settings,
                'locked_posts' => $lockedPosts,
                'leads' => $leads,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $baseUrl = $adminBase . '/paywall';
        $csrf = $this->session->csrfToken;

        $enabledChecked = !empty($settings['paywall_enabled']) ? ' checked' : '';
        $previewPara = (int) $settings['paywall_preview_paragraphs'];
        $cookieDays = (int) $settings['paywall_cookie_days'];

        $lockedHtml = '';
        if ($lockedPosts === []) {
            $lockedHtml = '<div class="empty-state">Henüz kilitli yazı veya sayfa yok. Herhangi bir yazıyı düzenlerken sağ panelden <strong>E-Posta Kilidi</strong> veya <strong>Üyelik Duvarı</strong> seçebilirsiniz.</div>';
        } else {
            $rows = '';
            foreach ($lockedPosts as $p) {
                $lt = LockType::fromString((string) ($p['lock_type'] ?? 'none'));
                $seg = (($p['type'] ?? 'post') === 'page') ? 'pages' : 'posts';
                $publicUrl = '/' . (string) $p['lang'] . '/' . (string) $p['slug'];
                $rows .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong><div class="sub-path"><code>%s</code></div></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td><span class="badge badge-neutral">%s</span></td>'
                    . '<td><div class="row-actions">'
                    . '<a href="%s" class="btn btn-ghost btn-sm">Düzenle</a>'
                    . '<a href="%s" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Görüntüle</a>'
                    . '</div></td></tr>',
                    $e((string) $p['title']),
                    $e($publicUrl),
                    $e($lt->badgeClass()),
                    $e($lt->shortLabel()),
                    $e((string) ($p['status'] ?? 'draft')),
                    $e($adminBase . '/' . $seg . '/' . (int) $p['id'] . '/edit'),
                    $e($publicUrl),
                );
            }
            $lockedHtml = '<div class="table-wrap"><table><thead><tr><th>Başlık</th><th>Kilit Türü</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $leadsHtml = '';
        if ($leads === []) {
            $leadsHtml = '<div class="empty-state">Henüz kilit açarak kayıt olan e-posta adresi bulunmuyor.</div>';
        } else {
            $rows = '';
            foreach ($leads as $lead) {
                $id = (int) $lead['id'];
                $status = (string) ($lead['status'] ?? 'active');
                $badgeCls = match ($status) {
                    'active' => 'badge-ok',
                    'unsubscribed' => 'badge-err',
                    default => 'badge-warn',
                };
                $rows .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td><span class="sub-path">%s</span></td>'
                    . '<td><form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td>'
                    . '</tr>',
                    $e((string) $lead['email']),
                    $badgeCls,
                    $e($status),
                    $e(substr((string) ($lead['created_at'] ?? ''), 0, 16)),
                    $e($baseUrl . '/leads/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $leadsHtml = '<div class="table-wrap"><table><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlem</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Kilitli İçerik</span>
<span class="stat-value">{$stats['locked_total']}</span>
<span class="stat-sub">{$stats['email_locked']} e-posta &bull; {$stats['member_locked']} üyelik</span>
</div>
<div class="stat-card">
<span class="stat-label">Toplanan E-Posta (Lead)</span>
<span class="stat-value">{$stats['leads_active']}</span>
<span class="stat-sub">Toplam {$stats['leads_total']} kayıt</span>
</div>
<div class="stat-card">
<span class="stat-label">Varsayılan Önizleme</span>
<span class="stat-value">{$previewPara} paragraf</span>
<span class="stat-sub">Veya yazı içi [paywall] kesimi</span>
</div>
<div class="stat-card">
<span class="stat-label">Kilit Açma Çerezi</span>
<span class="stat-value">{$cookieDays} gün</span>
<span class="stat-sub">HMAC-SHA256 &bull; HttpOnly</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">İçerik Kilidi &amp; Paywall Ayarları</h2>
<span class="badge {$e(!empty($settings['paywall_enabled']) ? 'badge-ok' : 'badge-warn')}">{$e(!empty($settings['paywall_enabled']) ? 'Aktif' : 'Duraklatıldı')}</span>
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item">
<input type="checkbox" name="paywall_enabled" value="1"{$enabledChecked}>
<span>İçerik kilidi (Lead Capture &amp; Paywall) motorunu site genelinde etkinleştir</span>
</label>
<div class="grid-2">
<div class="field">
<label for="pw-preview-p">Otomatik Önizleme Paragraf Sayısı (<code>[paywall]</code> yoksa)</label>
<input id="pw-preview-p" name="paywall_preview_paragraphs" type="number" min="1" max="20" value="{$previewPara}">
</div>
<div class="field">
<label for="pw-cookie-days">Kilit Açma Çerez Süresi (Gün)</label>
<input id="pw-cookie-days" name="paywall_cookie_days" type="number" min="1" max="365" value="{$cookieDays}">
</div>
</div>
<div class="grid-2">
<div class="stack-md">
<div class="field">
<label for="pw-email-title">E-Posta Kilidi Başlığı</label>
<input id="pw-email-title" name="paywall_email_title" type="text" maxlength="160" value="{$e((string) $settings['paywall_email_title'])}">
</div>
<div class="field">
<label for="pw-email-desc">E-Posta Kilidi Açıklaması</label>
<textarea id="pw-email-desc" name="paywall_email_desc" rows="2" maxlength="400">{$e((string) $settings['paywall_email_desc'])}</textarea>
</div>
<div class="field">
<label for="pw-email-cta">E-Posta Buton Metni</label>
<input id="pw-email-cta" name="paywall_email_cta" type="text" maxlength="60" value="{$e((string) $settings['paywall_email_cta'])}">
</div>
</div>
<div class="stack-md">
<div class="field">
<label for="pw-member-title">Üyelik Duvarı Başlığı</label>
<input id="pw-member-title" name="paywall_member_title" type="text" maxlength="160" value="{$e((string) $settings['paywall_member_title'])}">
</div>
<div class="field">
<label for="pw-member-desc">Üyelik Duvarı Açıklaması</label>
<textarea id="pw-member-desc" name="paywall_member_desc" rows="2" maxlength="400">{$e((string) $settings['paywall_member_desc'])}</textarea>
</div>
<div class="grid-2">
<div class="field">
<label for="pw-member-cta">Üyelik Buton Metni</label>
<input id="pw-member-cta" name="paywall_member_cta_text" type="text" maxlength="60" value="{$e((string) $settings['paywall_member_cta_text'])}">
</div>
<div class="field">
<label for="pw-member-url">Üyelik / Ödeme URL (Opsiyonel)</label>
<input id="pw-member-url" name="paywall_member_cta_url" type="text" maxlength="255" value="{$e((string) $settings['paywall_member_cta_url'])}" placeholder="/uyelik veya https://...">
</div>
</div>
</div>
</div>
<div>
<button type="submit" class="btn btn-primary">Paywall Ayarlarını Kaydet</button>
</div>
</form>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kilitli Yazılar &amp; Sayfalar ({$e((string) count($lockedPosts))})</h2>
</div>
{$lockedHtml}
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kazanılan E-Posta Lead'leri ({$e((string) count($leads))})</h2>
</div>
{$leadsHtml}
</article>
</section>
HTML;

        return $this->view->render('İçerik Kilidi (Lead & Paywall)', $content, $user, [
            'activeNav' => 'paywall',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->locker->saveSettings($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'paywall.settings', 'settings', null, $this->locker->settingsSummary(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->locker->settingsSummary()]);
            }

            $this->session->flash('success', 'İçerik kilidi (Paywall) ayarları kaydedildi ve önbellek temizlendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/paywall', HttpStatus::SEE_OTHER);
    }

    public function deleteLead(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->locker->deleteLead($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Abone kaydı bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'paywall.lead_delete', 'newsletter_subscriber', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'E-posta kaydı silindi.');

        return Response::redirect($this->config->adminPath . '/paywall', HttpStatus::SEE_OTHER);
    }
}
