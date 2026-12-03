<?php

declare(strict_types=1);

/**
 * Admin view: Kişisel profil, şifre değişikliği, 2FA ve oturum yönetimi.
 *
 * @var string $adminBase
 * @var string $csrf
 * @var \Core\Auth\User $user
 * @var array<string, mixed> $record
 * @var string $socialText
 * @var array{secret: string, qr_svg: string}|null $totpSetup
 * @var int $recoveryCount
 * @var list<string> $newRecoveryCodes
 */

$e = static fn(string $v): string => \Core\Response::escape($v);
$locale = ($defaultLocale ?? 'tr') !== '' ? (string) ($defaultLocale ?? 'tr') : 'tr';
$authorSlug = trim((string) ($record['author_slug'] ?? ''));
?>
<div class="grid-2 align-start">
<section class="card stack">
<div class="card-header">
<h2 class="card-title">Yazar Profili & İletişim</h2>
<?php if ($authorSlug !== ''): ?>
<a href="/<?= $e($locale) ?>/author/<?= $e($authorSlug) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Profilimi Gör</a>
<?php endif; ?>
</div>

<form method="post" action="<?= $e($adminBase . '/profile') ?>" class="stack">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<div class="field">
<label for="p-display">Görünen Ad</label>
<input id="p-display" name="display_name" type="text" value="<?= $e((string) ($record['display_name'] ?? $user->displayName)) ?>" required>
</div>

<div class="field">
<label for="p-email">E-posta</label>
<input id="p-email" name="email" type="email" value="<?= $e((string) ($record['email'] ?? $user->email)) ?>" required>
</div>

<div class="field">
<label for="p-email-confirm">Mevcut şifre <span class="text-muted">(yalnızca e-posta değişiyorsa)</span></label>
<input id="p-email-confirm" name="confirm_password" type="password" autocomplete="current-password">
<p class="hint-sm">E-posta adresi şifre sıfırlama bağlantılarını aldığı için değiştirirken şifrenizi ya da 2FA kodunuzu sorarız.</p>
</div>

<div class="field">
<label for="p-slug">Yazar URL Kısa Adı</label>
<input id="p-slug" name="author_slug" type="text" value="<?= $e($authorSlug) ?>">
</div>

<div class="field">
<label for="p-avatar">Avatar URL</label>
<input id="p-avatar" name="avatar_url" type="text" value="<?= $e((string) ($record['avatar_url'] ?? '')) ?>" placeholder="https://... veya /uploads/...">
</div>

<div class="field">
<label for="p-bio">Biyografi</label>
<textarea id="p-bio" name="bio" rows="4"><?= $e((string) ($record['bio'] ?? '')) ?></textarea>
</div>

<div class="field">
<label for="p-social">Sosyal Bağlantılar</label>
<textarea id="p-social" name="social_links" rows="3" placeholder="GitHub | https://github.com/kullanici"><?= $e($socialText) ?></textarea>
</div>

<button type="submit" class="btn btn-primary">Profili Kaydet</button>
</form>
</section>

<div class="stack">
<section class="card stack">
<h2 class="card-title">Şifre Değiştir</h2>
<form method="post" action="<?= $e($adminBase . '/profile/password') ?>" class="stack">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<div class="field">
<label for="p-cur-pw">Mevcut Şifre</label>
<input id="p-cur-pw" name="current_password" type="password" autocomplete="current-password" required>
</div>

<div class="field">
<label for="p-new-pw">Yeni Şifre (Min. 12 Karakter)</label>
<input id="p-new-pw" name="new_password" type="password" minlength="12" autocomplete="new-password" required>
</div>

<div class="field">
<label for="p-new-pw2">Yeni Şifre Tekrar</label>
<input id="p-new-pw2" name="new_password_confirm" type="password" minlength="12" autocomplete="new-password" required>
</div>

<button type="submit" class="btn btn-primary">Şifreyi Güncelle</button>
</form>
</section>

<section class="card stack">
<div class="card-header">
<h2 class="card-title">İki Adımlı Doğrulama (2FA)</h2>
<span class="badge <?= $user->totpEnabled ? 'badge-ok' : 'badge-warn' ?>"><?= $user->totpEnabled ? 'Etkin' : 'Devre Dışı' ?></span>
</div>

<?php if ($newRecoveryCodes !== []): ?>
<div class="alert alert-ok alert-stack">
<strong>Tek Kullanımlık Kurtarma Kodlarınız (Güvenle Saklayın):</strong>
<div style="display:flex;flex-wrap:wrap;gap:.45rem">
<?php foreach ($newRecoveryCodes as $code): ?><code><?= $e((string) $code) ?></code><?php endforeach; ?>
</div>
</div>
<?php endif; ?>

<?php if ($user->totpEnabled): ?>
<p class="help">Kalan tek kullanımlık kurtarma kodu sayısı: <strong><?= (int) $recoveryCount ?></strong></p>

<form method="post" action="<?= $e($adminBase . '/profile/2fa/recovery-codes') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="p-regen-pw">Kurtarma Kodlarını Yenilemek İçin Mevcut Şifre</label>
<input id="p-regen-pw" name="confirm_password" type="password" required>
</div>
<button type="submit" class="btn btn-ghost btn-sm">Yeni Kurtarma Kodları Oluştur</button>
</form>

<form method="post" action="<?= $e($adminBase . '/profile/2fa/disable') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="p-dis-pw">2FA Kapatmak İçin Mevcut Şifre veya TOTP Kodu</label>
<input id="p-dis-pw" name="confirm_password" type="password" required>
</div>
<button type="submit" class="btn btn-danger-ghost btn-sm">2FA Korumasını Kapat</button>
</form>
<?php elseif ($totpSetup !== null): ?>
<div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:center">
<div><?= $totpSetup['qr_svg'] ?></div>
<div class="stack-sm" style="flex:1;min-width:200px">
<p class="help">Google Authenticator / Authy ile QR kodu okutun veya gizli anahtarı manuel ekleyin:</p>
<code><?= $e($totpSetup['secret']) ?></code>
</div>
</div>

<form method="post" action="<?= $e($adminBase . '/profile/2fa/enable') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="p-totp-code">6 Haneli Doğrulama Kodu</label>
<input id="p-totp-code" name="code" type="text" maxlength="10" placeholder="000000" required>
</div>
<button type="submit" class="btn btn-primary btn-sm">2FA'yı Etkinleştir</button>
</form>
<?php endif; ?>
</section>

<section class="card stack-sm">
<h2 class="card-title">Oturumlar</h2>
<p class="help">Diğer tarayıcılar veya cihazlar dahil tüm aktif oturumlarınızı anında sonlandırabilirsiniz.</p>
<form method="post" action="<?= $e($adminBase . '/security/sessions/revoke') ?>" data-confirm="Tüm cihazlardaki aktif oturumlar kapatılacak ve yeniden giriş yapmanız gerekecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost btn-sm">Tüm Cihazlarda Oturumu Kapat</button>
</form>
</section>
</div>
</div>
