<?php

declare(strict_types=1);

/**
 * Admin view (PluginAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $manifests
 * @var mixed $rowsHtml
 * @var mixed $safeModeBanner
 * @var mixed $safeModeToggleForm
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Eklenti Yöneticisi (<?= $e((string) count($manifests)) ?>)</h2>
<div class="chip-row">
<span class="badge badge-ok">Panic Shield Kurtarma Aktif (Güvenilir PHP)</span>
<?= $safeModeToggleForm ?>
</div>
</div>
<?= $safeModeBanner ?>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Eklentiler izole bir sandbox değildir ve aynı PHP sürecinde <strong>güvenilir PHP kodu</strong> olarak çalışır (OS/PHP sandbox değildir); açılışta bütünlük özeti (SHA-256), süre bütçesi, aktivasyon rollback ve <code>shutdown</code> hata kurtarması (<code>storage/logs/panic.log</code>) uygulanır.</p>
<?= $rowsHtml ?>
</section>
