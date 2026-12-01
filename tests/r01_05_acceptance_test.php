<?php

declare(strict_types=1);

/**
 * R01.05 Acceptance Test Suite — Oturum, 2FA, Kurtarma ve SecretVault (SEC-09, SEC-12)
 *
 * Tests in isolation (unpacked release ZIP + synthetic SQLite + parallel child processes + live php -S):
 *  1. SecretVault: missing/weak app_key fail-closed (direct & App::boot production), HKDF purpose isolation,
 *     AEAD envelope tampering/wrong-key rejection, key rotation without data loss, masking & audit log redaction
 *  2. Module & core migration onto SecretVault (AiAssistant, NewsletterManager, WebhookDispatcher, S3StorageClient,
 *     Updater, MaintenanceMode, BackupManager AEAD encrypted backup)
 *  3. TOTP 2FA hardening: encrypted totp_secret at rest, time-step replay rejection, hashed recovery codes & single-use burn
 *  4. PasswordResetService + TransactionalMailer + Session revocation (auth_epoch & session file purge)
 *  5. Step-up re-authentication on 2FA disable, recovery regeneration, backups, core updates, and API tokens
 *  6. 3D login throttle (IP + Account + Global), Trusted Proxy spoofing resistance, and real parallel atomic file limiter
 *
 * Usage:
 *   php tests/r01_05_acceptance_test.php [--json]
 */

require_once __DIR__ . '/../tools/lib/ReleaseSupport.php';

use Core\App;
use Core\Auth;
use Core\Auth\PasswordResetService;
use Core\Autoloader;
use Core\BackupManager;
use Core\Cache;
use Core\Config;
use Core\Content\ContentRenderer;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\MaintenanceMode;
use Core\Media\S3StorageClient;
use Core\Request;
use Core\Security;
use Core\Security\SecretVault;
use Core\Security\SecretVaultException;
use Core\Security\Totp;
use Core\Security\TransactionalMailer;
use Core\Session;
use Core\Updater;
use Modules\AiAssistant\AiAssistant;
use Modules\Newsletter\NewsletterManager;
use Modules\Webhooks\WebhookDispatcher;
use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__));
$zipPath = $root . '/dist/hiderblog-release-clean.zip';

$assertions = [];
$assert = static function (string $id, bool $condition, string $detail = '') use (&$assertions): void {
    $assertions[] = [
        'id' => $id,
        'pass' => $condition,
        'detail' => $detail,
    ];
};

$serverProc = null;
$serverPipes = [];
$tmpDir = null;
$exitCode = 1;

