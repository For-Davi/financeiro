<?php

namespace App\Domain\Legacy;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Reagrupa as parcelas que vieram do legado sem `group_id` (compras anteriores à coluna).
 * É um passo separado e pedido de propósito: o importador continua copiando o legado como está.
 *
 * O legado gravava todas as parcelas de uma compra de uma só vez, com os mesmos devedor, origem,
 * categoria, descrição, data da compra, valor e total N, em competências seguidas. Só se junta o
 * que ainda bate em tudo isso e não repete número de parcela. Na dúvida, fica avulsa.
 *
 * Grava apenas `group_id` (valor, competência e `updated_at` não mudam).
 */
final class LegacyRegrouper
{
    public function __construct(private readonly Connection $target) {}

    public function regroup(bool $dryRun = false): LegacyRegroupResult
    {
        $purchases = [];
        $alone = [];
        $ambiguous = [];

        foreach ($this->candidatesBySignature() as $rows) {
            if (count($rows) === 1) {
                $alone[] = $rows[0]['id'];

                continue;
            }

            $found = $this->separate($rows);

            if ($found === null) {
                array_push($ambiguous, ...array_column($rows, 'id'));

                continue;
            }

            array_push($purchases, ...$found);
        }

        if (! $dryRun) {
            $this->write($purchases);
        }

        sort($alone);
        sort($ambiguous);

        return new LegacyRegroupResult(
            purchases: count($purchases),
            installments: array_sum(array_map(count(...), $purchases)),
            incompletePurchases: count(array_filter($purchases, fn (array $rows): bool => count($rows) < $rows[0]['total'])),
            aloneIds: $alone,
            ambiguousIds: $ambiguous,
            dryRun: $dryRun,
        );
    }

    /**
     * Parcelas sem grupo, separadas pelo que tem de ser igual entre as parcelas de uma mesma compra.
     * A comparação é feita no PHP, exata: a collation do MySQL igualaria "Cafe" e "café".
     *
     * @return array<string, list<array{id: int, number: int, total: int, created_at: string}>>
     */
    private function candidatesBySignature(): array
    {
        $rows = $this->target->table('movements')
            ->whereNull('group_id')
            ->where('installment', 'like', '%/%')
            ->orderBy('id')
            ->get(['id', 'installment', 'period', 'member_id', 'origin_id', 'category_id', 'description', 'date_buy', 'value', 'created_at']);

        $signatures = [];

        foreach ($rows as $row) {
            if (preg_match('/^(\d+)\/(\d+)$/', (string) $row->installment, $m) !== 1) {
                continue;
            }

            [$number, $total] = [(int) $m[1], (int) $m[2]];

            if ($total < 2 || $number < 1 || $number > $total) {
                continue;
            }

            // Mês da 1ª parcela: é o mesmo para todas quando as competências são seguidas.
            [$year, $month] = array_map(intval(...), explode('-', (string) $row->period));
            $firstMonth = $year * 12 + ($month - 1) - ($number - 1);

            $signature = serialize([
                $row->member_id, $row->origin_id, $row->category_id, $row->description,
                $row->date_buy, (string) $row->value, $total, $firstMonth,
            ]);

            $signatures[$signature][] = [
                'id' => (int) $row->id,
                'number' => $number,
                'total' => $total,
                'created_at' => (string) $row->created_at,
            ];
        }

        return $signatures;
    }

    /**
     * Compras de mesma assinatura. Sem número repetido, é uma só. Com número repetido (duas compras
     * iguais no mesmo dia), separa pelo instante da gravação — e só aceita se **cada** parte vier
     * completa; senão devolve `null` e nada é agrupado.
     *
     * @param  list<array{id: int, number: int, total: int, created_at: string}>  $rows
     * @return list<list<array{id: int, number: int, total: int, created_at: string}>>|null
     */
    private function separate(array $rows): ?array
    {
        if ($this->numbersAreUnique($rows)) {
            return [$rows];
        }

        $byMoment = [];

        foreach ($rows as $row) {
            $byMoment[$row['created_at']][] = $row;
        }

        foreach ($byMoment as $sameMoment) {
            if (count($sameMoment) !== $sameMoment[0]['total'] || ! $this->numbersAreUnique($sameMoment)) {
                return null;
            }
        }

        return array_values($byMoment);
    }

    /** @param  list<array{number: int}>  $rows */
    private function numbersAreUnique(array $rows): bool
    {
        return count(array_unique(array_column($rows, 'number'))) === count($rows);
    }

    /**
     * Query builder, e não o model, para não mexer em `updated_at`.
     *
     * @param  list<list<array{id: int}>>  $purchases
     */
    private function write(array $purchases): void
    {
        $this->target->transaction(function () use ($purchases): void {
            foreach ($purchases as $rows) {
                $this->target->table('movements')
                    ->whereIn('id', array_column($rows, 'id'))
                    ->whereNull('group_id')
                    ->update(['group_id' => (string) Str::uuid()]);
            }
        });
    }
}
