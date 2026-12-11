<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\BuiltProposal;
use App\Ai\Tools\Support\ProposalSession;
use App\Ai\Tools\Support\ProposalSummary;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Proposals\Proposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Services\ProposalResult;

/**
 * Base das tools de **proposta** (PROJETO.md, 8.3): `propose_*` e `revise_proposal`. **Nenhuma grava no banco de
 * domínio**: elas só montam uma {@see Proposal} e a entregam ao `PendingActionService`,
 * que a valida (erros e alertas da seção 7.1) e a guarda em `pending_actions` esperando o clique de um admin
 * (princípio central, seção 1). Quem grava é o PHP, depois do ✅.
 *
 * O que o modelo lê de volta é um JSON curto: se a proposta foi criada, o `id`, o `resumo` já calculado, os
 * `alertas` e uma `orientacao` que lembra as regras 1 e 2 do prompt (ainda não foi salvo; não repita a tabela).
 * A tabela de verdade o usuário vê pelo PHP: a tool só registra a pendência na {@see ProposalSession}, de onde o
 * `AgentHandler` (F3-06) a tira para enviar. Erro de validação não cria nada e volta como `criada: false`.
 *
 * `PendingActionService::propose` recusa quem não é admin no `.env` (lançando `ActionException`, que o
 * {@see AgentTool} devolve como `{"erro": …}`): mesmo que o registro das tools (F3-05) falhe em esconder estas tools
 * de um viewer, a proposta não sai.
 */
abstract class WriteTool extends AgentTool
{
    public function __construct(
        protected readonly ProposalSession $session,
        protected readonly PendingActionService $proposals,
        protected readonly ProposalSummary $summary,
    ) {}

    protected function unexpectedFailure(): string
    {
        return 'Não consegui preparar essa proposta agora. Nada foi criado nem alterado. Tente de novo em instantes.';
    }

    /**
     * Registra a proposta na sessão (se aceita) e conta o resultado ao modelo.
     *
     * @return array<string, mixed>
     */
    protected function report(ProposalResult $result, BuiltProposal $built, bool $revised): array
    {
        $key = $revised ? 'revisada' : 'criada';

        if (! $result->accepted()) {
            return [
                $key => false,
                'erros' => array_map(static fn (string $message): ?string => ToolPresenter::text($message, 300), $result->validation->errorMessages()),
                'orientacao' => $revised
                    ? 'Nada mudou: a proposta anterior continua como estava. Corrija o que for seu e tente de novo uma vez, ou conte ao usuário o que faltou.'
                    : 'Nenhuma proposta foi criada. Corrija o que for seu e tente de novo uma vez, ou conte ao usuário o que faltou.',
            ];
        }

        $pending = $result->pending;

        $this->session->record($pending, $result->validation);

        $warnings = array_map(static fn (string $message): ?string => ToolPresenter::text($message, 300), $result->validation->warningMessages());

        return ToolPresenter::compact([
            $key => true,
            'id' => (string) $pending->getKey(),
            'tipo' => $pending->type->label(),
            'resumo' => $this->summary->of($built->proposal),
            'alertas' => $warnings === [] ? null : $warnings,
            'avisos_do_sistema' => $built->notes === [] ? null : $built->notes,
            'orientacao' => $revised
                ? 'A proposta foi atualizada e o sistema vai editar a mensagem dela. Ela AINDA NÃO foi gravada. Diga em uma frase curta que corrigiu e que falta conferir e confirmar. Não repita a tabela nem diga que foi salva.'
                : 'A proposta AINDA NÃO foi gravada: o sistema vai mostrar a tabela de conferência com os botões. Diga em uma frase curta que está pronta para conferir (e passe adiante os avisos do sistema, se houver). Não repita a tabela nem diga que foi salva.',
        ]);
    }
}
