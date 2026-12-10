<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Movement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Varredura de parcelas e arredondamento (F2-10; PROJETO.md, 7.2 e 7.3), gravando de verdade pela
 * `CreateMovements` no banco `financeiro_test`. Os testes pontuais já existem (`CreateMovementsTest`,
 * `MoneySplitTest`); aqui as regras são conferidas em **muitas combinações** de total × parcelas, para
 * um arredondamento errado em algum canto (centavo que some ou sobra) não passar despercebido.
 *
 * Regras conferidas, para o valor total dividido em N: grava N linhas `i/N` num só `group_id`, com
 * competências consecutivas; as N−1 primeiras valem o total ÷ N arredondado **para baixo** ao centavo;
 * a última absorve a diferença (nunca é menor que as outras e passa delas em menos de N centavos); a
 * soma é **exatamente** o total; nenhuma parcela fica abaixo de R$ 0,01 (senão, nada é gravado).
 */
class InstallmentSweepTest extends TestCase
{
    use RefreshDatabase;

    /** Totais com centavos "difíceis": 1 centavo, 99 centavos, dízimas em 3/6/7 e valores grandes. */
    private const TOTAIS = ['0.01', '0.02', '0.99', '1.00', '10.00', '33.34', '99.99', '100.00', '123.45', '1000.00', '1234.56', '9999.99', '50000.00'];

    private const PARCELAS = [1, 2, 3, 4, 5, 6, 7, 10, 12, 24, 36, 60];

    private CreateMovements $create;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->create = app(CreateMovements::class);
        $this->member = Member::factory()->create(['name' => 'Beatriz']);
    }

    private function compra(string $valor, AmountMode $modo, int $parcelas): NewMovements
    {
        return new NewMovements(
            amount: Money::of($valor),
            mode: $modo,
            quantity: $parcelas,
            firstPeriod: Period::of(2027, 1),
            dateBuy: CarbonImmutable::parse('2026-12-10'),
            memberId: $this->member->id,
        );
    }

    /** `'33.34'` → `3334`. Só para valores positivos com 2 casas, que é o que o banco guarda. */
    private function centavos(string $valor): int
    {
        return (int) str_replace('.', '', $valor);
    }

    /** @return list<Movement> na ordem das parcelas */
    private function linhas(): array
    {
        return Movement::query()->withTrashed()->orderBy('id')->get()->all();
    }

    public function test_total_em_n_parcelas_sempre_soma_o_total_e_a_ultima_absorve_a_diferenca(): void
    {
        $gravadas = 0;
        $recusadas = 0;

        foreach (self::TOTAIS as $total) {
            foreach (self::PARCELAS as $n) {
                $rotulo = "R$ {$total} em {$n}x";
                Movement::query()->withTrashed()->forceDelete();

                // Parcela que ficaria abaixo de R$ 0,01: recusa e não grava nada.
                if ($this->centavos($total) < $n) {
                    try {
                        $this->create->handle($this->compra($total, AmountMode::Total, $n));
                        $this->fail("{$rotulo}: devia ser recusado (parcela abaixo de 1 centavo).");
                    } catch (ActionException) {
                        $this->assertSame(0, Movement::query()->withTrashed()->count(), "{$rotulo}: nada pode ter sido gravado");
                    }

                    $recusadas++;

                    continue;
                }

                $this->create->handle($this->compra($total, AmountMode::Total, $n));
                $linhas = $this->linhas();
                $valores = array_map(fn (Movement $m): int => $this->centavos((string) $m->value), $linhas);
                $base = intdiv($this->centavos($total), $n);

                $this->assertCount($n, $linhas, $rotulo);
                $this->assertSame($this->centavos($total), array_sum($valores), "{$rotulo}: a soma tem que ser exatamente o total");
                $this->assertGreaterThanOrEqual(1, min($valores), "{$rotulo}: nenhuma parcela abaixo de 1 centavo");

                foreach (array_slice($valores, 0, $n - 1) as $i => $centavos) {
                    $this->assertSame($base, $centavos, "{$rotulo}: a parcela ".($i + 1).' vale o total ÷ N arredondado para baixo');
                }

                $ultima = $valores[$n - 1];
                $this->assertGreaterThanOrEqual($base, $ultima, "{$rotulo}: a última nunca é menor que as outras");
                $this->assertLessThan($base + $n, $ultima, "{$rotulo}: a última passa das outras em menos de N centavos");

                $this->assertCount(1, array_unique(array_map(fn (Movement $m): string => $m->group_id, $linhas)), "{$rotulo}: um grupo só");

                foreach ($linhas as $i => $linha) {
                    $this->assertSame(($i + 1)."/{$n}", $linha->installment, $rotulo);
                    $this->assertSame(
                        CarbonImmutable::create(2027, 1, 1)->addMonthsNoOverflow($i)->format('Y-m'),
                        $linha->period,
                        "{$rotulo}: a parcela ".($i + 1).' cai um mês depois da anterior',
                    );
                    $this->assertSame('2026-12-10', $linha->date_buy->toDateString(), "{$rotulo}: a data da compra é a mesma em todas");
                }

                $gravadas++;
            }
        }

        // Garante que a varredura não passou "vazia": houve combinações gravadas e combinações recusadas.
        $this->assertGreaterThan(100, $gravadas);
        $this->assertGreaterThan(5, $recusadas);
    }

    public function test_por_parcela_repete_o_valor_em_todas_sem_arredondar(): void
    {
        foreach (['0.01', '33.33', '100.00', '1234.56'] as $valor) {
            foreach (self::PARCELAS as $n) {
                Movement::query()->withTrashed()->forceDelete();

                $this->create->handle($this->compra($valor, AmountMode::PerInstallment, $n));
                $valores = array_map(fn (Movement $m): string => (string) $m->value, $this->linhas());

                $this->assertSame(array_fill(0, $n, $valor), $valores, "R$ {$valor} por parcela, {$n}x");
            }
        }
    }

    public function test_a_vista_e_igual_nos_dois_modos(): void
    {
        foreach (self::TOTAIS as $valor) {
            Movement::query()->withTrashed()->forceDelete();
            $this->create->handle($this->compra($valor, AmountMode::Total, 1), $this->compra($valor, AmountMode::PerInstallment, 1));

            $this->assertSame([$valor, $valor], array_map(fn (Movement $m): string => (string) $m->value, $this->linhas()));
        }
    }
}
