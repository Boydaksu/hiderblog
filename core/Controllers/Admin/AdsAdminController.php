<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\SecurityHeadersPolicy;
use Core\Session;
use InvalidArgumentException;
use Modules\Ads\AdDevice;
use Modules\Ads\AdManager;
use Modules\Ads\AdPosition;
use Modules\Ads\AdSlot;

/**
 * Admin Panel controller for Smart Ad Manager (`modules/ads`):
 *  - CRUD & quick active/inactive toggling for `ad_slots`
 *  - Global ads & cache-friendly device delivery mode settings
 *  - Live DOM paragraph & device injection tester
 */
final class AdsAdminController
{
    private const string SAMPLE_PREVIEW_HTML = '<p>Birinci paragraf: HiderBlog PHP 8.4+ ile sıfır bağımlılıklı yüksek performans sunar.</p>'
        . '<blockquote><p>Alıntı içindeki paragraf: DOM ayrıştırıcısı bu paragrafı atlar ve alıntıyı bozmaz.</p></blockquote>'
        . '<p>İkinci paragraf: Akıllı reklam motoru yalnızca üst düzey paragrafları sayar.</p>'
        . '<p>Üçüncü paragraf: Masaüstü ve mobil kullanıcılar için ayrı reklam kodları tanımlanabilir.</p>'
        . '<p>Dördüncü paragraf: Tüm değişikliklerde sayfa önbelleği otomatik olarak temizlenir.</p>';

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AdManager $ads,
        private readonly SecurityHeadersPolicy $headers,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $posFilter = AdPosition::tryFromString((string) ($request->queryParam('position') ?? ''));
        $devFilter = AdDevice::tryFromString((string) ($request->queryParam('device') ?? ''));
        $editId = max(0, (int) ($request->queryParam('edit') ?? 0));

        $slots = $this->ads->all($posFilter, $devFilter);
        $editingSlot = $editId > 0 ? $this->ads->findById($editId) : null;
        $stats = $this->ads->stats();
        $settings = $this->ads->settingsSummary();

