<?php

declare(strict_types=1);

/**
 * Human date for posts: "30 Kasım 2026" / "30 November 2026", machine value in datetime.
 *
 * @var string $date stored as "Y-m-d H:i:s"
 * @var string $lang
 * @var callable $e
 */
$raw = (string) ($date ?? '');
$ts = \Core\Support\UtcDate::parseTimestamp($raw);
if ($ts === null) {
    return;
}
$monthsTr = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
$month = ($lang ?? 'tr') === 'en' ? gmdate('F', $ts) : $monthsTr[(int) gmdate('n', $ts) - 1];
?>
<time datetime="<?= $e(gmdate('Y-m-d', $ts)) ?>"><?= $e(gmdate('j', $ts) . ' ' . $month . ' ' . gmdate('Y', $ts)) ?></time>
