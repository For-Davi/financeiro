<?php

namespace App\Ai\Tools\Support;

use App\Domain\Services\ValidationResult;
use App\Models\PendingAction;
use App\Models\TelegramUser;

/**
 * O que as tools de proposta precisam saber da **mensagem em andamento**: quem pediu (o autor da pendência) e
 * em que chat. Quem monta o agente (registro de tools, F3-05) cria **uma por mensagem** e a entrega a cada tool
 * de escrita; nada fica guardado entre mensagens (o `nutgram:run` é um processo longo, estado global vazaria
 * de uma conversa para a outra).
 *
 * Também **coleta as propostas** que as tools criaram ou revisaram: o modelo só recebe um resumo, e o que o
 * usuário vê (a tabela com os botões) é gerado pelo PHP a partir da pendência (PROJETO.md, 4.1, item 7).
 * Depois da execução, o `AgentHandler` (F3-06) lê {@see self::proposed()} e, para cada uma, **envia** o preview
 * (pendência sem `message_id`) ou **edita** a mensagem que já existe (pendência revisada, com `message_id`).
 */
final class ProposalSession
{
    /** @var array<string, ProposedAction> por id da pendência: revisar a mesma proposta de novo troca a anterior */
    private array $proposed = [];

    public function __construct(
        public readonly TelegramUser $author,
        public readonly int $chatId,
    ) {}

    public function record(PendingAction $pending, ValidationResult $validation): void
    {
        $this->proposed[(string) $pending->getKey()] = new ProposedAction($pending, $validation);
    }

    /**
     * As propostas criadas ou revisadas nesta mensagem, na ordem em que apareceram pela primeira vez.
     *
     * @return list<ProposedAction>
     */
    public function proposed(): array
    {
        return array_values($this->proposed);
    }
}
