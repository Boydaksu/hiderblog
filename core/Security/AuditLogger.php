<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use Core\Database;
use Core\Enums\DatabaseDriver;
use Core\Event;
use Core\Request;
use Core\Support\TurkishFold;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Enterprise Audit Log service.
 *
 * Security & Integrity Model:
 *  - Enforce application-level append-only behavior: exposes INSERT (`record`) and retention pruning (`purgeExpired`) only; no update API exists.
 *  - NOT forensically immutable against attackers holding shared DB credentials; configure `security.audit_sink_path` for external append-only JSONL mirroring.
 *  - Automatically scrubs sensitive credentials (`SecretVault::sanitizeForLog` + inline pattern redaction) and binds per-request `correlation_id`.
 */
final class AuditLogger
{
    public const string SETTING_RETENTION_DAYS = 'security_audit_retention_days';

    public const int DEFAULT_RETENTION_DAYS = 90;

    /** Canonical critical event catalog that must always be audited. */
    public const array COVERAGE_CATALOG = [
        'auth.login',
        'auth.login_2fa',
        'auth.login_failed',
        'auth.2fa_failed',
        'auth.logout',
        'auth.password_reset_requested',
        'auth.password_reset_completed',
        'security.2fa_enabled',
        'security.2fa_disabled',
        'security.2fa_recovery_regenerated',
        'security.sessions_revoked_all',
        'security.integrity_baseline_updated',
        'security.headers_updated',
        'security.audit_retention_updated',
        'security.audit_purged',
        'security.audit_exported',
        'user.role_updated',
        'api_token.create',
        'api_token.revoke',
        'api_token.delete',
        'backup.create',
        'backup.download',
        'backup.delete',
        'post.restore',
        'post.restore_revision',
        'post.delete',
        'page.delete',
        'updater.apply',
        'updater.apply_failed',
        'plugin.activate',
        'plugin.activation_rolled_back',
        'plugin.deactivate',
        'plugin.isolated',
        'plugin.safe_mode_toggled',
        'plugin.panic_dismissed',
        'api.post.create',
        'api.post.update',
        'api.post.trash',
        'api.post.delete',
    ];

    public private(set) string $correlationId = '';

