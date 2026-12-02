<?php

declare(strict_types=1);

/**
 * Controller'larda HTML yok (kural koruması):
 *  - core/Controllers ve modules altındaki *Controller.php dosyalarında heredoc (<<<HTML / <<<JS) yok
 *  - '<etiket' ile başlayan string literal yok (HTML şablonda, core/Admin/views/ altında üretilir)
 *  - şablonlarda otomatik taşımadan kalma $__x0 gibi anlamsız değişken adları yok
 *  - eski `headExtra` seçeneği yerine `scripts` kullanılır
 */

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

// Örnek içerik metni (önizleme için sahte makale gövdesi), sayfa HTML'i değil.
$allowed = [
    'core/Controllers/Admin/AdsAdminController.php' => 'SAMPLE_PREVIEW_HTML',
];

$files = [];
foreach (['core/Controllers', 'modules'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if (str_ends_with($path, 'Controller.php')) {
            $files[] = substr($path, strlen($repoRoot) + 1);
        }
    }
}
sort($files);

$heredocs = [];
$literals = [];
foreach ($files as $rel) {
    $inAllowedConst = false;
    foreach (file($repoRoot . '/' . $rel) ?: [] as $no => $line) {
        if (isset($allowed[$rel]) && str_contains($line, $allowed[$rel])) {
            $inAllowedConst = true;
        }
        if ($inAllowedConst) {
            if (str_contains($line, ';')) {
                $inAllowedConst = false;
            }
            continue;
        }
        if (preg_match('/<<<[\'"]?(HTML|JS|CSS)\b/', $line) === 1) {
            $heredocs[] = $rel . ':' . ($no + 1);
        }
        if (preg_match('/[\'"]<\/?[a-z][a-z0-9]*[\s>\/]/', $line) === 1) {
            $literals[] = $rel . ':' . ($no + 1);
        }
    }
}

$assert('controllers_scanned', count($files) > 40, (string) count($files));
$assert('no_heredoc_html_in_controllers', $heredocs === [], implode(', ', $heredocs));
$assert('no_html_string_literals_in_controllers', $literals === [], implode(', ', array_slice($literals, 0, 20)));

$generated = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/core/Admin/views', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (preg_match('/\$__x\d+/', (string) file_get_contents($file->getPathname())) === 1) {
        $generated[] = basename(dirname($file->getPathname())) . '/' . $file->getFilename();
    }
}
$assert('no_generated_variable_names_in_views', $generated === [], implode(', ', $generated));

$headExtra = [];
foreach (['core/Admin/AdminView.php', 'core/Admin/views/layout.php'] as $rel) {
    if (str_contains((string) file_get_contents($repoRoot . '/' . $rel), 'headExtra')) {
        $headExtra[] = $rel;
    }
}
$assert('layout_uses_scripts_option', $headExtra === [], implode(', ', $headExtra));

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'admin/no_inline_html',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
