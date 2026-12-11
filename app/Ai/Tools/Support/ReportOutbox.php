<?php

namespace App\Ai\Tools\Support;

/**
 * Os relatórios que as tools pediram **nesta mensagem**, à espera de envio. É o par da {@see ProposalSession} para
 * arquivos: o modelo só recebe um resumo ("o arquivo vai em seguida") e o `AgentHandler` lê {@see self::requested()}
 * depois da execução para gerar e mandar cada um. Quem monta o agente cria **uma por mensagem** (o `nutgram:run` é um
 * processo longo: estado compartilhado vazaria de uma conversa para outra).
 *
 * Há um **teto por mensagem** ({@see self::MAX_PER_MESSAGE}): cada arquivo custa tempo e memória, e um modelo que se perde
 * num laço não pode travar o bot gerando PDFs.
 */
final class ReportOutbox
{
    public const MAX_PER_MESSAGE = 2;

    /** @var array<string, ReportRequest> por nome de arquivo: pedir o mesmo relatório de novo não gera outro */
    private array $requests = [];

    public function isFull(): bool
    {
        return count($this->requests) >= self::MAX_PER_MESSAGE;
    }

    public function has(ReportRequest $request): bool
    {
        return isset($this->requests[$request->key()]);
    }

    public function add(ReportRequest $request): void
    {
        $this->requests[$request->key()] = $request;
    }

    /**
     * Na ordem em que foram pedidos.
     *
     * @return list<ReportRequest>
     */
    public function requested(): array
    {
        return array_values($this->requests);
    }
}
