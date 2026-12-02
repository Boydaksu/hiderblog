<?php

declare(strict_types=1);

/**
 * Admin view (MediaController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $deleteLocalChecked
 * @var mixed $drvLocalSel
 * @var mixed $drvR2Sel
 * @var mixed $drvS3Sel
 * @var mixed $offloadDisabled
 * @var mixed $pathStyleChecked
 * @var mixed $pendingLocal
 * @var mixed $secretPlaceholder
 * @var string $driverLabel
 * @var bool $remoteActive
 * @var mixed $storageSummary
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Bulut Medya Aktarımı (Cloudflare R2 / Amazon S3)</h2>
<div class="chip-row"><span class="badge <?= $remoteActive ? 'badge-ok' : 'badge-neutral' ?>"><?= $e($driverLabel) ?></span><span class="badge badge-neutral"><?= $pendingLocal ?> yerel dosya bekliyor</span></div>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Sıfır SDK (saf PHP AWS Signature V4) ile yüklenen WebP/AVIF ve responsive <code>srcset</code> dosyalarını doğrudan Cloudflare R2 veya S3 bucket'ınıza aktarır. Secret Key <code>security.app_key</code> ile AES-256-GCM şifreli saklanır.</p>

<form method="post" action="<?= $e($baseUrl . '/storage/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="grid-2">
<div class="field">
<label for="s3-driver">Depolama Sürücüsü</label>
<select id="s3-driver" name="media_storage_driver">
<option value="local"<?= $drvLocalSel ?>>Yerel Disk (public/uploads)</option>
<option value="r2"<?= $drvR2Sel ?>>Cloudflare R2 (Sıfır Egress Ücreti)</option>
<option value="s3"<?= $drvS3Sel ?>>Amazon S3 / S3-Uyumlu (MinIO, Spaces)</option>
</select>
</div>
<div class="field">
<label for="s3-public-url">Public CDN / R2.dev URL</label>
<input id="s3-public-url" name="media_s3_public_url" type="url" value="<?= $e((string) $storageSummary['public_url']) ?>" placeholder="https://cdn.alanadiniz.com">
</div>
<div class="field">
<label for="s3-endpoint">S3 / R2 Endpoint URL</label>
<input id="s3-endpoint" name="media_s3_endpoint" type="url" value="<?= $e((string) $storageSummary['endpoint']) ?>" placeholder="https://<account_id>.r2.cloudflarestorage.com">
</div>
<div class="field">
<label for="s3-region">Bölge (Region — R2 için <code>auto</code>)</label>
<input id="s3-region" name="media_s3_region" type="text" value="<?= $e((string) $storageSummary['region']) ?>" placeholder="auto">
</div>
<div class="field">
<label for="s3-bucket">Bucket Adı</label>
<input id="s3-bucket" name="media_s3_bucket" type="text" value="<?= $e((string) $storageSummary['bucket']) ?>" placeholder="hiderblog-media">
</div>
<div class="field">
<label for="s3-prefix">Nesne Ön Eki (Prefix)</label>
<input id="s3-prefix" name="media_s3_path_prefix" type="text" value="<?= $e((string) $storageSummary['path_prefix']) ?>" placeholder="uploads">
</div>
<div class="field">
<label for="s3-access">Access Key ID</label>
<input id="s3-access" name="media_s3_access_key" type="text" value="<?= $e((string) $storageSummary['access_key']) ?>" autocomplete="off">
</div>
<div class="field">
<label for="s3-secret">Secret Access Key (AES-256-GCM)</label>
<input id="s3-secret" name="media_s3_secret_key" type="password" value="" placeholder="<?= $e($secretPlaceholder) ?>" autocomplete="new-password">
</div>
</div>
<div class="row-actions" style="flex-wrap:wrap;gap:1rem">
<label class="checkbox-item"><input type="checkbox" name="media_s3_use_path_style" value="1"<?= $pathStyleChecked ?>><span>Path-Style Endpoint kullan (R2 / MinIO için önerilen)</span></label>
<label class="checkbox-item"><input type="checkbox" name="media_s3_delete_local" value="1"<?= $deleteLocalChecked ?>><span>Başarılı aktarım sonrası yerel kopyayı diskten sil</span></label>
</div>
<div class="row-actions">
<button type="submit" class="btn btn-primary">Depolama Ayarlarını Kaydet</button>
</div>
</form>

<div class="row-actions" style="padding-top:.5rem;border-top:1px solid var(--border);flex-wrap:wrap">
<form method="post" action="<?= $e($baseUrl . '/storage/test') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Bucket Bağlantısını Test Et</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/storage/offload') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm"<?= $offloadDisabled ?>>Mevcut Yerel Medyayı R2/S3'e Aktar (<?= $pendingLocal ?>)</button>
</form>
</div>
</section>
