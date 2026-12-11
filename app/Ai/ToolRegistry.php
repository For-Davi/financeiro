<?php

namespace App\Ai;

use App\Ai\Tools\AgentTool;
use App\Ai\Tools\AggregateTool;
use App\Ai\Tools\FindEntitiesTool;
use App\Ai\Tools\GetBalanceTool;
use App\Ai\Tools\ListInstallmentsTool;
use App\Ai\Tools\ProposeDeleteMovementsTool;
use App\Ai\Tools\ProposeDeleteReceiptTool;
use App\Ai\Tools\ProposeEntityChangeTool;
use App\Ai\Tools\ProposeMovementsTool;
use App\Ai\Tools\ProposeReceiptTool;
use App\Ai\Tools\ProposeUpdateMovementsTool;
use App\Ai\Tools\ProposeUpdateReceiptTool;
use App\Ai\Tools\QueryMovementsTool;
use App\Ai\Tools\QueryReceiptsTool;
use App\Ai\Tools\ReviseProposalTool;
use App\Ai\Tools\Support\ProposalSession;
use App\Domain\Enums\Role;
use App\Models\TelegramUser;
use Illuminate\Contracts\Container\Container;

/**
 * Quais tools cada **papel** recebe (PROJETO.md, seções 8.2, 8.3 e 9). Quem só consulta (viewer) recebe as seis
 * de leitura; quem administra recebe também as oito de proposta. A autoridade é o {@see Role} que o middleware
 * resolveu pelo `.env`, nunca o que o modelo ou a linha de `telegram_users` dizem.
 *
 * É a **primeira** de duas travas: o viewer nem vê as tools de escrita. A segunda é o próprio
 * `PendingActionService::propose`, que recusa quem não é admin no `.env` (mesmo se esta aqui falhasse).
 *
 * Cada mensagem ganha tools **novas** e uma {@see ProposalSession} nova (autor + chat). Nada fica guardado no
 * registro: o `nutgram:run` é um processo longo, e uma sessão compartilhada misturaria as propostas de duas
 * conversas. A **ordem** das listas abaixo é fixa de propósito: as definições das tools vão no prefixo cacheado do
 * prompt, e trocar a ordem invalida o cache.
 *
 * `generate_report` (seção 8.2) entra aqui junto com a F4-02; hoje as tools são as 14 que o prompt cita.
 */
final class ToolRegistry
{
    /** Consultas (seção 8.2): só leem; todo papel as recebe. */
    public const READ_TOOLS = [
        FindEntitiesTool::class,
        QueryMovementsTool::class,
        AggregateTool::class,
        GetBalanceTool::class,
        ListInstallmentsTool::class,
        QueryReceiptsTool::class,
    ];

    /** Propostas (seção 8.3): só criam ou mudam uma pendência; só o admin as recebe. */
    public const WRITE_TOOLS = [
        ProposeMovementsTool::class,
        ProposeUpdateMovementsTool::class,
        ProposeDeleteMovementsTool::class,
        ProposeReceiptTool::class,
        ProposeUpdateReceiptTool::class,
        ProposeDeleteReceiptTool::class,
        ProposeEntityChangeTool::class,
        ReviseProposalTool::class,
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  TelegramUser  $author  quem escreveu (vira o autor das pendências)
     * @param  Role  $role  o papel resolvido pelo `.env` para esta mensagem
     * @param  int  $chatId  o chat da mensagem
     */
    public function forMessage(TelegramUser $author, Role $role, int $chatId): MessageTools
    {
        $session = new ProposalSession($author, $chatId);

        $tools = array_map(
            fn (string $class): AgentTool => $this->container->make($class),
            self::READ_TOOLS,
        );

        if ($role->canWrite()) {
            foreach (self::WRITE_TOOLS as $class) {
                $tools[] = $this->container->make($class, ['session' => $session]);
            }
        }

        return new MessageTools($tools, $session);
    }
}
