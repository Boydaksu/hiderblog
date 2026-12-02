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

        $baseUrl = $this->config->adminPath . '/series';
        $csrf = $this->session->csrfToken;
        $defaultLang = $this->config->defaultLocale;

        $content = $this->view->template('series/index', compact('baseUrl', 'csrf', 'defaultLang', 'items'));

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
