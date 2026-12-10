<?php

namespace Tests\Unit\Support;

use App\Domain\Support\DateParser;
use App\Domain\Support\ParseException;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Parser de data (F2-01). Puro: sem banco nem aplicação. */
class DateParserTest extends TestCase
{
    /** @return array<string, array{string, string}> entrada → `Y-m-d` */
    public static function aceitas(): array
    {
        return [
            'dd/mm/aaaa' => ['10/12/2026', '2026-12-10'],
            'd/m/aaaa' => ['1/2/2026', '2026-02-01'],
            'ISO' => ['2026-12-10', '2026-12-10'],
            'ano bissexto' => ['29/02/2028', '2028-02-29'],
            'ano bissexto em ISO' => ['2028-02-29', '2028-02-29'],
            'último dia do ano' => ['31/12/2026', '2026-12-31'],
            'espaços nas pontas' => ['  10/12/2026 ', '2026-12-10'],
        ];
    }

    #[DataProvider('aceitas')]
    public function test_parse(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, DateParser::parse($entrada)->toDateString());
    }

    public function test_devolve_data_imutavel_a_meia_noite(): void
    {
        $data = DateParser::parse('10/12/2026');

        $this->assertInstanceOf(CarbonImmutable::class, $data);
        $this->assertSame('00:00:00', $data->format('H:i:s'));
    }

    /** @return array<string, array{string}> */
    public static function recusadas(): array
    {
        return [
            'vazio' => [''],
            'dia inexistente' => ['31/02/2026'],
            'dia 31 em mês de 30' => ['31/04/2026'],
            'não é bissexto' => ['29/02/2027'],
            'não é bissexto em ISO' => ['2027-02-29'],
            'mês 13' => ['10/13/2026'],
            'mês 13 em ISO' => ['2026-13-01'],
            'dia 0' => ['0/12/2026'],
            'ano com 2 dígitos' => ['10/12/26'],
            'ano 0000' => ['10/12/0000'],
            'ISO zerada' => ['0000-00-00'],
            'só dia e mês' => ['10/12'],
            'separador com traço (só ISO)' => ['10-12-2026'],
            'ISO com barras' => ['2026/12/10'],
            'ISO sem zeros' => ['2026-1-5'],
            'com hora' => ['2026-12-10 08:30:00'],
            'palavra' => ['ontem'],
            'depois do ano' => ['10/12/2026x'],
        ];
    }

    #[DataProvider('recusadas')]
    public function test_recusa_em_vez_de_adivinhar(string $entrada): void
    {
        $this->expectException(ParseException::class);

        DateParser::parse($entrada);
    }

    public function test_mensagem_de_erro_mostra_os_formatos_aceitos(): void
    {
        try {
            DateParser::parse('ontem');
            $this->fail('Era para recusar.');
        } catch (ParseException $e) {
            $this->assertStringContainsString('Não entendi a data "ontem"', $e->getMessage());
            $this->assertStringContainsString('10/12/2026', $e->getMessage());
        }
    }

    public function test_try_parse_devolve_null_em_vez_de_lancar(): void
    {
        $this->assertSame('2026-12-10', DateParser::tryParse('10/12/2026')?->toDateString());
        $this->assertNull(DateParser::tryParse('31/02/2026'));
        $this->assertNull(DateParser::tryParse(''));
        $this->assertNull(DateParser::tryParse(null));
    }
}
