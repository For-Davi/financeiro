<?php

namespace Tests\Feature\Ai;

use App\Ai\Usage\UsageCost;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F3-08: o custo estimado de uma chamada ({@see UsageCost}), em US$ com 6 casas e todo em bcmath. Tarifas do Haiku 5.5 em
 * `config/financeiro.php`: entrada 0,10, saída 0,50, leitura de cache 0,01 e escrita de cache 0,125 por milhão de tokens.
 */
class UsageCostTest extends TestCase
{
    private const HAIKU = 'claude-haiku-5-5';

    /** @return array<string, array{int, int, int, int, string}> entrada, leitura, escrita, saída, custo */
    public static function umMilhaoDeCadaFaixa(): array
    {
        return [
            'entrada sem cache' => [1_000_000, 0, 0, 0, '0.100000'],
            'leitura de cache' => [0, 1_000_000, 0, 0, '0.010000'],
            'escrita de cache' => [0, 0, 1_000_000, 0, '0.125000'],
            'saída' => [0, 0, 0, 1_000_000, '0.500000'],
            'nada' => [0, 0, 0, 0, '0.000000'],
        ];
    }

    #[DataProvider('umMilhaoDeCadaFaixa')]
    public function test_cada_faixa_tem_a_sua_tarifa(int $entrada, int $leitura, int $escrita, int $saida, string $custo): void
    {
        $this->assertSame($custo, UsageCost::of(self::HAIKU, $entrada, $leitura, $escrita, $saida));
    }

    public function test_uma_mensagem_tipica_com_cache_soma_as_quatro_faixas(): void
    {
        // 740 sem cache + 15.000 lidos do cache + 150 de saída:
        // 740 × 0,10 + 15.000 × 0,01 + 150 × 0,50 = 74 + 150 + 75 = 299 milionésimos de dólar.
        $this->assertSame('0.000299', UsageCost::of(self::HAIKU, 740, 15_000, 0, 150));
    }

    public function test_a_primeira_mensagem_que_grava_o_cache_custa_mais_que_a_seguinte_que_so_le(): void
    {
        $gravando = UsageCost::of(self::HAIKU, 740, 0, 15_000, 150);
        $lendo = UsageCost::of(self::HAIKU, 740, 15_000, 0, 150);

        $this->assertSame('0.002024', $gravando); // 740 × 0,10 + 15.000 × 0,125 + 150 × 0,50 = 74 + 1.875 + 75
        $this->assertSame('0.000299', $lendo);
        $this->assertSame(1, bccomp($gravando, $lendo, 6));
    }

    public function test_arredonda_meio_para_cima_na_sexta_casa(): void
    {
        $this->assertSame('0.000001', UsageCost::of(self::HAIKU, 0, 0, 0, 1), '1 token de saída = 0,0000005');
        $this->assertSame('0.000000', UsageCost::of(self::HAIKU, 4, 0, 0, 0), '4 tokens de entrada = 0,0000004');
        $this->assertSame('0.000001', UsageCost::of(self::HAIKU, 5, 0, 0, 0), '5 tokens de entrada = 0,0000005');
    }

    public function test_quantidade_negativa_vira_zero_em_vez_de_dar_custo_negativo(): void
    {
        $this->assertSame('0.000010', UsageCost::of(self::HAIKU, -500, 0, 0, 20));
    }

    public function test_numeros_grandes_continuam_exatos(): void
    {
        $this->assertSame('1250.000000', UsageCost::of(self::HAIKU, 0, 0, 10_000_000_000, 0));
    }

    public function test_sonnet_e_opus_tem_a_propria_tarifa(): void
    {
        $this->assertSame('2.000000', UsageCost::of('claude-sonnet-5-5', 1_000_000, 0, 0, 0));
        $this->assertSame('10.000000', UsageCost::of('claude-sonnet-5-5', 0, 0, 0, 1_000_000));
        $this->assertSame('0.200000', UsageCost::of('claude-opus-5-5', 0, 1_000_000, 0, 0));
        $this->assertSame('5.000000', UsageCost::of('claude-opus-5-5', 0, 0, 1_000_000, 0));
    }

