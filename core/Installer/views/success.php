<?php

declare(strict_types=1);

/**
 * Installation finished page.
 * Rendered by Installer::view(); values are prepared (and escaped where noted) by the Installer.
 *
 * @var mixed $adminPath
 * @var mixed $adminUrl
 * @var mixed $destructBadge
 * @var mixed $indexNowKey
 * @var mixed $tablesCount
 * @var mixed $warningsHtml
 */
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Kurulum Tamamlandı &mdash; HiderBlog</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb;--ok:#15803d;--ok-bg:#dcfce7;--warn:#a16207;--warn-bg:#fef9c3}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#3b82f6;--ok:#4ade80;--ok-bg:#052e16;--warn:#facc15;--warn-bg:#422006}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.6}
main{max-width:38rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:14px;padding:2rem;display:grid;gap:1rem}
h1{margin:0;font-size:1.55rem}
p{margin:0;color:var(--muted)}
dl{display:grid;grid-template-columns:auto 1fr;gap:.55rem 1rem;margin:0;padding:1rem 0;border-top:1px solid var(--border);border-bottom:1px solid var(--border);font-size:.92rem}
dt{font-weight:600}
dd{margin:0;word-break:break-all}
.badge{display:inline-block;padding:.2rem .6rem;border-radius:999px;font-size:.8rem;font-weight:600}
.badge-ok{background:var(--ok-bg);color:var(--ok)}
.badge-warn{background:var(--warn-bg);color:var(--warn)}
.alert-warn{background:var(--warn-bg);color:var(--warn);padding:.75rem 1rem;border-radius:10px;font-size:.88rem}
.actions{display:flex;gap:.75rem;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;padding:.65rem 1.15rem;border-radius:9px;text-decoration:none;font-weight:600}
.btn-primary{background:var(--accent);color:#fff}
.btn-secondary{border:1px solid var(--border);color:var(--fg)}
</style>
</head>
<body>
<main>
<h1>Kurulum Başarıyla Tamamlandı!</h1>
<p>Veritabanı şeması (<?= $tablesCount ?> ifade) kuruldu, yönetici hesabı oluşturuldu ve <code>config.php</code> güvenle kaydedildi.</p>
<div><?= $destructBadge ?></div>
<?= $warningsHtml ?>

<dl>
<dt>Özel Admin Yolu</dt><dd><code><?= $adminPath ?></code></dd>
<dt>Admin Paneli</dt><dd><a href="<?= $adminUrl ?>"><?= $adminUrl ?></a></dd>
<dt>IndexNow Anahtarı</dt><dd><code><?= $indexNowKey ?></code></dd>
</dl>
<div class="actions">
<a href="<?= $adminPath ?>" class="btn btn-primary">Yönetim Paneline Git</a>
<a href="/" class="btn btn-secondary">Ana Sayfayı Görüntüle</a>
</div>
</main>
</body>
</html>
