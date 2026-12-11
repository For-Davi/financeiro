<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Queries\ReceiptReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `query_receipts` (seção 8.2): lista os recebimentos (dinheiro que o devedor pagou), com filtros opcionais.
 * Como em `query_movements`, devolve também quantos casam e a **soma de todos**, mesmo com a lista cortada.
 *
 * Competência (`period_*`) é o mês que o pagamento quita; data (`date_*`) é o dia em que o dinheiro entrou.
 * Do mais novo ao mais antigo, para o corte tirar o mais velho.
 */
final class QueryReceiptsTool extends ReadTool
{
    public function __construct(
        private readonly ReceiptReader $reader,
        private readonly ToolArguments $args,
    ) {}

    public function name(): string
    {
        return 'query_receipts';
    }

    public function description(): Stringable|string
    {
        return 'Lista recebimentos (dinheiro que o devedor pagou) com filtros opcionais. Devolve as linhas, o total de recebimentos '
            .'que casam e a soma de todos. Competência é o mês que o pagamento quita; data é o dia em que o dinheiro entrou.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('Devedor: nome ou id.'),
            'period_from' => $schema->string()->description('Competência inicial, inclusive: AAAA-MM.'),
            'period_to' => $schema->string()->description('Competência final, inclusive: AAAA-MM.'),
            'date_from' => $schema->string()->description('Data do recebimento inicial, inclusive: dd/mm/aaaa.'),
            'date_to' => $schema->string()->description('Data do recebimento final, inclusive: dd/mm/aaaa.'),
            'min_value' => $schema->string()->description('Valor mínimo, ex.: 100,00.'),
            'max_value' => $schema->string()->description('Valor máximo.'),
            'text' => $schema->string()->description('Trecho da descrição.'),
            'limit' => $schema->integer()->description('Quantas linhas mostrar (padrão 25, máximo 100). O total e a soma valem para todas as que casam.'),
        ];
    }

    protected function run(Request $request): array
    {
        $parsed = $this->args->receiptFilter($request);
        $limit = $this->args->limit($request, ReceiptReader::DEFAULT_LIMIT, ReceiptReader::MAX_LIMIT);

        $page = $this->reader->search($parsed->filter, $limit);

        $result = [
            'filtros' => $parsed->applied === [] ? ['nenhum (todos os recebimentos)'] : $parsed->applied,
            'total_de_recebimentos' => $page->total,
            'soma_de_todos' => $page->sum->format(),
            'mostrando' => count($page->rows),
            'recebimentos' => array_map(ToolPresenter::receipt(...), $page->rows),
        ];

        if ($page->isTruncated()) {
            $result['aviso'] = sprintf(
                'Mostrando %d de %d (os mais recentes). A soma acima é de todos os %d. Para ver o resto, refine os filtros ou aumente limit (máximo %d).',
                count($page->rows), $page->total, $page->total, ReceiptReader::MAX_LIMIT,
            );
        }

        return $result;
    }
}
