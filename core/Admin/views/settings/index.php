<?php

declare(strict_types=1);

/**
 * Admin view: Genel Ayarlar & Modül Yöneticisi.
 *
 * @var string $adminBase
 * @var callable(mixed): string $e
 * @var string $csrf
 * @var array<string, mixed> $settings
 * @var array<string, array{label: string, tier: string, enabled: bool, release_excluded: bool, available: bool, config_locked: bool}> $modules
 */

$e ??= static fn(mixed $v): string => \Core\Response::escape((string) $v);
?>
<div class="grid-2 align-start">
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
<span class="badge badge-neutral"><?= count(array_filter($modules, static fn(array $m): bool => $m['available'])) ?> modül</span>
</div>
<p class="help">Kullanmadığınız modülü kapatın; menüsü, adresleri ve sayfadaki etkisi kalkar, verisi silinmez. <code>config.php</code> içinde ayarlanan modüller buradan değiştirilemez.</p>

<form method="post" action="<?= $e($adminBase . '/settings/modules') ?>" class="stack">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<?php
$moduleRow = static function (string $id, array $m) use ($e): void {
    $disabled = !$m['available'] || $m['config_locked'];
    ?>
<label class="module-row<?= $disabled ? ' is-disabled' : '' ?>">
<input type="checkbox" name="modules[<?= $e($id) ?>]" value="1"<?= $m['enabled'] ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>>
<span class="grow"><strong><?= $e($m['label']) ?></strong> <code><?= $e($id) ?></code><?php if ($m['config_locked']): ?><span class="help">config.php ile kilitli</span><?php endif ?></span>
<?php if ($m['tier'] !== 'optional'): ?><span class="badge badge-neutral">Dondurulmuş</span><?php endif ?>
</label>
<?php
};
$installed = array_filter($modules, static fn(array $m): bool => $m['available']);
$missing = array_diff_key($modules, $installed);
?>
<div class="stack-sm">
<?php foreach ($installed as $id => $m) { $moduleRow($id, $m); } ?>
</div>
<?php if ($missing !== []): ?>
<details class="stack-sm">
<summary class="help">Bu sürümde yüklü olmayan modüller (<?= count($missing) ?>)</summary>
<div class="stack-sm">
<?php foreach ($missing as $id => $m) { $moduleRow($id, $m); } ?>
</div>
</details>
<?php endif ?>

<button type="submit" class="btn btn-primary">Modül Durumlarını Kaydet</button>
</form>
</section>
</div>
