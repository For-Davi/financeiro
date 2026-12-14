<?php

namespace App\Http\Controllers;

use App\Domain\Enums\AuditSubject;
use App\Http\Presenters\AuditLogPresenter;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Histórico (F6-05), só leitura: o que o bot e o painel gravaram, do mais novo para o mais antigo. Quem está logado
 * vê; o que aconteceu com as contas do painel, só o administrador.
 */
class HistoryController extends Controller
{
    public const PER_PAGE = 50;

    public function index(Request $request, AuditLogPresenter $presenter): Response
    {
        $page = AuditLog::query()
            ->with(['telegramUser:id,name,username', 'panelUser:id,name'])
            // 🔒 A tela de usuários é só do administrador; o histórico das contas também.
            ->when(! $request->user()->isAdmin(), fn (Builder $query) => $query->where('subject_type', '!=', AuditSubject::User->value))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        $presenter->prepare($page->getCollection());

        return Inertia::render('history/index', ['entries' => $page->through($presenter->row(...))]);
    }
}