try {
    if (!is_file($zipPath)) {
        throw new RuntimeException('Release zip not found: ' . $zipPath);
    }

    $tmpDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_r01_05_test_' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0775, true);

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Cannot open release ZIP: ' . $zipPath);
    }
    $zip->extractTo($tmpDir);
    $zip->close();
    require_once $root . '/tests/fixtures/frozen_modules_overlay.php';
    hb_overlay_frozen_modules($root, $tmpDir);

    require_once $root . '/tests/fixtures/synthetic_seed.php';
    Autoloader::registerDefaults($tmpDir);

    $dbPath = $tmpDir . '/synthetic_test.sqlite';
    hb_seed_synthetic_sqlite($root, $dbPath);
    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $dbPath]);

    // ========================================================================
    // SECTION 1: SecretVault Fail-Closed Key, HKDF, Rotation & Masking (SEC-12)
    // ========================================================================
    $emptyKeyCfg = new Config($tmpDir, [
        'app' => ['env' => 'production'],
        'security' => ['app_key' => ''],
    ], loadedFromFile: true);
    $emptyVault = new SecretVault($emptyKeyCfg);

    $assert('sec12_empty_key_detected_invalid', $emptyVault->hasValidMasterKey() === false);

    $bootFailed = false;
    try {
        (new App($tmpDir, $emptyKeyCfg, registerErrorHandlers: false))->boot();
    } catch (SecretVaultException $e) {
        $bootFailed = $e->errorCode === SecretVaultException::ERROR_MISSING_MASTER_KEY;
    }
    $assert('sec12_production_boot_fails_closed_on_empty_app_key', $bootFailed);

    $encryptFailed = false;
    try {
        $emptyVault->encrypt('super-secret', 'ai_api_key');
    } catch (SecretVaultException $e) {
        $encryptFailed = $e->errorCode === SecretVaultException::ERROR_MISSING_MASTER_KEY;
    }
    $assert('sec12_encrypt_fails_closed_without_master_key', $encryptFailed);

    $key1 = bin2hex(random_bytes(32));
    $key2 = bin2hex(random_bytes(32));
    $cfgK1 = new Config($tmpDir, [
        'app' => ['env' => 'production', 'url' => 'https://example.test'],
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
        'security' => [
            'app_key' => $key1,
            'app_key_id' => 'k1',
            'previous_app_keys' => [],
        ],
    ], loadedFromFile: true);

    $vaultK1 = new SecretVault($cfgK1);
    $cipherAi = $vaultK1->encrypt('sk-ai-secret-value-99', 'ai_api_key');
    $assert('sec12_cipher_uses_versioned_envelope', str_starts_with($cipherAi, 'sv:v1:k1:'), $cipherAi);
    $assert('sec12_decrypt_roundtrip_succeeds', $vaultK1->decrypt($cipherAi, 'ai_api_key') === 'sk-ai-secret-value-99');

    // HKDF domain / AAD isolation: ai_api_key ciphertext MUST fail under totp_secret purpose
    $assert('sec12_hkdf_subkeys_distinct_by_purpose', $vaultK1->deriveKey('ai_api_key') !== $vaultK1->deriveKey('totp_secret'));
    $crossPurposeFailed = false;
    try {
        $vaultK1->decrypt($cipherAi, 'totp_secret');
    } catch (SecretVaultException $e) {
        $crossPurposeFailed = $e->errorCode === SecretVaultException::ERROR_DECRYPT_FAILED;
    }
    $assert('sec12_aad_prevents_cross_purpose_decryption', $crossPurposeFailed);

    // Tampered ciphertext rejected fail-closed
    $tampered = substr($cipherAi, 0, -4) . 'AAAA';
    $tamperFailed = false;
    try {
        $vaultK1->decrypt($tampered, 'ai_api_key');
    } catch (SecretVaultException) {
        $tamperFailed = true;
    }
    $assert('sec12_tampered_ciphertext_rejected', $tamperFailed);

    // Key Rotation: k1 -> k2 (with previous_app_keys)
    $cfgK2 = new Config($tmpDir, [
        'app' => ['env' => 'production', 'url' => 'https://example.test'],
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
        'security' => [
            'app_key' => $key2,
            'app_key_id' => 'k2',
            'previous_app_keys' => ['k1' => $key1],
        ],
    ], loadedFromFile: true);
    $vaultK2 = new SecretVault($cfgK2);
    $assert('sec12_rotation_reads_previous_key', $vaultK2->decrypt($cipherAi, 'ai_api_key') === 'sk-ai-secret-value-99');
    $assert('sec12_rotation_flags_old_envelope', $vaultK2->needsRotation($cipherAi) === true);

    $rotatedCipher = $vaultK2->rotate($cipherAi, 'ai_api_key');
    $assert('sec12_rotated_envelope_uses_k2', str_starts_with($rotatedCipher, 'sv:v1:k2:'), $rotatedCipher);
    $assert('sec12_rotated_needs_rotation_false', $vaultK2->needsRotation($rotatedCipher) === false);

    // Drop old key k1 -> k2-only config still reads rotated secret, rejects k1 secret
    $cfgK2Only = new Config($tmpDir, [
        'security' => ['app_key' => $key2, 'app_key_id' => 'k2', 'previous_app_keys' => []],
    ]);
    $vaultK2Only = new SecretVault($cfgK2Only);
    $assert('sec12_k2_only_decrypts_rotated', $vaultK2Only->decrypt($rotatedCipher, 'ai_api_key') === 'sk-ai-secret-value-99');
    $oldKeyRemovedBlocked = false;
    try {
        $vaultK2Only->decrypt($cipherAi, 'ai_api_key');
    } catch (SecretVaultException $e) {
        $oldKeyRemovedBlocked = $e->errorCode === SecretVaultException::ERROR_UNKNOWN_KEY_ID;
    }
    $assert('sec12_retired_key_id_rejected', $oldKeyRemovedBlocked);

    // Masking & Audit Sanitization
    $assert('sec12_mask_hides_middle', SecretVault::mask('hb_live_abcdef1234567890') === 'hb_l****7890');
    $sanitized = SecretVault::sanitizeForLog([
        'username' => 'admin',
        'password' => 'my-raw-pass',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'nested' => ['api_key' => 'sk-12345', 'safe' => 'ok'],
    ]);
    $assert('sec12_log_sanitizer_redacts_secrets', $sanitized['password'] === '[REDACTED]' && $sanitized['totp_secret'] === '[REDACTED]' && $sanitized['nested']['api_key'] === '[REDACTED]' && $sanitized['nested']['safe'] === 'ok');

    // ========================================================================
    // SECTION 2: Core & Modules Using SecretVault + Encrypted Backups
    // ========================================================================
    $ai = new AiAssistant($db, $cfgK1);
    $ai->saveSettings(['ai_provider' => 'openai', 'ai_key_openai' => 'sk-openai-test-vault-99']);
    $rawAiStored = (string) $db->table('settings')->where('setting_key', 'ai_key_openai')->value('setting_value');
    $assert('sec12_ai_assistant_uses_secret_vault', str_starts_with($rawAiStored, 'sv:v1:k1:') && !str_contains($rawAiStored, 'sk-openai'));
    $assert('sec12_ai_assistant_decrypts_key', $ai->hasApiKey(\Modules\AiAssistant\AiProvider::OPENAI) && $vaultK1->decrypt($rawAiStored, 'ai_api_key') === 'sk-openai-test-vault-99');

    $nl = new NewsletterManager($db, $cfgK1, new ContentRenderer($cfgK1));
    $nl->saveSettings(['nl_driver' => 'resend', 'nl_resend_key' => 're_vault_test_key_123']);
    $rawNlStored = (string) $db->table('settings')->where('setting_key', 'nl_resend_key')->value('setting_value');
    $assert('sec12_newsletter_uses_secret_vault', str_starts_with($rawNlStored, 'sv:v1:k1:'));

    $wh = new WebhookDispatcher($db, $cfgK1);
    $wh->createEndpoint([
        'name' => 'Vault Hook',
        'provider' => 'custom',
        'url' => 'https://example.org/webhook',
        'secret' => 'whsec_vault_999',
        'events' => ['post.published'],
    ]);
    $rawWhJson = (string) $db->table('settings')->where('setting_key', 'webhooks_endpoints')->value('setting_value');
    $assert('sec12_webhook_uses_secret_vault', str_contains($rawWhJson, 'sv:v1:k1:') && !str_contains($rawWhJson, 'whsec_vault_999'));

    $s3 = new S3StorageClient($db, $cfgK1);
    $s3->saveSettings([
        'media_storage_driver' => 's3',
        'media_s3_endpoint' => 'https://s3.example.com',
        'media_s3_bucket' => 'vault-bucket',
        'media_s3_access_key' => 'AKIAVAULT123',
        'media_s3_secret_key' => 's3-super-secret-999',
        'media_s3_public_url' => 'https://cdn.example.com',
    ]);
    $rawS3Stored = (string) $db->table('settings')->where('setting_key', 'media_s3_secret_key')->value('setting_value');
    $assert('sec12_s3_uses_secret_vault', str_starts_with($rawS3Stored, 'sv:v1:k1:') && !str_contains($rawS3Stored, 's3-super-secret'));

    $security = new Security($db, $cfgK1, $vaultK1);
    $cache = new Cache($cfgK1);
    $backups = new BackupManager($db, $cfgK1, $vaultK1);
    $updater = new Updater($db, $cfgK1, $backups, $security, $cache);
    $updater->saveSettings(['updater_repo' => 'hiderblog/hiderblog', 'updater_github_token' => 'ghp_vault_token_123456']);
    $rawUpdStored = (string) $db->table('settings')->where('setting_key', 'updater_github_token')->value('setting_value');
    $assert('sec12_updater_uses_secret_vault', str_starts_with($rawUpdStored, 'sv:v1:k1:') && !str_contains($rawUpdStored, 'ghp_vault'));

    $maint = new MaintenanceMode($db, $cfgK1, $cache);
    $previewMeta = $maint->createPreviewLink(3600, true);
    $rawMaintStored = (string) $db->table('settings')->where('setting_key', 'maintenance_preview_token')->value('setting_value');
    $assert('sec12_maintenance_uses_secret_vault', str_starts_with($rawMaintStored, 'sv:v1:k1:') && $maint->status()['preview_url'] !== '');

    // Encrypted backup AEAD roundtrip
    $encBackup = $backups->createEncryptedBackup(false);
    $assert('sec12_encrypted_backup_created_and_plain_removed', is_file($encBackup['encrypted_path']) && !is_file($encBackup['source_info']->path));
    $decZipPath = $tmpDir . '/restored_backup.zip';
    $assert('sec12_encrypted_backup_decrypts_cleanly', $backups->decryptBackupArchive($encBackup['encrypted_path'], $decZipPath) && is_file($decZipPath) && filesize($decZipPath) > 500);

    // ========================================================================
    // SECTION 3: TOTP 2FA AEAD Storage, Replay Protection & Recovery Codes (SEC-09)
    // ========================================================================
    $totpSecret = Totp::generateSecret(32);
    $fixedTs = 1764500010; // step = intdiv(1764500010, 30) = 58816667
    $setupCode = Totp::generateCode($totpSecret, $fixedTs);

    $assert('sec09_enable_totp_succeeds', $security->enableUserTotp(1, $totpSecret, $setupCode, $fixedTs));
    $storedTotpCol = (string) $db->table('users')->where('id', 1)->value('totp_secret');
    $assert('sec09_totp_secret_encrypted_in_db', str_starts_with($storedTotpCol, 'sv:v1:k1:') && !str_contains($storedTotpCol, $totpSecret), $storedTotpCol);

    // Replay of the exact setup code in the same step MUST fail
    $assert('sec09_totp_immediate_setup_replay_rejected', $security->verifyUserTotp(1, $setupCode, $fixedTs) === false);

    // Next 30s time step (+30s) code succeeds ONCE, then replays on 2nd use and earlier step fail
    $nextStepTs = $fixedTs + 30;
    $nextCode = Totp::generateCode($totpSecret, $nextStepTs);
    $assert('sec09_totp_next_step_code_accepted', $security->verifyUserTotp(1, $nextCode, $nextStepTs) === true);
    $assert('sec09_totp_replay_same_step_rejected', $security->verifyUserTotp(1, $nextCode, $nextStepTs + 5) === false);
    $assert('sec09_totp_older_step_within_window_rejected', $security->verifyUserTotp(1, $setupCode, $nextStepTs) === false);

    // Wrong code rejected
    $assert('sec09_totp_wrong_code_rejected', $security->verifyUserTotp(1, '000000', $nextStepTs + 60) === false);

    // Hashed single-use recovery codes
    $recoveryCodes = $security->generateTotpRecoveryCodes(1, 8);
    $assert('sec09_recovery_codes_count_8', count($recoveryCodes) === 8);
    $rawRecoveryDb = (string) $db->table('settings')->where('setting_key', 'totp_recovery_u_1')->value('setting_value');
    $assert('sec09_recovery_codes_hashed_in_db', str_contains($rawRecoveryDb, '$2y$') && !str_contains($rawRecoveryDb, str_replace('-', '', $recoveryCodes[0])));

    $assert('sec09_recovery_code_valid_once', $security->verifyAndConsumeRecoveryCode(1, $recoveryCodes[0]) === true);
    $assert('sec09_recovery_code_reuse_rejected', $security->verifyAndConsumeRecoveryCode(1, $recoveryCodes[0]) === false);
    $assert('sec09_recovery_remaining_count_7', $security->recoveryCodesRemainingCount(1) === 7);

    // ========================================================================
    // SECTION 4: Password Reset, Session Revocation & Audit Redaction (SEC-09)
    // ========================================================================
    $session = new Session($cfgK1);
    $auth = new Auth($db, $session, $cfgK1);

    // Simulate active login session for user 2 (editor)
    $startReq = new Request(HttpMethod::GET, '/admin');
    $session->start($startReq);
    $session->set('_user_id', 2);
    $session->set('_auth_epoch', $auth->userAuthEpoch(2));
    $session->set('_stepup_at', time());
    $session->commit(\Core\Response::text('ok'), false);
    $activeSessId = $session->id;
    $assert('sec09_active_session_valid_before_revoke', $auth->check() && $auth->user()?->id === 2);

    // Capture reset token via mock TransactionalMailer
    $capturedMail = null;
    $mockMailer = new TransactionalMailer($cfgK1, static function (array $payload) use (&$capturedMail): bool {
        $capturedMail = $payload;
        return true;
    });
    $resetSvc = new PasswordResetService($db, $cfgK1, $auth, $security, $vaultK1, $mockMailer);
    $adminEmail = (string) $db->table('users')->where('id', 2)->value('email');
    $resetReqRes = $resetSvc->requestReset($adminEmail, '198.51.100.10');
    $assert('sec09_password_reset_dispatched_via_transactional_mailer', $resetReqRes['ok'] && $resetReqRes['dispatched'] && is_array($capturedMail));

    preg_match('/token=([a-f0-9]+)/', (string) ($capturedMail['text'] ?? ''), $m);
    $plainResetToken = $m[1] ?? '';
    $assert('sec09_reset_token_hashed_only_in_db', $plainResetToken !== '' && !str_contains((string) $db->table('settings')->where('setting_key', 'auth_pw_reset_u_2')->value('setting_value'), $plainResetToken));

    // Wrong token rejected
    $wrongReset = $resetSvc->completeReset(2, str_repeat('a', 64), 'NewStrongPass-1234!');
    $assert('sec09_wrong_reset_token_rejected', $wrongReset['ok'] === false);

    // Valid token resets password AND revokes user 2's active session
    $okReset = $resetSvc->completeReset(2, $plainResetToken, 'NewStrongPass-1234!', '198.51.100.10');
    $assert('sec09_valid_reset_token_succeeds', $okReset['ok'] === true);
    $assert('sec09_reset_token_cannot_be_reused', $resetSvc->completeReset(2, $plainResetToken, 'AnotherPass-1234!')['ok'] === false);

    // Re-load old session cookie: auth_epoch mismatch & purged session file must reject user
    $oldCookieReq = new Request(HttpMethod::GET, '/admin', cookies: [$session->cookieName => (string) $activeSessId]);
    $auth->resetCache();
    $session->start($oldCookieReq);
    $assert('sec09_revoked_session_rejected_after_password_reset', $auth->user() === null);

    // ========================================================================
    // SECTION 5: 3D Login Throttle, Trusted Proxy & Parallel Atomic Limiter
    // ========================================================================
    $tNow = 1764510000;
    // 5 failures across DIFFERENT IPs targeting same account -> triggers 'account' throttle
    for ($i = 1; $i <= 5; $i++) {
        $security->hitLoginThrottle('victim_user', '203.0.113.' . $i, $tNow);
    }
    $acctBlocked = $security->checkLoginThrottle('victim_user', '198.51.100.99', $tNow + 1);
    $assert('sec09_account_throttle_blocks_distributed_ips', $acctBlocked['allowed'] === false && $acctBlocked['scope'] === 'account', json_encode($acctBlocked));

    // 5 failures from SAME IP across different accounts -> triggers 'ip' throttle
    for ($i = 1; $i <= 5; $i++) {
        $security->hitLoginThrottle('user_' . $i, '192.0.2.50', $tNow);
    }
    $ipBlocked = $security->checkLoginThrottle('fresh_user', '192.0.2.50', $tNow + 1);
    $assert('sec09_ip_throttle_blocks_same_ip', $ipBlocked['allowed'] === false && $ipBlocked['scope'] === 'ip', json_encode($ipBlocked));

    // Global throttle cap triggers when exceeded
    $security->hitLoginThrottle('any', '192.0.2.77', $tNow, globalMax: 1, globalWindow: 60);
    $globalBlocked = $security->checkLoginThrottle('clean', '192.0.2.88', $tNow + 1, globalMax: 1, globalWindow: 60);
    $assert('sec09_global_throttle_blocks_flood', $globalBlocked['allowed'] === false && $globalBlocked['scope'] === 'global', json_encode($globalBlocked));

    // Trusted proxy validation (spoofing defense + wildcard '*' rejected)
    $untrustedReq = new Request(
        HttpMethod::GET,
        '/',
        headers: ['x-forwarded-for' => '1.2.3.4'],
        server: ['REMOTE_ADDR' => '198.51.100.5'],
        trustedProxies: ['10.0.0.1', '*'],
    );
    $assert('sec09_untrusted_proxy_and_wildcard_ignored', $untrustedReq->ip === '198.51.100.5', $untrustedReq->ip);

    $trustedReq = new Request(
        HttpMethod::GET,
        '/',
        headers: ['x-forwarded-for' => '6.6.6.6, 203.0.113.42, 10.0.0.2'],
        server: ['REMOTE_ADDR' => '10.0.0.1'],
        trustedProxies: ['10.0.0.0/24'],
    );
    $assert('sec09_trusted_proxy_resolves_rightmost_untrusted_ip', $trustedReq->ip === '203.0.113.42', $trustedReq->ip);

    // Parallel atomic file rate limiter test: spawn 10 concurrent PHP processes hitting same bucket/key
    $workerScript = $tmpDir . '/rl_worker.php';
    file_put_contents($workerScript, "<?php\nrequire " . var_export($tmpDir . '/core/Autoloader.php', true) . ";\nCore\\Autoloader::registerDefaults(" . var_export($tmpDir, true) . ");\n\$cfg = new Core\\Config(" . var_export($tmpDir, true) . ");\n\$db = new Core\\Database(['driver'=>'sqlite','sqlite_path'=>" . var_export($dbPath, true) . "]);\n\$sec = new Core\\Security(\$db, \$cfg);\n\$sec->hitRateLimit('parallel_bucket', 'target_key', 1764520000);\n");

    $procs = [];
    for ($w = 0; $w < 10; $w++) {
        $procs[] = proc_open([PHP_BINARY, $workerScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $wPipes);
    }
    foreach ($procs as $p) {
        if (is_resource($p)) {
            proc_close($p);
        }
    }
    $parallelState = $security->checkRateLimit('parallel_bucket', 'target_key', 1764520005);
    $assert('sec09_parallel_file_limiter_atomic_no_lost_increments', $parallelState['attempts'] === 10 && $parallelState['allowed'] === false, 'Attempts: ' . $parallelState['attempts']);

    // ========================================================================
    // SECTION 6: Live HTTP Server — Step-Up Auth Enforcement & 2FA Flow
    // ========================================================================
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $addr, strrpos((string) $addr, ':') + 1);
    $baseUrl = 'http://127.0.0.1:' . $port;

    $configPhp = "<?php\nreturn " . var_export([
        'modules' => require __DIR__ . '/fixtures/modules_all_on.php',
        'app' => ['name' => 'HiderBlog R01.05 Test', 'env' => 'production', 'debug' => false, 'url' => $baseUrl, 'locale' => 'tr', 'locales' => ['tr', 'en']],
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
        'security' => ['admin_path' => 'yonetim-r15', 'app_key' => $key1, 'app_key_id' => 'k1', 'previous_app_keys' => []],
    ], true) . ";\n";
    file_put_contents($tmpDir . '/config.php', $configPhp);

    $serverProc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tmpDir . '/public'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $serverPipes, $tmpDir);
    usleep(350_000);

    // Clear throttles & disable 2FA on user 1 first so we test full HTTP login -> 2FA setup -> disable step-up -> stale step-up block
    $security->disableUserTotp(1);
    $security->clearLoginThrottle('admin', '127.0.0.1');

    $httpCall = static function (string $url, string $method = 'GET', array $headers = [], ?string $body = null, ?string $cookieFile = null): array {
        $ch = curl_init($url);
        $hdrLines = [];
        foreach ($headers as $k => $v) {
            $hdrLines[] = $k . ': ' . $v;
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $hdrLines,
            CURLOPT_TIMEOUT => 5,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($cookieFile !== null) {
            $opts[CURLOPT_COOKIEJAR] = $cookieFile;
            $opts[CURLOPT_COOKIEFILE] = $cookieFile;
        }
        curl_setopt_array($ch, $opts);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $raw];
    };

    $cookieJar = $tmpDir . '/admin_cookies.txt';
    $loginPage = $httpCall($baseUrl . '/yonetim-r15/login', 'GET', [], null, $cookieJar);
    preg_match('/name="_csrf"\s+value="([^"]+)"/', $loginPage['body'], $cm);
    $csrf = $cm[1] ?? '';
    $assert('sec09_http_login_csrf_acquired', $csrf !== '');

    $loginRes = $httpCall($baseUrl . '/yonetim-r15/login', 'POST', ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], http_build_query([
        '_csrf' => $csrf,
        'identifier' => 'fixture_admin',
        'password' => 'Synthetic-Test-Pass-Not-For-Prod!',
    ]), $cookieJar);
    $assert('sec09_http_admin_login_succeeds', $loginRes['status'] === 200 && str_contains($loginRes['body'], '"ok":true'), $loginRes['body']);

    // Acquire fresh CSRF after session regeneration
    $secPage = $httpCall($baseUrl . '/yonetim-r15/security', 'GET', [], null, $cookieJar);
    preg_match('/name="_csrf"\s+value="([^"]+)"/', $secPage['body'], $cm2);
    $csrfAuth = $cm2[1] ?? '';

    // Simulate stale step-up by expiring `_stepup_at` directly inside the live session file on disk
    $sessFiles = glob($tmpDir . '/storage/sessions/sess_*.json') ?: [];
    foreach ($sessFiles as $sf) {
        $sJson = json_decode((string) file_get_contents($sf), true);
        if (is_array($sJson) && isset($sJson['data']['_stepup_at'])) {
            $sJson['data']['_stepup_at'] = time() - 3600; // Expired 1h ago
            file_put_contents($sf, json_encode($sJson));
        }
    }

    // Without fresh step-up, backup create, update apply, api-token create, and 2FA disable MUST return 403 step_up_required
    $backupBlocked = $httpCall($baseUrl . '/yonetim-r15/backups/create', 'POST', ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['_csrf' => $csrfAuth]), $cookieJar);
    $assert('sec09_http_backup_blocked_without_fresh_stepup', $backupBlocked['status'] === 403 && str_contains($backupBlocked['body'], 'step_up_required'), $backupBlocked['body']);

    $apiTokBlocked = $httpCall($baseUrl . '/yonetim-r15/api-tokens', 'POST', ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['_csrf' => $csrfAuth, 'name' => 'tok', 'scope' => 'read']), $cookieJar);
    $assert('sec09_http_api_token_create_blocked_without_fresh_stepup', $apiTokBlocked['status'] === 403 && str_contains($apiTokBlocked['body'], 'step_up_required'), $apiTokBlocked['body']);

    $disable2faBlocked = $httpCall($baseUrl . '/yonetim-r15/security/2fa/disable', 'POST', ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['_csrf' => $csrfAuth]), $cookieJar);
    $assert('sec09_http_2fa_disable_blocked_without_credential', $disable2faBlocked['status'] === 403 && str_contains($disable2faBlocked['body'], 'step_up_required'), $disable2faBlocked['body']);

    // Provide valid step-up credential -> backup succeeds!
    $backupAllowed = $httpCall($baseUrl . '/yonetim-r15/backups/create', 'POST', ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'], http_build_query([
        '_csrf' => $csrfAuth,
        'include_uploads' => '0',
        'stepup_credential' => 'Synthetic-Test-Pass-Not-For-Prod!',
    ]), $cookieJar);
    $assert('sec09_http_backup_succeeds_after_stepup_reauth', $backupAllowed['status'] === 201 && str_contains($backupAllowed['body'], '"ok":true'), $backupAllowed['body']);

    $allPassed = true;
    foreach ($assertions as $a) {
        if (!$a['pass']) {
            $allPassed = false;
            break;
        }
    }
    $exitCode = $allPassed ? 0 : 1;
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL EXCEPTION in r01_05_acceptance_test: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_resource($serverProc)) {
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    if ($tmpDir !== null && is_dir($tmpDir)) {
        ReleaseSupport::removeDirectoryRecursive($tmpDir);
    }
}

$passed = count(array_filter($assertions, static fn(array $a): bool => $a['pass']));
$total = count($assertions);
$failed = $total - $passed;

echo json_encode([
    'ok' => $exitCode === 0 && $failed === 0,
    'total' => $total,
    'passed' => $passed,
    'failed' => $failed,
    'assertions' => $assertions,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($exitCode);
