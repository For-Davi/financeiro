<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\MovementFilterSchema;
use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Queries\MovementOrder;
use App\Domain\Queries\MovementReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `query_movements` (seção 8.2): lista lançamentos com filtros opcionais que se combinam.
 *
 * Devolve as linhas (até `limit`), **quantos** lançamentos casam e a **soma de todos eles**, mesmo quando a
 * lista é cortada: assim o modelo cita o total certo sem somar nada de cabeça (regra 4 do prompt).
 */
final class QueryMovementsTool extends ReadTool
{
    public function __construct(
        private readonly MovementReader $reader,
        private readonly ToolArguments $args,
    ) {}

    public function name(): string
    {
        return 'query_movements';
    }

    public function description(): Stringable|string
    {
        return 'Lista lançamentos (compras; uma linha por parcela) com filtros opcionais combinados. Devolve as linhas, '
            .'o total de lançamentos que casam e a soma de todos eles. Competência é o mês de pagamento; data da compra é o dia da compra. '
            .'Valores são por parcela.';
    }

    public function schema(JsonSchema $schema): array
    {
        return MovementFilterSchema::fields($schema) + [
            'order' => $schema->string()->enum(MovementOrder::class)->description('Ordem das linhas. Padrão: date_buy_desc (compras mais recentes primeiro).'),
            'limit' => $schema->integer()->description('Quantas linhas mostrar (padrão 25, máximo 100). O total e a soma valem para todas as que casam.'),
        ];
    }

    protected function run(Request $request): array
    {
        $parsed = $this->args->movementFilter($request);
        $order = $this->args->enum($request, 'order', MovementOrder::class) ?? MovementOrder::DateBuyDesc;
        $limit = $this->args->limit($request, MovementReader::DEFAULT_LIMIT, MovementReader::MAX_LIMIT);

        $page = $this->reader->search($parsed->filter, $order, $limit);

        $result = [
            'filtros' => $parsed->applied === [] ? ['nenhum (todos os lançamentos)'] : $parsed->applied,
            'total_de_lancamentos' => $page->total,
            'soma_de_todos' => $page->sum->format(),
            'mostrando' => count($page->rows),
            'lancamentos' => array_map(ToolPresenter::movement(...), $page->rows),
        ];

        if ($page->isTruncated()) {
            $result['aviso'] = sprintf(
                'Mostrando %d de %d. A soma acima é de todos os %d. Para ver o resto, refine os filtros ou aumente limit (máximo %d).',
                count($page->rows), $page->total, $page->total, MovementReader::MAX_LIMIT,
            );
        }

        return $result;
    }
}
