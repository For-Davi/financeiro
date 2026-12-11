<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Enums\EntityKind;
use App\Domain\Services\BalanceGroup;
use App\Domain\Services\BalanceService;
use App\Domain\Services\BalanceTotals;
use App\Domain\Services\OriginBalance;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `get_balance` (seção 8.2): saldo devedor = lançamentos − recebimentos, por devedor e **competência**.
 * Positivo = ainda deve; negativo = pagou a mais. O cálculo é do {@see BalanceService}; esta tool só o conta
 * ao modelo, com a `situacao` por extenso para ele não errar o sinal.
 *
 * Sem `member` é o saldo de **todos** os devedores (com a quebra por devedor). Sem período, é o saldo de todas as
 * competências; o prompt manda o agente passar o ano de hoje quando o usuário não disser o ano.
 */
final class GetBalanceTool extends ReadTool
{
    /** Linhas de cada quebra que vão ao modelo (o total vale para todas). */
    private const MAX_PERIODS = 60;

    private const MAX_ORIGINS = 30;

    private const MAX_MEMBERS = 50;

    public function __construct(
        private readonly BalanceService $balances,
        private readonly ToolArguments $args,
    ) {}

    public function name(): string
    {
        return 'get_balance';
    }

    public function description(): Stringable|string
    {
        return 'Saldo devedor (lançamentos menos recebimentos) de um devedor ou de todos, por competência. '
            .'Positivo = ainda deve; negativo = pagou a mais. Devolve totais e a quebra por competência, por origem e (sem member) por devedor.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('Devedor: nome ou id. Sem isso, o saldo é de todos os devedores.'),
            'period_from' => $schema->string()->description('Competência inicial, inclusive: AAAA-MM. Sem período, vale tudo.'),
            'period_to' => $schema->string()->description('Competência final, inclusive: AAAA-MM.'),
        ];
    }

    protected function run(Request $request): array
    {
        $member = $this->args->entity($request, 'member', EntityKind::Member);
        $from = $this->args->period($request, 'period_from');
        $to = $this->args->period($request, 'period_to');

        $balance = $this->balances->balance($member[0] ?? null, $from, $to);
        $totals = $balance->totals;
        $notes = [];

        $periods = array_slice($balance->byPeriod, 0, self::MAX_PERIODS);
        $origins = array_slice($balance->byOrigin, 0, self::MAX_ORIGINS);
        $members = array_slice($balance->byMember, 0, self::MAX_MEMBERS);

        foreach ([['competências', $balance->byPeriod, self::MAX_PERIODS], ['origens', $balance->byOrigin, self::MAX_ORIGINS], ['devedores', $balance->byMember, self::MAX_MEMBERS]] as [$what, $all, $max]) {
            if (count($all) > $max) {
                $notes[] = sprintf('A quebra por %s mostra só as primeiras %d de %d; os totais valem para todas.', $what, $max, count($all));
            }
        }

        return ToolPresenter::compact([
            'devedor' => $member === null ? 'todos os devedores' : $member[1],
            'competencia' => match (true) {
                $from !== null && $to !== null => $from->equals($to) ? $from->label() : "de {$from->label()} a {$to->label()}",
                $from !== null => "a partir de {$from->label()}",
                $to !== null => "até {$to->label()}",
                default => 'todas',
            },
            'saldo' => $totals->balance()->format(),
            'situacao' => match (true) {
                $totals->isEmpty() => 'sem lançamentos nem recebimentos nesse recorte',
                $totals->balance()->isPositive() => 'ainda deve',
                $totals->balance()->isNegative() => 'pagou a mais',
                default => 'quitado (saldo zero)',
            },
            'lancamentos' => $totals->movements->format(),
            'qtd_lancamentos' => $totals->movementCount,
            'recebimentos' => $totals->receipts->format(),
            'qtd_recebimentos' => $totals->receiptCount,
            'por_competencia' => $periods === [] ? null : array_map(fn (BalanceGroup $g): array => [
                'competencia' => ToolPresenter::period((string) $g->key),
            ] + $this->totals($g->totals), $periods),
            'por_origem' => $origins === [] ? null : array_map($this->origin(...), $origins),
            'por_devedor' => $members === [] ? null : array_map(fn (BalanceGroup $g): array => ToolPresenter::compact([
                'id' => $g->key,
                'nome' => ToolPresenter::text($g->label, 60) ?? 'sem devedor',
            ]) + $this->totals($g->totals), $members),
            'avisos' => $notes === [] ? null : $notes,
        ]);
    }

    /** @return array<string, mixed> */
    private function totals(BalanceTotals $totals): array
    {
        return [
            'lancamentos' => $totals->movements->format(),
            'recebimentos' => $totals->receipts->format(),
            'saldo' => $totals->balance()->format(),
        ];
    }

    /** @return array<string, mixed> */
    private function origin(OriginBalance $origin): array
    {
        return ToolPresenter::compact([
            'origem' => ToolPresenter::text($origin->name, 60) ?? 'sem origem',
            'tipo' => $origin->kind?->label(),
            'vencimento' => $origin->payday === null ? null : 'dia '.$origin->payday,
            'arquivada' => $origin->archived ? true : null,
            'lancamentos' => $origin->total->format(),
            'quantidade' => $origin->count,
        ]);
    }
}