    public function test_id_com_data_no_fim_usa_a_tarifa_do_prefixo(): void
    {
        $this->assertSame('0.500000', UsageCost::of('claude-haiku-5-5-20261101', 0, 0, 0, 1_000_000));
    }

    public function test_modelo_fora_da_lista_cobra_a_tarifa_mais_alta_para_o_teto_nunca_subestimar(): void
    {
        $desconhecido = UsageCost::of('modelo-que-ninguem-cadastrou', 1_000_000, 0, 0, 1_000_000);

        $this->assertSame('48.000000', $desconhecido); // 8 + 40
        $this->assertSame(1, bccomp($desconhecido, UsageCost::of('claude-opus-5-5', 1_000_000, 0, 0, 1_000_000), 6));
    }

    public function test_a_tarifa_vem_do_config_e_uma_faixa_ausente_conta_zero(): void
    {
        config(['financeiro.ai.pricing' => ['modelo-x' => ['input' => '1.00', 'output' => '3.00']]]);

        $this->assertSame('1.000000', UsageCost::of('modelo-x', 1_000_000, 0, 0, 0));
        $this->assertSame('3.000000', UsageCost::of('modelo-x', 0, 0, 0, 1_000_000));
        $this->assertSame('0.000000', UsageCost::of('modelo-x', 0, 1_000_000, 1_000_000, 0), 'sem tarifa de cache cadastrada');
    }

    public function test_o_prefixo_mais_longo_ganha(): void
    {
        config(['financeiro.ai.pricing' => [
            'claude' => ['input' => '9.00', 'output' => '9.00', 'cache_read' => '9.00', 'cache_write' => '9.00'],
            'claude-haiku' => ['input' => '1.00', 'output' => '1.00', 'cache_read' => '1.00', 'cache_write' => '1.00'],
        ]]);

        $this->assertSame('1.000000', UsageCost::of('claude-haiku-9', 1_000_000, 0, 0, 0));
        $this->assertSame('9.000000', UsageCost::of('claude-opus-9', 1_000_000, 0, 0, 0));
    }

    public function test_diz_se_o_modelo_tem_tarifa_propria(): void
    {
        $this->assertTrue(UsageCost::hasRatesFor('claude-haiku-5-5'));
        $this->assertTrue(UsageCost::hasRatesFor('claude-sonnet-5-5'));
        $this->assertTrue(UsageCost::hasRatesFor('claude-opus-5-5'));
        // O id com data no fim também casa pelo prefixo.
        $this->assertTrue(UsageCost::hasRatesFor('claude-haiku-5-5-20261101'));
    }

    public function test_modelo_fora_da_lista_nao_tem_tarifa_propria_nem_a_linha_default_conta_como_tarifa(): void
    {
        $this->assertFalse(UsageCost::hasRatesFor('modelo-que-ninguem-cadastrou'));
        // A linha `default` é só a reserva conservadora: um modelo chamado "default..." não "casa" com ela.
        $this->assertFalse(UsageCost::hasRatesFor('default'));
        $this->assertFalse(UsageCost::hasRatesFor('default-algo'));
        $this->assertFalse(UsageCost::hasRatesFor(''));
    }

    public function test_a_deteccao_de_tarifa_propria_concorda_com_a_tarifa_que_e_cobrada(): void
    {
        // Sem linha própria, `ratesFor` devolve a `default` (8,00 de entrada); com linha própria, a do modelo.
        $this->assertSame('8.00', UsageCost::ratesFor('modelo-que-ninguem-cadastrou')['input']);
        $this->assertSame('0.10', UsageCost::ratesFor('claude-haiku-5-5')['input']);

        config(['financeiro.ai.pricing' => ['modelo-x' => ['input' => '1.00']]]);

        $this->assertTrue(UsageCost::hasRatesFor('modelo-x'));
        $this->assertFalse(UsageCost::hasRatesFor('claude-haiku-5-5'), 'a tabela trocada não tem mais o Haiku');
    }
}
