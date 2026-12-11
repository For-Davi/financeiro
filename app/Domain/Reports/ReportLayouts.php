<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportLineKind;
use App\Domain\Enums\ReportType;
use App\Domain\Support\Money;
use App\Domain\Support\NameNormalizer;
use App\Domain\Support\Period;

/**
 * Reagrupa os dados de um {@see DebtReport} (devedor → competência → linhas) nos desenhos dos outros tipos de relatório:
 * por origem, por categoria e o extrato. Só reorganiza e soma (bcmath, {@see Money}); não busca nada no banco, então o
 * PDF e a planilha mostram exatamente os mesmos números do relatório de dívidas.
 *
 * A soma das linhas de cada grupo é o total do grupo, e a dos grupos é o total do relatório (testado).
 */
final class ReportLayouts
{
    private function __construct() {}

    /**
     * Os grupos do relatório por origem ou por categoria (`[]` nos outros tipos).
     *
     * @return list<ReportGroup>
     */
    public static function groups(DebtReport $report): array
    {
        return match ($report->type) {
            ReportType::Origin => self::byOrigin($report),
            ReportType::Category => self::byCategory($report),
            default => [],
        };
    }

    /**
     * Por origem: o vencimento (número) e o nome, "sem origem" por último.
     *
     * @return list<ReportGroup>
     */
    public static function byOrigin(DebtReport $report): array
    {
        $groups = self::grouped(
            $report,
            static fn (ReportMovement $m): ?int => $m->originId,
            static fn (ReportMovement $m): string => $m->originName ?? 'Sem origem',
            withPayday: true,
        );

        usort($groups, static fn (ReportGroup $a, ReportGroup $b): int => [
            $a->id === null ? 2 : ($a->payday === null ? 1 : 0),
            $a->payday ?? 0,
            NameNormalizer::normalize($a->name),
            $a->id ?? 0,
        ] <=> [
            $b->id === null ? 2 : ($b->payday === null ? 1 : 0),
            $b->payday ?? 0,
            NameNormalizer::normalize($b->name),
            $b->id ?? 0,
        ]);

        return $groups;
    }

    /**
     * Por categoria: pelo nome (sem acento e caixa), "sem categoria" por último.
     *
     * @return list<ReportGroup>
     */
    public static function byCategory(DebtReport $report): array
    {
        $groups = self::grouped(
            $report,
            static fn (ReportMovement $m): ?int => $m->categoryId,
            static fn (ReportMovement $m): string => $m->categoryName ?? 'Sem categoria',
        );

        usort($groups, static fn (ReportGroup $a, ReportGroup $b): int => [
            $a->id === null ? 1 : 0,
            NameNormalizer::normalize($a->name),
            $a->id ?? 0,
        ] <=> [
            $b->id === null ? 1 : 0,
            NameNormalizer::normalize($b->name),
            $b->id ?? 0,
        ]);

        return $groups;
    }

    /**
     * O extrato: lançamentos e recebimentos juntos, por data (a da compra ou a do recebimento; sem data por último), com o
     * lançamento antes do recebimento no mesmo dia, depois o devedor e o id.
     *
     * @return list<StatementLine>
     */
    public static function statement(DebtReport $report): array
    {
        $lines = [];

        foreach ($report->members as $member) {
            foreach ($member->periods as $period) {
                foreach ($period->movements as $m) {
                    $lines[] = new StatementLine(
                        ReportLineKind::Movement, $m->id, $m->dateBuy, $period->period, $member->name, $m->description,
                        $m->originName, $m->originPayday, $m->categoryName, $m->installment, $m->value,
                    );
                }

                foreach ($period->receipts as $r) {
                    $lines[] = new StatementLine(
                        ReportLineKind::Receipt, $r->id, $r->dateReceipt, $period->period, $member->name, $r->description,
                        null, null, null, null, $r->value,
                    );
                }
            }
        }

        usort($lines, static fn (StatementLine $a, StatementLine $b): int => [
            $a->date?->format('Y-m-d') ?? '9999-12-31',
            $a->kind === ReportLineKind::Movement ? 0 : 1,
            NameNormalizer::normalize($a->memberName),
            $a->id,
        ] <=> [
            $b->date?->format('Y-m-d') ?? '9999-12-31',
            $b->kind === ReportLineKind::Movement ? 0 : 1,
            NameNormalizer::normalize($b->memberName),
            $b->id,
        ]);

        return $lines;
    }

    /**
     * @param  callable(ReportMovement): ?int  $keyOf
     * @param  callable(ReportMovement): string  $nameOf
     * @param  bool  $withPayday  o grupo é uma origem, então leva o vencimento dela
     * @return list<ReportGroup> sem ordem definida (quem chama ordena)
     */
    private static function grouped(DebtReport $report, callable $keyOf, callable $nameOf, bool $withPayday = false): array
    {
        /** @var array<int, array{id: ?int, name: string, payday: ?int, periods: array<string, list<GroupLine>>, periodOf: array<string, Period>}> $buckets */
        $buckets = [];

        foreach ($report->members as $member) {
            foreach ($member->periods as $period) {
                foreach ($period->movements as $m) {
                    $id = $keyOf($m);
                    $bucket = $id ?? 0;

                    $buckets[$bucket] ??= ['id' => $id, 'name' => $nameOf($m), 'payday' => $withPayday ? $m->originPayday : null, 'periods' => [], 'periodOf' => []];
                    $buckets[$bucket]['periods'][$period->period->value()][] = new GroupLine(
                        $m->id, $member->name, $m->dateBuy, $m->description, $m->installment, $m->value,
                        $m->originName, $m->originPayday, $m->categoryName,
                    );
                    $buckets[$bucket]['periodOf'][$period->period->value()] = $period->period;
                }
            }
        }

        $groups = [];

        foreach ($buckets as $bucket) {
            ksort($bucket['periods'], SORT_STRING);

            $periods = [];
            $groupTotal = Money::zero();
            $groupCount = 0;

            foreach ($bucket['periods'] as $key => $lines) {
                usort($lines, static fn (GroupLine $a, GroupLine $b): int => [
                    $a->dateBuy?->format('Y-m-d') ?? '9999-12-31',
                    NameNormalizer::normalize($a->memberName),
                    $a->id,
                ] <=> [
                    $b->dateBuy?->format('Y-m-d') ?? '9999-12-31',
                    NameNormalizer::normalize($b->memberName),
                    $b->id,
                ]);

                $total = array_reduce($lines, static fn (Money $carry, GroupLine $l): Money => $carry->add($l->value), Money::zero());

                $periods[] = new GroupPeriod($bucket['periodOf'][$key], $lines, $total, count($lines));
                $groupTotal = $groupTotal->add($total);
                $groupCount += count($lines);
            }

            $groups[] = new ReportGroup($bucket['id'], $bucket['name'], $bucket['payday'], $periods, $groupTotal, $groupCount);
        }

        return $groups;
    }
}
