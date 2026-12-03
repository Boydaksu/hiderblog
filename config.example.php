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
        'allow_unsigned_updates' => false,       // true: imzasız tek tık çekirdek güncellemesi (önerilmez)
        'allow_locked_private_exports' => false, // true: kilitli içerikler için Markdown/API çıktısı
        'allow_raw_html_preview' => false,       // true: panelde ham HTML önizlemesi (HtmlSanitizer'dan geçer)
        'allow_outbound_http' => false,          // true: dış HTTP istekleri (bağlantı taraması, uzak medya); SafeHttpClient ile
        'allow_unverified_plugins' => false,     // true: üçüncü parti eklentiler çalışır (sitenin PHP süreci içinde; yalnızca güvendiğiniz kod)
        'allow_outbound_dispatches' => false,    // true yapılmadıkça HİÇBİR e-posta gitmez (şifre sıfırlama, bülten, iletişim bildirimi); canlıda açın
    ],
    'security' => [
        'admin_path' => 'yonetim-x9k2',
        'app_key' => '',
        'app_key_id' => 'k1',                   // etkin ana anahtarın kimliği (anahtar değiştirirken artırın)
        'previous_app_keys' => [],              // eski anahtarlar ['k0' => '...']: değiştirme sırasında eski şifreli verileri açmak için
        'trusted_proxies' => [],                // veya ortam değişkeni: HIDERBLOG_TRUSTED_PROXIES (virgülle ayrılmış CIDR/IP)
        'allowed_hosts' => [],                  // izin verilen alan adları, ör. ['example.com', '*.example.com'] (kurulumda otomatik doldurulur; alt klasör kurulumu desteklenmez)
        'force_https' => false,
        'force_https_admin' => null,            // null: canlıda panel her zaman HTTPS ister (localhost hariç)
        'csp_mode' => 'enforce',                // 'enforce' | 'report-only' | 'off'
        'csp_report_uri' => '',
        'csp' => null,
        'x_frame_options' => 'SAMEORIGIN',
        'hsts_enabled' => null,                 // null: force_https ile aynı; true/false ile ayrıca belirleyebilirsiniz
        'hsts_max_age' => 31536000,
        'hsts_include_subdomains' => false,     // true: tüm alt alan adları da HTTPS ise
        'allow_private_outbound' => false,      // true: dış isteklerin özel ağ adreslerine gitmesine izin verir
        'plugin_boot_timeout_ms' => 2000,       // bu süreyi aşan eklenti karantinaya alınır (ms)
        'audit_sink_path' => '',                // isteğe bağlı: denetim kayıtlarının ayrıca yazılacağı JSONL dosyası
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
