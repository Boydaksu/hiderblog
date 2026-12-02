<?php

declare(strict_types=1);

/**
 * Admin view: Genel Ayarlar & Modül Yöneticisi.
 *
 * @var string $adminBase
 * @var string $csrf
 * @var array<string, mixed> $settings
 * @var array<string, array{label: string, tier: string, enabled: bool, release_excluded: bool, available: bool, config_locked: bool}> $modules
 */

$e = static fn(string $v): string => \Core\Response::escape($v);
?>
<div class="grid-2" style="align-items:start">
<section class="card stack">
<h2 class="card-title">Genel Site Ayarları</h2>
<form method="post" action="<?= $e($adminBase . '/settings/general') ?>" class="stack">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<div class="field">
<label for="s-name">Site Adı</label>
<input id="s-name" name="site_name" type="text" value="<?= $e((string) ($settings['site_name'] ?? '')) ?>" required>
</div>

<div class="field">
<label for="s-desc">Site Açıklaması (Meta Description)</label>
<textarea id="s-desc" name="site_description" rows="2"><?= $e((string) ($settings['site_description'] ?? '')) ?></textarea>
</div>

<div class="field">
<label for="s-url">Site URL (Canonical Taban)</label>
<input id="s-url" name="site_url" type="url" value="<?= $e((string) ($settings['site_url'] ?? '')) ?>" placeholder="https://example.com">
</div>

<div class="field">
<label for="s-ppp">Sayfa Başına Yazı Sayısı (1–50)</label>
<input id="s-ppp" name="posts_per_page" type="number" min="1" max="50" value="<?= (int) ($settings['posts_per_page'] ?? 12) ?>" required>
</div>

<label class="checkbox-item">
<input type="checkbox" name="comments_enabled" value="1"<?= !empty($settings['comments_enabled']) ? ' checked' : '' ?>>
<span>Yeni yazılarda herkese açık yorum formunu etkinleştir</span>
</label>

<div class="field">
<label for="s-og">Varsayılan Sosyal Paylaşım Görseli (OG Image)</label>
<input id="s-og" name="default_og_image" type="text" value="<?= $e((string) ($settings['default_og_image'] ?? '')) ?>" placeholder="/uploads/... veya https://...">
<small class="help">Öne çıkan görseli olmayan sayfa ve arşivlerde yedek olarak kullanılır.</small>
</div>

<div class="field">
<label for="s-robots">Ek <code>robots.txt</code> Kuralları</label>
<textarea id="s-robots" name="robots_txt_extra" rows="3" placeholder="User-agent: GPTBot&#10;Disallow: /ozel-alan/"><?= $e((string) ($settings['robots_txt_extra'] ?? '')) ?></textarea>
</div>

<div class="field">
<label for="s-ads"><code>/ads.txt</code> İçeriği</label>
<textarea id="s-ads" name="ads_txt" rows="3" placeholder="google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0"><?= $e((string) ($settings['ads_txt'] ?? '')) ?></textarea>
</div>

<button type="submit" class="btn btn-primary">Genel Ayarları Kaydet</button>
</form>
</section>

<section class="card stack">
<div class="card-header">
<h2 class="card-title">Modül Yöneticisi</h2>
<span class="badge badge-muted"><?= count($modules) ?> modül</span>
</div>
<p class="sub-path">İsteğe bağlı ve geliştirme modüllerini panelden açıp kapatabilirsiniz. <code>config.php</code> içinde tanımlanan modüller güvenlik amacıyla kilitlenir.</p>

<form method="post" action="<?= $e($adminBase . '/settings/modules') ?>" class="stack">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<div class="stack-sm">
<?php foreach ($modules as $id => $m):
    $disabled = !$m['available'] || $m['config_locked'];
    $tierBadge = $m['tier'] === 'optional'
        ? '<span class="badge badge-ok">Varsayılan Açık</span>'
        : '<span class="badge badge-muted">Dondurulmuş</span>';
?>
<div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.55rem .7rem;border:1px solid var(--border);border-radius:var(--radius)">
<label style="display:flex;align-items:center;gap:.6rem;cursor:<?= $disabled ? 'not-allowed' : 'pointer' ?>;flex:1">
<input type="checkbox" name="modules[<?= $e($id) ?>]" value="1"<?= $m['enabled'] ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>>
<span>
<strong><?= $e($m['label']) ?></strong>
<span class="sub-path"><code><?= $e($id) ?></code><?php if (!$m['available']): ?> &bull; Bu sürümde yüklü değil<?php elseif ($m['config_locked']): ?> &bull; config.php ile kilitli<?php endif; ?></span>
</span>
</label>
<?= $tierBadge ?>
</div>
<?php endforeach; ?>
</div>

<button type="submit" class="btn btn-primary">Modül Durumlarını Kaydet</button>
</form>
</section>
</div>
