<?php

namespace App\Http\Controllers;

use App\Actions\Ledger\AlertsNeedConfirmation;
use App\Domain\Actions\ActionException;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * O que as telas de lançamentos e de recebimentos têm em comum (F6-07). Ver a lista é para os dois papéis; gravar, só
 * para o administrador (`role:admin` nas rotas). O controller só liga requisição, ação e aviso na tela.
 */
abstract class LedgerController extends Controller
{
    public const PER_PAGE = 50;

    /** O nome da rota da lista, para onde voltar quando não há de onde (`movements.index`). */
    abstract protected function indexRoute(): string;

    /**
     * Roda a gravação e traduz as recusas para o formulário: erro vira `form` (uma mensagem por linha) e alerta vira
     * `alertas` + `assinatura`, que o formulário devolve ao confirmar.
     *
     * @param  Closure(): int  $write  devolve quantas linhas mudaram
     */
    protected function attempt(Closure $write): int
    {
        try {
            return $write();
        } catch (ActionException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        } catch (AlertsNeedConfirmation $e) {
            throw ValidationException::withMessages(['alertas' => implode("\n", $e->messages), 'assinatura' => $e->signature]);
        }
    }

    /** Volta para a lista como ela estava (filtros e página), com o aviso. */
    protected function saved(string $message, int $rows): RedirectResponse
    {
        Inertia::flash('toast', [
            'type' => $rows === 0 ? 'info' : 'success',
            'message' => trans_choice($message, $rows),
        ]);

        return back(fallback: route($this->indexRoute()));
    }
}
