<?php

namespace Tests\Unit\Support;

use App\Domain\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Divisão exata de valor em parcelas (F2-03; PROJETO.md, 7.3). Pura: sem banco nem aplicação. */
class MoneySplitTest extends TestCase
{
    /** @return array<string, array{string, int, list<string>}> total, partes → valores esperados */
    public static function divisoes(): array
    {
        return [
            'cem em 3: a última absorve o centavo' => ['100.00', 3, ['33.33', '33.33', '33.34']],
            'trezentos em 3: sem sobra' => ['300.00', 3, ['100.00', '100.00', '100.00']],
            'uma parte só' => ['10.00', 1, ['10.00']],
            'dez centavos em 3' => ['0.10', 3, ['0.03', '0.03', '0.04']],
            'três centavos em 3' => ['0.03', 3, ['0.01', '0.01', '0.01']],
            'dois centavos em 3: partes zeradas' => ['0.02', 3, ['0.00', '0.00', '0.02']],
            'mil em 7' => ['1000.00', 7, ['142.85', '142.85', '142.85', '142.85', '142.85', '142.85', '142.90']],
            'em 2, com sobra' => ['0.01', 2, ['0.00', '0.01']],
            'valor com centavos' => ['1250.50', 4, ['312.62', '312.62', '312.62', '312.64']],
            'zero' => ['0.00', 3, ['0.00', '0.00', '0.00']],
        ];
    }

    /** @param  list<string>  $esperado */
    #[DataProvider('divisoes')]
    public function test_divide_arredondando_para_baixo_e_a_ultima_absorve(string $total, int $partes, array $esperado): void
    {
        $resultado = array_map(fn (Money $m): string => $m->amount(), Money::of($total)->splitEvenly($partes));

        $this->assertSame($esperado, $resultado);
    }

    /** @return array<string, array{string, int}> */
    public static function somasExatas(): array
    {
        return [
            ['0.01', 1], ['0.01', 1000], ['99.99', 7], ['100.00', 3], ['100.00', 6],
            ['1234567.89', 12], ['9999999999999.99', 1000], ['10.00', 60], ['0.99', 100],
        ];
    }

    #[DataProvider('somasExatas')]
    public function test_as_partes_sempre_somam_exatamente_o_total(string $total, int $partes): void
    {
        $lista = Money::of($total)->splitEvenly($partes);
        $soma = array_reduce($lista, fn (Money $s, Money $m): Money => $s->add($m), Money::zero());

        $this->assertCount($partes, $lista);
        $this->assertSame($total, $soma->amount());
    }

    public function test_a_ultima_parcela_nunca_e_menor_que_as_outras(): void
    {
        foreach ([['100.00', 3], ['0.10', 3], ['1000.00', 7], ['0.02', 3]] as [$total, $partes]) {
            $lista = Money::of($total)->splitEvenly($partes);

            $this->assertGreaterThanOrEqual(0, end($lista)->compare($lista[0]), "$total em $partes");
        }
    }

    public function test_valor_negativo_arredonda_em_direcao_a_zero_e_ainda_soma_certo(): void
    {
        $lista = Money::of('-100.00')->splitEvenly(3);

        $this->assertSame(['-33.33', '-33.33', '-33.34'], array_map(fn (Money $m): string => $m->amount(), $lista));
    }

    public function test_recusa_menos_de_uma_parte(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of('10')->splitEvenly(0);
    }

    public function test_recusa_numero_negativo_de_partes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of('10')->splitEvenly(-1);
    }
}
