<?php

namespace Tests\Unit\Support;

use App\Domain\Support\MoneyParser;
use App\Domain\Support\ParseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Parser de dinheiro em português (F2-01). Puro: sem banco nem aplicação. Só valores fictícios. */
class MoneyParserTest extends TestCase
{
    /** @return array<string, array{string, string}> entrada digitada → valor canônico */
    public static function aceitos(): array
    {
        return [
            // Formato brasileiro
            'R$ com milhar e centavos' => ['R$ 1.250,50', '1250.50'],
            'R$ colado no número' => ['R$1.250,50', '1250.50'],
            'r$ minúsculo' => ['r$ 10,00', '10.00'],
            'sem R$' => ['1.250,50', '1250.50'],
            'sem milhar' => ['1250,50', '1250.50'],
            'uma casa decimal' => ['10,5', '10.50'],
            'só centavos' => ['0,50', '0.50'],
            'cinco centavos' => ['0,05', '0.05'],
            'milhões' => ['1.000.000,00', '1000000.00'],
            'máximo do banco' => ['9.999.999.999.999,99', '9999999999999.99'],
            // Inteiros
            'inteiro' => ['10', '10.00'],
            'R$ inteiro' => ['R$ 10', '10.00'],
            'espaços nas pontas' => ['  10,00  ', '10.00'],
            'espaço não separável' => ["R$\u{00A0}10", '10.00'],
            // O ponto
            'ponto com 3 dígitos é milhar' => ['1.250', '1250.00'],
            'milhar com vários pontos' => ['1.250.000', '1250000.00'],
            'dez mil e quinhentos' => ['10.500', '10500.00'],
            'ponto com 1 casa é decimal' => ['10.5', '10.50'],
            'ponto com 2 casas é decimal' => ['1250.50', '1250.50'],
            'ponto com 2 casas, valor baixo' => ['1.25', '1.25'],
            // Palavras
            '10 reais' => ['10 reais', '10.00'],
            '1 real' => ['1 real', '1.00'],
            '10 real (singular digitado)' => ['10 real', '10.00'],
            'reais com centavos' => ['10,50 reais', '10.50'],
            'reais colado' => ['10reais', '10.00'],
            'R$ e reais juntos' => ['R$ 10 reais', '10.00'],
            'maiúsculas' => ['10 REAIS', '10.00'],
            'milhar em reais' => ['1.250,50 reais', '1250.50'],
            '50 centavos' => ['50 centavos', '0.50'],
            '5 centavos' => ['5 centavos', '0.05'],
            '1 centavo' => ['1 centavo', '0.01'],
            'reais e centavos' => ['10 reais e 50 centavos', '10.50'],
            '5 centavos valem 0,05' => ['10 reais e 5 centavos', '10.05'],
            'um real e centavos' => ['1 real e 5 centavos', '1.05'],
            'milhar em reais e centavos' => ['1.000 reais e 50 centavos', '1000.50'],
        ];
    }

    #[DataProvider('aceitos')]
    public function test_interpreta_o_que_se_digita_no_chat(string $entrada, string $esperado): void
    {
        $this->assertSame($esperado, MoneyParser::parse($entrada)->amount());
    }

    /** @return array<string, array{string}> */
    public static function recusados(): array
    {
        return [
            'vazio' => [''],
            'só espaços' => ['   '],
            'texto' => ['abc'],
            'só o símbolo' => ['R$'],
            'negativo' => ['-10'],
            'negativo com R$' => ['R$ -10'],
            'mais de 2 casas (vírgula)' => ['10,555'],
            'mais de 2 casas (ponto não é milhar)' => ['1.2345'],
            'ponto no meio de um grupo' => ['1.25.0'],
            'vírgula antes do ponto (formato inglês)' => ['1,250.50'],
            'grupo de milhar errado' => ['1.25,50'],
            'dois pontos seguidos' => ['1..250'],
            'vírgula sem centavos' => ['10,'],
            'vírgula sem inteiro' => [',50'],
            'duas vírgulas' => ['1,2,3'],
            'outra moeda' => ['10 dólares'],
            'centavos demais' => ['100 centavos'],
            'reais e sem centavos' => ['10 reais e'],
            'espaço no meio do número' => ['1 250'],
            'não cabe no banco' => ['99999999999999,00'],
            'notação científica' => ['1e3'],
        ];
    }

    #[DataProvider('recusados')]
    public function test_recusa_em_vez_de_adivinhar(string $entrada): void
    {
        $this->expectException(ParseException::class);

        MoneyParser::parse($entrada);
    }

    public function test_mensagem_de_erro_ajuda_o_usuario(): void
    {
        try {
            MoneyParser::parse('dez');
            $this->fail('Era para recusar.');
        } catch (ParseException $e) {
            $this->assertStringContainsString('Não entendi o valor "dez"', $e->getMessage());
            $this->assertStringContainsString('R$ 1.250,50', $e->getMessage());
        }
    }

    public function test_mensagem_de_casas_decimais_e_especifica(): void
    {
        try {
            MoneyParser::parse('10,555');
            $this->fail('Era para recusar.');
        } catch (ParseException $e) {
            $this->assertStringContainsString('mais de 2 casas decimais', $e->getMessage());
        }
    }

    public function test_mensagem_cita_so_um_trecho_de_texto_longo(): void
    {
        try {
            MoneyParser::parse(str_repeat('x', 500));
            $this->fail('Era para recusar.');
        } catch (ParseException $e) {
            $this->assertLessThan(200, mb_strlen($e->getMessage()));
        }
    }

    public function test_try_parse_devolve_null_em_vez_de_lancar(): void
    {
        $this->assertSame('1250.50', MoneyParser::tryParse('R$ 1.250,50')?->amount());
        $this->assertNull(MoneyParser::tryParse('abc'));
        $this->assertNull(MoneyParser::tryParse(''));
        $this->assertNull(MoneyParser::tryParse(null));
    }
}
