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

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Reklam Slotu</span>
<span class="stat-value">{$stats['total']}</span>
<span class="stat-sub">{$stats['active']} aktif &bull; {$stats['inactive']} pasif</span>
</div>
<div class="stat-card">
<span class="stat-label">Paragraf İçi Slotlar</span>
<span class="stat-value">{$stats['after_paragraph']}</span>
<span class="stat-sub">DOM/HTML5 güvenli enjeksiyon</span>
</div>
<div class="stat-card">
<span class="stat-label">Cihaz Bazlı Slotlar</span>
<span class="stat-value">{$stats['desktop_only']} / {$stats['mobile_only']}</span>
<span class="stat-sub">Masaüstü / Mobil özel kod</span>
</div>
<div class="stat-card">
<span class="stat-label">Teslimat Modu</span>
<span class="stat-value">{$e($modeLabel)}</span>
<span class="stat-sub">{$stats['sidebar']} sidebar slotu</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">{$e($formHeading)}</h2>
{$cancelEditLink}
</div>
<form method="post" action="{$e($formAction)}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="ad-name">Slot Adı</label>
<input id="ad-name" name="name" type="text" maxlength="100" value="{$e($slotName)}" placeholder="Örn: Yazı İçi 2. Paragraf Banner" required>
</div>
<div class="grid-2">
<div class="field">
<label for="ad-position">Konum</label>
<select id="ad-position" name="position">{$positionOptions}</select>
</div>
<div class="field">
<label for="ad-device">Hedef Cihaz</label>
<select id="ad-device" name="device">{$deviceOptions}</select>
</div>
</div>
<div class="field" id="ad-paragraph-wrap"{$paraHiddenStyle}>
<label for="ad-paragraph-index">Kaçıncı Paragraftan Sonra? (1–255)</label>
<input id="ad-paragraph-index" name="paragraph_index" type="number" min="1" max="255" value="{$slotParaIdx}">
</div>
<div class="field">
<label for="ad-html">Reklam HTML / AdSense / Banner Kodu</label>
<textarea id="ad-html" name="html_code" rows="6" style="font-family:var(--font-mono);font-size:.85rem" placeholder="&lt;div class=&quot;banner&quot;&gt;...&lt;/div&gt;" required>{$e($slotHtml)}</textarea>
</div>
<label class="checkbox-item">
<input type="checkbox" name="is_active" value="1"{$slotActiveChecked}>
<span>Bu reklam slotunu aktif olarak yayınla</span>
</label>
<button type="submit" class="btn btn-primary">{$e($submitLabel)}</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Genel Reklam &amp; Cihaz Teslimat Ayarları</h2>
<span class="badge {$e($settings['ads_enabled'] ? 'badge-ok' : 'badge-warn')}">{$e($settings['ads_enabled'] ? 'Aktif' : 'Duraklatıldı')}</span>
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item">
<input type="checkbox" name="ads_enabled" value="1"{$enabledChecked}>
<span>Site genelinde akıllı reklam enjeksiyonunu etkinleştir</span>
</label>
<div class="field">
<label for="ads-delivery-mode">Cihaz Ayrımı Modu</label>
<select id="ads-delivery-mode" name="ads_delivery_mode">
<option value="responsive"{$responsiveSelected}>CSS Medya Sorgusu — önerilen; sayfalar önbellekte kalır</option>
<option value="server"{$serverSelected}>Sunucu Tarafı (cihaz algılama) — cihaza özel alan varsa sayfalar önbelleğe alınmaz</option>
</select>
</div>
<div class="grid-2">
<div class="field">
<label for="ads-label">Reklam Etiketi (Boş = Gizli)</label>
<input id="ads-label" name="ads_label" type="text" maxlength="40" value="{$e($settings['ads_label'])}" placeholder="Reklam">
</div>
<div class="field">
<label for="ads-min-p">Min. Paragraf Sayısı</label>
<input id="ads-min-p" name="ads_min_paragraphs" type="number" min="1" max="50" value="{$settings['ads_min_paragraphs']}">
</div>
</div>
<label class="checkbox-item">
<input type="checkbox" name="ads_on_pages" value="1"{$onPagesChecked}>
<span>Statik sayfalarda (<code>page</code>) da içerik içi reklam göster</span>
</label>
<button type="submit" class="btn btn-primary">Reklam Ayarlarını Kaydet</button>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Tanımlı Reklam Slotları ({$e((string) count($slots))})</h2>
<div class="chip-row">
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">Tümü</a>
<a href="{$e($baseUrl . '?position=after_paragraph')}" class="btn btn-ghost btn-sm">Paragraf İçi</a>
<a href="{$e($baseUrl . '?position=before_content')}" class="btn btn-ghost btn-sm">İçerik Öncesi</a>
<a href="{$e($baseUrl . '?position=after_content')}" class="btn btn-ghost btn-sm">İçerik Sonrası</a>
<a href="{$e($baseUrl . '?position=sidebar')}" class="btn btn-ghost btn-sm">Sidebar</a>
<a href="{$e($baseUrl . '?device=desktop')}" class="btn btn-ghost btn-sm">Masaüstü</a>
<a href="{$e($baseUrl . '?device=mobile')}" class="btn btn-ghost btn-sm">Mobil</a>
</div>
</div>
{$tableHtml}
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Canlı Paragraf &amp; Cihaz Enjeksiyon Testi</h2>
<div class="row-actions">
<select id="ad-preview-device" aria-label="Test cihazı" style="padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<option value="desktop">Masaüstü Ziyaretçi</option>
<option value="mobile">Mobil Ziyaretçi</option>
</select>
<button type="button" id="ad-preview-btn" class="btn btn-primary btn-sm" data-preview-url="{$e($baseUrl . '/preview')}">Enjeksiyonu Test Et</button>
</div>
</div>
<pre id="ad-preview-output" style="margin:0;padding:1rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-family:var(--font-mono);font-size:.82rem;white-space:pre-wrap;overflow-x:auto">Aktif slotlarınızın 4 paragraflı + alıntılı örnek bir yazıya nasıl enjekte edildiğini görmek için "Enjeksiyonu Test Et" butonuna tıklayın.</pre>
</section>
{$inlineScript}
HTML;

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
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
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

        return '<div class="table-wrap"><table><thead><tr>'
            . '<th>Slot Adı &amp; Kod Özeti</th><th>Konum</th><th>Cihaz</th><th>Durum</th><th>İşlemler</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }
}
