<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\PostRepository;
use Core\Content\PublicationException;
use Core\Content\PublicationService;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Editorial Calendar & One-Click Review Approval Controller (`/calendar`).
 */
final class CalendarAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Database $db,
        private readonly PostRepository $posts,
        private readonly PublicationService $publication,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $rawMonth = trim((string) ($request->queryParam('month') ?? ''));
        $utc = new DateTimeZone('UTC');
        $monthStart = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rawMonth) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m', $rawMonth, $utc)
            : new DateTimeImmutable(gmdate('Y-m-01'), $utc);

        if (!$monthStart instanceof DateTimeImmutable) {
            $monthStart = new DateTimeImmutable(gmdate('Y-m-01'), $utc);
        }

        $monthKey = $monthStart->format('Y-m');
        $prevMonth = $monthStart->modify('-1 month')->format('Y-m');
        $nextMonth = $monthStart->modify('+1 month')->format('Y-m');
        $startStr = $monthStart->format('Y-m-01 00:00:00');
        $endStr = $monthStart->format('Y-m-t 23:59:59');

        $hasNote = $this->hasEditorialNoteColumn();
        $noteSelect = $hasNote ? ', p.editorial_note' : '';
        $authorFilterSql = $user->role->canPublish() ? '' : ' AND p.author_id = ?';

        $monthParams = [$startStr, $endStr];
        if ($authorFilterSql !== '') {
            $monthParams[] = $user->id;
        }

        $monthRows = $this->db->fetchAll(
            'SELECT p.id, p.title, p.slug, p.lang, p.status, p.author_id, p.published_at, p.updated_at, p.created_at'
            . $noteSelect
            . ', COALESCE(p.published_at, p.updated_at, p.created_at) AS calendar_at'
            . ', COALESCE(NULLIF(u.display_name, \'\'), u.username, \'Editör\') AS author_name'
            . ' FROM posts p'
            . ' LEFT JOIN users u ON u.id = p.author_id'
            . " WHERE p.type = 'post' AND p.status != 'trash'"
            . ' AND COALESCE(p.published_at, p.updated_at, p.created_at) >= ?'
            . ' AND COALESCE(p.published_at, p.updated_at, p.created_at) <= ?'
            . $authorFilterSql
            . ' ORDER BY calendar_at ASC, p.id ASC',
            $monthParams,
        );

        $pendingParams = [];
        if ($authorFilterSql !== '') {
            $pendingParams[] = $user->id;
        }
        $pendingRows = $this->db->fetchAll(
            'SELECT p.id, p.title, p.slug, p.lang, p.status, p.author_id, p.published_at, p.updated_at'
            . $noteSelect
            . ', COALESCE(NULLIF(u.display_name, \'\'), u.username, \'Editör\') AS author_name'
            . ' FROM posts p'
            . ' LEFT JOIN users u ON u.id = p.author_id'
            . " WHERE p.type = 'post' AND p.status = 'pending_review'"
            . $authorFilterSql
            . ' ORDER BY p.updated_at DESC, p.id DESC'
            . ' LIMIT 30',
            $pendingParams,
        );

        $summary = [
            'total' => count($monthRows),
            'published' => 0,
            'scheduled' => 0,
            'pending_review' => count($pendingRows),
            'draft' => 0,
        ];

        /** @var array<string, list<array<string, mixed>>> $days */
        $days = [];
        foreach ($monthRows as $row) {
            $st = (string) ($row['status'] ?? 'draft');
            if ($st === PostStatus::PUBLISHED->value) {
                $summary['published']++;
            } elseif ($st === PostStatus::SCHEDULED->value) {
                $summary['scheduled']++;
            } elseif ($st === PostStatus::DRAFT->value) {
                $summary['draft']++;
            }
            $dateKey = substr((string) ($row['calendar_at'] ?? ''), 0, 10);
            if ($dateKey !== '') {
                $days[$dateKey][] = $row;
            }
        }
        ksort($days);

        if ($request->wantsJson) {
            return Response::json([
                'month' => $monthKey,
                'prev_month' => $prevMonth,
                'next_month' => $nextMonth,
                'summary' => $summary,
                'pending_review' => $pendingRows,
                'days' => $days,
            ]);
        }

        $adminBase = $this->config->adminPath;
        $csrf = $this->session->csrfToken;
        $canPublish = $user->role->canPublish();

        return $this->view->page(
            'Yayın Takvimi & Onay Akışı',
            'calendar/index',
            compact('adminBase', 'canPublish', 'csrf', 'days', 'monthKey', 'nextMonth', 'pendingRows', 'prevMonth', 'summary', 'user'),
            $user,
            ['activeNav' => 'calendar'],
        );
    }

    public function transitionStatus(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $id = (int) $request->routeParam('id', 0);
        $target = strtolower(trim((string) ($request->input('status') ?? '')));
        if (!in_array($target, [PostStatus::PUBLISHED->value, PostStatus::DRAFT->value], true)) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Yalnızca published veya draft durumuna hızlı geçiş yapılabilir.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Geçersiz hedef yayın durumu seçildi.');
            return Response::redirect($this->config->adminPath . '/calendar', HttpStatus::SEE_OTHER);
        }

        $expectedVersion = $request->input('expected_version');
        $ver = is_string($expectedVersion) && trim($expectedVersion) !== '' ? trim($expectedVersion) : null;

        try {
            $updated = $this->publication->transition($user, $id, $target, $ver);

            $rawNote = $request->input('editorial_note');
            if ($rawNote !== null && $this->hasEditorialNoteColumn()) {
                $note = mb_substr(trim((string) $rawNote), 0, 2000);
                $this->db->table('posts')->where('id', $id)->update(['editorial_note' => $note]);
                $updated['editorial_note'] = $note;
            }

            $this->auth->recordAudit($user->id, 'calendar.transition', 'post', $id, [
                'status' => $target,
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'post' => $updated]);
            }

            $label = $target === PostStatus::PUBLISHED->value ? 'yayınlandı' : 'taslağa alındı';
            $this->session->flash('success', sprintf('"%s" başlıklı yazı %s.', (string) ($updated['title'] ?? '#' . $id), $label));
        } catch (PublicationException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
            }
            $this->session->flash('error', $e->getMessage());
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::NOT_FOUND);
            }
            $this->session->flash('error', $e->getMessage());
        }

        $returnMonth = trim((string) ($request->input('month') ?? ''));
        $suffix = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $returnMonth) === 1 ? '?month=' . rawurlencode($returnMonth) : '';

        return Response::redirect($this->config->adminPath . '/calendar' . $suffix, HttpStatus::SEE_OTHER);
    }

    private function hasEditorialNoteColumn(): bool
    {
        try {
            $this->db->fetchAll('SELECT editorial_note FROM posts WHERE 1 = 0');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
