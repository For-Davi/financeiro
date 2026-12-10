<?php

namespace Tests\Unit\Legacy;

use App\Domain\Legacy\LegacyNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Normalização dos formatos do legado (F1-06). Funções puras: sem banco nem aplicação. */
class LegacyNormalizerTest extends TestCase
{
    /** @return array<string, array{mixed, ?string}> */
    public static function periodos(): array
    {
        return [
            'formato novo' => ['2027-01', '2027-01'],
            'formato antigo MM/YYYY' => ['01/2027', '2027-01'],
            'mês de 1 dígito (novo)' => ['2027-3', '2027-03'],
            'mês de 1 dígito (antigo)' => ['3/2027', '2027-03'],
            'espaços nas pontas' => [' 2027-01 ', '2027-01'],
            'ano impossível passa (é só suspeito)' => ['0269-02', '0269-02'],
            'mês 13' => ['2027-13', null],
            'mês 00' => ['2027-00', null],
            'texto' => ['janeiro/2027', null],
            'vazio' => ['', null],
            'nulo' => [null, null],
            'ano com 2 dígitos' => ['01/27', null],
        ];
    }

    #[DataProvider('periodos')]
    public function test_period(mixed $entrada, ?string $esperado): void
    {
        $this->assertSame($esperado, LegacyNormalizer::period($entrada));
    }

    /** @return array<string, array{mixed, string|false|null}> */
    public static function datas(): array
    {
        return [
            'formato novo' => ['2026-12-10', '2026-12-10'],
            'com hora' => ['2026-12-10 08:30:00', '2026-12-10'],
            'formato antigo d/m/Y' => ['10/12/2026', '2026-12-10'],
            'dia e mês de 1 dígito' => ['1/2/2026', '2026-02-01'],
            'ano bissexto' => ['29/02/2028', '2028-02-29'],
            'nulo' => [null, null],
            'em branco' => ['  ', null],
            'zerada' => ['0000-00-00', false],
            'dia inexistente' => ['31/02/2026', false],
            'não é bissexto' => ['2027-02-29', false],
            'texto' => ['ontem', false],
            'ano com 2 dígitos' => ['10/12/26', false],
        ];
    }

    #[DataProvider('datas')]
    public function test_date(mixed $entrada, string|false|null $esperado): void
    {
        $this->assertSame($esperado, LegacyNormalizer::date($entrada));
    }

    /** @return array<string, array{mixed, ?int}> */
    public static function vencimentos(): array
    {
        return [
            'dia comum' => ['10', 10],
            'dia 5 com zero' => ['05', 5],
            'limite inferior' => ['1', 1],
            'limite superior' => ['31', 31],
            'espaços' => [' 15 ', 15],
            'zero' => ['0', null],
            'acima de 31' => ['32', null],
            'texto' => ['dia 10', null],
            'vazio' => ['', null],
            'nulo' => [null, null],
            'negativo' => ['-5', null],
            'decimal' => ['10.5', null],
        ];
    }

    #[DataProvider('vencimentos')]
    public function test_payday(mixed $entrada, ?int $esperado): void
    {
        $this->assertSame($esperado, LegacyNormalizer::payday($entrada));
    }
}
