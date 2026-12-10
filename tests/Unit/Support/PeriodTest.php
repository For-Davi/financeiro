<?php

namespace Tests\Unit\Support;

use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Value object de competência `YYYY-MM` (F2-01). Puro: sem banco nem aplicação. */
class PeriodTest extends TestCase
{
    /** @return array<string, array{string, string}> entrada → `YYYY-MM` */
    public static function aceitos(): array
    {
        return [
            'ano-mês' => ['2027-01', '2027-01'],
            'ano-mês de 1 dígito' => ['2027-3', '2027-03'],
            'mês/ano' => ['01/2027', '2027-01'],
            'mês/ano de 1 dígito' => ['3/2027', '2027-03'],
            'dezembro' => ['12/2026', '2026-12'],
            'espaços nas pontas' => ['  2027-01 ', '2027-01'],
            'ano baixo, mas de 4 dígitos' => ['0269-02', '0269-02'],
        ];
    }

    #[DataProvider('aceitos')]
    public function test_parse_aceita_os_dois_formatos(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, Period::parse($entrada)->value());
    }

    /** @return array<string, array{string}> */
    public static function recusados(): array
    {
        return [
            'vazio' => [''],
            'mês 13' => ['2027-13'],
            'mês 00' => ['2027-00'],
            'mês 13 em mês/ano' => ['13/2027'],
            'ano com 2 dígitos' => ['01/27'],
            'ano 0000' => ['0000-01'],
            'ano 0000 em mês/ano' => ['01/0000'],
            'nome do mês (é com o agente de IA)' => ['janeiro/2027'],
            'só o mês' => ['01'],
            'data completa' => ['2027-01-15'],
            'separador errado' => ['2027/01'],
            'ano de 5 dígitos' => ['12027-01'],
        ];
    }

    #[DataProvider('recusados')]
    public function test_parse_recusa_o_que_nao_e_um_mes(string $entrada): void
    {
        $this->expectException(ParseException::class);

        Period::parse($entrada);
    }

    public function test_mensagem_de_erro_mostra_os_formatos_aceitos(): void
    {
        try {
            Period::parse('janeiro');
            $this->fail('Era para recusar.');
        } catch (ParseException $e) {
            $this->assertStringContainsString('Não entendi o período "janeiro"', $e->getMessage());
            $this->assertStringContainsString('01/2027', $e->getMessage());
            $this->assertStringContainsString('2027-01', $e->getMessage());
        }
    }

    public function test_try_parse_devolve_null_em_vez_de_lancar(): void
    {
        $this->assertSame('2027-01', Period::tryParse('01/2027')?->value());
        $this->assertNull(Period::tryParse('2027-13'));
        $this->assertNull(Period::tryParse(''));
        $this->assertNull(Period::tryParse(null));
    }

    public function test_formatos_de_saida(): void
    {
        $periodo = Period::of(2027, 1);

        $this->assertSame('2027-01', $periodo->value());
        $this->assertSame('2027-01', (string) $periodo);
        $this->assertSame('01/2027', $periodo->label());
        $this->assertSame([2027, 1], [$periodo->year, $periodo->month]);
    }

    public function test_of_recusa_mes_e_ano_fora_do_intervalo(): void
    {
        foreach ([[2027, 0], [2027, 13], [0, 1], [10000, 1], [-1, 5]] as [$ano, $mes]) {
            try {
                Period::of($ano, $mes);
                $this->fail("Era para recusar {$ano}-{$mes}.");
            } catch (ParseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_from_date_usa_o_mes_da_data(): void
    {
        $this->assertSame('2026-12', Period::fromDate(CarbonImmutable::create(2026, 12, 31, 23, 59))->value());
        $this->assertSame('2027-01', Period::fromDate(CarbonImmutable::create(2027, 1, 1, 0, 0))->value());
    }

    /** @return array<string, array{string, int, string}> */
    public static function somas(): array
    {
        return [
            'mês seguinte' => ['2027-01', 1, '2027-02'],
            'zero' => ['2027-01', 0, '2027-01'],
            'virando o ano' => ['2026-12', 1, '2027-01'],
            'um ano exato' => ['2027-05', 12, '2028-05'],
            'parcelas em sequência (rule 7.2): 5ª parcela de quem começa em nov/2026' => ['2026-11', 4, '2027-03'],
            'para trás' => ['2027-01', -1, '2026-12'],
            'para trás mais de um ano' => ['2027-03', -15, '2025-12'],
            'muito à frente' => ['2027-01', 1000, '2110-05'],
        ];
    }

    #[DataProvider('somas')]
    public function test_add_months(string $inicio, int $meses, string $esperado): void
    {
        $this->assertSame($esperado, Period::parse($inicio)->addMonths($meses)->value());
    }

    public function test_add_months_nao_altera_o_original(): void
    {
        $periodo = Period::of(2027, 1);
        $periodo->addMonths(5);

        $this->assertSame('2027-01', $periodo->value());
    }

    public function test_add_months_recusa_sair_do_intervalo_de_anos(): void
    {
        $this->expectException(ParseException::class);

        Period::of(9999, 12)->addMonths(1);
    }

    public function test_add_months_para_antes_do_ano_1_e_recusado(): void
    {
        $this->expectException(ParseException::class);

        Period::of(1, 1)->addMonths(-1);
    }

    public function test_months_until(): void
    {
        $this->assertSame(0, Period::of(2027, 1)->monthsUntil(Period::of(2027, 1)));
        $this->assertSame(1, Period::of(2026, 12)->monthsUntil(Period::of(2027, 1)));
        $this->assertSame(60, Period::of(2026, 12)->monthsUntil(Period::of(2031, 12)));
        $this->assertSame(-13, Period::of(2027, 1)->monthsUntil(Period::of(2025, 12)));
    }

    public function test_comparacao(): void
    {
        $janeiro = Period::of(2027, 1);

        $this->assertTrue($janeiro->isBefore(Period::of(2027, 2)));
        $this->assertTrue($janeiro->isBefore(Period::of(2028, 1)));
        $this->assertTrue($janeiro->isAfter(Period::of(2026, 12)));
        $this->assertFalse($janeiro->isAfter($janeiro));
        $this->assertFalse($janeiro->isBefore($janeiro));
        $this->assertTrue($janeiro->equals(Period::parse('01/2027')));
        $this->assertFalse($janeiro->equals(Period::of(2027, 2)));
        $this->assertLessThan(0, $janeiro->compare(Period::of(2027, 2)));
        $this->assertGreaterThan(0, Period::of(2027, 10)->compare(Period::of(2027, 9)));
        $this->assertSame(0, $janeiro->compare(Period::of(2027, 1)));
    }
}
