<?php

namespace Tests\Unit\Support;

use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Value object de dinheiro (F2-01). Puro: sem banco nem aplicação. Só valores fictícios. */
class MoneyTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validos(): array
    {
        return [
            'inteiro' => ['10', '10.00'],
            'uma casa' => ['10.5', '10.50'],
            'duas casas' => ['1250.50', '1250.50'],
            'centavos' => ['0.05', '0.05'],
            'zero' => ['0', '0.00'],
            'zero negativo vira zero' => ['-0.00', '0.00'],
            'negativo' => ['-3.25', '-3.25'],
            'espaços nas pontas' => [' 7 ', '7.00'],
            'zeros à esquerda' => ['007.5', '7.50'],
            'máximo do DECIMAL(15,2)' => ['9999999999999.99', '9999999999999.99'],
        ];
    }

    #[DataProvider('validos')]
    public function test_of_normaliza_para_duas_casas(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, Money::of($entrada)->amount());
    }

    public function test_of_aceita_inteiro_php(): void
    {
        $this->assertSame('42.00', Money::of(42)->amount());
    }

    /** @return array<string, array{string}> */
    public static function invalidos(): array
    {
        return [
            'vazio' => [''],
            'texto' => ['abc'],
            'vírgula (isso é do MoneyParser)' => ['10,50'],
            'formato brasileiro' => ['1.250,50'],
            'três casas' => ['10.555'],
            'sem inteiro' => ['.5'],
            'sem decimais depois do ponto' => ['5.'],
            'dois sinais' => ['--1'],
            'sinal de mais' => ['+5'],
            'notação científica' => ['1e3'],
            'com unidade' => ['10 reais'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_of_recusa_o_que_nao_e_decimal_canonico(string $entrada): void
    {
        $this->expectException(ParseException::class);

        Money::of($entrada);
    }

    public function test_of_recusa_valor_que_nao_cabe_no_banco(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('grande demais');

        Money::of('10000000000000.00');
    }

    public function test_zero(): void
    {
        $this->assertSame('0.00', Money::zero()->amount());
        $this->assertTrue(Money::zero()->isZero());
    }

    public function test_soma_e_subtracao_sao_exatas_onde_float_erraria(): void
    {
        // Em float, 0.1 + 0.2 dá 0.30000000000000004.
        $this->assertSame('0.30', Money::of('0.10')->add(Money::of('0.20'))->amount());
        $this->assertSame('1234.86', Money::of('0.10')->add(Money::of('0.20'))->add(Money::of('1234.56'))->amount());
        $this->assertSame('0.10', Money::of('0.30')->subtract(Money::of('0.20'))->amount());
    }

    public function test_subtracao_pode_dar_negativo_e_zero_nunca_e_negativo(): void
    {
        $this->assertSame('-5.00', Money::of('5')->subtract(Money::of('10'))->amount());
        $this->assertSame('0.00', Money::of('5')->subtract(Money::of('5'))->amount());
    }

    public function test_operacoes_nao_alteram_o_original(): void
    {
        $dez = Money::of('10');
        $dez->add(Money::of('5'));
        $dez->subtract(Money::of('5'));

        $this->assertSame('10.00', $dez->amount());
    }

    public function test_soma_que_estoura_o_limite_do_banco_e_recusada(): void
    {
        $this->expectException(ParseException::class);

        Money::of('9999999999999.99')->add(Money::of('0.01'));
    }

    public function test_comparacao(): void
    {
        $this->assertLessThan(0, Money::of('9.99')->compare(Money::of('10')));
        $this->assertGreaterThan(0, Money::of('10.01')->compare(Money::of('10')));
        $this->assertSame(0, Money::of('10')->compare(Money::of('10.00')));
        $this->assertTrue(Money::of('10')->equals(Money::of('10.00')));
        $this->assertFalse(Money::of('10')->equals(Money::of('10.01')));
        // Comparar como número, não como texto: '9' < '10' mesmo sendo '9' > '1' como string.
        $this->assertLessThan(0, Money::of('9')->compare(Money::of('10')));
    }

    public function test_sinal(): void
    {
        $this->assertTrue(Money::of('0.01')->isPositive());
        $this->assertFalse(Money::of('0')->isPositive());
        $this->assertFalse(Money::of('-0.01')->isPositive());
        $this->assertTrue(Money::of('-0.01')->isNegative());
        $this->assertFalse(Money::of('0')->isNegative());
        $this->assertTrue(Money::of('0.00')->isZero());
        $this->assertFalse(Money::of('0.01')->isZero());
    }

    /** @return array<string, array{string, string}> */
    public static function formatos(): array
    {
        return [
            'milhar e centavos' => ['1250.50', 'R$ 1.250,50'],
            'só centavos' => ['0.05', 'R$ 0,05'],
            'zero' => ['0', 'R$ 0,00'],
            'sem milhar' => ['999.99', 'R$ 999,99'],
            'mil exato' => ['1000', 'R$ 1.000,00'],
            'milhões' => ['1234567.8', 'R$ 1.234.567,80'],
            'negativo' => ['-10', '-R$ 10,00'],
            'negativo com milhar' => ['-1250.5', '-R$ 1.250,50'],
            'máximo' => ['9999999999999.99', 'R$ 9.999.999.999.999,99'],
        ];
    }

    #[DataProvider('formatos')]
    public function test_format_em_reais(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, Money::of($entrada)->format());
    }

    public function test_to_string_e_o_valor_canonico(): void
    {
        $this->assertSame('1250.50', (string) Money::of('1250.5'));
    }
}
