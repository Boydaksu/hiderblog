<?php

declare(strict_types=1);

/**
 * Admin şablonlarında telefon uyumu ve tutarlılık kuralları:
 *  - başlıklı (thead) her liste tablosu `table-cards` sınıfını taşır ve her hücrede `data-label` vardır
 *    (telefonda kart görünümü; anahtar-değer tabloları thead'siz yazılır ve muaftır)
 *  - uyarı kutusunun içeriği `<span>` içindedir (kalın başlık ayrı sütuna kaymaz)
 *  - şablonda kullanılan her sınıf admin.css'te tanımlı (tanımsız sınıf = stilsiz ekran)
 *  - formlarda etkisiz `style="margin:0"` yok; satır içi stil sayısı artmaz (yerine admin.css sınıfları)
 */

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

// Satır içi stil üst sınırı: yalnızca azalabilir. Bir stili kaldırdığında bu sayıyı da düşür.
$inlineStyleCeiling = 120;

$views = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/core/Admin/views', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_ends_with($file->getFilename(), '.php')) {
        $views[substr(str_replace('\\', '/', $file->getPathname()), strlen($repoRoot) + 1)] = (string) file_get_contents($file->getPathname());
    }
}
ksort($views);

$noCards = [];
$noLabel = [];
$alerts = [];
$formMargins = [];
$styles = 0;
foreach ($views as $rel => $src) {
    preg_match_all('/<table(\s[^>]*)?>(.*?)<\/table>/s', $src, $tables, PREG_SET_ORDER);
    foreach ($tables as $t) {
        if (!str_contains($t[2], '<thead')) {
            continue;
        }
        if (!str_contains($t[1] ?? '', 'table-cards')) {
            $noCards[] = $rel;
        }
        $body = substr($t[2], (int) strpos($t[2], '</thead>'));
        preg_match_all('/<td(\s[^>]*)?>/', $body, $tds);
        foreach ($tds[0] as $td) {
            if (!str_contains($td, 'data-label') && !str_contains($td, 'colspan')) {
                $noLabel[] = $rel;
                break;
            }
        }
    }
    // alert-stack kutuları bilinçli olarak alt alta dizilir (başlık kendi satırında).
    if (preg_match_all('/class="alert(?![^"]*alert-stack)[^"]*"[^>]*><strong/', $src) > 0) {
        $alerts[] = $rel;
    }
    // Etiketi tırnaklı öznitelikler dahil sonuna kadar oku (PHP kapanış etiketi etiketi bitirmez).
    if (preg_match_all('/<form\b(?:[^>"]|"[^"]*")*style="margin:0"/', $src) > 0) {
        $formMargins[] = $rel;
    }
    $styles += substr_count($src, 'style="');
}

$assert('views_scanned', count($views) > 50, (string) count($views));
$assert('list_tables_use_table_cards', $noCards === [], implode(', ', array_unique($noCards)));
$assert('list_cells_have_data_label', $noLabel === [], implode(', ', array_unique($noLabel)));
$assert('alert_text_wrapped_in_span', $alerts === [], implode(', ', $alerts));
$assert('no_form_margin_zero', $formMargins === [], implode(', ', $formMargins));
$assert('inline_styles_not_growing', $styles <= $inlineStyleCeiling, $styles . ' > ' . $inlineStyleCeiling);

$css = (string) file_get_contents($repoRoot . '/public/assets/admin.css');
$missing = [];
foreach (['.hint', '.w-full', '.grow', '.split-row', '.code-block', '.alert-stack', 'input:not([type])'] as $selector) {
    if (!str_contains($css, $selector)) {
        $missing[] = $selector;
    }
}
$assert('admin_css_has_helpers', $missing === [], implode(', ', $missing));

preg_match_all('/\.([a-zA-Z][\w-]*)/', $css, $cssClasses);
$defined = array_flip($cssClasses[1]);
$undefined = [];
foreach ($views as $rel => $src) {
    preg_match_all('/class="([^"]*)"/', $src, $attrs);
    foreach ($attrs[1] as $value) {
        // PHP ile üretilen kısımlar denetlenmez; yalnızca sabit sınıf adları.
        foreach (preg_split('/\s+/', (string) preg_replace('/<\?.*?\?>/s', ' ', $value)) ?: [] as $class) {
            if (preg_match('/^[a-zA-Z][\w-]*$/', $class) === 1 && !isset($defined[$class])) {
                $undefined[$class] = $rel;
            }
        }
    }
}
$assert('view_classes_defined_in_css', $undefined === [], json_encode($undefined, JSON_UNESCAPED_SLASHES) ?: '');

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'admin/view_markup',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
