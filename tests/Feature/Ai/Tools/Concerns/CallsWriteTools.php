<?php

namespace Tests\Feature\Ai\Tools\Concerns;

use App\Ai\Tools\Support\ProposalSession;
use App\Models\PendingAction;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Tests\Feature\Domain\Concerns\MakesPendingActions;

/**
 * Apoio dos testes das tools de **proposta** (F3-04): o autor admin e o "hoje" de `MakesPendingActions` (10/12/2026),
 * uma {@see ProposalSession} como a que o registro de tools (F3-05) cria por mensagem, e a chamada à tool do jeito que o
 * SDK a faria (`handle(Request)`), devolvendo o JSON que o modelo leria.
 */
trait CallsWriteTools
{
    use MakesPendingActions;

    protected ProposalSession $sessao;

    protected function prepararEscrita(): void
    {
        $this->prepararServico();

        $this->sessao = new ProposalSession($this->autor, $this->autor->telegram_id);
    }

    /**
     * @param  class-string<Tool>  $classe
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    protected function chamarEscrita(string $classe, array $argumentos = []): array
    {
        $saida = (string) $this->app->make($classe, ['session' => $this->sessao])->handle(new Request($argumentos));

        $json = json_decode($saida, true);

        $this->assertIsArray($json, "a tool devolveu algo que não é JSON: {$saida}");

        return $json;
    }

    /** Exige que a resposta diga que a proposta foi criada (ou revisada) e devolve a pendência dela. */
    protected function pendenciaDe(array $resposta): PendingAction
    {
        $ok = ($resposta['criada'] ?? false) || ($resposta['revisada'] ?? false);

        $this->assertTrue($ok, 'a proposta devia ter sido aceita; a tool disse: '.json_encode($resposta, JSON_UNESCAPED_UNICODE));
        $this->assertIsString($resposta['id']);

        return PendingAction::query()->findOrFail($resposta['id']);
    }

    protected function totalDePendencias(): int
    {
        return PendingAction::query()->count();
    }
}
