<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\SeriesRepository;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin Panel CRUD controller for Post Series / Guide Mode (`v3.0 Faz 10.2`).
 */
final class SeriesController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly SeriesRepository $series,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $search = trim((string) ($request->queryParam('q') ?? ''));
        $items = $this->series->list($search);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'series' => $items]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/series';
        $csrf = $this->session->csrfToken;
        $defaultLang = $this->config->defaultLocale;

        $rowsHtml = '';
        if ($items === []) {
            $rowsHtml = '<div class="empty-state">Henüz tanımlı yazı serisi yok. Sağdaki formdan ilk eğitim/kılavuz serinizi oluşturabilirsiniz.</div>';
        } else {
            $tr = '';
            foreach ($items as $s) {
                $id = (int) $s['id'];
                $slug = (string) $s['slug'];
                $title = (string) $s['title'];
                $desc = (string) ($s['description'] ?? '');
                $pubCount = (int) ($s['published_count'] ?? 0);
                $totalCount = (int) ($s['post_count'] ?? 0);
                $publicUrl = '/' . $defaultLang . '/series/' . $slug;

                $tr .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong><div class="sub-path"><a href="%s" target="_blank" rel="noopener">%s</a></div>'
                    . '<details style="margin-top:.35rem"><summary class="sub-path" style="cursor:pointer">Düzenle</summary>'
                    . '<form method="post" action="%s" class="stack-sm" style="margin-top:.5rem">'
                    . '<input type="hidden" name="_csrf" value="%s">'
                    . '<input type="text" name="title" value="%s" required>'
                    . '<input type="text" name="slug" value="%s" placeholder="slug">'
                    . '<textarea name="description" rows="2" placeholder="Açıklama">%s</textarea>'
                    . '<button type="submit" class="btn btn-primary btn-sm">Güncelle</button>'
                    . '</form></details></td>'
                    . '<td><span class="badge badge-ok">%d yayında</span> <span class="sub-path">(%d toplam)</span></td>'
                    . '<td><form method="post" action="%s" style="margin:0" data-confirm="Bu yazı serisini silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td>'
                    . '</tr>',
                    $e($title),
                    $e($publicUrl),
                    $e($publicUrl),
                    $e($baseUrl . '/' . $id),
                    $e($csrf),
                    $e($title),
                    $e($slug),
                    $e($desc),
                    $pubCount,
                    $totalCount,
                    $e($baseUrl . '/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $rowsHtml = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Seri / Kılavuz</th><th>Bölümler</th><th>İşlem</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $content = $this->view->template('series/index', compact('baseUrl', 'csrf', 'items', 'rowsHtml'));

        return $this->view->render('Yazı Serileri (Kılavuz Modu)', $content, $user, [
            'activeNav' => 'series',
        ]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->series->create($request->allInput());
            $created = $this->series->findById($id);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'series.create', 'series', $id, [
                'slug' => $created['slug'] ?? '',
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'series' => $created], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Yeni yazı serisi oluşturuldu.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/series', HttpStatus::SEE_OTHER);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);

        try {
            $ok = $this->series->update($id, $request->allInput());
            if (!$ok) {
                return Response::error(HttpStatus::NOT_FOUND, 'Seri bulunamadı.', $request->wantsJson);
            }

            $updated = $this->series->findById($id);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'series.update', 'series', $id, [
                'slug' => $updated['slug'] ?? '',
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'series' => $updated]);
            }

            $this->session->flash('success', 'Yazı serisi güncellendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/series', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        if (!$this->series->delete($id)) {
            return Response::error(HttpStatus::NOT_FOUND, 'Seri bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'series.delete', 'series', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Yazı serisi silindi (üye yazılar korundu).');

        return Response::redirect($this->config->adminPath . '/series', HttpStatus::SEE_OTHER);
    }
}
