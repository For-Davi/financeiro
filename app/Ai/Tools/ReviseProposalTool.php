<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ProposalSchema;
use App\Ai\Tools\Support\ProposalSession;
use App\Ai\Tools\Support\ProposalSummary;
use App\Ai\Tools\Support\RevisionBuilder;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\OriginKind;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Services\PendingActionService;
use App\Models\PendingAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `revise_proposal` (seção 8.3 e 4.2): corrige uma proposta que **ainda espera o clique** ("é 2026", "muda para
 * 12x", "era a Maria"). O modelo manda o id da proposta (está no CONTEXTO AUTOMÁTICO) e **só o que mudou**; o
 * {@see RevisionBuilder} refaz a proposta com os mesmos argumentos da `propose_*` do tipo dela, e o
 * `PendingActionService::revise` revalida, atualiza o payload e recomeça o prazo. O tipo não muda.
 *
 * Só enxerga propostas **do mesmo usuário e do mesmo chat** da mensagem (as que o CONTEXTO AUTOMÁTICO lista);
 * qualquer outro id volta como "não encontrei", sem revelar que existe. Com erro de validação a proposta antiga
 * fica como estava. A mensagem do bot é editada depois pelo `AgentHandler` (F3-06), a partir da
 * {@see ProposalSession}.
 */
final class ReviseProposalTool extends WriteTool
{
    public function __construct(
        ProposalSession $session,
        PendingActionService $proposals,
        ProposalSummary $summary,
        private readonly RevisionBuilder $revisions,
    ) {
        parent::__construct($session, $proposals, $summary);
    }

    public function name(): string
    {
        return 'revise_proposal';
    }

    public function description(): Stringable|string
    {
        return 'Corrige uma proposta que ainda espera o clique do usuário ("é 2026", "muda para 12x", "era a Maria"): mande o id dela e SÓ os campos que mudam '
            .'(os mesmos nomes da propose_* do tipo dela). Não muda o tipo da proposta. Em propostas com vários itens, item escolhe qual (sem ele vale para todos). '
            .'Para tirar um campo use clear. Não grava nada.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('Id da proposta (de "Propostas aguardando clique").')->required(),
            'item' => $schema->integer()->description('Em proposta com vários itens: qual item (1, 2…). Sem isso, a mudança vale para todos.'),
            'value' => $schema->string()->description('Novo valor em reais.'),
            'value_mode' => $schema->string()->enum(AmountMode::class)->description('Lançar compras: per_installment (valor de cada parcela) ou total.'),
            'quantity' => $schema->integer()->description('Lançar compras: novo número de parcelas.'),
            'first_period' => $schema->string()->description('Lançar compras: competência da primeira parcela, AAAA-MM.'),
            'date_buy' => $schema->string()->description('Lançamentos: data da compra, dd/mm/aaaa.'),
            'date_receipt' => $schema->string()->description('Recebimentos: data do recebimento, dd/mm/aaaa.'),
            'period' => $schema->string()->description('Recebimentos e alterações: competência, AAAA-MM.'),
            'shift_months' => $schema->integer()->description('Alterar lançamentos: meses a adiantar (positivo) ou antecipar (negativo).'),
            'member' => $schema->string()->description('Devedor: nome ou id.'),
            'origin' => $schema->string()->description('Origem: nome ou id.'),
            'category' => $schema->string()->description('Categoria: nome ou id.'),
            'description' => $schema->string()->description('Descrição.'),
            'name' => $schema->string()->description('Cadastro: o nome (novo ou novo nome).'),
            'aliases' => $schema->array()->items($schema->string())->description('Criar devedor: apelidos (substitui a lista).'),
            'origin_kind' => $schema->string()->enum(OriginKind::class)->description('Criar origem: card, bank, batch ou other.'),
            'payday' => $schema->integer()->description('Criar origem: dia do vencimento, 1 a 31.'),
            'holder' => $schema->string()->description('Criar origem: titular (devedor): nome ou id.'),
            'ids' => $schema->array()->items($schema->integer())->description('Alterar ou apagar: troca os ids atingidos.'),
            'clear' => ProposalSchema::clear($schema, 'Campos a TIRAR da proposta.', RevisionBuilder::CLEARABLE),
        ];
    }

    protected function run(Request $request): array
    {
        $id = trim((string) $request->string('id'));

        if (! Str::isUuid($id)) {
            throw new ToolInputException('id deve ser o id da proposta, como aparece em "Propostas aguardando clique".');
        }

        // Só as do próprio usuário e deste chat: é o que o CONTEXTO AUTOMÁTICO mostra ao modelo.
        $pending = PendingAction::query()
            ->where('telegram_user_id', $this->session->author->getKey())
            ->where('chat_id', $this->session->chatId)
            ->find($id);

        if ($pending === null) {
            throw new ToolInputException('Não encontrei essa proposta neste chat. Confira o id em "Propostas aguardando clique".');
        }

        try {
            $current = $pending->proposal();
        } catch (InvalidProposalPayload $e) {
            report($e);

            throw new ToolInputException('Não consegui ler essa proposta. Peça ao usuário para cancelá-la (❌) e refazer o pedido.');
        }

        $built = $this->revisions->rebuild($current, $request);

        return $this->report(
            $this->proposals->revise($id, (int) $this->session->author->telegram_id, $built->proposal),
            $built,
            revised: true,
        );
    }
}
