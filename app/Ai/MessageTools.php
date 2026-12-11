<?php

namespace App\Ai;

use App\Ai\Tools\AgentTool;
use App\Ai\Tools\Support\ProposalSession;
use App\Ai\Tools\Support\ReportOutbox;

/**
 * As tools de **uma mensagem**, a {@see ProposalSession} que as oito de escrita repartem e a {@see ReportOutbox} do
 * `generate_report`: o que {@see ToolRegistry::forMessage()} devolve. O agente recebe {@see self::$tools}; o
 * `AgentHandler` (F3-06) guarda {@see self::$session} para, depois da execução, enviar ou editar o preview de cada
 * proposta que as tools criaram, e {@see self::$outbox} para gerar e enviar os relatórios pedidos (F4-02). Nada daqui
 * vive além da mensagem.
 */
final class MessageTools
{
    /**
     * @param  list<AgentTool>  $tools  na ordem de {@see ToolRegistry}: ela é parte do prefixo cacheado do prompt
     */
    public function __construct(
        public readonly array $tools,
        public readonly ProposalSession $session,
        public readonly ReportOutbox $outbox,
    ) {}

    /**
     * Os nomes que o modelo enxerga (`name()` de cada tool), na ordem.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (AgentTool $tool): string => $tool->name(), $this->tools);
    }
}
