<?php

declare(strict_types=1);

/**
 * Admin view (AiAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $info
 * @var mixed $pKey
 * @var mixed $provider
 * @var mixed $suggestions
 */
?>
<div class="card stack-sm" style="background:var(--bg)">
<div class="card-header">
<strong><?= $e($provider->label()) ?></strong>
<?php if ($info['has_key']): ?><span class="badge badge-ok">Anahtar Kayıtlı (<?= $e($info['masked_key']) ?>)</span><?php else: ?><span class="badge badge-neutral">Anahtar Yok</span><?php endif ?>
</div>
<div class="field">
<label for="model-<?= $e($pKey) ?>">Model Adı (Önerilen: <code><?= $e($suggestions) ?></code>)</label>
<input id="model-<?= $e($pKey) ?>" name="<?= $e($provider->modelSettingKey()) ?>" type="text" value="<?= $e($info['model']) ?>" maxlength="100">
</div>
<div class="field">
<label for="key-<?= $e($pKey) ?>">API Anahtarı (AES-256-GCM şifreli saklanır)</label>
<input id="key-<?= $e($pKey) ?>" name="<?= $e($provider->apiKeySettingKey()) ?>" type="password" value="" placeholder="<?= $e($info['has_key'] ? 'Değiştirmek için yeni anahtar girin' : 'API anahtarınızı yapıştırın') ?>" autocomplete="new-password">
</div>
<?php if ($info['has_key']): ?><label class="checkbox-item"><input type="checkbox" name="clear_<?= $e($provider->apiKeySettingKey()) ?>" value="1"><span>Kayıtlı anahtarı sil</span></label><?php endif ?>
</div>