    public int $retentionDays {
        get => $this->loadRetentionDays();
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {}

    public function bindRequest(Request $request): void
    {
        $this->bindCorrelationId($request->correlationId);
    }

    public function bindCorrelationId(string $correlationId): void
    {
        $clean = trim($correlationId);
        if (preg_match('/\A[a-zA-Z0-9._-]{8,64}\z/', $clean) === 1) {
            $this->correlationId = $clean;
        }
    }

    public function activeCorrelationId(?string $override = null): string
    {
        if ($override !== null && preg_match('/\A[a-zA-Z0-9._-]{8,64}\z/', trim($override)) === 1) {
            return trim($override);
        }

        if ($this->correlationId !== '') {
            return $this->correlationId;
        }

        $this->correlationId = bin2hex(random_bytes(12));

        return $this->correlationId;
    }

    /**
     * Explicit append-only & non-WORM security boundary metadata.
     *
     * @return array{
     *     append_only_policy: bool,
     *     forensic_immutable: bool,
     *     statement: string,
     *     retention_days: int,
     *     external_sink_enabled: bool,
     *     coverage_events: list<string>
     * }
     */
    public function policyMetadata(): array
    {
        return [
            'append_only_policy' => true,
            'forensic_immutable' => false,
            'statement' => 'Uygulama katmanında yalnızca ekleme (append-only) politikası uygulanır; ancak audit_logs aynı veritabanı yetkileriyle tutulduğundan adli açıdan değiştirilemez (WORM) kabul edilmez. İleri bütünlük için harici JSONL sink (security.audit_sink_path) kullanılabilir.',
            'retention_days' => $this->retentionDays,
            'external_sink_enabled' => trim($this->config->string('security.audit_sink_path', '')) !== '',
            'coverage_events' => self::COVERAGE_CATALOG,
        ];
    }

    /**
     * Recursively masks sensitive keys and inline secret/credential strings before audit persistence or export.
     *
     * @param array<mixed> $details
     * @return array<mixed>
     */
    public static function sanitizeDetails(array $details): array
    {
        $keySanitized = SecretVault::sanitizeForLog($details);

        return self::scrubInlineSecrets($keySanitized);
    }

    /**
     * Writes an append-only, secret-redacted, correlation-tagged audit trail entry
     * without throwing if DB is unavailable.
     *
     * @param array<string, mixed> $details
     */
    public function record(
        ?int $userId,
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        array $details = [],
        string $ipAddress = '0.0.0.0',
        ?string $correlationId = null,
    ): void {
        $cleanAction = substr(trim($action), 0, 100);
        if ($cleanAction === '') {
            return;
        }

        $corr = $this->activeCorrelationId($correlationId);
        $safeDetails = self::sanitizeDetails($details);
        $createdAt = gmdate('Y-m-d H:i:s');
        $cleanEntity = $entityType !== null ? substr(trim($entityType), 0, 50) : null;
        $cleanIp = substr(trim($ipAddress) !== '' ? trim($ipAddress) : '0.0.0.0', 0, 45);

        try {
            $json = json_encode($safeDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $json = '{}';
        }

        $rowPayload = [
            'user_id' => $userId,
            'action' => $cleanAction,
            'entity_type' => $cleanEntity,
            'entity_id' => $entityId,
            'correlation_id' => $corr,
            'details' => $json,
            'ip_address' => $cleanIp,
            'created_at' => $createdAt,
        ];

        try {
            $this->db->insert('audit_logs', $rowPayload);
        } catch (Throwable) {
            // Legacy fallback when older SQLite/MySQL schema lacks correlation_id column yet
            try {
                $fallbackDetails = $safeDetails;
                $fallbackDetails['_correlation_id'] = $corr;
                unset($rowPayload['correlation_id']);
                $rowPayload['details'] = json_encode($fallbackDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                $this->db->insert('audit_logs', $rowPayload);
            } catch (Throwable) {
                // Audit logging must remain non-blocking.
            }
        }

        $eventRecord = [
            'user_id' => $userId,
            'action' => $cleanAction,
            'entity_type' => $cleanEntity,
            'entity_id' => $entityId,
            'correlation_id' => $corr,
            'details' => $safeDetails,
            'ip_address' => $cleanIp,
            'created_at' => $createdAt,
        ];

        $this->appendToExternalSink($eventRecord);

        try {
            Event::dispatch('audit.recorded', $eventRecord);
        } catch (Throwable) {
            // Never let downstream observers break callers.
        }
    }

    /**
     * Maps an internal audit action identifier to human-readable Turkish metadata.
     *
     * @return array{label: string, category: string, severity: string}
     */
    public function describe(string $action): array
    {
        $exact = match ($action) {
            'auth.login', 'auth.login_success' => ['label' => 'Yönetici Girişi', 'category' => 'Kimlik', 'severity' => 'info'],
            'auth.login_2fa' => ['label' => '2FA ile Yönetici Girişi', 'category' => 'Kimlik', 'severity' => 'info'],
            'auth.login_failed' => ['label' => 'Başarısız Giriş Denemesi', 'category' => 'Kimlik', 'severity' => 'warning'],
            'auth.2fa_failed' => ['label' => 'Başarısız 2FA Kodu', 'category' => 'Kimlik', 'severity' => 'warning'],
            'auth.logout' => ['label' => 'Oturum Kapatıldı', 'category' => 'Kimlik', 'severity' => 'info'],
            'post.create' => ['label' => 'Yazı Oluşturuldu', 'category' => 'İçerik', 'severity' => 'info'],
            'post.update' => ['label' => 'Yazı Güncellendi', 'category' => 'İçerik', 'severity' => 'info'],
            'post.trash' => ['label' => 'Yazı Çöpe Taşındı', 'category' => 'İçerik', 'severity' => 'warning'],
            'post.restore' => ['label' => 'Yazı Çöpten Geri Alındı', 'category' => 'İçerik', 'severity' => 'info'],
            'post.restore_revision' => ['label' => 'Yazı Revizyonu Geri Yüklendi', 'category' => 'İçerik', 'severity' => 'info'],
            'post.delete' => ['label' => 'Yazı Kalıcı Silindi', 'category' => 'İçerik', 'severity' => 'critical'],
            'post.mark_refreshed' => ['label' => 'Yazı Tazelenmiş İşaretlendi', 'category' => 'İçerik', 'severity' => 'info'],
            'page.create' => ['label' => 'Sayfa Oluşturuldu', 'category' => 'İçerik', 'severity' => 'info'],
            'page.update' => ['label' => 'Sayfa Güncellendi', 'category' => 'İçerik', 'severity' => 'info'],
            'page.trash' => ['label' => 'Sayfa Çöpe Taşındı', 'category' => 'İçerik', 'severity' => 'warning'],
            'page.restore' => ['label' => 'Sayfa Çöpten Geri Alındı', 'category' => 'İçerik', 'severity' => 'info'],
            'page.delete' => ['label' => 'Sayfa Kalıcı Silindi', 'category' => 'İçerik', 'severity' => 'critical'],
            'taxonomy.create' => ['label' => 'Kategori/Etiket Eklendi', 'category' => 'İçerik', 'severity' => 'info'],
            'taxonomy.update' => ['label' => 'Kategori/Etiket Güncellendi', 'category' => 'İçerik', 'severity' => 'info'],
            'taxonomy.delete' => ['label' => 'Kategori/Etiket Silindi', 'category' => 'İçerik', 'severity' => 'warning'],
            'series.create' => ['label' => 'Yazı Serisi Oluşturuldu', 'category' => 'İçerik', 'severity' => 'info'],
            'series.update' => ['label' => 'Yazı Serisi Güncellendi', 'category' => 'İçerik', 'severity' => 'info'],
            'series.delete' => ['label' => 'Yazı Serisi Silindi', 'category' => 'İçerik', 'severity' => 'warning'],
            'comment.status_changed' => ['label' => 'Yorum Durumu Değiştirildi', 'category' => 'Etkileşim', 'severity' => 'info'],
            'comment.delete' => ['label' => 'Yorum Silindi', 'category' => 'Etkileşim', 'severity' => 'warning'],
            'comment.settings' => ['label' => 'Yorum Anti-Spam Ayarları Güncellendi', 'category' => 'Ayarlar', 'severity' => 'warning'],
            'media.upload' => ['label' => 'Medya Yüklendi', 'category' => 'Medya', 'severity' => 'info'],
            'media.delete' => ['label' => 'Medya Silindi', 'category' => 'Medya', 'severity' => 'warning'],
            'media.storage_settings' => ['label' => 'S3/R2 Depolama Ayarları Güncellendi', 'category' => 'Medya', 'severity' => 'warning'],
            'media.storage_offload' => ['label' => 'Medya Buluta Aktarıldı', 'category' => 'Medya', 'severity' => 'info'],
            'media.orphans_purged' => ['label' => 'Yetim Medya Dosyaları Silindi', 'category' => 'Medya', 'severity' => 'critical'],
            'plugin.activate' => ['label' => 'Eklenti Etkinleştirildi', 'category' => 'Sistem', 'severity' => 'warning'],
            'plugin.activation_rolled_back' => ['label' => 'Eklenti Aktivasyonu Geri Alındı', 'category' => 'Sistem', 'severity' => 'critical'],
            'plugin.deactivate' => ['label' => 'Eklenti Devre Dışı Bırakıldı', 'category' => 'Sistem', 'severity' => 'warning'],
            'plugin.isolated' => ['label' => 'Eklenti Panic Shield ile Karantinaya Alındı', 'category' => 'Güvenlik', 'severity' => 'critical'],
            'plugin.safe_mode_toggled' => ['label' => 'Acil Safe Mode Durumu Değiştirildi', 'category' => 'Güvenlik', 'severity' => 'critical'],
            'plugin.panic_dismissed' => ['label' => 'Panic Shield Uyarısı Kapatıldı', 'category' => 'Sistem', 'severity' => 'info'],
            'theme.activate' => ['label' => 'Aktif Tema Değiştirildi', 'category' => 'Sistem', 'severity' => 'warning'],
            'user.role_updated' => ['label' => 'Kullanıcı Rolü Güncellendi', 'category' => 'Güvenlik', 'severity' => 'critical'],
            'security.2fa_enabled' => ['label' => 'TOTP 2FA Etkinleştirildi', 'category' => 'Güvenlik', 'severity' => 'info'],
            'security.2fa_disabled' => ['label' => 'TOTP 2FA Devre Dışı Bırakıldı', 'category' => 'Güvenlik', 'severity' => 'critical'],
            'security.2fa_recovery_regenerated' => ['label' => '2FA Kurtarma Kodları Yenilendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'security.sessions_revoked_all' => ['label' => 'Tüm Aktif Oturumlar İptal Edildi', 'category' => 'Güvenlik', 'severity' => 'critical'],
            'auth.password_reset_requested' => ['label' => 'Şifre Sıfırlama Talebi', 'category' => 'Kimlik', 'severity' => 'warning'],
            'auth.password_reset_completed' => ['label' => 'Şifre Sıfırlama Tamamlandı', 'category' => 'Kimlik', 'severity' => 'critical'],
            'security.integrity_baseline_updated' => ['label' => 'Çekirdek Bütünlük Referansı Güncellendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'security.headers_updated' => ['label' => 'Güvenlik Başlıkları (CSP/HSTS) Güncellendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'security.audit_retention_updated' => ['label' => 'Denetim Günlüğü Saklama Süresi Güncellendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'security.audit_purged' => ['label' => 'Eski Denetim Kayıtları Temizlendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'maintenance.toggle' => ['label' => 'Bakım Modu (503) Değiştirildi', 'category' => 'Sistem', 'severity' => 'warning'],
            'maintenance.settings' => ['label' => 'Bakım Modu Ayarları Güncellendi', 'category' => 'Ayarlar', 'severity' => 'warning'],
            'maintenance.preview_created' => ['label' => 'Gizli Önizleme Tokenı Oluşturuldu', 'category' => 'Güvenlik', 'severity' => 'info'],
            'maintenance.preview_revoked' => ['label' => 'Gizli Önizleme Tokenları İptal Edildi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'updater.apply' => ['label' => 'Çekirdek Güncellemesi Uygulandı', 'category' => 'Sistem', 'severity' => 'critical'],
            'updater.apply_failed' => ['label' => 'Çekirdek Güncellemesi Başarısız', 'category' => 'Sistem', 'severity' => 'critical'],
            'api_token.create' => ['label' => 'REST API Token Oluşturuldu', 'category' => 'API', 'severity' => 'warning'],
            'api_token.revoke' => ['label' => 'REST API Token İptal Edildi', 'category' => 'API', 'severity' => 'warning'],
            'api_token.delete' => ['label' => 'REST API Token Kalıcı Silindi', 'category' => 'API', 'severity' => 'critical'],
            'backup.create' => ['label' => 'Tam Yedek Oluşturuldu', 'category' => 'Yedekleme', 'severity' => 'info'],
            'backup.download' => ['label' => 'Yedek Arşivi İndirildi', 'category' => 'Yedekleme', 'severity' => 'warning'],
            'backup.delete' => ['label' => 'Yedek Arşivi Silindi', 'category' => 'Yedekleme', 'severity' => 'critical'],
            'cache.purge_all' => ['label' => 'Tüm Önbellek Temizlendi', 'category' => 'Sistem', 'severity' => 'info'],
            'cron.rotate_token' => ['label' => 'Cron Webhook Tokenı Yenilendi', 'category' => 'Güvenlik', 'severity' => 'warning'],
            'migration.wordpress_wxr' => ['label' => 'WordPress WXR İçe Aktarımı', 'category' => 'Sistem', 'severity' => 'warning'],
            default => null,
        };

        if ($exact !== null) {
            return $exact;
        }

        $prefix = explode('.', $action, 2)[0];
        $category = match ($prefix) {
            'auth' => 'Kimlik',
            'security' => 'Güvenlik',
            'post', 'page', 'taxonomy', 'series' => 'İçerik',
            'media' => 'Medya',
            'seo' => 'SEO & GEO',
            'ads', 'affiliate', 'paywall' => 'Gelir Motoru',
            'ai', 'newsletter', 'webhook' => 'Otomasyon',
            'plugin', 'theme', 'updater', 'maintenance', 'cron', 'cache', 'migration' => 'Sistem',
            'sqlite', 'database' => 'Veritabanı',
            'backup' => 'Yedekleme',
            'api', 'api_token' => 'API',
            'comment' => 'Etkileşim',
            default => 'Genel',
        };

        $severity = match (true) {
            str_contains($action, 'delete') || str_contains($action, 'purge') || str_contains($action, 'disable') || str_contains($action, 'vacuum') => 'critical',
            str_contains($action, 'failed') || str_contains($action, 'settings') || str_contains($action, 'rotate') || str_contains($action, 'toggle') || str_contains($action, 'create') => 'warning',
            default => 'info',
        };

        return [
            'label' => $action,
            'category' => $category,
            'severity' => $severity,
        ];
    }

    /**
     * Queries `audit_logs` with portable filters, summary metrics, and pagination.
     *
     * @param array<string, mixed> $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     per_page: int,
     *     total_pages: int,
     *     summary: array{total_all: int, last_24h: int, failed_logins_24h: int, critical_7d: int},
     *     distinct_actions: list<string>,
     *     distinct_entities: list<string>,
     *     users: list<array{id: int, username: string, display_name: string}>
     * }
     */
    public function query(array $filters = [], int $page = 1, int $perPage = 40): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));

        [$whereSql, $params] = $this->buildWhere($filters);

        $countSql = 'SELECT COUNT(*) AS cnt FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id' . $whereSql;
        $countRow = $this->db->fetchOne($countSql, $params);
        $total = (int) ($countRow['cnt'] ?? 0);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $dataSql = 'SELECT a.*, u.username AS actor_username, u.display_name AS actor_display_name, u.role AS actor_role '
            . 'FROM audit_logs a '
            . 'LEFT JOIN users u ON u.id = a.user_id'
            . $whereSql
            . ' ORDER BY a.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;

        $rows = $this->db->fetchAll($dataSql, $params);
        $items = [];

        foreach ($rows as $row) {
            $action = (string) ($row['action'] ?? '');
            $meta = $this->describe($action);
            $rawDetails = (string) ($row['details'] ?? '');
            $decoded = [];
            if ($rawDetails !== '') {
                $parsed = json_decode($rawDetails, true);
                if (is_array($parsed)) {
                    $decoded = self::sanitizeDetails($parsed);
                }
            }
            $corrId = (string) ($row['correlation_id'] ?? ($decoded['_correlation_id'] ?? ''));
            $safeJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'actor_username' => $row['actor_username'] !== null ? (string) $row['actor_username'] : null,
                'actor_display_name' => $row['actor_display_name'] !== null ? (string) $row['actor_display_name'] : null,
                'actor_role' => $row['actor_role'] !== null ? (string) $row['actor_role'] : null,
                'action' => $action,
                'label' => $meta['label'],
                'category' => $meta['category'],
                'severity' => $meta['severity'],
                'entity_type' => $row['entity_type'] !== null ? (string) $row['entity_type'] : null,
                'entity_id' => $row['entity_id'] !== null ? (int) $row['entity_id'] : null,
                'correlation_id' => $corrId,
                'details' => $decoded,
                'details_json' => $safeJson,
                'ip_address' => (string) ($row['ip_address'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'summary' => $this->summaryStats(),
            'distinct_actions' => $this->distinctColumnValues('action'),
            'distinct_entities' => $this->distinctColumnValues('entity_type'),
            'users' => $this->actorList(),
        ];
    }

    /**
     * Generates a CSV export (with formula-injection hardening) for the active filters.
     *
     * @param array<string, mixed> $filters
     */
    public function exportCsv(array $filters = [], int $limit = 2000): string
    {
        $result = $this->query($filters, 1, max(1, min(5000, $limit)));

        $fh = fopen('php://temp', 'w+b');
        if ($fh === false) {
            return '';
        }

        // UTF-8 BOM for spreadsheet compatibility
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['ID', 'Tarih (UTC)', 'Correlation ID', 'Kullanıcı', 'Rol', 'Aksiyon', 'Açıklama', 'Önem', 'Varlık Türü', 'Varlık ID', 'IP Adresi', 'Detaylar'], ',', '"', '');

        foreach ($result['items'] as $item) {
            $actor = $item['actor_display_name'] !== null
                ? ($item['actor_display_name'] . ' (@' . $item['actor_username'] . ')')
                : ($item['user_id'] !== null ? 'Kullanıcı #' . $item['user_id'] : 'Sistem / Misafir');

            fputcsv($fh, [
                (string) $item['id'],
                self::csvSafeCell((string) $item['created_at']),
                self::csvSafeCell((string) ($item['correlation_id'] ?? '')),
                self::csvSafeCell($actor),
                self::csvSafeCell((string) ($item['actor_role'] ?? '-')),
                self::csvSafeCell((string) $item['action']),
                self::csvSafeCell((string) $item['label']),
                self::csvSafeCell((string) $item['severity']),
                self::csvSafeCell((string) ($item['entity_type'] ?? '')),
                $item['entity_id'] !== null ? (string) $item['entity_id'] : '',
                self::csvSafeCell((string) $item['ip_address']),
                self::csvSafeCell((string) $item['details_json']),
            ], ',', '"', '');
        }

        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return is_string($csv) ? $csv : '';
    }

    /**
     * Generates a JSON export for the active filters.
     *
     * @param array<string, mixed> $filters
     */
    public function exportJson(array $filters = [], int $limit = 2000): string
    {
        $result = $this->query($filters, 1, max(1, min(5000, $limit)));

        return json_encode([
            'exported_at' => gmdate('c'),
            'site_url' => $this->config->baseUrl,
            'total_matched' => $result['total'],
            'count' => count($result['items']),
            'items' => $result['items'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
    }

    public function saveRetentionDays(int $days): int
    {
        if ($days < 0 || $days > 3650) {
            throw new InvalidArgumentException('Saklama süresi 0 (sınırsız) ile 3650 gün arasında olmalıdır.');
        }

        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::SETTING_RETENTION_DAYS,
                'setting_value' => (string) $days,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        return $days;
    }

    /**
     * Deletes audit log entries older than the configured retention period (`0` disables pruning).
     */
    public function purgeExpired(?int $daysOverride = null): int
    {
        $days = $daysOverride ?? $this->retentionDays;
        if ($days <= 0) {
            return 0;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

        return $this->db->execute('DELETE FROM audit_logs WHERE created_at < ?', [$cutoff]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildWhere(array $filters): array
    {
        $clauses = [];
        $params = [];

        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $clauses[] = 'a.action = ?';
            $params[] = $action;
        }

        $prefix = trim((string) ($filters['prefix'] ?? ''));
        if ($prefix !== '') {
            $prefixes = array_values(array_filter(array_map('trim', explode(',', $prefix)), static fn(string $p): bool => $p !== ''));
            if ($prefixes !== []) {
                $sub = [];
                foreach ($prefixes as $pfx) {
                    $cleanPfx = preg_replace('/[^a-zA-Z0-9_]/', '', $pfx) ?? '';
                    if ($cleanPfx !== '') {
                        $sub[] = "a.action LIKE ? ESCAPE '!'";
                        $params[] = TurkishFold::escapeLike($cleanPfx . '.') . '%';
                    }
                }
                if ($sub !== []) {
                    $clauses[] = '(' . implode(' OR ', $sub) . ')';
                }
            }
        }

        $entityType = trim((string) ($filters['entity_type'] ?? ''));
        if ($entityType !== '') {
            $clauses[] = 'a.entity_type = ?';
            $params[] = $entityType;
        }

        $userFilter = trim((string) ($filters['user_id'] ?? ''));
        if ($userFilter === 'system') {
            $clauses[] = 'a.user_id IS NULL';
        } elseif ($userFilter !== '' && ctype_digit($userFilter)) {
            $clauses[] = 'a.user_id = ?';
            $params[] = (int) $userFilter;
        }

        $ip = trim((string) ($filters['ip'] ?? ''));
        if ($ip !== '') {
            $clauses[] = "a.ip_address LIKE ? ESCAPE '!'";
            $params[] = TurkishFold::escapeLike($ip) . '%';
        }

        $correlationFilter = trim((string) ($filters['correlation_id'] ?? ''));
        if ($correlationFilter !== '') {
            $clauses[] = "COALESCE(a.correlation_id, '') = ?";
            $params[] = $correlationFilter;
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $clauses[] = 'a.created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
            $clauses[] = 'a.created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $detailsExpr = $this->db->driver === DatabaseDriver::MYSQL
                ? "COALESCE(CAST(a.details AS CHAR), '')"
                : "COALESCE(a.details, '')";
            [$match, $matchParams] = $this->db->containsAnySql([
                'a.action',
                "COALESCE(a.entity_type, '')",
                'a.ip_address',
                $detailsExpr,
                "COALESCE(u.username, '')",
                "COALESCE(u.display_name, '')",
            ], $q);
            $clauses[] = $match;
            array_push($params, ...$matchParams);
        }

        $whereSql = $clauses !== [] ? (' WHERE ' . implode(' AND ', $clauses)) : '';

        return [$whereSql, $params];
    }

    /**
     * @return array{total_all: int, last_24h: int, failed_logins_24h: int, critical_7d: int}
     */
    private function summaryStats(): array
    {
        $since24h = gmdate('Y-m-d H:i:s', time() - 86400);
        $since7d = gmdate('Y-m-d H:i:s', time() - (7 * 86400));

        $totalAll = (int) (($this->db->fetchOne('SELECT COUNT(*) AS c FROM audit_logs')['c'] ?? 0));
        $last24h = (int) (($this->db->fetchOne('SELECT COUNT(*) AS c FROM audit_logs WHERE created_at >= ?', [$since24h])['c'] ?? 0));
        $failed24h = (int) (($this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM audit_logs WHERE created_at >= ? AND action IN ('auth.login_failed', 'auth.2fa_failed')",
            [$since24h],
        )['c'] ?? 0));

        $rows7d = $this->db->fetchAll(
            'SELECT action FROM audit_logs WHERE created_at >= ? ORDER BY id DESC LIMIT 1000',
            [$since7d],
        );
        $critical7d = 0;
        foreach ($rows7d as $row) {
            if ($this->describe((string) ($row['action'] ?? ''))['severity'] === 'critical') {
                $critical7d++;
            }
        }

        return [
            'total_all' => $totalAll,
            'last_24h' => $last24h,
            'failed_logins_24h' => $failed24h,
            'critical_7d' => $critical7d,
        ];
    }

    /**
     * @return list<string>
     */
    private function distinctColumnValues(string $column): array
    {
        $col = match ($column) {
            'action' => 'action',
            'entity_type' => 'entity_type',
            default => throw new InvalidArgumentException('Unsupported audit column'),
        };

        $rows = $this->db->fetchAll(
            "SELECT DISTINCT {$col} AS val FROM audit_logs WHERE {$col} IS NOT NULL AND {$col} <> '' ORDER BY {$col} ASC LIMIT 120",
        );

        $out = [];
        foreach ($rows as $row) {
            $val = (string) ($row['val'] ?? '');
            if ($val !== '') {
                $out[] = $val;
            }
        }

        return $out;
    }

    /**
     * @return list<array{id: int, username: string, display_name: string}>
     */
    private function actorList(): array
    {
        $rows = $this->db->fetchAll('SELECT id, username, display_name FROM users ORDER BY id ASC');
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'username' => (string) ($row['username'] ?? ''),
                'display_name' => (string) ($row['display_name'] ?? ''),
            ];
        }

        return $out;
    }

    private function loadRetentionDays(): int
    {
        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', self::SETTING_RETENTION_DAYS)
                ->value('setting_value');
            if ($raw !== null && is_numeric($raw)) {
                return max(0, min(3650, (int) $raw));
            }
        } catch (Throwable) {
            // Default fallback.
        }

        return self::DEFAULT_RETENTION_DAYS;
    }

    private static function csvSafeCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function scrubInlineSecrets(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $out[$key] = self::scrubInlineSecrets($value);
            } elseif (is_string($value)) {
                $out[$key] = self::scrubStringValue($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function scrubStringValue(string $value): string
    {
        $patterns = [
            '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i' => 'Bearer [REDACTED]',
            '/\b(sk-[A-Za-z0-9\-_]{16,})\b/' => '[REDACTED]',
            '/\b(hb_live_[A-Za-z0-9\-_]{12,})\b/' => '[REDACTED]',
            '/\b((?:ghp|gho|ghu|ghs)_[A-Za-z0-9\-_]{16,})\b/' => '[REDACTED]',
            '/\b(github_pat_[A-Za-z0-9_]{16,})\b/' => '[REDACTED]',
            '/\b(AIza[0-9A-Za-z\-_]{20,})\b/' => '[REDACTED]',
            '/\b(AKIA[0-9A-Z]{16})\b/' => '[REDACTED]',
            '#([a-z][a-z0-9+.-]*://)([^:/@\s]+):([^/@\s]+)@#i' => '$1$2:[REDACTED]@',
        ];

        $masked = preg_replace(array_keys($patterns), array_values($patterns), $value);

        return is_string($masked) ? $masked : $value;
    }

    /**
     * Resolves and validates security.audit_sink_path, rejecting traversal, control chars,
     * stream wrappers, UNC shares, symlinks, and public webroot targets before appending JSONL.
     *
     * @param array<string, mixed> $record
     */
    private function appendToExternalSink(array $record): void
    {
        $rawPath = trim($this->config->string('security.audit_sink_path', ''));
        if ($rawPath === '' || preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1) {
            return;
        }

        $normPath = str_replace('\\', '/', $rawPath);
        if (
            str_starts_with($normPath, '//')
            || preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $normPath) === 1
            || preg_match('#(^|/)\.\.(?:/|$)#', $normPath) === 1
        ) {
            return;
        }

        $isAbsolute = str_starts_with($normPath, '/') || preg_match('/^[a-zA-Z]:\//', $normPath) === 1;
        $baseRoot = rtrim(str_replace('\\', '/', $this->config->basePath), '/');
        $target = $isAbsolute
            ? $normPath
            : $baseRoot . '/' . ltrim($normPath, '/');
        $normTarget = strtolower($target);

        $publicRoot = strtolower(rtrim(str_replace('\\', '/', $this->config->string('paths.public', $baseRoot . '/public')), '/'));
        if ($publicRoot !== '' && ($normTarget === $publicRoot || str_starts_with($normTarget, $publicRoot . '/'))) {
            return;
        }

        $dir = dirname($target);
        if (is_link($target) || is_link($dir)) {
            return;
        }

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($line)) {
            @file_put_contents($target, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            @chmod($target, 0640);
        }
    }
}
