<?php

declare(strict_types=1);

/**
 * Yönetim kabuğu ve "üs" paneli:
 *  - menü beş gruba (Panel, İçerik, Kitle, Site, Sistem) ayrılır; grubu belirtilmemiş eklenti öğesi
 *    bölümüne göre yerleşir, açık sayfanın grubu işaretlenir, boş grup çizilmez
 *  - panel varsayılan olarak koyu açılır (kullanıcı açık temayı seçmedikçe)
 *  - selamlama, Türkçe tarih, "… önce" ve küçük grafik noktaları
 */

use Core\Admin\AdminView;
use Core\Controllers\Admin\DashboardController;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$view = (new ReflectionClass(AdminView::class))->newInstanceWithoutConstructor();
$group = (new ReflectionMethod(AdminView::class, 'groupMenu'))->getClosure($view);
$groups = $group([
    ['id' => 'dashboard', 'group' => 'panel', 'section' => '', 'label' => 'Kontrol Paneli', 'href' => '/y'],
    ['id' => 'posts', 'group' => 'icerik', 'section' => '', 'label' => 'Yazılar', 'href' => '/y/posts'],
    ['id' => 'ads', 'group' => 'kitle', 'section' => 'Gelir', 'label' => 'Reklamlar', 'href' => '/y/ads'],
    ['id' => 'comments', 'group' => 'kitle', 'section' => 'Etkileşim', 'label' => 'Yorumlar', 'href' => '/y/comments'],
    ['id' => 'plugin-x', 'section' => 'Bakım', 'label' => 'Eklenti X', 'href' => '/y/x'],
    ['id' => 'plugin-y', 'label' => 'Eklenti Y', 'href' => '/y/y'],
    ['label' => 'eksik öğe'],
], 'posts');
$byId = array_column($groups, null, 'id');

$assert('groups_in_fixed_order', array_keys($byId) === ['panel', 'icerik', 'kitle', 'site', 'sistem'], implode(',', array_keys($byId)));
$assert('current_group_marked', $byId['icerik']['current'] && !$byId['panel']['current']);
$assert('active_item_marked', $byId['icerik']['items'][0]['active'] === true);
$assert('sections_sorted_inside_group', array_column($byId['kitle']['items'], 'section') === ['Etkileşim', 'Gelir']);
$assert('plugin_item_follows_section', ($byId['sistem']['items'][0]['label'] ?? '') === 'Eklenti X');
$assert('plugin_item_without_section_goes_to_site', ($byId['site']['items'][0]['label'] ?? '') === 'Eklenti Y');
$assert('plugin_section_not_shown_as_header', ($byId['sistem']['items'][0]['section'] ?? 'x') === '');

$only = $group([['id' => 'posts', 'group' => 'icerik', 'label' => 'Yazılar', 'href' => '/y/posts']], 'dashboard');
$assert('empty_groups_dropped', array_column($only, 'id') === ['icerik']);

$init = (new ReflectionMethod(AdminView::class, 'themeInitScript'))->invoke(null, '');
$assert('panel_dark_by_default', str_contains($init, 'var t="dark"') && str_contains($init, 's==="light"'));

$assert('greeting_morning', DashboardController::greeting(8) === 'Günaydın');
$assert('greeting_night', DashboardController::greeting(2) === 'İyi geceler');
$date = DashboardController::turkishDate(new DateTimeImmutable('2026-12-03 10:00'));
$assert('turkish_date', $date === '3 Aralık 2026, Perşembe', $date);
$assert('ago_hours', DashboardController::ago(3 * 3600 + 5) === '3 saat önce');
$assert('ago_days', DashboardController::ago(9 * 86400) === '9 gün önce');

[$line, $area] = DashboardController::sparkline([0, 5, 10], 240, 56);
$assert('sparkline_points', $line === '0,52 120,28 240,4', $line);
$assert('sparkline_area_closed', str_starts_with($area, '0,56 ') && str_ends_with($area, ' 240,56'), $area);
$assert('sparkline_all_zero_flat', DashboardController::sparkline([0, 0], 240, 56)[0] === '0,52 240,52');

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'admin/dashboard_base',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
