<?php

declare(strict_types=1);

/**
 * Admin home: what a writer needs first (write, drafts, comments), system details for admins.
 *
 * @var callable(mixed): string $e
 * @var \Core\Admin\AdminView $view
 * @var \Core\Auth\User $user
 * @var list<array{kind: string, count?: int, detail?: string}> $alerts
 * @var string $adminBase
 * @var string $csrf
 * @var array{published: int, drafts: int, pages: int, taxonomies: int, media: int, pending_comments: int} $stats
 * @var list<array{title: string, path: string, edit_url: string, status_label: string, status_class: string, updated_at: string}> $recent
 * @var list<array{title: string, edit_url: string, updated_at: string}> $drafts
 * @var list<array<string, mixed>> $audits
 * @var bool $isAdmin
 * @var bool $canModerate
 * @var bool $totpEnabled
 * @var array{maintenance: bool, php: string, db: string, cache_pages: int, cache_kb: string, last_login: string}|null $system
 */
?>
<?php foreach ($alerts as $alert): ?>
<?php if ($alert['kind'] === 'integrity'): ?>
<div class="alert alert-err" role="alert"><span><strong>Güvenlik uyarısı:</strong> core/ dizininde <?= (int) $alert['count'] ?> beklenmeyen dosya değişikliği var.</span><a href="<?= $e($adminBase) ?>/security" class="btn btn-danger-ghost btn-sm">İncele</a></div>
<?php elseif ($alert['kind'] === 'schema'): ?>
<div class="alert alert-warn" role="status"><span><strong>Veritabanı güncellemesi bekliyor:</strong> <?= (int) $alert['count'] ?> migration uygulanmadı. <a href="<?= $e($adminBase) ?>/database#schema-migrations">Veritabanı sayfasından</a> yedek alıp güncelleyin.</span></div>
<?php elseif ($alert['kind'] === 'mail'): ?>
<div class="alert alert-warn" role="status"><span><strong>E-posta gönderilmiyor:</strong> <?= $e($alert['detail'] ?? '') ?></span></div>
<?php elseif ($alert['kind'] === 'decay'): ?>
<div class="alert alert-warn" role="status"><span><strong>İçerik tazeliği:</strong> <?= (int) $alert['count'] ?> yazı güncellenmeyi bekliyor.</span><a href="<?= $e($adminBase) ?>/content-decay" class="btn btn-ghost btn-sm">Aç</a></div>
<?php endif ?>
<?php endforeach ?>

<section class="quick-actions" aria-label="Hızlı işlemler">
<a href="<?= $e($adminBase . '/posts/create') ?>" class="btn btn-primary">+ Yeni yazı</a>
<?php if ($canModerate && $stats['pending_comments'] > 0): ?>
<a href="<?= $e($adminBase . '/comments?status=pending') ?>" class="btn btn-ghost"><?= $stats['pending_comments'] ?> yorum onay bekliyor</a>
<?php endif; ?>
<a href="/" target="_blank" rel="noopener" class="btn btn-ghost">Siteyi gör</a>
</section>

<section class="stats-grid" aria-label="Özet">
<a class="stat-card" href="<?= $e($adminBase . '/posts?status=published') ?>">
<span class="stat-label">Yayında</span>
<span class="stat-value"><?= $stats['published'] ?></span>
<span class="stat-sub">yazı</span>
</a>
<a class="stat-card" href="<?= $e($adminBase . '/posts?status=draft') ?>">
<span class="stat-label">Taslak</span>
<span class="stat-value"><?= $stats['drafts'] ?></span>
<span class="stat-sub">yazı</span>
</a>
<a class="stat-card" href="<?= $e($adminBase . '/comments?status=pending') ?>">
<span class="stat-label">Bekleyen yorum</span>
<span class="stat-value"><?= $stats['pending_comments'] ?></span>
<span class="stat-sub">onay bekliyor</span>
</a>
<a class="stat-card" href="<?= $e($adminBase . '/media') ?>">
<span class="stat-label">Medya</span>
<span class="stat-value"><?= $stats['media'] ?></span>
<span class="stat-sub"><?= $stats['pages'] ?> sayfa · <?= $stats['taxonomies'] ?> kategori/etiket</span>
</a>
</section>

