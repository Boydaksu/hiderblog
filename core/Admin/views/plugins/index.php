<?php

declare(strict_types=1);

/**
 * Admin view (PluginAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $manifests
 * @var list<array<string, mixed>> $pluginRows
 * @var bool $safeModeActive
 * @var string $baseUrl
 * @var string $csrf
 * @var bool $emergencySafe
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Eklenti Yöneticisi (<?= $e((string) count($manifests)) ?>)</h2>
<div class="chip-row">
<span class="badge badge-ok">Panic Shield Kurtarma Aktif (Güvenilir PHP)</span>
<form method="post" action="<?= $e($baseUrl . '/safe-mode') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="enabled" value="<?= $emergencySafe ? '0' : '1' ?>"><button type="submit" class="btn btn-ghost btn-sm"><?= $emergencySafe ? 'Acil Safe Mode Kilidini Kaldır' : 'Acil Safe Mode Başlat' ?></button></form>
</div>
</div>
<?php if ($safeModeActive): ?><div class="alert alert-warn"><strong>Safe Mode Aktif:</strong> Eklentiler <strong>güvenilir PHP kodu</strong> modelinde aynı süreçte çalışır (OS/PHP sandbox değildir). İmzalı eklenti doğrulaması (R07) ve acil durum kilidi devrede olduğundan yürütme kapalıdır.</div><?php endif ?>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Eklentiler izole bir sandbox değildir ve aynı PHP sürecinde <strong>güvenilir PHP kodu</strong> olarak çalışır (OS/PHP sandbox değildir); açılışta bütünlük özeti (SHA-256), süre bütçesi, aktivasyon rollback ve <code>shutdown</code> hata kurtarması (<code>storage/logs/panic.log</code>) uygulanır.</p>
<?php if ($pluginRows === []): ?>
<div class="empty-state"><code>plugins/</code> dizininde yüklü eklenti bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Eklenti</th><th>Kancalar</th><th>Durum</th><th>İşlem</th></tr></thead><tbody>
<?php foreach ($pluginRows as $pl): $plUrl = $baseUrl . '/' . $pl['slug']; $disabled = $pl['php_ok'] ? '' : ' disabled'; ?>
<tr><td><strong><?= $e($pl['name']) ?></strong> <span class="sub-path">v<?= $e($pl['version']) ?></span><div style="font-size:.82rem;color:var(--fg-muted)"><?= $e($pl['description']) ?></div><div class="sub-path">plugins/<?= $e($pl['slug']) ?> &bull; Min PHP <?= $e($pl['min_php']) ?> &bull; <?= $e($pl['author']) ?></div></td><td><?php if ($pl['hooks'] !== []): ?><?= implode(' ', array_map(static fn(string $h): string => '<code>' . $e($h) . '</code>', $pl['hooks'])) ?><?php else: ?><span class="sub-path">-</span><?php endif ?></td><td><?php if ($pl['quarantined']): ?><span class="badge badge-err">Panic Shield Karantinasında</span><?php elseif ($pl['active']): ?><span class="badge badge-ok">Aktif</span><?php else: ?><span class="badge badge-neutral">Pasif</span><?php endif ?></td><td><?php if ($pl['active']): ?><form method="post" action="<?= $e($plUrl . '/deactivate') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Devre Dışı Bırak</button></form><?php elseif ($pl['quarantined']): ?><div class="chip-row"><form method="post" action="<?= $e($plUrl . '/dismiss-panic') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Karantina Uyarısını Kapat</button></form><form method="post" action="<?= $e($plUrl . '/activate') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-primary btn-sm"<?= $disabled ?>>Yeniden Etkinleştir</button></form></div><?php else: ?><form method="post" action="<?= $e($plUrl . '/activate') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-primary btn-sm"<?= $disabled ?>>Etkinleştir</button></form><?php endif ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
