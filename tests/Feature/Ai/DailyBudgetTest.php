<?php

namespace Tests\Feature\Ai;

use App\Ai\Usage\DailyBudget;
use App\Models\LlmUsage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F3-08: o teto diário de gasto com IA ({@see DailyBudget}). Banco `financeiro_test`, só dados fictícios.
 * Hoje = 10/12/2026, meio-dia, no fuso do app.
 */
class DailyBudgetTest extends TestCase
{
    use RefreshDatabase;

    private DailyBudget $teto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', config('app.timezone')));

        config(['financeiro.ai.daily_budget_usd' => '1.00']);

        $this->teto = new DailyBudget;
    }

    private function gastar(string $custo, string $quando = '2026-12-10 09:00:00'): LlmUsage
    {
        return LlmUsage::factory()->create(['cost_usd' => $custo, 'created_at' => $quando]);
    }

    // ---------------------------------------------------------------------
    // o valor do teto
    // ---------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function valoresValidos(): array
    {
        return [
            'padrão' => ['1.00', '1.000000'],
            'inteiro' => ['5', '5.000000'],
            'vírgula (pt-BR)' => ['1,50', '1.500000'],
            'espaços nas pontas' => ['  2.25 ', '2.250000'],
            'fração de centavo' => ['0.000001', '0.000001'],
            'zero desliga a IA' => ['0', '0.000000'],
        ];
    }

    #[DataProvider('valoresValidos')]
    public function test_o_teto_aceita_ponto_virgula_e_espacos(string $bruto, string $esperado): void
    {
        config(['financeiro.ai.daily_budget_usd' => $bruto]);

        $this->assertSame($esperado, $this->teto->limit());
    }

    /** @return array<string, array{string}> */
    public static function valoresInvalidos(): array
    {
        return [
            'texto' => ['abc'],
            'vazio' => [''],
            'negativo' => ['-1'],
            'dois pontos' => ['1.2.3'],
            'notação científica' => ['1e3'],
            'com cifrão' => ['$1.00'],
            'milhar com vírgula e ponto' => ['1,000.50'],
        ];
    }

    #[DataProvider('valoresInvalidos')]
    public function test_teto_invalido_vira_zero_e_desliga_a_ia_com_um_aviso(string $bruto): void
    {
        Log::spy();
        config(['financeiro.ai.daily_budget_usd' => $bruto]);

        $this->assertSame('0.000000', $this->teto->limit());
        $this->assertTrue($this->teto->exceeded(), 'errar para o lado de não gastar');

        Log::shouldHaveReceived('warning')->with('agente.teto_invalido', ['valor' => $bruto])->atLeast()->once();
    }

    // ---------------------------------------------------------------------
    // o gasto de hoje
    // ---------------------------------------------------------------------

    public function test_sem_uso_o_gasto_e_zero(): void
    {
        $this->assertSame('0.000000', $this->teto->spent());
        $this->assertFalse($this->teto->exceeded());
    }

    public function test_soma_o_uso_de_todos_os_usuarios_de_hoje(): void
    {
        $this->gastar('0.250000');
        $this->gastar('0.100000');
        $this->gastar('0.000001');

        $this->assertSame('0.350001', $this->teto->spent());
    }

    public function test_a_soma_e_exata_em_centesimos_de_milionesimo(): void
    {
        foreach (range(1, 10) as $_) {
            $this->gastar('0.000003');
        }

        $this->assertSame('0.000030', $this->teto->spent(), 'float daria 0.0000299999…');
    }

    public function test_o_dia_vai_da_meia_noite_no_fuso_do_app(): void
    {
        $this->gastar('0.500000', '2026-12-09 23:59:59');
        $this->gastar('0.200000', '2026-12-10 00:00:00');
        $this->gastar('0.030000', '2026-12-10 11:59:59');

        $this->assertSame('0.230000', $this->teto->spent(), 'ontem fica de fora; 00:00:00 de hoje entra');
    }

    public function test_na_virada_do_dia_o_gasto_zera_e_a_ia_volta(): void
    {
        $this->gastar('1.500000');
        $this->assertTrue($this->teto->exceeded());

        $this->travelTo(CarbonImmutable::parse('2026-12-11 00:00:00', config('app.timezone')));

        $this->assertSame('0.000000', $this->teto->spent());
        $this->assertFalse($this->teto->exceeded());
    }

    // ---------------------------------------------------------------------
    // estourou?
    // ---------------------------------------------------------------------

    public function test_abaixo_do_teto_nao_estourou(): void
    {
        $this->gastar('0.999999');

        $this->assertFalse($this->teto->exceeded());
    }

    public function test_chegar_exatamente_no_teto_conta_como_estourar(): void
    {
        $this->gastar('1.000000');

        $this->assertTrue($this->teto->exceeded());
    }

    public function test_passar_do_teto_estourou(): void
    {
        $this->gastar('0.600000');
        $this->gastar('0.600000');

        $this->assertTrue($this->teto->exceeded());
    }

    public function test_teto_zero_bloqueia_mesmo_sem_nenhum_gasto(): void
    {
        config(['financeiro.ai.daily_budget_usd' => '0']);

        $this->assertTrue($this->teto->exceeded());
    }

    public function test_o_gasto_de_ontem_nao_conta_para_o_teto_de_hoje(): void
    {
        $this->gastar('5.000000', '2026-12-09 15:00:00');

        $this->assertFalse($this->teto->exceeded());
    }
}
