<?php

declare(strict_types=1);

/**
 * Admin view (AffiliateAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $prefix
 */
?>
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kullanım Kılavuzu</h2>
<span class="badge badge-ok">Otomatik rel="sponsored nofollow"</span>
</div>
<p style="margin:0;color:var(--fg-muted)">Yazı editöründe <code>[Ürünü İncele](/<?= $e($prefix) ?>/urun-adi)</code> şeklinde eklediğiniz tüm bağlantılar ziyaretçi çıktısında otomatik olarak <code>rel="sponsored nofollow noopener"</code> özniteliğini alır.</p>
<p style="margin:0;color:var(--fg-muted)">Yönlendirme yanıtları arama motorlarına <code>X-Robots-Tag: noindex, nofollow</code> ve <code>Cache-Control: no-store</code> başlıklarıyla döner.</p>
</article>
