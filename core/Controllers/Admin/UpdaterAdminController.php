<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Session;
use Core\Updater;
use InvalidArgumentException;
use Throwable;

/**
 * Admin Panel controller for One-Click Self-Updater (GitHub Releases).
 */
final class UpdaterAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Updater $updater,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $settings = $this->updater->settingsSummary();
        $release = $this->updater->lastCheckedRelease();
        $updateAvailable = $release !== null && $release->isNewerThan($settings['current_version']);
        $history = $this->updater->history();

        if ($request->wantsJson) {
            return Response::json([
                'settings' => $settings,
                'update_available' => $updateAvailable,
                'release' => $release?->toArray(),
                'history' => $history,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/updates';
        $backupsUrl = $this->config->adminPath . '/backups';
        $csrf = $this->session->csrfToken;

        $ready = $settings['zip_supported'] && $settings['curl_supported'] && $settings['core_writable'];
        $statusText = $release === null
            ? 'Kontrol Edilmedi'
            : ($updateAvailable ? 'Yeni Sürüm Var (v' . $release->version . ')' : 'Güncel');
        $statusSub = $release !== null
            ? 'Son kontrol: ' . substr($release->checkedAt, 0, 19) . ' UTC'
            : 'GitHub Releases sorgusu henüz çalıştırılmadı';

        $envBadges = sprintf(
            '<div class="row-actions">'
            . '<span class="badge %s">ZipArchive</span>'
            . '<span class="badge %s">cURL</span>'
            . '<span class="badge %s">core/ Yazılabilir</span>'
            . '</div>',
            $settings['zip_supported'] ? 'badge-ok' : 'badge-err',
            $settings['curl_supported'] ? 'badge-ok' : 'badge-err',
            $settings['core_writable'] ? 'badge-ok' : 'badge-err',
        );

        $releaseCardHtml = '';
        if ($release === null) {
            $releaseCardHtml = '<div class="empty-state">Henüz sürüm kontrolü yapılmadı. Güncel GitHub Releases sürümünü sorgulamak için <strong>Şimdi Kontrol Et</strong> butonuna tıklayın.</div>';
        } else {
            $releaseBadge = $updateAvailable
                ? '<span class="badge badge-warn">Güncelleme Mevcut</span>'
                : '<span class="badge badge-ok">En Güncel Sürüm</span>';
            $shaBadge = $release->sha256 !== null
                ? '<span class="badge badge-ok">SHA-256 Doğrulamalı</span>'
                : '<span class="badge badge-neutral">SHA-256 İsteğe Bağlı</span>';
            $preBadge = $release->prerelease
                ? '<span class="badge badge-warn">Ön Sürüm (Pre-release)</span>'
                : '';

            $notesPreview = trim($release->body) !== ''
                ? '<pre style="margin:0;padding:.85rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.84rem;white-space:pre-wrap;max-height:240px;overflow:auto">' . $e($release->body) . '</pre>'
                : '<p style="margin:0;color:var(--fg-muted);font-size:.88rem">Bu sürüm için sürüm notu girilmemiş.</p>';

            $releaseLink = $release->htmlUrl !== ''
                ? sprintf('<a href="%s" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm">GitHub Sürüm Sayfası &rarr;</a>', $e($release->htmlUrl))
                : '';

            $applyDisabled = (!$ready || !$updateAvailable) ? ' disabled' : '';
            $applyForm = sprintf(
                '<form id="updater-apply-form" method="post" action="%s" style="margin:0">'
                . '<input type="hidden" name="_csrf" value="%s">'
                . '<button type="submit" class="btn btn-primary"%s>Yedekle ve v%s Sürümüne Güncelle</button>'
                . '</form>'
                . '<script%s>document.getElementById("updater-apply-form")?.addEventListener("submit",function(e){if(!window.confirm("Önce otomatik tam yedek alınacak ve yalnızca core/ dizini güncellenecek. Devam edilsin mi?")){e.preventDefault();}});</script>',
                $e($baseUrl . '/apply'),
                $e($csrf),
                $applyDisabled,
                $e($release->version),
                $this->view->nonceAttr(),
            );

            $releaseCardHtml = <<<HTML
<div class="stack-md">
<div class="row-actions" style="justify-content:space-between;flex-wrap:wrap">
<div>
<strong>{$e($release->name)}</strong> <code>{$e($release->tagName)}</code>
<div class="sub-path">Yayın Tarihi: {$e(substr($release->publishedAt, 0, 19))} UTC</div>
</div>
<div class="row-actions">{$releaseBadge}{$preBadge}{$shaBadge}</div>
</div>
{$notesPreview}
<div class="alert alert-ok" style="margin:0">
<span><strong>Güvenli Güncelleme Garantisi:</strong> Güncelleme öncesi otomatik tam <code>.zip</code> yedeği alınır. Yalnızca <code>core/</code> dizini atomik olarak yenilenir; <code>config.php</code>, <code>storage/</code>, <code>public/uploads/</code>, <code>themes/</code> ve <code>plugins/</code> korunur.</span>
</div>
<div class="row-actions">{$applyForm}{$releaseLink}</div>
</div>
HTML;
        }

        $stableSelected = $settings['channel'] === 'stable' ? ' selected' : '';
        $preSelected = $settings['channel'] === 'prerelease' ? ' selected' : '';
        $autoChecked = $settings['auto_check'] ? ' checked' : '';
        $tokenStatus = $settings['has_token']
            ? '<span class="badge badge-ok">Kayıtlı (AES-256-GCM Şifreli)</span>'
            : '<span class="badge badge-neutral">Tanımlı Değil (Anonim 60 istek/saat)</span>';
        $clearTokenHtml = $settings['has_token']
            ? '<label class="checkbox-item"><input type="checkbox" name="clear_github_token" value="1"><span>Kayıtlı GitHub erişim anahtarını temizle</span></label>'
            : '';

        $historyHtml = '';
        if ($history === []) {
            $historyHtml = '<div class="empty-state">Henüz kaydedilmiş bir güncelleme geçmişi bulunmuyor.</div>';
        } else {
            $rows = '';
            foreach ($history as $item) {
                $ok = !empty($item['success']);
                $rolledBack = !empty($item['rolled_back']);
                $badge = $ok
                    ? '<span class="badge badge-ok">Başarılı</span>'
                    : ($rolledBack ? '<span class="badge badge-warn">Geri Alındı</span>' : '<span class="badge badge-err">Hata</span>');
                $backupFile = is_string($item['backup_filename'] ?? null) ? $item['backup_filename'] : '';
                $backupCell = $backupFile !== ''
                    ? sprintf('<a href="%s"><code>%s</code></a>', $e($backupsUrl . '/' . $backupFile . '/download'), $e($backupFile))
                    : '&mdash;';
                $rows .= sprintf(
                    '<tr><td><code>v%s</code> &rarr; <code>v%s</code></td><td>%s</td><td>%d dosya</td><td>%s</td><td>%s</td></tr>',
                    $e((string) ($item['previous_version'] ?? '')),
                    $e((string) ($item['target_version'] ?? '')),
                    $badge,
                    (int) ($item['files_updated'] ?? 0),
                    $backupCell,
                    $e(substr((string) ($item['completed_at'] ?? ''), 0, 19)),
                );
            }
            $historyHtml = '<div class="table-wrap"><table><thead><tr><th>Sürüm Geçişi</th><th>Durum</th><th>Güncellenen</th><th>Ön Yedek</th><th>Tarih (UTC)</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $safety = SafetyFlags::fromConfig($this->config);
        $safetyBanner = (!$safety->unsignedUpdatesAllowed() || !$safety->outboundHttpAllowed())
            ? '<div class="alert alert-warn"><strong>Güvenlik Kısıtı (R00.03):</strong> İmzasız tek tık çekirdek güncellemesi (<code>R02.04 / SEC-08</code> Ed25519 imza doğrulaması eklenene kadar) ve dış ağ sürüm kontrolü (<code>R02.01 / SEC-12</code>) geçici olarak kapalıdır. Geçmiş ve depo ayarları korunmaktadır.</div>'
            : '';

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Mevcut Çekirdek Sürümü</span>
<span class="stat-value" style="font-size:1.25rem">v{$e($settings['current_version'])}</span>
<span class="stat-sub">PHP {$e(PHP_VERSION)}</span>
</div>
<div class="stat-card">
<span class="stat-label">Güncelleme Durumu</span>
<span class="stat-value" style="font-size:1.1rem">{$e($statusText)}</span>
<span class="stat-sub">{$e($statusSub)}</span>
</div>
<div class="stat-card">
<span class="stat-label">Kaynak Depo</span>
<span class="stat-value" style="font-size:1.05rem"><code>{$e($settings['repo'])}</code></span>
<span class="stat-sub">Kanal: {$e($settings['channel'] === 'prerelease' ? 'Ön Sürüm' : 'Kararlı (Stable)')}</span>
</div>
<div class="stat-card">
<span class="stat-label">Sunucu Hazırlığı</span>
<span class="stat-value" style="font-size:1.1rem">{$e($ready ? 'Hazır' : 'Eksik Var')}</span>
<span class="stat-sub">Atomik core/ Değişimi</span>
</div>
</section>

{$safetyBanner}

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Sürüm Kontrolü &amp; Tek Tık Güncelleme</h2>
<div class="row-actions">
{$envBadges}
<form method="post" action="{$e($baseUrl . '/check')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Şimdi Kontrol Et</button>
</form>
</div>
</div>
{$releaseCardHtml}
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Ayarları</h2>
{$tokenStatus}
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="upd-repo">GitHub Deposu (<code>sahip/depo</code>)</label>
<input id="upd-repo" name="updater_repo" type="text" value="{$e($settings['repo'])}" placeholder="hiderblog/hiderblog" required>
</div>
<div class="field">
<label for="upd-channel">Yayın Kanalı</label>
<select id="upd-channel" name="updater_channel">
<option value="stable"{$stableSelected}>Kararlı Sürümler (Stable / releases/latest)</option>
<option value="prerelease"{$preSelected}>Ön Sürümler Dahil (Beta / RC)</option>
</select>
</div>
<div class="field">
<label for="upd-token">GitHub Personal Access Token (İsteğe Bağlı &mdash; Özel Depo / Yüksek API Limiti)</label>
<input id="upd-token" name="updater_github_token" type="password" autocomplete="new-password" placeholder="github_pat_... (boş bırakılırsa mevcut korunur)">
</div>
{$clearTokenHtml}
<label class="checkbox-item"><input type="checkbox" name="updater_auto_check" value="1"{$autoChecked}><span>Periyodik sürüm kontrol önbelleğini etkinleştir</span></label>
<button type="submit" class="btn btn-primary">Güncelleyici Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header"><h2 class="card-title">Güncelleme Geçmişi</h2></div>
{$historyHtml}
</article>
</section>
HTML;

        return $this->view->render('Tek Tık Güncelleyici', $content, $user, [
            'activeNav' => 'updates',
        ]);
    }

    public function check(Request $request): Response
    {
        $user = $this->auth->user();
        $result = $this->updater->checkForUpdates(force: true);

        $this->auth->recordAudit($user?->id, 'updater.check', 'updater', null, [
            'ok' => $result['ok'],
            'update_available' => $result['update_available'],
            'latest' => $result['release']?->version,
            'blocked' => !empty($result['blocked']),
        ], $request->ip);

        if (!empty($result['blocked'])) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                $request->wantsJson,
                'GitHub Releases sürüm kontrolü duraklatıldı.',
            );
        }

        if ($request->wantsJson) {
            return Response::json([
                'ok' => $result['ok'],
                'current_version' => $result['current_version'],
                'update_available' => $result['update_available'],
                'release' => $result['release']?->toArray(),
                'error' => $result['error'],
            ], $result['ok'] ? HttpStatus::OK : HttpStatus::BAD_GATEWAY);
        }

        if (!$result['ok']) {
            $this->session->flash('error', (string) ($result['error'] ?? 'Sürüm kontrolü başarısız oldu.'));
        } elseif ($result['update_available'] && $result['release'] !== null) {
            $this->session->flash('success', sprintf('Yeni sürüm bulundu: v%s (%s).', $result['release']->version, $result['release']->tagName));
        } else {
            $this->session->flash('success', sprintf('Sistem güncel (v%s).', $result['current_version']));
        }

        return Response::redirect($this->config->adminPath . '/updates', HttpStatus::SEE_OTHER);
    }

    public function apply(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/updates', 'Çekirdek güncelleme')) !== null) {
            return $blocked;
        }

        $user = $this->auth->user();

        try {
            $cached = $this->updater->lastCheckedRelease();
            $result = $this->updater->performUpdate($cached);

            $this->auth->recordAudit($user?->id, 'updater.apply', 'updater', null, $result->toArray(), $request->ip);

            if ($request->wantsJson) {
                return Response::json($result->toArray(), $result->success ? HttpStatus::OK : HttpStatus::INTERNAL_SERVER_ERROR);
            }

            if ($result->success) {
                $this->session->flash('success', $result->message);
            } else {
                $this->session->flash('error', $result->message);
            }
        } catch (SafetyDisabledException $e) {
            $this->auth->recordAudit($user?->id, 'updater.apply_blocked', 'updater', null, ['flag' => $e->flag, 'error' => $e->getMessage()], $request->ip);

            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_UNSIGNED_UPDATES,
                $request->wantsJson,
                'Güncelleme başlatılamadı:',
            );
        } catch (Throwable $e) {
            $this->auth->recordAudit($user?->id, 'updater.apply_failed', 'updater', null, ['error' => $e->getMessage()], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', 'Güncelleme başlatılamadı: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/updates', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $user = $this->auth->user();

        try {
            $this->updater->saveSettings($request->allInput());
            $this->auth->recordAudit($user?->id, 'updater.settings', 'updater', null, [
                'repo' => $this->updater->settingsSummary()['repo'],
                'channel' => $this->updater->settingsSummary()['channel'],
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->updater->settingsSummary()]);
            }

            $this->session->flash('success', 'GitHub Releases güncelleyici ayarları kaydedildi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/updates', HttpStatus::SEE_OTHER);
    }
}
