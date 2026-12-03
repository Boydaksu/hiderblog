<?php

declare(strict_types=1);

/**
 * Installation wizard (4 steps: server check, database, site, admin account).
 * Rendered by Installer::view(); values are prepared (and escaped where noted) by the Installer.
 *
 * @var mixed $actionUrl
 * @var mixed $canInstall
 * @var mixed $checks
 * @var mixed $checksRows
 * @var mixed $e
 * @var mixed $enSelected
 * @var mixed $envSummaryHtml
 * @var mixed $fieldErr
 * @var mixed $globalErrorHtml
 * @var mixed $initialStep
 * @var mixed $mysqlChecked
 * @var mixed $mysqlDisabledAttr
 * @var mixed $mysqlNote
 * @var mixed $nextDisabledAttr
 * @var mixed $nonceAttr
 * @var mixed $passedCount
 * @var mixed $previewAdminUrl
 * @var mixed $reservedJson
 * @var mixed $safeCsrf
 * @var mixed $setupTokenFieldHtml
 * @var mixed $sqliteChecked
 * @var mixed $sqliteDisabledAttr
 * @var mixed $sqliteNote
 * @var mixed $submitDisabled
 * @var mixed $trSelected
 * @var mixed $tzOptions
 * @var mixed $values
 */
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>HiderBlog &mdash; Kurulum Sihirbazı</title>
<script<?= $nonceAttr ?>>document.documentElement.classList.add('js-wizard');</script>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--subtle:#f1f5f9;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb;--accent-hover:#1d4ed8;--accent-soft:#eff6ff;--ok:#15803d;--ok-bg:#dcfce7;--warn:#a16207;--warn-bg:#fef9c3;--err:#b91c1c;--err-bg:#fee2e2;--input-bg:#ffffff;--shadow:0 12px 32px -16px rgba(15,23,42,.14)}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--subtle:#0f172a;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#3b82f6;--accent-hover:#60a5fa;--accent-soft:rgba(59,130,246,.14);--ok:#4ade80;--ok-bg:#052e16;--warn:#facc15;--warn-bg:#422006;--err:#f87171;--err-bg:#450a0a;--input-bg:#0f172a;--shadow:0 16px 36px -16px rgba(0,0,0,.55)}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;padding:2rem 1rem 3.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.55}
.shell{max-width:46rem;margin:0 auto;display:grid;gap:1.25rem}
header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem}
.brand h1{margin:0;font-size:1.55rem;letter-spacing:-.025em}
.brand p{margin:.2rem 0 0;color:var(--muted);font-size:.9rem}
.stepper{display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem;padding:.55rem;background:var(--card);border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow)}
.step-tab{appearance:none;background:transparent;border:1px solid transparent;border-radius:10px;padding:.55rem .65rem;display:flex;align-items:center;gap:.55rem;text-align:left;color:var(--muted);font:inherit;cursor:pointer;transition:background .15s ease,border-color .15s ease,color .15s ease}
.step-tab:hover:not(:disabled){background:var(--subtle);color:var(--fg)}
.step-tab:disabled{opacity:.55;cursor:not-allowed}
.step-tab.is-active{background:var(--accent-soft);border-color:var(--accent);color:var(--fg)}
.step-tab.is-done{color:var(--fg)}
.step-tab.is-error{border-color:var(--err);color:var(--err)}
.step-dot{flex:0 0 auto;width:1.65rem;height:1.65rem;border-radius:999px;display:grid;place-items:center;font-size:.8rem;font-weight:700;background:var(--subtle);color:var(--muted);border:1px solid var(--border)}
.step-tab.is-active .step-dot{background:var(--accent);border-color:var(--accent);color:#fff}
.step-tab.is-done .step-dot{background:var(--ok);border-color:var(--ok);color:#fff}
.step-tab.is-error .step-dot{background:var(--err);border-color:var(--err);color:#fff}
.step-meta{display:flex;flex-direction:column;min-width:0}
.step-kicker{font-size:.68rem;text-transform:uppercase;letter-spacing:.05em;opacity:.75;line-height:1.1}
.step-label{font-size:.85rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.progress-track{height:4px;border-radius:999px;background:var(--border);overflow:hidden}
.progress-fill{height:100%;width:25%;background:var(--accent);border-radius:999px;transition:width .25s ease}
.card{background:var(--card);border:1px solid var(--border);border-radius:16px;padding:1.65rem;box-shadow:var(--shadow)}
.js-wizard .step-panel{display:none}
.js-wizard .step-panel.is-active{display:block;animation:stepIn .18s ease}
@keyframes stepIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}
@media(prefers-reduced-motion:reduce){.js-wizard .step-panel.is-active{animation:none}.progress-fill{transition:none}}
.step-head{margin-bottom:1.25rem}
.step-head h2{margin:0;font-size:1.25rem;letter-spacing:-.015em}
.step-head p{margin:.3rem 0 0;color:var(--muted);font-size:.9rem}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{padding:.55rem .5rem;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
th{color:var(--muted);font-weight:600;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em}
tr:last-child td{border-bottom:none}
.check-hint{font-size:.78rem;color:var(--muted);margin-top:.2rem}
.badge{display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.76rem;font-weight:600;white-space:nowrap}
.badge-ok{background:var(--ok-bg);color:var(--ok)}
.badge-warn{background:var(--warn-bg);color:var(--warn)}
.badge-fail{background:var(--err-bg);color:var(--err)}
.driver-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:.85rem;margin-bottom:1.15rem}
.driver-card{position:relative;display:flex;align-items:flex-start;gap:.75rem;padding:1rem;border:1.5px solid var(--border);border-radius:12px;background:var(--subtle);cursor:pointer;transition:border-color .15s ease,background .15s ease}
.driver-card:has(input:checked){border-color:var(--accent);background:var(--accent-soft)}
.driver-card:has(input:disabled){opacity:.5;cursor:not-allowed}
.driver-card input{width:auto;margin:.2rem 0 0;accent-color:var(--accent)}
.driver-title{display:block;font-weight:700;font-size:.95rem}
.driver-desc{display:block;font-size:.8rem;color:var(--muted);margin-top:.15rem}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:1rem}
.field{display:flex;flex-direction:column;gap:.35rem}
.field.full{grid-column:1/-1}
.field label{font-size:.86rem;font-weight:600}
.field small{font-size:.78rem;color:var(--muted)}
input,select{width:100%;padding:.62rem .78rem;border:1px solid var(--border);border-radius:9px;background:var(--input-bg);color:var(--fg);font:inherit;font-size:.94rem}
input:focus,select:focus{outline:2px solid var(--accent);outline-offset:1px;border-color:var(--accent)}
input[aria-invalid="true"],select[aria-invalid="true"]{border-color:var(--err)}
.input-row{display:flex;gap:.5rem;align-items:stretch}
.input-row input{flex:1}
.security-box{margin-top:1rem;padding:1rem;border:1px solid var(--border);border-radius:12px;background:var(--subtle)}
.url-preview{display:inline-block;margin-top:.35rem;padding:.2rem .5rem;border-radius:6px;background:var(--card);border:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.8rem;word-break:break-all}
.summary-box{margin-top:1.15rem;padding:1rem 1.1rem;border:1px solid var(--border);border-radius:12px;background:var(--subtle)}
.summary-box h3{margin:0 0 .65rem;font-size:.86rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.summary-list{display:grid;grid-template-columns:auto 1fr;gap:.35rem 1rem;margin:0;font-size:.88rem}
.summary-list dt{color:var(--muted);font-weight:600}
.summary-list dd{margin:0;font-weight:600;word-break:break-all}
.pw-meter{height:5px;border-radius:999px;background:var(--border);overflow:hidden;margin-top:.2rem}
.pw-meter-bar{height:100%;width:0;border-radius:999px;transition:width .2s ease,background .2s ease}
.pw-hint{font-size:.78rem;color:var(--muted);min-height:1.1rem}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:.4rem;padding:.65rem 1.2rem;border:1px solid transparent;border-radius:10px;font:inherit;font-size:.92rem;font-weight:600;cursor:pointer;transition:background .15s ease,border-color .15s ease}
.btn-primary{background:var(--accent);color:#fff}
.btn-primary:hover:not(:disabled){background:var(--accent-hover)}
.btn-secondary{background:transparent;border-color:var(--border);color:var(--fg)}
.btn-secondary:hover:not(:disabled){background:var(--subtle)}
.btn-sm{padding:.48rem .85rem;font-size:.84rem}
.btn:disabled{opacity:.5;cursor:not-allowed}
.alert{padding:.85rem 1rem;border-radius:11px;font-size:.9rem;margin-bottom:1rem}
.alert-danger{background:var(--err-bg);color:var(--err)}
.alert-ok{background:var(--ok-bg);color:var(--ok)}
.field-error{font-size:.8rem;color:var(--err);font-weight:500}
.probe-bar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem;margin-top:1rem;padding:.8rem .95rem;border:1px dashed var(--border);border-radius:11px;background:var(--subtle)}
.db-probe{font-size:.86rem;font-weight:500;flex:1;min-width:12rem}
.step-footer{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem;margin-top:1.5rem;padding-top:1.15rem;border-top:1px solid var(--border)}
.step-footer-note{font-size:.8rem;color:var(--muted)}
.hidden{display:none!important}
@media(max-width:640px){
  .stepper{grid-template-columns:repeat(2,1fr)}
  .card{padding:1.2rem}
}
</style>
</head>
<body>
<main class="shell">
<header>
<div class="brand">
<h1>HiderBlog Kurulum Sihirbazı</h1>
<p>PHP 8.4+ Sıfır Bağımlılıklı Modüler Blog Motoru &mdash; 4 Adımda Hızlı Kurulum</p>
</div>
<span class="badge badge-ok">PHP <?= $e(PHP_VERSION) ?></span>
</header>

<nav class="stepper" aria-label="Kurulum adımları" id="wizard-stepper">
<button type="button" class="step-tab is-active" data-step-target="1" aria-current="step">
<span class="step-dot">1</span>
<span class="step-meta"><span class="step-kicker">Adım 1</span><span class="step-label">Sunucu</span></span>
</button>
<button type="button" class="step-tab" data-step-target="2" <?= $nextDisabledAttr ?>>
<span class="step-dot">2</span>
<span class="step-meta"><span class="step-kicker">Adım 2</span><span class="step-label">Veritabanı</span></span>
</button>
<button type="button" class="step-tab" data-step-target="3" <?= $nextDisabledAttr ?>>
<span class="step-dot">3</span>
<span class="step-meta"><span class="step-kicker">Adım 3</span><span class="step-label">Site &amp; Güvenlik</span></span>
</button>
<button type="button" class="step-tab" data-step-target="4" <?= $nextDisabledAttr ?>>
<span class="step-dot">4</span>
<span class="step-meta"><span class="step-kicker">Adım 4</span><span class="step-label">Yönetici</span></span>
</button>
</nav>

<div class="progress-track" aria-hidden="true"><div class="progress-fill" id="wizard-progress"></div></div>

<?= $globalErrorHtml ?>


<form method="post" action="<?= $actionUrl ?>" id="install-form" data-initial-step="<?= $initialStep ?>" data-can-install="<?= $e($canInstall ? '1' : '0') ?>" novalidate>
<input type="hidden" name="_csrf" value="<?= $safeCsrf ?>">
<input type="hidden" name="action" value="install">

<!-- ADIM 1: SUNUCU KONTROLÜ -->
<section class="card step-panel is-active" data-step="1" aria-labelledby="heading-step-1">
<div class="step-head">
<h2 id="heading-step-1">1. Sunucu Uyumluluk Kontrolü</h2>
<p>Kuruluma başlamadan önce PHP sürümü, eklentiler ve klasör yazma izinleri doğrulandı (<?= $passedCount ?>/<?= $e((string) count($checks)) ?> uygun).</p>
</div>
<?= $envSummaryHtml ?>

<div style="overflow-x:auto">
<table>
<thead><tr><th>Bileşen</th><th>Mevcut</th><th>Gereksinim</th><th>Durum</th></tr></thead>
<tbody><?= $checksRows ?></tbody>
</table>
</div>
<div class="step-footer">
<span class="step-footer-note">Tüm zorunlu maddeler yeşil olduğunda sonraki adıma geçebilirsiniz.</span>
<button type="button" class="btn btn-primary" data-next-step="2" <?= $nextDisabledAttr ?>>İleri: Veritabanı &rarr;</button>
</div>
</section>

<!-- ADIM 2: VERİTABANI -->
<section class="card step-panel" data-step="2" aria-labelledby="heading-step-2">
<div class="step-head">
<h2 id="heading-step-2">2. Veritabanı Yapılandırması</h2>
<p>Hızlı yerel/küçük kurulumlar için <strong>SQLite 3</strong>, yüksek trafikli sunucular için <strong>MySQL / MariaDB</strong> seçin.</p>
</div>

<div class="driver-grid" role="radiogroup" aria-label="Veritabanı sürücüsü">
<label class="driver-card">
<input type="radio" name="db_driver" value="sqlite" <?= $sqliteChecked ?> <?= $sqliteDisabledAttr ?>>
<span>
<span class="driver-title">SQLite 3 (Önerilen Hızlı Kurulum)</span>
<span class="driver-desc"><?= $e($sqliteNote) ?></span>
</span>
</label>
<label class="driver-card">
<input type="radio" name="db_driver" value="mysql" <?= $mysqlChecked ?> <?= $mysqlDisabledAttr ?>>
<span>
<span class="driver-title">MySQL 8+ / MariaDB 10.6+</span>
<span class="driver-desc"><?= $e($mysqlNote) ?></span>
</span>
</label>
</div>
<?= $fieldErr('db_driver') ?>


<div id="mysql-fields" class="grid">
<div class="field">
<label for="db_host">Sunucu (Host)</label>
<input id="db_host" name="db_host" type="text" value="<?= $e($values['db_host']) ?>" autocomplete="off" required>
<?= $fieldErr('db_host') ?>

</div>
<div class="field">
<label for="db_port">Port</label>
<input id="db_port" name="db_port" type="number" min="1" max="65535" value="<?= $e($values['db_port']) ?>" required>
<?= $fieldErr('db_port') ?>

</div>
<div class="field">
<label for="db_name">Veritabanı Adı</label>
<input id="db_name" name="db_name" type="text" value="<?= $e($values['db_name']) ?>" autocomplete="off" required>
<?= $fieldErr('db_name') ?>

</div>
<div class="field">
<label for="db_user">Veritabanı Kullanıcısı</label>
<input id="db_user" name="db_user" type="text" value="<?= $e($values['db_user']) ?>" autocomplete="off" required>
<?= $fieldErr('db_user') ?>

</div>
<div class="field full">
<label for="db_pass">Veritabanı Şifresi</label>
<input id="db_pass" name="db_pass" type="password" value="" autocomplete="new-password">
</div>
</div>

<div id="sqlite-fields" class="grid hidden">
<div class="field full">
<label for="sqlite_path">SQLite Dosya Yolu</label>
<input id="sqlite_path" name="sqlite_path" type="text" value="<?= $e($values['sqlite_path']) ?>" autocomplete="off" required>
<small>Önerilen: <code>storage/database.sqlite</code> (doğrudan web erişimine kapalı dizin)</small>
<?= $fieldErr('sqlite_path') ?>

</div>
</div>

<div class="probe-bar">
<button type="button" id="test-db-btn" class="btn btn-secondary btn-sm">Bağlantıyı Test Et</button>
<div id="db-probe-result" class="db-probe" aria-live="polite">Devam etmeden önce bağlantıyı test etmeniz önerilir.</div>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="1">&larr; Geri</button>
<button type="button" class="btn btn-primary" data-next-step="3">İleri: Site &amp; Güvenlik &rarr;</button>
</div>
</section>

<!-- ADIM 3: SİTE & GİZLİ ADMİN YOLU -->
<section class="card step-panel" data-step="3" aria-labelledby="heading-step-3">
<div class="step-head">
<h2 id="heading-step-3">3. Site Bilgileri ve Gizli Admin Yolu</h2>
<p>Temel yayın ayarlarınızı ve klasik <code>/wp-admin</code> taramalarına karşı özel yönetim adresinizi belirleyin.</p>
</div>

<div class="grid">
<div class="field">
<label for="site_name">Site Adı</label>
<input id="site_name" name="site_name" type="text" value="<?= $e($values['site_name']) ?>" maxlength="120" required>
<?= $fieldErr('site_name') ?>

</div>
<div class="field">
<label for="site_url">Site Adresi (URL)</label>
<input id="site_url" name="site_url" type="url" value="<?= $e($values['site_url']) ?>" required>
<?= $fieldErr('site_url') ?>

</div>
<div class="field">
<label for="locale">Varsayılan Dil</label>
<select id="locale" name="locale">
<option value="tr" <?= $trSelected ?>>Türkçe (tr)</option>
<option value="en" <?= $enSelected ?>>English (en)</option>
</select>
<?= $fieldErr('locale') ?>

</div>
<div class="field">
<label for="timezone">Zaman Dilimi</label>
<select id="timezone" name="timezone"><?= $tzOptions ?></select>
<?= $fieldErr('timezone') ?>

</div>
</div>

<div class="security-box">
<div class="field">
<label for="admin_path">Özel Gizli Admin URL Yolu</label>
<div class="input-row">
<input id="admin_path" name="admin_path" type="text" value="<?= $e($values['admin_path']) ?>" pattern="[a-z0-9][a-z0-9\-]{2,46}[a-z0-9]" autocomplete="off" required>
<button type="button" id="regen-admin-path" class="btn btn-secondary btn-sm">Rastgele Üret</button>
</div>
<small>Yönetim paneliniz şu adresten açılacaktır (not alın):</small>
<div><span class="url-preview" id="admin-url-preview"><?= $e($previewAdminUrl) ?></span></div>
<?= $fieldErr('admin_path') ?>

</div>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="2">&larr; Geri</button>
<button type="button" class="btn btn-primary" data-next-step="4">İleri: Yönetici Hesabı &rarr;</button>
</div>
</section>

<!-- ADIM 4: YÖNETİCİ HESABI & ONAY -->
<section class="card step-panel" data-step="4" aria-labelledby="heading-step-4">
<div class="step-head">
<h2 id="heading-step-4">4. Yönetici Hesabı ve Kurulum Onayı</h2>
<p>İlk süper yönetici hesabınızı oluşturun. Şifreniz Argon2id / Bcrypt ile güvenle özetlenir.</p>
</div>

<div class="grid">
<div class="field">
<label for="admin_username">Yönetici Kullanıcı Adı</label>
<input id="admin_username" name="admin_username" type="text" value="<?= $e($values['admin_username']) ?>" pattern="[a-zA-Z0-9_.\-]{3,60}" autocomplete="username" required>
<?= $fieldErr('admin_username') ?>

</div>
<div class="field">
<label for="admin_display_name">Görünen Ad</label>
<input id="admin_display_name" name="admin_display_name" type="text" value="<?= $e($values['admin_display_name']) ?>" maxlength="120" autocomplete="name" required>
<?= $fieldErr('admin_display_name') ?>

</div>
<div class="field full">
<label for="admin_email">Yönetici E-posta</label>
<input id="admin_email" name="admin_email" type="email" value="<?= $e($values['admin_email']) ?>" autocomplete="email" required>
<?= $fieldErr('admin_email') ?>

</div>
<div class="field">
<label for="admin_password">Yönetici Şifresi (en az 10 karakter)</label>
<div class="input-row">
<input id="admin_password" name="admin_password" type="password" minlength="10" autocomplete="new-password" required>
<button type="button" class="btn btn-secondary btn-sm" id="toggle-pw">Göster</button>
</div>
<div class="pw-meter" aria-hidden="true"><div class="pw-meter-bar" id="pw-meter-bar"></div></div>
<span class="pw-hint" id="pw-hint" aria-live="polite"></span>
<?= $fieldErr('admin_password') ?>

</div>
<div class="field">
<label for="admin_password_confirm">Şifre Tekrar</label>
<input id="admin_password_confirm" name="admin_password_confirm" type="password" minlength="10" autocomplete="new-password" required>
<span class="pw-hint" id="pw-match-hint" aria-live="polite"></span>
<?= $fieldErr('admin_password_confirm') ?>

</div>
<?= $setupTokenFieldHtml ?>

</div>

<div class="summary-box" aria-label="Kurulum özeti">
<h3>Kurulum Özeti</h3>
<dl class="summary-list">
<dt>Veritabanı</dt><dd id="sum-db">-</dd>
<dt>Site</dt><dd id="sum-site">-</dd>
<dt>Gizli Admin</dt><dd id="sum-admin">-</dd>
</dl>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="3">&larr; Geri</button>
<div style="display:flex;align-items:center;gap:.85rem;flex-wrap:wrap">
<span class="step-footer-note">Kurulum sonunda <code>install.php</code> otomatik silinir.</span>
<button type="submit" id="submit-install" class="btn btn-primary" <?= $submitDisabled ?>>Kurulumu Tamamla</button>
</div>
</div>
</section>
</form>
</main>

<script<?= $nonceAttr ?>>
(() => {
  const form = document.getElementById('install-form');
  const panels = Array.from(form.querySelectorAll('.step-panel'));
  const tabs = Array.from(document.querySelectorAll('.step-tab'));
  const progressFill = document.getElementById('wizard-progress');
  const driverInputs = Array.from(form.querySelectorAll('input[name="db_driver"]'));
  const mysqlBox = document.getElementById('mysql-fields');
  const sqliteBox = document.getElementById('sqlite-fields');
  const testBtn = document.getElementById('test-db-btn');
  const probeEl = document.getElementById('db-probe-result');
  const siteNameEl = document.getElementById('site_name');
  const siteUrlEl = document.getElementById('site_url');
  const adminInput = document.getElementById('admin_path');
  const adminPreviewEl = document.getElementById('admin-url-preview');
  const regenBtn = document.getElementById('regen-admin-path');
  const pwInput = document.getElementById('admin_password');
  const pwConfirmInput = document.getElementById('admin_password_confirm');
  const togglePwBtn = document.getElementById('toggle-pw');
  const pwBar = document.getElementById('pw-meter-bar');
  const pwHint = document.getElementById('pw-hint');
  const pwMatchHint = document.getElementById('pw-match-hint');
  const submitBtn = document.getElementById('submit-install');
  const sumDb = document.getElementById('sum-db');
  const sumSite = document.getElementById('sum-site');
  const sumAdmin = document.getElementById('sum-admin');
  const canInstall = form.dataset.canInstall === '1';
  const reservedSlugs = new Set(<?= $reservedJson ?>);

  let currentStep = Math.min(4, Math.max(1, parseInt(form.dataset.initialStep || '1', 10)));
  let highestStep = currentStep;

  const getDriver = () => {
    const checked = driverInputs.find((el) => el.checked);
    return checked ? checked.value : 'sqlite';
  };

  const setFieldError = (input, message) => {
    const field = input.closest('.field');
    if (!field) return;
    let errEl = field.querySelector('.client-error');
    if (message) {
      input.setAttribute('aria-invalid', 'true');
      if (!errEl) {
        errEl = document.createElement('span');
        errEl.className = 'field-error client-error';
        errEl.setAttribute('role', 'alert');
        field.appendChild(errEl);
      }
      errEl.textContent = message;
    } else {
      input.removeAttribute('aria-invalid');
      if (errEl) errEl.remove();
    }
  };

  const clearStepErrors = (stepNum) => {
    const panel = panels[stepNum - 1];
    if (!panel) return;
    panel.querySelectorAll('.client-error').forEach((el) => el.remove());
    panel.querySelectorAll('[aria-invalid="true"]').forEach((el) => el.removeAttribute('aria-invalid'));
  };

  const syncDriverUI = () => {
    const isSqlite = getDriver() === 'sqlite';
    mysqlBox.classList.toggle('hidden', isSqlite);
    sqliteBox.classList.toggle('hidden', !isSqlite);
    mysqlBox.querySelectorAll('input').forEach((el) => { el.disabled = isSqlite; });
    sqliteBox.querySelectorAll('input').forEach((el) => { el.disabled = !isSqlite; });
    updateSummary();
  };

  const updateAdminPreview = () => {
    const base = (siteUrlEl.value || '').trim().replace(/\/+$/, '') || window.location.origin;
    const slug = (adminInput.value || '').trim().replace(/^\/+|\/+$/g, '');
    adminPreviewEl.textContent = base + '/' + (slug || 'ozel-panel');
    updateSummary();
  };

  const updateSummary = () => {
    const driver = getDriver();
    if (driver === 'sqlite') {
      const pathVal = (document.getElementById('sqlite_path').value || 'storage/database.sqlite').trim();
      sumDb.textContent = 'SQLite 3 (' + pathVal + ')';
    } else {
      const host = (document.getElementById('db_host').value || '127.0.0.1').trim();
      const dbName = (document.getElementById('db_name').value || '?').trim();
      sumDb.textContent = 'MySQL / MariaDB (' + host + ' / ' + dbName + ')';
    }
    const sName = (siteNameEl.value || '').trim() || '-';
    const sUrl = (siteUrlEl.value || '').trim().replace(/\/+$/, '') || '';
    sumSite.textContent = sUrl ? sName + ' (' + sUrl + ')' : sName;
    const slug = (adminInput.value || '').trim().replace(/^\/+|\/+$/g, '');
    sumAdmin.textContent = '/' + (slug || '...');
  };

  const validateStep = (stepNum) => {
    clearStepErrors(stepNum);
    if (stepNum === 1) {
      return canInstall;
    }

    const panel = panels[stepNum - 1];
    let firstInvalid = null;
    const fail = (input, msg) => {
      setFieldError(input, msg);
      if (!firstInvalid) firstInvalid = input;
    };

    if (stepNum === 2) {
      if (getDriver() === 'sqlite') {
        const sp = document.getElementById('sqlite_path');
        const v = sp.value.trim();
        if (!v || v.includes('..')) {
          fail(sp, 'Geçerli ve güvenli bir SQLite dosya yolu girin.');
        }
      } else {
        const host = document.getElementById('db_host');
        const port = document.getElementById('db_port');
        const dbName = document.getElementById('db_name');
        const dbUser = document.getElementById('db_user');
        if (!host.value.trim()) fail(host, 'MySQL sunucu adresi zorunludur.');
        const portNum = parseInt(port.value, 10);
        if (!portNum || portNum < 1 || portNum > 65535) fail(port, 'Geçerli bir port numarası girin (1-65535).');
        if (!dbName.value.trim()) fail(dbName, 'Veritabanı adı zorunludur.');
        if (!dbUser.value.trim()) fail(dbUser, 'Veritabanı kullanıcı adı zorunludur.');
      }
    }

    if (stepNum === 3) {
      const nameVal = siteNameEl.value.trim();
      if (!nameVal || nameVal.length > 120) fail(siteNameEl, 'Site adı 1 ile 120 karakter arasında olmalıdır.');
      const urlVal = siteUrlEl.value.trim();
      if (!/^https?:\/\/[^/\s]+/i.test(urlVal)) fail(siteUrlEl, 'Geçerli bir site adresi girin (örn. http://127.0.0.1:8080).');
      const slug = adminInput.value.trim().toLowerCase().replace(/^\/+|\/+$/g, '');
      adminInput.value = slug;
      if (!/^[a-z0-9][a-z0-9\-]{2,46}[a-z0-9]$/.test(slug)) {
        fail(adminInput, 'Özel admin yolu 4-48 karakter olmalı (küçük harf, rakam ve tire).');
      } else if (reservedSlugs.has(slug)) {
        fail(adminInput, '"' + slug + '" güvenlik nedeniyle yasaklı veya ayrılmış bir yoldur.');
      }
    }

    if (stepNum === 4) {
      const userEl = document.getElementById('admin_username');
      const dispEl = document.getElementById('admin_display_name');
      const mailEl = document.getElementById('admin_email');
      if (!/^[a-zA-Z0-9_.\-]{3,60}$/.test(userEl.value.trim())) {
        fail(userEl, 'Kullanıcı adı 3-60 karakter olmalı (harf, rakam, _, ., -).');
      }
      if (!dispEl.value.trim() || dispEl.value.trim().length > 120) {
        fail(dispEl, 'Görünen ad zorunludur.');
      }
      if (!mailEl.value.trim() || !mailEl.checkValidity()) {
        fail(mailEl, 'Geçerli bir e-posta adresi girin.');
      }
      if (pwInput.value.length < 10) {
        fail(pwInput, 'Yönetici şifresi en az 10 karakter olmalıdır.');
      } else if (pwInput.value !== pwConfirmInput.value) {
        fail(pwConfirmInput, 'Şifreler birbiriyle eşleşmiyor.');
      }
    }

    if (firstInvalid) {
      firstInvalid.focus();
      return false;
    }
    return true;
  };

  const goToStep = (targetStep, skipScroll = false) => {
    if (!canInstall && targetStep > 1) return;
    currentStep = Math.min(4, Math.max(1, targetStep));
    if (currentStep > highestStep) highestStep = currentStep;

    panels.forEach((panel, idx) => {
      const active = (idx + 1) === currentStep;
      panel.classList.toggle('is-active', active);
    });

    tabs.forEach((tab, idx) => {
      const num = idx + 1;
      const isActive = num === currentStep;
      const hasServerErr = panels[idx].querySelector('.field-error') !== null;
      const isDone = num < currentStep && !hasServerErr;
      tab.classList.toggle('is-active', isActive);
      tab.classList.toggle('is-done', isDone);
      tab.classList.toggle('is-error', hasServerErr && !isActive);
      if (isActive) {
        tab.setAttribute('aria-current', 'step');
      } else {
        tab.removeAttribute('aria-current');
      }
      const dot = tab.querySelector('.step-dot');
      if (dot) dot.textContent = isDone ? '✓' : String(num);
    });

    progressFill.style.width = (currentStep * 25) + '%';
    updateSummary();

    if (!skipScroll) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  };

  form.querySelectorAll('[data-next-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const next = parseInt(btn.getAttribute('data-next-step') || '1', 10);
      if (validateStep(currentStep)) {
        goToStep(next);
      }
    });
  });

  form.querySelectorAll('[data-prev-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const prev = parseInt(btn.getAttribute('data-prev-step') || '1', 10);
      goToStep(prev);
    });
  });

  tabs.forEach((tab) => {
    tab.addEventListener('click', () => {
      const target = parseInt(tab.getAttribute('data-step-target') || '1', 10);
      if (target === currentStep) return;
      if (target < currentStep) {
        goToStep(target);
        return;
      }
      for (let s = currentStep; s < target; s++) {
        if (!validateStep(s)) {
          goToStep(s);
          return;
        }
      }
      goToStep(target);
    });
  });

  form.addEventListener('keydown', (ev) => {
    if (ev.key === 'Enter' && ev.target instanceof HTMLInputElement && currentStep < 4) {
      ev.preventDefault();
      if (validateStep(currentStep)) {
        goToStep(currentStep + 1);
      }
    }
  });

  form.addEventListener('submit', (ev) => {
    for (let s = 1; s <= 4; s++) {
      if (!validateStep(s)) {
        ev.preventDefault();
        goToStep(s);
        return;
      }
    }
    submitBtn.disabled = true;
    submitBtn.textContent = 'Kuruluyor...';
  });

  driverInputs.forEach((el) => el.addEventListener('change', syncDriverUI));
  [siteNameEl, siteUrlEl, adminInput, document.getElementById('sqlite_path'), document.getElementById('db_host'), document.getElementById('db_name')]
    .forEach((el) => el && el.addEventListener('input', updateAdminPreview));

  regenBtn.addEventListener('click', () => {
    const bytes = new Uint8Array(4);
    crypto.getRandomValues(bytes);
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('').slice(0, 6);
    adminInput.value = 'yonetim-' + hex;
    setFieldError(adminInput, '');
    updateAdminPreview();
  });

  togglePwBtn.addEventListener('click', () => {
    const show = pwInput.type === 'password';
    pwInput.type = show ? 'text' : 'password';
    pwConfirmInput.type = show ? 'text' : 'password';
    togglePwBtn.textContent = show ? 'Gizle' : 'Göster';
  });

  const updatePasswordUI = () => {
    const val = pwInput.value;
    let score = 0;
    if (val.length >= 10) score++;
    if (val.length >= 14) score++;
    if (/[a-z]/.test(val) && /[A-Z]/.test(val)) score++;
    if (/\d/.test(val)) score++;
    if (/[^a-zA-Z0-9]/.test(val)) score++;

    if (!val) {
      pwBar.style.width = '0%';
      pwHint.textContent = '';
    } else if (val.length < 10) {
      pwBar.style.width = '25%';
      pwBar.style.background = 'var(--err)';
      pwHint.textContent = 'En az 10 karakter gerekli (' + (10 - val.length) + ' karakter kaldı).';
      pwHint.style.color = 'var(--err)';
    } else if (score <= 2) {
      pwBar.style.width = '50%';
      pwBar.style.background = 'var(--warn)';
      pwHint.textContent = 'Orta güçlükte — rakam veya sembol ekleyebilirsiniz.';
      pwHint.style.color = 'var(--warn)';
    } else {
      pwBar.style.width = score >= 4 ? '100%' : '75%';
      pwBar.style.background = 'var(--ok)';
      pwHint.textContent = score >= 4 ? 'Çok güçlü şifre.' : 'Güçlü şifre.';
      pwHint.style.color = 'var(--ok)';
    }

    if (pwConfirmInput.value) {
      if (pwConfirmInput.value === val) {
        pwMatchHint.textContent = 'Şifreler eşleşiyor.';
        pwMatchHint.style.color = 'var(--ok)';
      } else {
        pwMatchHint.textContent = 'Şifreler henüz eşleşmiyor.';
        pwMatchHint.style.color = 'var(--err)';
      }
    } else {
      pwMatchHint.textContent = '';
    }
  };
  pwInput.addEventListener('input', updatePasswordUI);
  pwConfirmInput.addEventListener('input', updatePasswordUI);

  testBtn.addEventListener('click', async () => {
    if (!validateStep(2)) return;
    testBtn.disabled = true;
    probeEl.textContent = 'Bağlantı test ediliyor...';
    probeEl.style.color = 'var(--muted)';
    try {
      const fd = new FormData(form);
      fd.set('action', 'test-db');
      const res = await fetch('/install.php?action=test-db', {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
        credentials: 'same-origin',
      });
      const data = await res.json();
      if (data.ok) {
        const walInfo = data.journal_mode ? ' • ' + data.journal_mode + ' modu' : '';
        probeEl.textContent = 'Bağlantı başarılı (' + data.driver + ' ' + data.version + walInfo + ').';
        probeEl.style.color = 'var(--ok)';
      } else {
        probeEl.textContent = 'Hata: ' + (data.error || 'Bağlantı kurulamadı.');
        probeEl.style.color = 'var(--err)';
      }
    } catch (err) {
      probeEl.textContent = 'İstek başarısız: ' + (err instanceof Error ? err.message : String(err));
      probeEl.style.color = 'var(--err)';
    } finally {
      testBtn.disabled = false;
    }
  });

  syncDriverUI();
  updateAdminPreview();
  goToStep(currentStep, true);
})();
</script>
</body>
</html>
