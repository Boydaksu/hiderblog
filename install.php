<?php

declare(strict_types=1);

/*
 * Bu dosya yalnızca paket kökü web'e açık olduğunda VE sunucu .htaccess yönlendirmesini
 * uygulamadığında (mod_rewrite kapalı, nginx vb.) çalışır. Kurulum sihirbazı yalnızca
 * public/install.php üzerinden çalıştırılır; burada güvenli şekilde 503 döner.
 */

http_response_code(503);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
?>
<!DOCTYPE html>
<html lang="tr">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kurulum klasörü yanlış yerde</title>
<body style="font-family:system-ui,sans-serif;max-width:40rem;margin:10vh auto;padding:0 1.25rem;line-height:1.6;color:#1f2937">
<h1 style="font-size:1.4rem">Kurulum sihirbazı public klasöründen çalıştırılmalıdır</h1>
<p>HiderBlog dosyaları web kök dizinine olduğu gibi açılmış, ama sunucu <code>.htaccess</code> yönlendirmesini uygulamıyor.
Güvenlik nedeniyle kök dizindeki kurulum durduruldu ve kurulum anahtarı oluşturulmadı. Şunlardan birini yapın:</p>
<ol>
<li><strong>Önerilen:</strong> <code>public</code> klasörünün <em>içindekileri</em> <code>public_html</code>'e taşıyın; geri kalan klasörleri (<code>core</code>, <code>modules</code>, <code>storage</code>, <code>themes</code>…) <code>public_html</code>'in yanındaki <code>private</code> klasörüne koyun.</li>
<li>Ya da barındırma panelinden alan adının belge kökünü (document root) bu paketin <code>public</code> klasörü yapın.</li>
<li>Apache/LiteSpeed kullanıyorsanız <code>mod_rewrite</code> ve <code>AllowOverride</code> kurallarının aktif olduğundan emin olun.</li>
</ol>
<p>Ayrıntılar paketteki <code>deploy/CANLIYA-CIKIS.md</code> dosyasında.</p>
</body>
</html>
