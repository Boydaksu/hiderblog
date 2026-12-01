<?php

declare(strict_types=1);

/**
 * Admin view (AiAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $clearCheckbox
 * @var mixed $info
 * @var mixed $keyBadge
 * @var mixed $pKey
 * @var mixed $provider
 * @var mixed $suggestions
 */
?>
<div class="card stack-sm" style="background:var(--bg)">
<div class="card-header">
<strong><?= $e($provider->label()) ?></strong>
<?= $keyBadge ?>
</div>
<div class="field">
<label for="model-<?= $e($pKey) ?>">Model Adı (Önerilen: <code><?= $e($suggestions) ?></code>)</label>
<input id="model-<?= $e($pKey) ?>" name="<?= $e($provider->modelSettingKey()) ?>" type="text" value="<?= $e($info['model']) ?>" maxlength="100">
</div>
<div class="field">
<label for="key-<?= $e($pKey) ?>">API Anahtarı (AES-256-GCM şifreli saklanır)</label>
<input id="key-<?= $e($pKey) ?>" name="<?= $e($provider->apiKeySettingKey()) ?>" type="password" value="" placeholder="<?= $e($info['has_key'] ? 'Değiştirmek için yeni anahtar girin' : 'API anahtarınızı yapıştırın') ?>" autocomplete="new-password">
</div>
<?= $clearCheckbox ?>
</div>
