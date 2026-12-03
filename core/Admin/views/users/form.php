<?php

declare(strict_types=1);

/**
 * Admin view: Kullanıcı oluştur / düzenle formu.
 *
 * @var string $adminBase
 * @var string $csrf
 * @var \Core\Auth\User $currentUser
 * @var array<string, mixed>|null $item
 * @var bool $isEdit
 * @var list<\Core\Enums\UserRole> $roles
 * @var callable(mixed): string $e
 * @var string $socialText
 * @var string|null $stepupBanner
 */

$e ??= static fn(mixed $v): string => \Core\Response::escape((string) $v);
$uid = (int) ($item['id'] ?? 0);
$action = $isEdit ? ($adminBase . '/users/' . $uid) : ($adminBase . '/users');
$currentRole = (string) ($item['role'] ?? 'author');
$locale = ($defaultLocale ?? 'tr') !== '' ? (string) ($defaultLocale ?? 'tr') : 'tr';
$authorSlug = trim((string) ($item['author_slug'] ?? ''));
?>
<?= $stepupBanner ?? '' ?>
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem;flex-wrap:wrap;gap:.5rem">
<a href="<?= $e($adminBase . '/users') ?>" class="btn btn-ghost btn-sm">&larr; Kullanıcılara Dön</a>
<?php if ($isEdit && $authorSlug !== ''): ?>
<a href="/<?= $e($locale) ?>/author/<?= $e($authorSlug) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Yazar Sayfasını Gör</a>
<?php endif; ?>
</div>
<form method="post" action="<?= $e($action) ?>" class="grid-2 align-start">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

<section class="card stack">
<h2 class="card-title">Hesap & Rol Bilgileri</h2>

<div class="field">
<label for="u-username">Kullanıcı Adı</label>
<input id="u-username" name="username" type="text" value="<?= $e((string) ($item['username'] ?? '')) ?>" maxlength="60" pattern="[a-z0-9][a-z0-9._-]{2,59}" required>
<small class="help">Küçük harf, rakam, nokta, alt çizgi ve tire kullanılabilir (3–60 karakter).</small>
</div>

<div class="field">
<label for="u-email">E-posta Adresi</label>
<input id="u-email" name="email" type="email" value="<?= $e((string) ($item['email'] ?? '')) ?>" maxlength="190" required>
</div>

<div class="field">
<label for="u-display-name">Görünen Ad (Yazar Adı)</label>
<input id="u-display-name" name="display_name" type="text" value="<?= $e((string) ($item['display_name'] ?? '')) ?>" maxlength="120" placeholder="Örn. Ahmet Yılmaz">
</div>

<div class="field">
<label for="u-role">Rol</label>
<select id="u-role" name="role">
<?php foreach ($roles as $r): ?>
<option value="<?= $e($r->value) ?>"<?= $currentRole === $r->value ? ' selected' : '' ?>><?= $e($r->label()) ?></option>
<?php endforeach; ?>
</select>
</div>

<div class="field">
<label for="u-password"><?= $isEdit ? 'Yeni Şifre (Opsiyonel)' : 'Şifre (Min. 12 Karakter)' ?></label>
<input id="u-password" name="password" type="password" minlength="12" autocomplete="new-password"<?= $isEdit ? '' : ' required' ?>>
<?php if ($isEdit): ?>
<small class="help">Şifreyi değiştirmek istemiyorsanız boş bırakın.</small>
<?php endif; ?>
</div>
</section>

<section class="card stack">
<h2 class="card-title">Yazar Profili (/<?= $e($locale) ?>/author/...)</h2>

<div class="field">
<label for="u-slug">Yazar URL Kısa Adı (Slug)</label>
<input id="u-slug" name="author_slug" type="text" value="<?= $e((string) ($item['author_slug'] ?? '')) ?>" placeholder="otomatik-olusturulur">
</div>

<div class="field">
<label for="u-avatar">Avatar URL</label>
<input id="u-avatar" name="avatar_url" type="text" value="<?= $e((string) ($item['avatar_url'] ?? '')) ?>" maxlength="255" placeholder="https://... veya /uploads/...">
</div>

<div class="field">
<label for="u-bio">Kısa Biyografi</label>
<textarea id="u-bio" name="bio" rows="4" placeholder="Yazar kartında ve E-E-A-T şemasında görünecek kısa tanıtım..."><?= $e((string) ($item['bio'] ?? '')) ?></textarea>
</div>

<div class="field">
<label for="u-social">Sosyal Bağlantılar (Her satıra bir tane)</label>
<textarea id="u-social" name="social_links" rows="4" placeholder="GitHub | https://github.com/kullanici&#10;X | https://x.com/kullanici"><?= $e($socialText) ?></textarea>
<small class="help">Biçim: <code>Etiket | https://...</code> veya yalnızca <code>https://...</code></small>
</div>

<div style="display:flex;gap:.6rem;justify-content:flex-end">
<a href="<?= $e($adminBase . '/users') ?>" class="btn btn-ghost">İptal</a>
<button type="submit" class="btn btn-primary"><?= $isEdit ? 'Değişiklikleri Kaydet' : 'Kullanıcı Oluştur' ?></button>
</div>
</section>
</form>