<section class="grid-2">
<article class="card">
<div class="card-header">
<h2 class="card-title">Taslaklarım</h2>
</div>
<?php if ($drafts === []): ?>
<div class="empty-state">Taslağın yok. <a href="<?= $e($adminBase . '/posts/create') ?>">Yeni bir yazıya başla.</a></div>
<?php else: ?>
<ul class="plain-list">
<?php foreach ($drafts as $d): ?>
<li><a href="<?= $e($d['edit_url']) ?>" class="row-title"><?= $e($d['title']) ?></a><span class="sub-path"><?= $view->template('partials/date', ['value' => $d['updated_at']]) ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</article>

<article class="card">
<div class="card-header">
<h2 class="card-title">Son güncellenenler</h2>
<a href="<?= $e($adminBase . '/posts') ?>" class="btn btn-ghost btn-sm">Tümü</a>
</div>
<?php if ($recent === []): ?>
<div class="empty-state">Henüz içerik yok.</div>
<?php else: ?>
<ul class="plain-list">
<?php foreach ($recent as $p): ?>
<li>
<a href="<?= $e($p['edit_url']) ?>" class="row-title"><?= $e($p['title']) ?></a>
<span class="sub-path"><span class="badge <?= $e($p['status_class']) ?>"><?= $e($p['status_label']) ?></span> <?= $view->template('partials/date', ['value' => $p['updated_at']]) ?></span>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</article>
</section>

<?php if ($isAdmin && $system !== null): ?>
<section class="grid-2">
<article class="card">
<div class="card-header">
<h2 class="card-title">Güvenlik</h2>
<div class="row-actions">
<?php if ($totpEnabled): ?>
<span class="badge badge-ok">2FA açık</span>
<?php else: ?>
<a href="<?= $e($adminBase . '/security') ?>" class="badge badge-warn">2FA'yı aç</a>
<?php endif; ?>
<a href="<?= $e($adminBase . '/audit-logs') ?>" class="btn btn-ghost btn-sm">Denetim günlüğü</a>
</div>
</div>
<?php if ($audits === []): ?>
<div class="empty-state">Kayıt yok.</div>
<?php else: ?>
<ul class="plain-list">
<?php foreach ($audits as $log): ?>
<li><code><?= $e((string) ($log['action'] ?? '')) ?></code><span class="sub-path"><?= $e((string) ($log['ip_address'] ?? '')) ?> · <?= $view->template('partials/date', ['value' => (string) ($log['created_at'] ?? '')]) ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</article>

<article class="card">
<div class="card-header">
<h2 class="card-title">Sistem</h2>
<?php if ($system['maintenance']): ?>
<a href="<?= $e($adminBase . '/maintenance') ?>" class="badge badge-warn">Bakım modunda</a>
<?php else: ?>
<span class="badge badge-ok">Site yayında</span>
<?php endif; ?>
</div>
<dl class="kv-list">
<div><dt>PHP</dt><dd><?= $e($system['php']) ?></dd></div>
<div><dt>Veritabanı</dt><dd><a href="<?= $e($adminBase . '/database') ?>"><?= $e($system['db']) ?></a></dd></div>
<div><dt>Önbellek</dt><dd><?= $system['cache_pages'] ?> sayfa · <?= $e($system['cache_kb']) ?> KB</dd></div>
<div><dt>Son giriş</dt><dd><?= $system['last_login'] !== '' ? $view->template('partials/date', ['value' => $system['last_login']]) : 'İlk oturum' ?></dd></div>
</dl>
<form method="post" action="<?= $e($adminBase . '/cache/purge') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Önbelleği temizle</button>
</form>
</article>
</section>
<?php endif; ?>

<?php if (!empty($widgets) && is_array($widgets)): ?>
<section class="grid-2">
<?php foreach ($widgets as $widget): ?>
<article class="card stack-sm">
<div class="card-header"><h2 class="card-title"><?= $e((string) ($widget['title'] ?? 'Eklenti')) ?></h2></div>
<div><?= (string) ($widget['html'] ?? '') ?></div>
</article>
<?php endforeach; ?>
</section>
<?php endif; ?>
