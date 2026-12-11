<?php

namespace Tests\Unit\Queries;

use App\Domain\Queries\AggregateRow;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\ReceiptFilter;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Filtros de consulta (F3-03): intervalo invertido nem chega a existir; a média arredonda ao centavo.
 * Puro (sem banco).
 */
class FiltersTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function intervalosInvertidos(): array
    {
        return [
            'competência' => [['periodFrom' => Period::of(2027, 2), 'periodTo' => Period::of(2027, 1)], 'A competência inicial vem depois da final.'],
            'valor' => [['minValue' => Money::of('10.01'), 'maxValue' => Money::of('10.00')], 'O valor mínimo é maior que o máximo.'],
        ];
    }

    /** @param  array<string, mixed>  $argumentos */
    #[DataProvider('intervalosInvertidos')]
    public function test_intervalo_invertido_e_recusado_nos_dois_filtros(array $argumentos, string $mensagem): void
    {
        foreach ([MovementFilter::class, ReceiptFilter::class] as $classe) {
            try {
                new $classe(...$argumentos);
                $this->fail("{$classe} aceitou um intervalo invertido");
            } catch (InvalidArgumentException $e) {
                $this->assertSame($mensagem, $e->getMessage());
            }
        }
    }

    public function test_data_da_compra_invertida_e_recusada(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A data inicial vem depois da final.');

        new MovementFilter(dateBuyFrom: CarbonImmutable::parse('2027-01-11'), dateBuyTo: CarbonImmutable::parse('2027-01-10'));
    }

    public function test_data_do_recebimento_invertida_e_recusada(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A data inicial vem depois da final.');

        new ReceiptFilter(dateFrom: CarbonImmutable::parse('2027-01-11'), dateTo: CarbonImmutable::parse('2027-01-10'));
    }

    public function test_intervalo_de_um_so_dia_mes_ou_valor_vale(): void
    {
        $dia = CarbonImmutable::parse('2027-01-10');
        $mes = Period::of(2027, 1);
        $valor = Money::of('10.00');

        $this->assertSame($mes, (new MovementFilter(periodFrom: $mes, periodTo: $mes, dateBuyFrom: $dia, dateBuyTo: $dia, minValue: $valor, maxValue: $valor))->periodFrom);
        $this->assertSame($dia, (new ReceiptFilter(periodFrom: $mes, periodTo: $mes, dateFrom: $dia, dateTo: $dia, minValue: $valor, maxValue: $valor))->dateFrom);
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> */
    public static function medias(): array
    {
        return [
            'exata' => ['30.00', 3, '10.00'],
            'arredonda para baixo' => ['100.00', 3, '33.33'],
            'arredonda para cima' => ['200.00', 3, '66.67'],
            'meio centavo sobe' => ['0.03', 2, '0.02'],
            'um só' => ['12.34', 1, '12.34'],
            'quase meio, desce' => ['30.01', 3, '10.00'],
            'sem linhas' => ['0.00', 0, '0.00'],
        ];
    }

    #[DataProvider('medias')]
    public function test_media_arredonda_meio_centavo_para_cima(string $soma, int $quantidade, string $esperado): void
    {
        $linha = new AggregateRow(null, null, Money::of($soma), $quantidade);

        $this->assertSame($esperado, $linha->average()->amount());
    }
}
