<?php

declare(strict_types=1);

/**
 * Admin view (WebhookAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $__x0
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $endpoints
 * @var mixed $epRows
 * @var mixed $logRows
 * @var mixed $logs
 */
?>
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kayıtlı Webhook &amp; Sosyal Medya Otopilotları (<?= $e((string) count($endpoints)) ?>)</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Yazı yayınlandığında (anında veya zamanlanmış cron ile), güncellendiğinde ya da silindiğinde yanıt gönderildikten sonra (<code>onTerminate</code>) asenkron JSON bildirimi fırlatılır.</p>
<?= $epRows ?>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni Otopilot Uç Noktası Ekle</h2>
</div>
<form method="post" action="<?= $e($baseUrl) ?>" class="stack-md" id="webhook-create-form">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="wh-name">Bağlantı Adı</label>
<input id="wh-name" name="name" type="text" maxlength="100" placeholder="Örn: Discord Duyuru Kanalı" required>
</div>
<div class="field">
<label for="wh-provider">Sağlayıcı</label>
<select id="wh-provider" name="provider">
<option value="discord">Discord Webhook</option>
<option value="slack">Slack Incoming Webhook</option>
<option value="telegram">Telegram Bot API</option>
<option value="custom">Özel JSON Webhook (n8n / Make / Zapier)</option>
</select>
</div>
<div class="field" id="wh-url-field">
<label for="wh-url">Webhook URL</label>
<input id="wh-url" name="url" type="url" placeholder="https://discord.com/api/webhooks/...">
</div>
<div class="grid-2" id="wh-tg-fields" style="display:none">
<div class="field">
<label for="wh-tg-token">Telegram Bot Token (AES-256-GCM)</label>
<input id="wh-tg-token" name="bot_token" type="password" autocomplete="new-password" placeholder="123456:ABC...">
</div>
<div class="field">
<label for="wh-tg-chat">Chat ID / Kanal</label>
<input id="wh-tg-chat" name="chat_id" type="text" placeholder="@kanaladi veya -100123456">
</div>
</div>
<div class="field" id="wh-secret-field">
<label for="wh-secret">HMAC İmza Anahtarı (İsteğe bağlı — <code>X-HiderBlog-Signature</code>)</label>
<input id="wh-secret" name="secret" type="password" autocomplete="new-password" placeholder="Özel webhook doğrulaması için...">
</div>
<div class="field">
<label>Tetiklenecek Olaylar</label>
<div class="row-actions" style="gap:1rem">
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.published" checked><span>Yazı Yayınlandı</span></label>
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.updated"><span>Yazı Güncellendi</span></label>
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.deleted"><span>Yazı Silindi</span></label>
</div>
</div>
<button type="submit" class="btn btn-primary">Otopilot Uç Noktası Ekle</button>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Son Teslimat Günlüğü (<?= $e((string) count($logs)) ?>)</h2>
<form method="post" action="<?= $e($baseUrl . '/logs/clear') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Günlüğü Temizle</button>
</form>
</div>
<?= $logRows ?>
</section>

<script<?= $__x0 ?>>
(() => {
  const providerEl = document.getElementById('wh-provider');
  const urlField = document.getElementById('wh-url-field');
  const tgFields = document.getElementById('wh-tg-fields');
  const secretField = document.getElementById('wh-secret-field');
  if (!providerEl) return;
  const sync = () => {
    const val = providerEl.value;
    const isTg = val === 'telegram';
    urlField.style.display = isTg ? 'none' : '';
    tgFields.style.display = isTg ? '' : 'none';
    secretField.style.display = val === 'custom' ? '' : 'none';
  };
  providerEl.addEventListener('change', sync);
  sync();
})();
</script>
