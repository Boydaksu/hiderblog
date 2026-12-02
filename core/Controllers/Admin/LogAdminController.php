<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\App;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Core\Support\FilesystemProbe;

/**
 * Admin viewer and cleaner for storage/logs/*.log JSONL operational & panic logs.
 */
final class LogAdminController
{
    private const int MAX_LINES = 200;

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly App $app,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $channels = $this->discoverChannels();
        $requestedChannel = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $request->queryParam('channel', '')) ?: '';
        $activeChannel = ($requestedChannel !== '' && in_array($requestedChannel, $channels, true))
            ? $requestedChannel
            : ($channels[0] ?? 'error');

        $levelFilter = strtolower(trim((string) $request->queryParam('level', '')));
        $search = trim((string) $request->queryParam('q', ''));

        $entries = $this->readEntries($activeChannel, $levelFilter, $search, self::MAX_LINES);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'channels' => $channels,
                'channel' => $activeChannel,
                'entries' => $entries,
            ]);
        }

        return $this->view->page('Sistem Günlükleri', 'logs/index', [
            'baseUrl' => $this->config->adminPath . '/logs',
            'csrf' => $this->session->csrfToken,
            'channels' => $channels,
            'activeChannel' => $activeChannel,
            'levelFilter' => $levelFilter,
            'search' => $search,
            'entries' => $entries,
        ], $user, ['activeNav' => 'logs']);
    }

    public function clear(Request $request): Response
    {
        $channel = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $request->input('channel', 'error')) ?: 'error';
        $logDir = $this->app->storagePath('logs');
        $file = $logDir . '/' . $channel . '.log';

        if (is_file($file)) {
            @file_put_contents($file, '', LOCK_EX);
        }

        $actor = $this->auth->user();
        $this->auth->recordAudit($actor?->id, 'logs.clear', 'log', null, ['channel' => $channel], $request->ip);
        $this->session->flash('success', sprintf('"%s.log" günlüğü temizlendi.', $channel));

        return Response::redirect($this->config->adminPath . '/logs?channel=' . rawurlencode($channel), HttpStatus::SEE_OTHER);
    }

    /**
     * @return list<string>
     */
    private function discoverChannels(): array
    {
        $logDir = $this->app->storagePath('logs');
        if (!is_dir($logDir)) {
            return ['error', 'panic'];
        }

        $files = glob($logDir . '/*.log') ?: [];
        $names = [];
        foreach ($files as $f) {
            $base = basename($f, '.log');
            if ($base !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $base) === 1) {
                $names[] = $base;
            }
        }
        sort($names);

        return $names !== [] ? $names : ['error', 'panic'];
    }

    /**
     * @return list<array{timestamp: string, level: string, message: string, correlation_id: string, context_json: string}>
     */
    private function readEntries(string $channel, string $levelFilter, string $search, int $limit): array
    {
        $file = $this->app->storagePath('logs/' . $channel . '.log');
        if (!FilesystemProbe::isReadableFile($file)) {
            return [];
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || $lines === []) {
            return [];
        }

        // Scan newest lines first up to $limit matching entries.
        $lines = array_reverse(array_slice($lines, -1000));
        $out = [];

        foreach ($lines as $rawLine) {
            $decoded = json_decode($rawLine, true);
            if (!is_array($decoded)) {
                $entry = [
                    'timestamp' => '',
                    'level' => 'info',
                    'message' => $rawLine,
                    'correlation_id' => '',
                    'context_json' => '',
                ];
            } else {
                $ctx = is_array($decoded['context'] ?? null) ? $decoded['context'] : [];
                $entry = [
                    'timestamp' => (string) ($decoded['timestamp'] ?? ''),
                    'level' => strtolower((string) ($decoded['level'] ?? 'info')),
                    'message' => (string) ($decoded['message'] ?? ''),
                    'correlation_id' => (string) ($decoded['correlation_id'] ?? ($ctx['correlation_id'] ?? '')),
                    'context_json' => $ctx !== []
                        ? (string) (json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '')
                        : '',
                ];
            }

            if ($levelFilter !== '' && $entry['level'] !== $levelFilter) {
                continue;
            }
            if ($search !== '') {
                $haystack = $entry['message'] . ' ' . $entry['context_json'] . ' ' . $entry['correlation_id'];
                if (stripos($haystack, $search) === false) {
                    continue;
                }
            }

            $out[] = $entry;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
