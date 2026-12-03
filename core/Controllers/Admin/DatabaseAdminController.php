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

        $st = $this->schema->status();
        $pendingCount = count($st['pending']);
        $applied = implode(', ', $st['applied']) ?: ($st['adopt_legacy'] ? 'eski kurulum (kayıt yok)' : '-');
        $pending = implode(', ', $st['pending']) ?: '-';
        $problems = $st['problems'];
        $canMigrate = $pendingCount > 0 && $problems === [];

        return $this->view->template('database/schema-card', compact('applied', 'baseUrl', 'canMigrate', 'csrf', 'pending', 'pendingCount', 'problems'));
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

        $baseUrl = $this->config->adminPath . '/database';
        $csrf = $this->session->csrfToken;

        $stepupBanner = $this->view->stepupBanner($this->auth, $baseUrl, 'Şema güncellemesi (migrate) ve .sqlite indirme işlemleri için');

        if (!$this->sqlite->isSqlite) {
            $driver = strtoupper($this->db->driver->value);
            $version = (string) ($health['server_version'] ?? '');

            $schemaCard = $this->schemaCard($baseUrl, $csrf);
            $content = $stepupBanner . $this->view->template('database/index', compact('driver', 'schemaCard', 'version'));

            return $this->view->render('Veritabanı', $content, $user, [
                'activeNav' => 'database',
            ]);
        }

        $isWal = (bool) ($health['is_wal'] ?? false);
        $isMemory = (bool) ($health['is_memory'] ?? false);
        $writable = !empty($health['directory_writable']) && !empty($health['file_writable']);

        $fragPct = number_format((float) ($health['fragmentation_percent'] ?? 0.0), 2);
        $disableActions = $isMemory ? ' disabled' : '';

        $content = $this->view->template('database/index-2', compact('baseUrl', 'csrf', 'disableActions', 'fragPct', 'health', 'isMemory', 'isWal', 'writable'));

        $content = $stepupBanner . $this->schemaCard($baseUrl, $csrf) . $content;

        return $this->view->render('Veritabanı', $content, $user, [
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
        // The file holds password hashes and 2FA secrets: same re-authentication as a backup download.
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/database', 'Veritabanı dosyası indirme')) !== null) {
            return $blocked;
        }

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
