<?php

namespace Tests\Unit\Presenters;

use App\Http\Presenters\DateShortcuts;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Os atalhos de período da tela de lançamentos (F8-01). Puro: sem banco e sem o relógio do app. */
class DateShortcutsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<string, array{0: string, 1: string}>}> o dia de hoje e, por atalho, de/até */
    public static function dias(): array
    {
        return [
            'meio de dezembro' => ['2026-12-15', [
                'Este mês' => ['2026-12-01', '2026-12-31'],
                'Mês passado' => ['2026-11-01', '2026-11-30'],
                'Últimos 30 dias' => ['2026-11-16', '2026-12-15'],
                'Este ano' => ['2026-01-01', '2026-12-31'],
            ]],
            'em janeiro o mês passado é dezembro do ano anterior' => ['2027-01-10', [
                'Este mês' => ['2027-01-01', '2027-01-31'],
                'Mês passado' => ['2026-12-01', '2026-12-31'],
                'Últimos 30 dias' => ['2026-12-12', '2027-01-10'],
                'Este ano' => ['2027-01-01', '2027-12-31'],
            ]],
            'dia 31 de março: fevereiro não tem dia 31' => ['2027-03-31', [
                'Este mês' => ['2027-03-01', '2027-03-31'],
                'Mês passado' => ['2027-02-01', '2027-02-28'],
                'Últimos 30 dias' => ['2027-03-02', '2027-03-31'],
                'Este ano' => ['2027-01-01', '2027-12-31'],
            ]],
            'ano bissexto' => ['2028-03-31', [
                'Este mês' => ['2028-03-01', '2028-03-31'],
                'Mês passado' => ['2028-02-01', '2028-02-29'],
                'Últimos 30 dias' => ['2028-03-02', '2028-03-31'],
                'Este ano' => ['2028-01-01', '2028-12-31'],
            ]],
        ];
    }

    /** @param  array<string, array{0: string, 1: string}>  $esperado */
    #[DataProvider('dias')]
    public function test_calcula_os_intervalos_a_partir_de_hoje(string $hoje, array $esperado): void
    {
        $atalhos = DateShortcuts::purchase(CarbonImmutable::parse($hoje.' 23:59:59'));

        $this->assertSame(array_keys($esperado), array_column($atalhos, 'label'));

        foreach ($atalhos as $atalho) {
            $this->assertSame($esperado[$atalho['label']], [$atalho['from'], $atalho['to']], $atalho['label']);
        }
    }
}
