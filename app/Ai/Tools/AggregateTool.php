<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\MovementFilterSchema;
use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Queries\AggregateBy;
use App\Domain\Queries\AggregateMetric;
use App\Domain\Queries\AggregateRow;
use App\Domain\Queries\MovementReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `aggregate` (seção 8.2): soma, contagem ou média dos lançamentos, agrupadas por devedor, origem, categoria,
 * competência ou vencimento, com os mesmos filtros de `query_movements`. É a ferramenta de "total da fatura do
 * Nubank em janeiro" (origem + competência) e de "quanto cada um deve".
 *
 * Sempre devolve também o **total geral** do filtro, calculado à parte: a média geral não é a média das
 * médias, e o modelo não deve somar grupos de cabeça.
 */
final class AggregateTool extends ReadTool
{
    /** Grupos mostrados; o total de grupos vem em `total_de_grupos`. */
    private const MAX_GROUPS = 50;

    public function __construct(
        private readonly MovementReader $reader,
        private readonly ToolArguments $args,
    ) {}

    public function name(): string
    {
        return 'aggregate';
    }

    public function description(): Stringable|string
    {
        return 'Soma, conta ou tira a média dos lançamentos (valores por parcela), com os mesmos filtros de query_movements, '
            .'opcionalmente agrupando por devedor, origem, categoria, competência ou vencimento da origem. Sempre devolve também o total geral.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'metric' => $schema->string()->enum(AggregateMetric::class)->description('O que calcular: sum (soma), count (quantidade) ou avg (média por parcela).')->required(),
            'group_by' => $schema->string()->enum(AggregateBy::class)->description('Agrupar por. Sem isso, devolve só o total geral.'),
        ] + MovementFilterSchema::fields($schema);
    }

    protected function run(Request $request): array
    {
        $metric = $this->args->enum($request, 'metric', AggregateMetric::class)
            ?? throw new ToolInputException('metric é obrigatório: sum, count ou avg.');
        $by = $this->args->enum($request, 'group_by', AggregateBy::class);
        $parsed = $this->args->movementFilter($request);

        $total = $this->reader->aggregate($parsed->filter)[0];

        $result = [
            'filtros' => $parsed->applied === [] ? ['nenhum (todos os lançamentos)'] : $parsed->applied,
            'metrica' => match ($metric) {
                AggregateMetric::Sum => 'soma',
                AggregateMetric::Count => 'quantidade',
                AggregateMetric::Avg => 'média por parcela',
            },
            'total_geral' => $this->metrics($total, $metric),
        ];

        if ($by === null) {
            return $result;
        }

        $groups = $this->reader->aggregate($parsed->filter, $by);

        if (in_array($by, [AggregateBy::Member, AggregateBy::Origin, AggregateBy::Category], true)) {
            $groups = $this->rankedBy($groups, $metric);
        }

        $result['agrupado_por'] = match ($by) {
            AggregateBy::Member => 'devedor',
            AggregateBy::Origin => 'origem',
            AggregateBy::Category => 'categoria',
            AggregateBy::Period => 'competência',
            AggregateBy::Payday => 'vencimento da origem',
        };
        $result['total_de_grupos'] = count($groups);
        $result['grupos'] = array_map(fn (AggregateRow $row): array => $this->present($row, $by, $metric), array_slice($groups, 0, self::MAX_GROUPS));

        if (count($groups) > self::MAX_GROUPS) {
            $result['aviso'] = sprintf('Mostrando os primeiros %d de %d grupos; o total geral vale para todos.', self::MAX_GROUPS, count($groups));
        }

        return $result;
    }

    /**
     * A ordem do domínio é pela soma; quem pede contagem ou média quer o maior nessa métrica primeiro.
     * "Sem …" continua por último.
     *
     * @param  list<AggregateRow>  $rows
     * @return list<AggregateRow>
     */
    private function rankedBy(array $rows, AggregateMetric $metric): array
    {
        if ($metric === AggregateMetric::Sum) {
            return $rows;
        }

        // `usort` é estável (PHP 8+): o empate fica na ordem do domínio (soma, depois nome).
        usort($rows, fn (AggregateRow $a, AggregateRow $b): int => ($a->key === null) <=> ($b->key === null)
            ?: ($metric === AggregateMetric::Count ? $b->count <=> $a->count : $b->average()->compare($a->average())));

        return $rows;
    }

    /** @return array<string, mixed> */
    private function metrics(AggregateRow $row, AggregateMetric $metric): array
    {
        return match ($metric) {
            AggregateMetric::Sum => ['soma' => $row->sum->format(), 'quantidade' => $row->count],
            AggregateMetric::Count => ['quantidade' => $row->count],
            AggregateMetric::Avg => ['media' => $row->average()->format(), 'quantidade' => $row->count],
        };
    }

    /** @return array<string, mixed> */
    private function present(AggregateRow $row, AggregateBy $by, AggregateMetric $metric): array
    {
        $label = match ($by) {
            AggregateBy::Member, AggregateBy::Origin, AggregateBy::Category => [
                'id' => $row->key,
                'nome' => ToolPresenter::text($row->label, 60) ?? 'sem '.$by->entity()->label(),
            ],
            AggregateBy::Period => ['competencia' => ToolPresenter::period((string) $row->key)],
            AggregateBy::Payday => ['vencimento' => $row->key === null ? 'sem vencimento' : 'dia '.$row->key],
        };

        return ToolPresenter::compact($label + $this->metrics($row, $metric));
    }
}
