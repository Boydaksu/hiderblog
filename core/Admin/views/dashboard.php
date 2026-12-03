<?php

declare(strict_types=1);

/**
 * Admin home ("üs"): greeting and one button to write, status lights, today's traffic,
 * what is waiting, then recent work. System details for admins sit in one quiet line at the end.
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
 * @var bool $isAdmin
 * @var bool $canModerate
 * @var bool $totpEnabled
 * @var array{maintenance: bool, php: string, db: string, cache_pages: int, cache_kb: string, last_login: string}|null $system
 * @var string $greeting
 * @var string $firstName
 * @var string $dateLabel
 * @var list<array{label: string, value: string, state: string, href: string, title: string}> $status
 * @var list<array{icon: string, label: string, count: int, href: string, note: string}> $queue
 * @var array{views: int, visitors: int, delta: ?int, week: int, points: string, area: string}|null $today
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

<section class="base-hero">
<div>
<p class="base-date"><?= $e($dateLabel) ?></p>
<h2 class="base-greeting"><?= $e($greeting) ?>, <?= $e($firstName) ?>.</h2>
</div>
<div class="base-actions">
<a href="/" target="_blank" rel="noopener" class="btn btn-ghost">Siteyi gör</a>
<a href="<?= $e($adminBase . '/posts/create') ?>" class="btn btn-primary"><?= $view->template('partials/icon', ['name' => 'pen']) ?>Yeni yazı</a>
</div>
</section>

<section class="status-strip" aria-label="Sistem durumu">
<?php foreach ($status as $light): ?>
<a href="<?= $e($light['href']) ?>" class="status-light" data-state="<?= $e($light['state']) ?>" title="<?= $e($light['title']) ?>">
<span class="status-dot" aria-hidden="true"></span>
<span class="status-label"><?= $e($light['label']) ?></span>
<strong class="status-value"><?= $e($light['value']) ?></strong>
</a>
<?php endforeach ?>
</section>

<section class="base-grid">
<article class="card">
<div class="card-header">
<h2 class="card-title">Bugün</h2>
<?php if ($today !== null): ?><a href="<?= $e($adminBase . '/analytics') ?>" class="btn btn-ghost btn-sm">İstatistikler</a><?php endif ?>
</div>
<?php if ($today === null): ?>
<div class="empty-state">İstatistik modülü kapalı.<?php if ($isAdmin): ?> Açmak için <a href="<?= $e($adminBase . '/settings') ?>">Genel ayarlar</a>.<?php endif ?></div>
<?php else: ?>
<div class="today-figures">
<div>
<span class="today-value"><?= number_format($today['views'], 0, ',', '.') ?></span>
<span class="today-label">görüntülenme<?php if ($today['delta'] !== null): ?> · <span class="<?= $today['delta'] >= 0 ? 'delta-up' : 'delta-down' ?>"><?= $today['delta'] >= 0 ? '+' : '' ?><?= $today['delta'] ?>%</span> düne göre<?php endif ?></span>
</div>
<div>
<span class="today-value today-value-sm"><?= number_format($today['visitors'], 0, ',', '.') ?></span>
<span class="today-label">tekil ziyaretçi</span>
</div>
</div>
<svg class="sparkline" viewBox="0 0 240 56" preserveAspectRatio="none" role="img" aria-label="Son 7 gün: toplam <?= (int) $today['week'] ?> görüntülenme">
<polygon class="sparkline-area" points="<?= $e($today['area']) ?>"/>
<polyline class="sparkline-line" points="<?= $e($today['points']) ?>"/>
</svg>
<p class="hint-sm">Son 7 gün: <?= number_format($today['week'], 0, ',', '.') ?> görüntülenme</p>
<?php endif ?>
</article>

<article class="card">
<div class="card-header">
<h2 class="card-title">Sırada</h2>
</div>
<?php if ($queue === []): ?>
<div class="queue-clear"><?= $view->template('partials/icon', ['name' => 'shield']) ?><span>Bekleyen bir şey yok. Yazmak için iyi bir an.</span></div>
<?php else: ?>
<ul class="queue-list">
<?php foreach ($queue as $row): ?>
<li><a href="<?= $e($row['href']) ?>">
<span class="queue-icon"><?= $view->template('partials/icon', ['name' => $row['icon']]) ?></span>
<span class="queue-text"><strong><?= $e($row['label']) ?></strong><?php if ($row['note'] !== ''): ?><span class="sub-path"><?= $e($row['note']) ?></span><?php endif ?></span>
<span class="queue-count"><?= (int) $row['count'] ?></span>
</a></li>
<?php endforeach ?>
</ul>
<?php endif ?>
</article>
</section>

<section class="grid-2">
<article class="card">
<div class="card-header">
<h2 class="card-title">Taslaklarım</h2>
<a href="<?= $e($adminBase . '/posts?status=draft') ?>" class="btn btn-ghost btn-sm">Tümü</a>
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

<?php if ($isAdmin && $system !== null): ?>
<footer class="base-foot">
<span>PHP <?= $e($system['php']) ?></span>
<span><a href="<?= $e($adminBase . '/database') ?>"><?= $e($system['db']) ?></a></span>
<span>Önbellek: <?= $system['cache_pages'] ?> sayfa · <?= $e($system['cache_kb']) ?> KB</span>
<span>Son giriş: <?= $system['last_login'] !== '' ? $view->template('partials/date', ['value' => $system['last_login']]) : 'ilk oturum' ?></span>
<form method="post" action="<?= $e($adminBase . '/cache/purge') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Önbelleği temizle</button>
</form>
</footer>
<?php endif; ?>
