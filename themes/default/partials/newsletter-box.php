<?php

declare(strict_types=1);

/**
 * Editorial newsletter signup card rendered when the newsletter module is enabled.
 *
 * @var string $lang
 * @var string $newsletterFormHtml
 * @var callable $e
 */
$formHtml = trim((string) ($newsletterFormHtml ?? ''));
if ($formHtml === '') {
    return;
}
$en = ($lang ?? 'tr') === 'en';
?>
<section class="newsletter-box" aria-labelledby="newsletter-title">
<h2 class="section-title" id="newsletter-title"><?= $e($en ? 'Newsletter' : 'E-Bülten') ?></h2>
<p class="newsletter-desc"><?= $e($en ? 'Get new articles delivered straight to your inbox.' : 'Yeni yazılar yayınlandığında doğrudan e-postanıza gelsin.') ?></p>
<?= $formHtml ?>
</section>