        if ($request->wantsJson) {
            return Response::json([
                'stats' => $stats,
                'settings' => $settings,
                'slots' => array_map(static fn(AdSlot $slot): array => $slot->toArray(), $slots),
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/ads';
        $csrf = $this->session->csrfToken;

        $formAction = $editingSlot !== null ? $baseUrl . '/' . $editingSlot->id : $baseUrl;
        $formHeading = $editingSlot !== null
            ? 'Reklam Slotunu Düzenle (#' . $editingSlot->id . ')'
            : 'Yeni Reklam Slotu Ekle';
        $submitLabel = $editingSlot !== null ? 'Slotu Güncelle' : 'Reklam Slotu Ekle';

        $slotName = $editingSlot?->name ?? '';
        $slotPosition = $editingSlot?->position ?? AdPosition::AFTER_PARAGRAPH;
        $slotParaIdx = $editingSlot?->paragraphIndex ?? 2;
        $slotDevice = $editingSlot?->device ?? AdDevice::ALL;
        $slotHtml = $editingSlot?->htmlCode ?? '';
        $slotActiveChecked = ($editingSlot === null || $editingSlot->isActive) ? ' checked' : '';
        $paraHiddenStyle = $slotPosition->requiresParagraphIndex() ? '' : ' style="display:none"';

        $positionOptions = '';
        foreach (AdPosition::cases() as $pos) {
            $sel = $pos === $slotPosition ? ' selected' : '';
            $positionOptions .= sprintf('<option value="%s"%s>%s</option>', $e($pos->value), $sel, $e($pos->label()));
        }

        $deviceOptions = '';
        foreach (AdDevice::cases() as $dev) {
            $sel = $dev === $slotDevice ? ' selected' : '';
            $deviceOptions .= sprintf('<option value="%s"%s>%s</option>', $e($dev->value), $sel, $e($dev->label()));
        }

        $enabledChecked = $settings['ads_enabled'] ? ' checked' : '';
        $onPagesChecked = $settings['ads_on_pages'] ? ' checked' : '';
        $serverSelected = $settings['ads_delivery_mode'] === AdManager::DELIVERY_SERVER ? ' selected' : '';
        $responsiveSelected = $settings['ads_delivery_mode'] === AdManager::DELIVERY_RESPONSIVE ? ' selected' : '';
        $modeLabel = $settings['ads_delivery_mode'] === AdManager::DELIVERY_SERVER ? 'Sunucu (UA)' : 'CSS (Önbellek)';

        $cancelEditLink = $editingSlot !== null
            ? '<a href="' . $e($baseUrl) . '" class="btn btn-ghost btn-sm">Yeni Ekle</a>'
            : '';

        $tableHtml = $this->renderSlotsTable($slots, $baseUrl, $csrf);

        $inlineScript = str_replace('<script>', '<script' . $this->view->nonceAttr() . '>', <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const posSelect = document.getElementById('ad-position');
    const paraWrap = document.getElementById('ad-paragraph-wrap');
    const paraInput = document.getElementById('ad-paragraph-index');
    const syncPara = () => {
        if (!posSelect || !paraWrap || !paraInput) return;
        const isPara = posSelect.value === 'after_paragraph';
        paraWrap.style.display = isPara ? '' : 'none';
        paraInput.required = isPara;
    };
    if (posSelect) {
        posSelect.addEventListener('change', syncPara);
        syncPara();
    }

    const previewBtn = document.getElementById('ad-preview-btn');
    const previewDevice = document.getElementById('ad-preview-device');
    const previewOutput = document.getElementById('ad-preview-output');
    if (previewBtn && previewDevice && previewOutput && window.HiderAdmin) {
        previewBtn.addEventListener('click', async () => {
            previewBtn.disabled = true;
            previewOutput.textContent = 'Enjeksiyon test ediliyor...';
            try {
                const res = await window.HiderAdmin.request(previewBtn.dataset.previewUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ device: previewDevice.value }),
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    previewOutput.textContent = data.error || 'Önizleme alınamadı.';
                } else {
                    previewOutput.textContent =
                        'Tespit Edilen Üst Düzey Paragraf: ' + data.paragraph_count
                        + ' | Mod: ' + data.delivery_mode
                        + ' | Cihaz: ' + data.device
                        + '\n\n--- İÇERİK HTML ÇIKTISI ---\n' + data.html
                        + (data.sidebar_html ? '\n\n--- SIDEBAR HTML ÇIKTISI ---\n' + data.sidebar_html : '');
                }
            } catch (err) {
                previewOutput.textContent = 'İstek sırasında hata oluştu.';
            } finally {
                previewBtn.disabled = false;
            }
        });
    }
});
</script>
JS);

        $customCsp = $this->headers->resolveSettings()['csp'] !== '';

        $content = $this->view->template('ads/index', compact('baseUrl', 'customCsp', 'cancelEditLink', 'csrf', 'deviceOptions', 'enabledChecked', 'formAction', 'formHeading', 'inlineScript', 'modeLabel', 'onPagesChecked', 'paraHiddenStyle', 'positionOptions', 'responsiveSelected', 'serverSelected', 'settings', 'slotActiveChecked', 'slotHtml', 'slotName', 'slotParaIdx', 'slots', 'stats', 'submitLabel', 'tableHtml'));

        return $this->view->render('Akıllı Reklam Yöneticisi', $content, $user, [
            'activeNav' => 'ads',
        ]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->ads->create([
                'name' => $request->input('name', ''),
                'position' => $request->input('position', 'after_paragraph'),
                'paragraph_index' => $request->input('paragraph_index'),
                'device' => $request->input('device', 'all'),
                'html_code' => $request->input('html_code', ''),
                'is_active' => $request->input('is_active') ? 1 : 0,
            ]);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'ads.create', 'ad_slot', $id, [
                'name' => $request->input('name', ''),
                'position' => $request->input('position', 'after_paragraph'),
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'id' => $id,
                    'slot' => $this->ads->findById($id)?->toArray(),
                ], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Reklam slotu oluşturuldu ve önbellek yenilendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/ads', HttpStatus::SEE_OTHER);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);

        try {
            $updated = $this->ads->update($id, [
                'name' => $request->input('name', ''),
                'position' => $request->input('position', 'after_paragraph'),
                'paragraph_index' => $request->input('paragraph_index'),
                'device' => $request->input('device', 'all'),
                'html_code' => $request->input('html_code', ''),
                'is_active' => $request->input('is_active') ? 1 : 0,
            ]);

            if (!$updated) {
                return Response::error(HttpStatus::NOT_FOUND, 'Reklam slotu bulunamadı.', $request->wantsJson);
            }

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'ads.update', 'ad_slot', $id, [
                'name' => $request->input('name', ''),
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'slot' => $this->ads->findById($id)?->toArray(),
                ]);
            }

            $this->session->flash('success', 'Reklam slotu güncellendi ve önbellek yenilendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());

            return Response::redirect($this->config->adminPath . '/ads?edit=' . $id, HttpStatus::SEE_OTHER);
        }

        return Response::redirect($this->config->adminPath . '/ads', HttpStatus::SEE_OTHER);
    }

    public function toggle(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $nextState = $this->ads->toggleActive($id);

        if ($nextState === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Reklam slotu bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'ads.toggle', 'ad_slot', $id, ['is_active' => $nextState], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'is_active' => $nextState]);
        }

        $this->session->flash('success', $nextState ? 'Reklam slotu aktifleştirildi.' : 'Reklam slotu pasifleştirildi.');

        return Response::redirect($this->config->adminPath . '/ads', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->ads->delete($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Reklam slotu bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'ads.delete', 'ad_slot', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Reklam slotu silindi ve önbellek yenilendi.');

        return Response::redirect($this->config->adminPath . '/ads', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $this->ads->saveSettings([
            'ads_enabled' => $request->input('ads_enabled') ? '1' : '0',
            'ads_label' => (string) ($request->input('ads_label') ?? 'Reklam'),
            'ads_delivery_mode' => (string) ($request->input('ads_delivery_mode') ?? AdManager::DELIVERY_RESPONSIVE),
            'ads_on_pages' => $request->input('ads_on_pages') ? '1' : '0',
            'ads_min_paragraphs' => (int) ($request->input('ads_min_paragraphs') ?? 1),
            'ads_excluded_slugs' => (string) ($request->input('ads_excluded_slugs') ?? ''),
            'ads_head_code' => (string) ($request->input('ads_head_code') ?? ''),
        ]);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'ads.settings', 'settings', null, $this->ads->settingsSummary(), $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'settings' => $this->ads->settingsSummary()]);
        }

        $this->session->flash('success', 'Reklam ayarları kaydedildi ve önbellek temizlendi.');

        return Response::redirect($this->config->adminPath . '/ads', HttpStatus::SEE_OTHER);
    }

    public function preview(Request $request): Response
    {
        $device = AdDevice::fromString((string) ($request->input('device') ?? 'desktop'));
        if ($device === AdDevice::ALL) {
            $device = AdDevice::DESKTOP;
        }

        $sampleHtml = trim((string) ($request->input('html') ?? ''));
        if ($sampleHtml === '') {
            $sampleHtml = self::SAMPLE_PREVIEW_HTML;
        }

        $paragraphCount = $this->ads->countParagraphs($sampleHtml);
        $injectedHtml = $this->ads->injectContentAds($sampleHtml, $device, 'post');
        $sidebarHtml = $this->ads->renderSidebar($device);

        return Response::json([
            'ok' => true,
            'device' => $device->value,
            'delivery_mode' => $this->ads->deliveryMode,
            'paragraph_count' => $paragraphCount,
            'html' => $injectedHtml,
            'sidebar_html' => $sidebarHtml,
        ]);
    }

    /**
     * @param list<AdSlot> $slots
     */
    private function renderSlotsTable(array $slots, string $baseUrl, string $csrf): string
    {
        if ($slots === []) {
            return '<div class="empty-state">Henüz tanımlı reklam slotu yok. Yukarıdaki formdan paragraf içi, içerik öncesi/sonrası veya sidebar reklamı ekleyebilirsiniz.</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $rows = '';

        foreach ($slots as $slot) {
            $snippet = preg_replace('/\s+/', ' ', trim($slot->htmlCode)) ?? '';
            if (mb_strlen($snippet) > 90) {
                $snippet = mb_substr($snippet, 0, 90) . '…';
            }

            $statusBadge = $slot->isActive
                ? '<span class="badge badge-ok">Aktif</span>'
                : '<span class="badge badge-neutral">Pasif</span>';
            $toggleLabel = $slot->isActive ? 'Pasifleştir' : 'Aktifleştir';

            $rows .= sprintf(
                '<tr>'
                . '<td><strong>%s</strong><div class="sub-path"><code>%s</code></div></td>'
                . '<td><span class="badge %s">%s</span></td>'
                . '<td><span class="badge %s">%s</span></td>'
                . '<td>%s</td>'
                . '<td><div class="row-actions">'
                . '<a href="%s" class="btn btn-ghost btn-sm">Düzenle</a>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">%s</button></form>'
                . '<form method="post" action="%s" style="margin:0" data-confirm="Bu reklam slotunu silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                . '</div></td>'
                . '</tr>',
                $e($slot->name),
                $e($snippet),
                $e($slot->position->badgeClass()),
                $e($slot->positionSummary),
                $e($slot->device->badgeClass()),
                $e($slot->device->label()),
                $statusBadge,
                $e($baseUrl . '?edit=' . $slot->id),
                $e($baseUrl . '/' . $slot->id . '/toggle'),
                $e($csrf),
                $e($toggleLabel),
                $e($baseUrl . '/' . $slot->id . '/delete'),
                $e($csrf),
            );
        }

        return '<div class="table-wrap"><table class="table-cards"><thead><tr>'
            . '<th>Slot Adı &amp; Kod Özeti</th><th>Konum</th><th>Cihaz</th><th>Durum</th><th>İşlemler</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }
}
