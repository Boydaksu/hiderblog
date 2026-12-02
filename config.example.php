<?php

declare(strict_types=1);

/**
 * Reference configuration template.
 * During installation, install.php generates config.php from this structure.
 */
return [
    'app' => [
        'name' => 'HiderBlog',
        'env' => 'production',
        'debug' => false,
        'url' => 'https://example.com',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'locales' => ['tr', 'en'],
    ],
    'db' => [
        'driver' => 'sqlite', // 'sqlite' (zero-config WAL) or 'mysql'
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'hiderblog',
        'username' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'sqlite_path' => __DIR__ . '/storage/database.sqlite',
        'sqlite' => [
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'busy_timeout' => 5000,
            'cache_size' => -16384,
            'temp_store' => 'MEMORY',
            'foreign_keys' => true,
            'wal_autocheckpoint' => 1000,
        ],
    ],
    'cache' => [
        'enabled' => true,
        'page_ttl' => 3600,
        'litespeed_enabled' => true,
        'litespeed_ttl' => 3600,
        'public_mirror' => false, // Statik disk aynası kapalı: önbellek PHP CachePolicy üzerinden sunulur
    ],
    'safety' => [
        'allow_unsigned_updates' => false,       // ST95 R00.03: re-enable in R02.04 (SEC-08) after Ed25519 manifest signing
        'allow_locked_private_exports' => false, // ST95 R00.03: re-enable in R01.03 (SEC-03) after unified ContentAccessPolicy
        'allow_raw_html_preview' => false,       // ST95 R01.01 (SEC-01): verified safe with HtmlSanitizer; set true to enable raw HTML admin preview
        'allow_outbound_http' => false,          // ST95 R00.03: re-enable in R01.04 (SEC-04) after SafeHttpClient SSRF protection
        'allow_unverified_plugins' => false,     // ST95 R01.07 (SEC-15): stays false (trusted-PHP model) until R07 signed plugin contract
        'allow_outbound_dispatches' => false,    // true yapılmadıkça HİÇBİR e-posta gitmez (şifre sıfırlama, bülten, iletişim bildirimi); canlıda açın
    ],
    'security' => [
        'admin_path' => 'yonetim-x9k2',
        'app_key' => '',
        'app_key_id' => 'k1',                   // ST95 R01.05 (SEC-12): active SecretVault master key ID
        'previous_app_keys' => [],              // ST95 R01.05 (SEC-12): map of legacy ['k0' => '...'] keys during rotation
        'trusted_proxies' => [],
        'allowed_hosts' => [],                  // ST95 R01.06 (SEC-10): trusted Host allowlist (e.g. ['example.com', '*.example.com'])
        'force_https' => false,
        'force_https_admin' => null,            // ST95 R01.06 (SEC-10): null enforces HTTPS for non-loopback production admin routes
        'csp_mode' => 'enforce',                // ST95 R01.06 (SEC-10): 'enforce' | 'report-only' | 'off'
        'csp_report_uri' => '',
        'csp' => null,
        'x_frame_options' => 'SAMEORIGIN',
        'hsts_enabled' => null,                 // ST95 R01.06 (SEC-10): null follows force_https; set bool explicitly
        'hsts_max_age' => 31536000,
        'hsts_include_subdomains' => false,     // ST95 R01.06 (SEC-10): opt-in explicitly before adding includeSubDomains
        'allow_private_outbound' => false,      // ST95 R01.04 (SEC-04): true allows admin-configured private network endpoints
        'plugin_boot_timeout_ms' => 2000,       // ST95 R01.07 (SEC-15): slow/stalled plugin boot budget before Panic Shield quarantine
        'audit_sink_path' => '',                // ST95 R01.07 (DATA-09): optional external append-only JSONL audit sink path
    ],
    'session' => [
        'name' => 'hb_session',
        'lifetime' => 7200,
        'same_site' => 'Strict',
        'http_only' => true,
    ],
    'seo' => [
        'markdown_endpoint' => true,
        'llms_txt' => true,
        'indexnow_key' => '',
    ],
    // Modüller config üzerinden sabitlenmediği sürece Genel Ayarlar -> Modüller panelinden açılıp kapatılabilir.
    'modules' => [
        // İsteğe bağlı modüller (varsayılan: true)
        // 'ads' => true,
        // 'affiliate' => true,
        // 'newsletter' => true,
        // 'wp_import' => true,
        // 'analytics' => true,
        // Dondurulmuş / geliştirme modülleri (varsayılan: false)
        // 'ai' => false,
        // 'api' => false,
        // 'webhooks' => false,
        // 'updater' => false,
        // 'plugins' => false,
        // 'paywall' => false,
        // 's3' => false,
        // 'og_image' => false,
        // 'speculation' => false,
        // 'decay' => false,
    ],
];
