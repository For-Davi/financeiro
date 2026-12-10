<?php

namespace App\Domain\Legacy;

use Illuminate\Database\Connection;

/**
 * Compara o banco legado com o banco novo depois da importação (PROJETO.md, seção 10, passo 5).
 * Só LÊ dos dois bancos. Três conferências, todas por valor exato (bcmath, nunca float):
 *
 *  1. por tabela: contagem de linhas e, em movements/receipts, a soma de `value`;
 *  2. por (membro, período), em movements e receipts: contagem e soma (é o que se confere contra
 *     o painel antigo);
 *  3. linha a linha, pelo ID (a importação preserva IDs): o que sumiu, o que sobrou e o que mudou de valor.
 *
 * Regras que espelham o importador, para que um importador correto sempre "feche":
 *  - `period` do legado é normalizado (`MM/YYYY` → `YYYY-MM`) antes de agrupar;
 *  - `member_id` que aponta para membro inexistente no legado conta como "sem membro" (o importador grava NULL);
 *  - o banco novo é lido sem o filtro de soft delete: linha apagada continua sendo linha importada.
 *
 * Só faz sentido enquanto o banco novo não recebeu dados do bot; depois disso, a diferença é esperada.
 */
class LegacyReconciler
{
    /** Tabelas com a coluna `value` (dinheiro) e com `member_id` + `period`. */
    private const MONEY_TABLES = ['movements', 'receipts'];

    public function __construct(
        private readonly Connection $legacy,
        private readonly Connection $target,
    ) {}

    /**
     * @throws LegacyImportException se o legado aponta para o mesmo banco do novo ou falta tabela nele
     */
    public function reconcile(): LegacyReconcileResult
    {
        LegacyPreconditions::assertSeparate($this->legacy, $this->target);
        LegacyPreconditions::assertTablesExist($this->legacy);

        $tables = [];
        $rows = [];

        foreach (LegacyImporter::TABLES as $table) {
            $money = in_array($table, self::MONEY_TABLES, true);

            [$legacyCount, $legacySum] = $this->totals($this->legacy, $table, $money);
            [$targetCount, $targetSum] = $this->totals($this->target, $table, $money);

            $tables[$table] = new ReconcileTotals($legacyCount, $targetCount, $legacySum, $targetSum);
            $rows[] = $this->rowDifferences($table, $money);
        }

        $knownMembers = array_flip(
            $this->legacy->table('members')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()
        );

        $groups = [];

        foreach (self::MONEY_TABLES as $table) {
            array_push($groups, ...$this->groups($table, $knownMembers));
        }

        return new LegacyReconcileResult($tables, $groups, $rows);
    }

    // ---------------------------------------------------------------------
    // Por tabela
    // ---------------------------------------------------------------------

    /** @return array{0: int, 1: ?string} contagem e soma (nula se a tabela não tem dinheiro) */
    private function totals(Connection $connection, string $table, bool $money): array
    {
        $row = $connection->table($table)
            ->selectRaw($money ? 'COUNT(*) AS n, COALESCE(SUM(value), 0) AS total' : 'COUNT(*) AS n')
            ->first();

        return [(int) $row->n, $money ? $this->money($row->total) : null];
    }

    // ---------------------------------------------------------------------
    // Por membro e período
    // ---------------------------------------------------------------------

    /**
     * @param  array<int, int>  $knownMembers  IDs de members no legado (como chaves)
     * @return list<ReconcileGroup>
     */
    private function groups(string $table, array $knownMembers): array
    {
        $legacy = $this->groupTotals($this->legacy, $table, $knownMembers);
        $target = $this->groupTotals($this->target, $table, null);

        $groups = [];

        foreach (array_unique([...array_keys($legacy), ...array_keys($target)]) as $key) {
            $reference = $legacy[$key] ?? $target[$key];

            $groups[] = new ReconcileGroup(
                $table,
                $reference['member'],
                $reference['period'],
                new ReconcileTotals(
                    $legacy[$key]['count'] ?? 0,
                    $target[$key]['count'] ?? 0,
                    $legacy[$key]['sum'] ?? '0.00',
                    $target[$key]['sum'] ?? '0.00',
                ),
            );
        }

        // Sem membro por último; dentro de cada membro, período crescente.
        usort($groups, fn (ReconcileGroup $a, ReconcileGroup $b): int => [$a->memberId ?? PHP_INT_MAX, $a->period]
            <=> [$b->memberId ?? PHP_INT_MAX, $b->period]);

        return $groups;
    }

    /**
     * Agrupa por (membro, período). `$knownMembers` só é passado para o lado do legado: é ele que
     * precisa passar pela mesma normalização do importador (período e membro órfão).
     *
     * @param  array<int, int>|null  $knownMembers
     * @return array<string, array{member: ?int, period: string, count: int, sum: string}>
     */
    private function groupTotals(Connection $connection, string $table, ?array $knownMembers): array
    {
        $found = $connection->table($table)
            ->selectRaw('member_id, period, COUNT(*) AS n, SUM(value) AS total')
            ->groupBy('member_id', 'period')
            ->get();

        $groups = [];

        foreach ($found as $row) {
            $member = $row->member_id === null ? null : (int) $row->member_id;
            $period = (string) $row->period;

            if ($knownMembers !== null) {
                if ($member !== null && ! isset($knownMembers[$member])) {
                    $member = null;
                }

                $period = LegacyNormalizer::period($period) ?? $period;
            }

            $key = ($member ?? 'null').'|'.$period;
            $groups[$key] ??= ['member' => $member, 'period' => $period, 'count' => 0, 'sum' => '0.00'];
            $groups[$key]['count'] += (int) $row->n;
            $groups[$key]['sum'] = bcadd($groups[$key]['sum'], $this->money($row->total), 2);
        }

        return $groups;
    }

    // ---------------------------------------------------------------------
    // Linha a linha
    // ---------------------------------------------------------------------

    private function rowDifferences(string $table, bool $money): ReconcileRows
    {
        $legacy = $this->idMap($this->legacy, $table, $money);
        $target = $this->idMap($this->target, $table, $money);

        $missing = array_keys(array_diff_key($legacy, $target));
        $extra = array_keys(array_diff_key($target, $legacy));
        $changed = [];

        foreach (array_intersect_key($legacy, $target) as $id => $value) {
            if ($value !== null && bccomp($value, (string) $target[$id], 2) !== 0) {
                $changed[] = $id;
            }
        }

        sort($missing);
        sort($extra);
        sort($changed);

        return new ReconcileRows($table, $missing, $extra, $changed);
    }

    /** @return array<int, ?string> ID => valor (`null` nas tabelas sem dinheiro) */
    private function idMap(Connection $connection, string $table, bool $money): array
    {
        if (! $money) {
            return array_fill_keys($connection->table($table)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(), null);
        }

        $map = [];

        foreach ($connection->table($table)->pluck('value', 'id') as $id => $value) {
            $map[(int) $id] = $this->money($value);
        }

        return $map;
    }

    /** Valor do banco como string decimal com 2 casas. */
    private function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
