<?php

declare(strict_types=1);

/**
 * Admin view: Kullanıcılar & Roller listesi.
 *
 * @var string $adminBase
 * @var string $csrf
 * @var \Core\Auth\User $currentUser
 * @var string $defaultLocale
 * @var list<array<string, mixed>> $items
 * @var list<\Core\Enums\UserRole> $roles
 */

$e = static fn(string $v): string => \Core\Response::escape($v);
$locale = $defaultLocale !== '' ? $defaultLocale : 'tr';
$dateTemplate = static fn(string $raw): string => $raw === ''
    ? '—'
    : $view->template('partials/date', ['value' => $raw]);
?>
<div class="card">
<div class="card-header" style="margin-bottom:.75rem">
<h2 class="card-title">Kayıtlı Kullanıcılar</h2>
<a href="<?= $e($adminBase . '/users/create') ?>" class="btn btn-primary btn-sm">+ Yeni Kullanıcı</a>
</div>
<table class="table-cards">
<thead>
<tr>
<th>Kullanıcı</th>
<th>E-posta</th>
<th>Rol</th>
<th>2FA</th>
<th>Son Giriş</th>
<th style="text-align:right">İşlemler</th>
</tr>
</thead>
<tbody>
<?php if ($items === []): ?>
<tr><td colspan="6"><div class="empty-state"><p>Kayıtlı kullanıcı bulunamadı.</p></div></td></tr>
<?php else: ?>
<?php foreach ($items as $u):
    $uid = (int) ($u['id'] ?? 0);
    $roleEnum = \Core\Enums\UserRole::tryFrom((string) ($u['role'] ?? 'author')) ?? \Core\Enums\UserRole::AUTHOR;
    $totpOn = ((int) ($u['totp_enabled'] ?? 0)) === 1;
    $authorSlug = trim((string) ($u['author_slug'] ?? ''));
    $badgeClass = match ($roleEnum) {
        \Core\Enums\UserRole::ADMIN => 'badge-accent',
        \Core\Enums\UserRole::EDITOR => 'badge-ok',
        \Core\Enums\UserRole::AUTHOR => 'badge-neutral',
    };
?>
<tr>
<td data-label="Kullanıcı">
<strong><?= $e((string) ($u['display_name'] ?? '')) ?></strong>
<div class="sub-path">@<?= $e((string) ($u['username'] ?? '')) ?><?php if ($authorSlug !== ''): ?> &bull; <a href="/<?= $e($locale) ?>/author/<?= $e($authorSlug) ?>" target="_blank" rel="noopener">/<?= $e($locale) ?>/author/<?= $e($authorSlug) ?></a><?php endif; ?></div>
</td>
<td data-label="E-posta"><code><?= $e((string) ($u['email'] ?? '')) ?></code></td>
<td data-label="Rol"><span class="badge <?= $badgeClass ?>"><?= $e($roleEnum->label()) ?></span></td>
<td data-label="2FA">
<?php if ($totpOn): ?>
<span class="badge badge-ok">Açık</span>
<?php else: ?>
<span class="badge badge-warn">Kapalı</span>
<?php endif; ?>
</td>
<td data-label="Son Giriş"><?= $dateTemplate((string) ($u['last_login_at'] ?? '')) ?></td>
<td data-label="İşlemler" style="text-align:right;white-space:nowrap">
<a href="<?= $e($adminBase . '/users/' . $uid . '/edit') ?>" class="btn btn-ghost btn-sm">Düzenle</a>
<?php if ($uid !== $currentUser->id): ?>
<form method="post" action="<?= $e($adminBase . '/users/' . $uid . '/delete') ?>" style="display:inline" data-confirm="Bu kullanıcıyı silmek ve yazılarını hesabınıza aktarmak istediğinize emin misiniz?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button>
</form>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
</div>
