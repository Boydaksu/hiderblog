<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Database;
use Core\Database\SchemaUpdater;
use Core\Database\SqliteManager;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Throwable;

/**
 * Admin Panel controller for SQLite Zero-Configuration Mode (WAL),
 * live PRAGMA health telemetry, WAL checkpoint/VACUUM/optimize/integrity maintenance,
 * and consistent single-file `.sqlite` snapshot export (`v3.0 Faz 8.1`).
 */
final class DatabaseAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Database $db,
        private readonly SqliteManager $sqlite,
        private readonly ?SchemaUpdater $schema = null,
    ) {}

    /**
     * Applies pending schema migrations (maintenance + backup first). Admin only, step-up required.
     */
    public function migrate(Request $request): Response
    {
        $back = $this->config->adminPath . '/database';
        if (($blocked = $this->auth->enforceStepUp($request, $back, 'Veritabanı şema güncellemesi')) !== null) {
            return $blocked;
        }
        if ($this->schema === null) {
            return Response::redirect($back, HttpStatus::SEE_OTHER);
        }

        $result = $this->schema->update();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'database.migrate', 'database', null, $result, $request->ip);

        if ($request->wantsJson) {
            return Response::json($result, $result['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY);
        }

        if ($result['ok']) {
            $this->session->flash('success', $result['applied'] === []
                ? 'Veritabanı şeması zaten güncel.'
                : sprintf('Şema güncellendi: %s. Güncelleme öncesi yedek: %s', implode(', ', $result['applied']), $result['backup'] ?? '-'));
        } else {
            $this->session->flash('error', 'Şema güncellemesi başarısız: ' . (string) $result['error']
                . ($result['backup'] !== null ? ' (Güncelleme öncesi yedek: ' . $result['backup'] . ')' : ''));
        }

        return Response::redirect($back, HttpStatus::SEE_OTHER);
    }

    private function schemaCard(string $baseUrl, string $csrf): string
    {
        if ($this->schema === null) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $st = $this->schema->status();
        $pendingCount = count($st['pending']);
        $badge = $st['problems'] !== []
            ? '<span class="badge badge-err">Sorun var</span>'
            : ($pendingCount > 0 ? '<span class="badge badge-warn">' . $pendingCount . ' bekleyen</span>' : '<span class="badge badge-ok">Güncel</span>');
        $applied = $e(implode(', ', $st['applied']) ?: ($st['adopt_legacy'] ? 'eski kurulum (kayıt yok)' : '-'));
        $pending = $e(implode(', ', $st['pending']) ?: '-');
        $problems = '';
        foreach ($st['problems'] as $p) {
            $problems .= '<div class="alert alert-err" role="alert">' . $e($p) . '</div>';
        }
        $button = $pendingCount > 0 && $st['problems'] === []
            ? '<form method="post" action="' . $e($baseUrl . '/migrate') . '"><input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
                . '<button type="submit" class="btn btn-primary">Yedek al ve güncelle</button></form>'
            : '';

        return <<<HTML
<section class="card stack-md" id="schema-migrations">
<div class="card-header">
<h2 class="card-title">Şema Güncellemesi</h2>
{$badge}
</div>
{$problems}
<dl class="stack-sm" style="margin:0;font-size:.9rem">
<div><dt style="color:var(--fg-muted)">Uygulanmış</dt><dd style="margin:0"><code>{$applied}</code></dd></div>
<div><dt style="color:var(--fg-muted)">Bekleyen</dt><dd style="margin:0"><code>{$pending}</code></dd></div>
</dl>
<p style="margin:0;color:var(--fg-muted);font-size:.85rem">Yeni sürüm yükledikten sonra çalıştırın. Site güncelleme süresince bakım moduna alınır ve önce veritabanı yedeği oluşturulur. CLI karşılığı: <code>php migrate.php</code></p>
{$button}
</section>
HTML;
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $health = $this->sqlite->health();

        if ($request->wantsJson) {
            return Response::json($health);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/database';
        $csrf = $this->session->csrfToken;

        if (!$this->sqlite->isSqlite) {
            $driver = $e(strtoupper($this->db->driver->value));
            $version = $e((string) ($health['server_version'] ?? ''));

            $schemaCard = $this->schemaCard($baseUrl, $csrf);
            $content = <<<HTML
{$schemaCard}
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Veritabanı Altyapısı</h2>
<span class="badge badge-neutral">{$driver} {$version}</span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.92rem">Bu kurulum şu anda <strong>{$driver}</strong> sürücüsü ile çalışıyor. SQLite Sıfır-Konfigürasyon (WAL) bakım araçları yalnızca <code>db.driver = 'sqlite'</code> modunda aktiftir.</p>
</section>
HTML;

            return $this->view->render('Veritabanı & WAL', $content, $user, [
                'activeNav' => 'database',
            ]);
        }

        $isWal = (bool) ($health['is_wal'] ?? false);
        $isMemory = (bool) ($health['is_memory'] ?? false);
        $walBadge = $isWal
            ? '<span class="badge badge-ok">WAL Modu Aktif</span>'
            : ($isMemory
                ? '<span class="badge badge-neutral">Bellek İçi (:memory:)</span>'
                : '<span class="badge badge-warn">Mod: ' . $e(strtoupper((string) $health['journal_mode'])) . '</span>');

        $writeBadge = !empty($health['directory_writable']) && !empty($health['file_writable'])
            ? '<span class="badge badge-ok">Okuma / Yazma Hazır</span>'
            : ($isMemory
                ? '<span class="badge badge-neutral">Bellek</span>'
                : '<span class="badge badge-err">Yazma İzni Sorunu</span>');

        $fkBadge = !empty($health['foreign_keys'])
            ? '<span class="badge badge-ok">ON</span>'
            : '<span class="badge badge-warn">OFF</span>';

        $fragPct = number_format((float) ($health['fragmentation_percent'] ?? 0.0), 2);
        $disableActions = $isMemory ? ' disabled' : '';

        $content = <<<HTML
<section class="stats-grid" aria-label="SQLite Özet Metrikleri">
<div class="stat-card">
<span class="stat-label">Veritabanı Dosyası</span>
<span class="stat-value">{$e((string) $health['db_size_human'])}</span>
<span class="stat-sub">{$e((string) $health['table_count'])} tablo &bull; SQLite {$e((string) $health['sqlite_version'])}</span>
</div>
<div class="stat-card">
<span class="stat-label">WAL Günlüğü (-wal)</span>
<span class="stat-value">{$e((string) $health['wal_size_human'])}</span>
<span class="stat-sub">SHM: {$e((string) $health['shm_size_human'])} &bull; Toplam: {$e((string) $health['total_size_human'])}</span>
</div>
<div class="stat-card">
<span class="stat-label">Sayfa Önbelleği (cache_size)</span>
<span class="stat-value">{$e((string) $health['cache_size_human'])}</span>
<span class="stat-sub">temp_store: {$e((string) $health['temp_store'])} &bull; sync: {$e((string) $health['synchronous'])}</span>
</div>
<div class="stat-card">
<span class="stat-label">Parçalanma (Freelist)</span>
<span class="stat-value">{$fragPct}%</span>
<span class="stat-sub">{$e((string) $health['freelist_count'])} / {$e((string) $health['page_count'])} sayfa ({$e((string) $health['page_size'])} B)</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">SQLite Sıfır-Konfigürasyon &amp; PRAGMA Sağlığı</h2>
<div class="row-actions">{$walBadge}{$writeBadge}</div>
</div>
<div class="table-wrap">
<table>
<tbody>
<tr><th>Dosya Yolu</th><td><code>{$e((string) $health['relative_path'])}</code></td></tr>
<tr><th>Journal Modu</th><td><code>{$e(strtoupper((string) $health['journal_mode']))}</code></td></tr>
<tr><th>Synchronous</th><td><code>{$e((string) $health['synchronous'])}</code></td></tr>
<tr><th>Busy Timeout</th><td><code>{$e((string) $health['busy_timeout'])} ms</code></td></tr>
<tr><th>Foreign Keys</th><td>{$fkBadge}</td></tr>
<tr><th>WAL Autocheckpoint</th><td><code>{$e((string) $health['wal_autocheckpoint'])} sayfa</code></td></tr>
<tr><th>Bu İstek Sorguları</th><td><code>{$e((string) $health['query_count'])} sorgu ({$e(number_format((float) $health['total_query_time_ms'], 2))} ms)</code></td></tr>
</tbody>
</table>
</div>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">WAL Bakım &amp; Tek Dosya Taşınabilirlik</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Write-Ahead Logging (WAL) modunda okuma istekleri yazma kilitlerine takılmaz. Periyodik checkpoint ve VACUUM işlemleri dosya boyutunu dengede tutar.</p>

<div class="stack-sm">
<form method="post" action="{$e($baseUrl . '/checkpoint')}" class="row-actions" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<input type="hidden" name="mode" value="TRUNCATE">
<button type="submit" class="btn btn-primary"{$disableActions}>WAL Checkpoint (TRUNCATE)</button>
</form>

<form method="post" action="{$e($baseUrl . '/vacuum')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost"{$disableActions}>VACUUM &amp; PRAGMA optimize Çalıştır</button>
</form>

<form method="post" action="{$e($baseUrl . '/optimize')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost">Sorgu Planlayıcıyı Optimize Et</button>
</form>

<form method="post" action="{$e($baseUrl . '/integrity')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost">Bütünlük Testi (integrity_check)</button>
</form>

<a href="{$e($baseUrl . '/export-sqlite')}" class="btn btn-ghost">Tutarlı Tek Dosya İndir (.sqlite)</a>
</div>
</article>
</section>
HTML;

        $content = $this->schemaCard($baseUrl, $csrf) . $content;

        return $this->view->render('Veritabanı (SQLite WAL)', $content, $user, [
            'activeNav' => 'database',
        ]);
    }

    public function checkpoint(Request $request): Response
    {
        $mode = strtoupper(trim((string) ($request->input('mode') ?? 'TRUNCATE')));

        try {
            $result = $this->sqlite->checkpoint($mode);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'sqlite.checkpoint', 'database', null, $result, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => $result['ok'], 'checkpoint' => $result]);
            }

            $this->session->flash(
                $result['ok'] ? 'success' : 'warning',
                sprintf(
                    'WAL Checkpoint (%s) tamamlandı: %d/%d frame işlendi (WAL %s → %s).',
                    $result['mode'],
                    $result['checkpointed_frames'],
                    $result['log_frames'],
                    SqliteManager::formatBytes($result['wal_size_before']),
                    SqliteManager::formatBytes($result['wal_size_after']),
                ),
            );
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'WAL Checkpoint başarısız: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/database', HttpStatus::SEE_OTHER);
    }

    public function vacuum(Request $request): Response
    {
        try {
            $result = $this->sqlite->vacuum();
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'sqlite.vacuum', 'database', null, $result, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'vacuum' => $result]);
            }

            $this->session->flash(
                'success',
                sprintf(
                    'VACUUM tamamlandı (%.1f ms): %s → %s (%s kazanıldı).',
                    $result['duration_ms'],
                    SqliteManager::formatBytes($result['size_before']),
                    SqliteManager::formatBytes($result['size_after']),
                    SqliteManager::formatBytes($result['reclaimed_bytes']),
                ),
            );
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'VACUUM başarısız: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/database', HttpStatus::SEE_OTHER);
    }

    public function optimize(Request $request): Response
    {
        try {
            $result = $this->sqlite->optimize(true);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'sqlite.optimize', 'database', null, $result, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'optimize' => $result]);
            }

            $this->session->flash(
                'success',
                sprintf('ANALYZE ve PRAGMA optimize başarıyla çalıştırıldı (%.1f ms).', $result['duration_ms']),
            );
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Optimize başarısız: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/database', HttpStatus::SEE_OTHER);
    }

    public function integrity(Request $request): Response
    {
        try {
            $result = $this->sqlite->integrityCheck(full: true);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'sqlite.integrity_check', 'database', null, $result, $request->ip);

            if ($request->wantsJson) {
                return Response::json($result, $result['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY);
            }

            if ($result['ok']) {
                $this->session->flash('success', 'SQLite bütünlük doğrulaması (PRAGMA integrity_check) temiz: ok.');
            } else {
                $this->session->flash('error', 'SQLite bütünlük hatası: ' . implode(' | ', $result['messages']));
            }
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Bütünlük testi çalıştırılamadı: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/database', HttpStatus::SEE_OTHER);
    }

    public function exportSqlite(Request $request): Response
    {
        if (!$this->sqlite->isSqlite) {
            return Response::error(
                HttpStatus::UNPROCESSABLE_ENTITY,
                'Tek dosya .sqlite dışa aktarma yalnızca SQLite sürücüsünde kullanılabilir.',
                $request->wantsJson,
            );
        }

        $tmpFile = sys_get_temp_dir() . '/hb_snapshot_' . bin2hex(random_bytes(8)) . '.sqlite';

        try {
            $snap = $this->sqlite->createConsistentSnapshot($tmpFile);
            $bytes = @file_get_contents($tmpFile);
            if (!is_string($bytes)) {
                return Response::error(HttpStatus::INTERNAL_SERVER_ERROR, 'Snapshot dosyası okunamadı.', $request->wantsJson);
            }

            $filename = 'hiderblog-snapshot-' . gmdate('Ymd-His') . '.sqlite';
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'sqlite.export_snapshot', 'database', null, [
                'filename' => $filename,
                'size_bytes' => $snap['size_bytes'],
            ], $request->ip);

            return (new Response($bytes, HttpStatus::OK, [
                'Content-Type' => 'application/vnd.sqlite3',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Content-Length' => (string) strlen($bytes),
            ]))->withNoCache();
        } catch (Throwable $e) {
            return Response::error(HttpStatus::INTERNAL_SERVER_ERROR, 'Snapshot oluşturulamadı: ' . $e->getMessage(), $request->wantsJson);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }
}
