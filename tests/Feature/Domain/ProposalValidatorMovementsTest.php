<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateMovements;
use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\IssueCode;
use App\Domain\Services\ProposalValidator;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Concerns\FixesProposalRules;
use Tests\TestCase;

/**
 * Erros e alertas de compras novas (F2-04; PROJETO.md, tabela da seção 7.1). Roda no banco
 * financeiro_test. "Hoje" é 10/12/2026 (fixo). Só nomes fictícios.
 */
class ProposalValidatorMovementsTest extends TestCase
{
    use FixesProposalRules;
    use RefreshDatabase;

    private ProposalValidator $validator;

    private Member $member;

    private Origin $origin;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixarHojeELimites();

        $this->validator = app(ProposalValidator::class);
        $this->member = Member::factory()->create(['name' => 'Beatriz']);
        $this->origin = Origin::factory()->create(['name' => 'Nubank']);
        $this->category = Category::factory()->create(['name' => 'Mercado']);
    }

    /** O exemplo da seção 8.4: R$ 10, Beatriz, Nubank, pagar em janeiro de 2027, compra em 10/12/2026. */
    private function compra(array $mudancas = []): NewMovements
    {
        return new NewMovements(...array_merge([
            'amount' => Money::of('10'),
            'mode' => AmountMode::PerInstallment,
            'quantity' => 1,
            'firstPeriod' => Period::of(2027, 1),
            'dateBuy' => CarbonImmutable::parse('2026-12-10'),
            'memberId' => $this->member->id,
            'originId' => $this->origin->id,
            'categoryId' => $this->category->id,
            'description' => null,
        ], $mudancas));
    }

    /** Um lançamento já gravado, igual à compra do exemplo. */
    private function lancamentoExistente(array $atributos = []): Movement
    {
        return Movement::factory()
            ->for($this->member)
            ->for($this->origin)
            ->for($this->category)
            ->create(array_merge(['value' => '10.00', 'date_buy' => '2026-12-10', 'period' => '2027-01'], $atributos));
    }

    // ── o caso feliz ───────────────────────────────────────────────────────────

    public function test_a_compra_do_exemplo_nao_tem_erro_nem_alerta(): void
    {
        $resultado = $this->validator->createMovements($this->compra());

        $this->assertTrue($resultado->isValid());
        $this->assertSemProblemas($resultado);
    }

    public function test_origem_e_categoria_sao_opcionais(): void
    {
        $this->assertSemProblemas($this->validator->createMovements($this->compra(['originId' => null, 'categoryId' => null])));
    }

    public function test_so_le_nunca_grava(): void
    {
        $this->validator->createMovements($this->compra(['quantity' => 3]), $this->compra());

        $this->assertSame(0, Movement::query()->withTrashed()->count());
    }

    // ── erros ──────────────────────────────────────────────────────────────────

    public function test_nada_para_lancar_e_erro(): void
    {
        $resultado = $this->validator->createMovements();

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::NothingToDo, $resultado, 'Não há nada para lançar.');
    }

    public function test_valor_zero_e_erro(): void
    {
        $resultado = $this->validator->createMovements($this->compra(['amount' => Money::of('0')]));

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::ValueTooSmall, $resultado, 'O valor precisa ser de pelo menos R$ 0,01.');
    }

    public function test_um_centavo_e_o_menor_valor_valido(): void
    {
        $this->assertTrue($this->validator->createMovements($this->compra(['amount' => Money::of('0.01')]))->isValid());
    }

    public function test_total_pequeno_demais_para_as_parcelas_e_erro(): void
    {
        $resultado = $this->validator->createMovements($this->compra([
            'amount' => Money::of('0.02'),
            'mode' => AmountMode::Total,
            'quantity' => 3,
        ]));

        $this->assertTem(IssueCode::ValueTooSmall, $resultado, 'R$ 0,02 em 3x deixaria menos de R$ 0,01 por parcela.');
    }

    /** @return array<string, array{int}> */
    public static function quantidadesInvalidas(): array
    {
        return ['zero' => [0], 'negativa' => [-1], 'acima do teto' => [1001], 'absurda' => [50_000]];
    }

    #[DataProvider('quantidadesInvalidas')]
    public function test_quantidade_fora_de_1_a_1000_e_erro_e_nao_quebra(int $quantidade): void
    {
        $resultado = $this->validator->createMovements($this->compra(['quantity' => $quantidade]));

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::QuantityOutOfRange, $resultado, "entre 1 e 1000 (veio {$quantidade})");
    }

    public function test_os_limites_da_quantidade_sao_validos(): void
    {
        $this->assertTrue($this->validator->createMovements($this->compra(['quantity' => 1]))->isValid());
        $this->assertTrue($this->validator->createMovements($this->compra(['quantity' => 1000]))->isValid());
    }

    public function test_periodo_da_ultima_parcela_fora_dos_anos_permitidos_e_erro(): void
    {
        $resultado = $this->validator->createMovements($this->compra([
            'firstPeriod' => Period::of(9999, 12),
            'quantity' => 2,
            'dateBuy' => CarbonImmutable::parse('9999-12-01'),
        ]));

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::PeriodOutOfRange, $resultado, 'a partir de 12/9999');
    }

    public function test_devedor_inexistente_e_erro(): void
    {
        $resultado = $this->validator->createMovements($this->compra(['memberId' => 999_999]));

        $this->assertTem(IssueCode::EntityUnavailable, $resultado, 'Devedor #999999 não existe.');
    }

    public function test_devedor_origem_ou_categoria_arquivados_sao_erro(): void
    {
        $devedor = Member::factory()->archived()->create(['name' => 'Ana']);
        $origem = Origin::factory()->archived()->create(['name' => 'Itaú']);
        $categoria = Category::factory()->archived()->create(['name' => 'Lazer']);

        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->createMovements($this->compra(['memberId' => $devedor->id])), 'Devedor «Ana» está arquivado.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->createMovements($this->compra(['originId' => $origem->id])), 'Origem «Itaú» está arquivada.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->createMovements($this->compra(['categoryId' => $categoria->id])), 'Categoria «Lazer» está arquivada.');
    }

    public function test_varios_erros_do_mesmo_item_aparecem_juntos(): void
    {
        $resultado = $this->validator->createMovements($this->compra([
            'amount' => Money::of('0'),
            'memberId' => 999_999,
            'originId' => 888_888,
        ]));

        $this->assertSame(['value_too_small', 'entity_unavailable', 'entity_unavailable'], $this->codigos($resultado));
    }

    public function test_item_com_erro_nao_recebe_alertas(): void
    {
        $resultado = $this->validator->createMovements($this->compra([
            'amount' => Money::of('0'),
            'dateBuy' => CarbonImmutable::parse('2027-12-10'),
        ]));

        $this->assertSame(['value_too_small'], $this->codigos($resultado));
    }

    // ── alertas ────────────────────────────────────────────────────────────────

    public function test_mais_de_60_parcelas_e_alerta_e_nao_erro(): void
    {
        $com60 = $this->validator->createMovements($this->compra(['quantity' => 60]));
        $com61 = $this->validator->createMovements($this->compra(['quantity' => 61]));

        $this->assertNaoTem(IssueCode::ManyInstallments, $com60);
        $this->assertTem(IssueCode::ManyInstallments, $com61, 'São 61 parcelas (acima de 60): confira a quantidade.');
        $this->assertTrue($com61->isValid());
    }

    public function test_data_da_compra_a_mais_de_7_dias_de_hoje_e_alerta(): void
    {
        $nolimite = $this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2026-12-17')]));
        $passou = $this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2026-12-18')]));

        $this->assertNaoTem(IssueCode::DateTooFarAhead, $nolimite);
        $this->assertTem(IssueCode::DateTooFarAhead, $passou, 'A data da compra (18/12/2026) está a mais de 7 dias à frente de hoje.');
        $this->assertTrue($passou->isValid());
    }

    public function test_o_exemplo_com_o_ano_trocado_alerta_da_data_e_do_periodo_antes_da_compra(): void
    {
        // Seção 8.4: "compra em 10/12/2027", pagando em 01/2027.
        $resultado = $this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2027-12-10')]));

        $this->assertTem(IssueCode::DateTooFarAhead, $resultado, '10/12/2027');
        $this->assertTem(IssueCode::PeriodBeforePurchase, $resultado);
        $this->assertTrue($resultado->isValid());
    }

    public function test_data_no_passado_nao_alerta(): void
    {
        $this->assertSemProblemas($this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2026-01-05')])));
    }

    public function test_periodo_anterior_ao_mes_da_compra_e_alerta_e_o_mesmo_mes_nao(): void
    {
        $antes = $this->validator->createMovements($this->compra(['firstPeriod' => Period::of(2026, 11)]));
        $mesmo = $this->validator->createMovements($this->compra(['firstPeriod' => Period::of(2026, 12)]));

        $this->assertTem(IssueCode::PeriodBeforePurchase, $antes, 'O período (11/2026) é anterior ao mês da compra (12/2026).');
        $this->assertNaoTem(IssueCode::PeriodBeforePurchase, $mesmo);
    }

    public function test_periodo_a_mais_de_60_meses_e_alerta(): void
    {
        $no60 = $this->validator->createMovements($this->compra(['firstPeriod' => Period::of(2031, 12)]));
        $no61 = $this->validator->createMovements($this->compra(['firstPeriod' => Period::of(2032, 1)]));

        $this->assertNaoTem(IssueCode::PeriodTooFarAhead, $no60);
        $this->assertTem(IssueCode::PeriodTooFarAhead, $no61, 'O período (01/2032) está a mais de 60 meses à frente.');
    }

    public function test_o_alerta_de_periodo_olha_a_primeira_parcela_e_nao_a_ultima(): void
    {
        $resultado = $this->validator->createMovements($this->compra(['quantity' => 24, 'firstPeriod' => Period::of(2030, 1)]));

        $this->assertNaoTem(IssueCode::PeriodTooFarAhead, $resultado);
    }

    public function test_valor_acima_de_50_mil_e_alerta_e_exatamente_50_mil_nao(): void
    {
        $nolimite = $this->validator->createMovements($this->compra(['amount' => Money::of('50000')]));
        $passou = $this->validator->createMovements($this->compra(['amount' => Money::of('50000.01')]));

        $this->assertNaoTem(IssueCode::HighValue, $nolimite);
        $this->assertTem(IssueCode::HighValue, $passou, 'O valor informado (R$ 50.000,01) passa de R$ 50.000,00.');
    }

    public function test_o_alerta_de_valor_alto_diz_se_e_por_parcela_ou_no_total(): void
    {
        $porParcela = $this->validator->createMovements($this->compra(['amount' => Money::of('60000'), 'quantity' => 3]));
        $total = $this->validator->createMovements($this->compra(['amount' => Money::of('60000'), 'quantity' => 3, 'mode' => AmountMode::Total]));

        $this->assertTem(IssueCode::HighValue, $porParcela, 'O valor informado (R$ 60.000,00 por parcela) passa de R$ 50.000,00.');
        $this->assertTem(IssueCode::HighValue, $total, 'O valor informado (R$ 60.000,00 no total) passa de R$ 50.000,00.');
    }

    public function test_os_limites_vem_da_configuracao(): void
    {
        config([
            'financeiro.rules.max_future_days' => 30,
            'financeiro.rules.high_value' => '1000',
            'financeiro.rules.warn_installments' => 12,
            'financeiro.rules.warn_months_ahead' => 12,
        ]);

        $this->assertNaoTem(IssueCode::DateTooFarAhead, $this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2027-01-05')])));
        $this->assertTem(IssueCode::HighValue, $this->validator->createMovements($this->compra(['amount' => Money::of('1000.01')])), 'passa de R$ 1.000,00');
        $this->assertTem(IssueCode::ManyInstallments, $this->validator->createMovements($this->compra(['quantity' => 13])), 'acima de 12');
        $this->assertTem(IssueCode::PeriodTooFarAhead, $this->validator->createMovements($this->compra(['firstPeriod' => Period::of(2028, 1)])), 'mais de 12 meses');
    }

    // ── possível duplicata ─────────────────────────────────────────────────────

    public function test_lancamento_igual_criado_agora_e_possivel_duplicata(): void
    {
        $this->lancamentoExistente();

        $resultado = $this->validator->createMovements($this->compra());

        $this->assertTem(
            IssueCode::PossibleDuplicate,
            $resultado,
            'Parece repetido: já existe um lançamento com o mesmo devedor, valor, origem e data criado há menos de 10 minutos.',
        );
        $this->assertTrue($resultado->isValid(), 'duplicata é alerta, não erro');
    }

    public function test_a_janela_e_de_10_minutos_contando_o_limite(): void
    {
        $this->lancamentoExistente(['created_at' => now()->subMinutes(10)]);
        $this->assertTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra()));

        Movement::query()->delete();
        $this->lancamentoExistente(['created_at' => now()->subMinutes(10)->subSecond()]);
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra()));
    }

    public function test_a_janela_vem_da_configuracao(): void
    {
        config(['financeiro.rules.duplicate_window_minutes' => 60]);
        $this->lancamentoExistente(['created_at' => now()->subMinutes(45)]);

        $this->assertTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra()), 'menos de 60 minutos');
    }

    public function test_qualquer_diferenca_nos_quatro_campos_desfaz_a_suspeita(): void
    {
        $outroDevedor = Member::factory()->create();
        $outraOrigem = Origin::factory()->create();

        $this->lancamentoExistente();

        // valor, devedor, origem (outra e nenhuma) e data
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['amount' => Money::of('10.01')])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['memberId' => $outroDevedor->id])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['originId' => $outraOrigem->id])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['originId' => null])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['dateBuy' => CarbonImmutable::parse('2026-12-09')])));
    }

    public function test_sem_origem_dos_dois_lados_tambem_e_duplicata(): void
    {
        $this->lancamentoExistente(['origin_id' => null]);

        $this->assertTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra(['originId' => null])));
    }

    public function test_lancamento_apagado_nao_conta(): void
    {
        $this->lancamentoExistente()->delete();

        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createMovements($this->compra()));
    }

    public function test_no_modo_total_compara_a_primeira_parcela(): void
    {
        $this->lancamentoExistente(['value' => '33.33']);

        $resultado = $this->validator->createMovements($this->compra(['amount' => Money::of('100'), 'mode' => AmountMode::Total, 'quantity' => 3]));

        $this->assertTem(IssueCode::PossibleDuplicate, $resultado);
    }

    // ── vários itens ───────────────────────────────────────────────────────────

    public function test_com_um_item_so_o_problema_nao_leva_numero(): void
    {
        $resultado = $this->validator->createMovements($this->compra(['quantity' => 0]));

        $this->assertNull($resultado->issues[0]->item);
        $this->assertStringStartsWith('A quantidade', $resultado->errorMessages()[0]);
    }

    public function test_com_varios_itens_cada_problema_leva_o_numero_do_item(): void
    {
        $resultado = $this->validator->createMovements(
            $this->compra(['dateBuy' => CarbonImmutable::parse('2026-12-18')]),
            $this->compra(),
            $this->compra(['quantity' => 0]),
        );

        $this->assertSame(1, $this->assertTem(IssueCode::DateTooFarAhead, $resultado)->item);
        $this->assertSame(3, $this->assertTem(IssueCode::QuantityOutOfRange, $resultado)->item);
        $this->assertSame(['Item 3: A quantidade de parcelas deve ficar entre 1 e 1000 (veio 0).'], $resultado->errorMessages());
        $this->assertFalse($resultado->isValid());
    }

    public function test_um_item_ruim_invalida_a_proposta_inteira(): void
    {
        $resultado = $this->validator->createMovements($this->compra(), $this->compra(['memberId' => 999_999]));

        $this->assertFalse($resultado->isValid());
        $this->assertSame(2, $resultado->errors()[0]->item);
    }

    // ── a mesma mensagem que a Action daria ────────────────────────────────────

    /** @return array<string, array{array<string, mixed>}> */
    public static function comprasQueAActionRecusa(): array
    {
        return [
            'valor zero' => [['amount' => Money::of('0')]],
            'total pequeno demais' => [['amount' => Money::of('0.02'), 'mode' => AmountMode::Total, 'quantity' => 3]],
            'quantidade zero' => [['quantity' => 0]],
            'quantidade acima do teto' => [['quantity' => 1001]],
            'período fora dos anos' => [['firstPeriod' => Period::of(9999, 12), 'quantity' => 2]],
            'devedor inexistente' => [['memberId' => 999_999]],
            'origem inexistente' => [['originId' => 999_999]],
            'categoria inexistente' => [['categoryId' => 999_999]],
        ];
    }

    #[DataProvider('comprasQueAActionRecusa')]
    public function test_o_erro_tem_a_mesma_mensagem_que_a_action_lancaria(array $mudancas): void
    {
        $compra = $this->compra($mudancas);
        $resultado = $this->validator->createMovements($compra);

        try {
            app(CreateMovements::class)->handle($compra);
            $this->fail('A Action deveria ter recusado.');
        } catch (ActionException $e) {
            $this->assertCount(1, $resultado->errors());
            $this->assertSame($e->getMessage(), $resultado->errors()[0]->message);
        }
    }

    public function test_o_mesmo_vale_para_entidade_arquivada(): void
    {
        $devedor = Member::factory()->archived()->create(['name' => 'Ana']);
        $compra = $this->compra(['memberId' => $devedor->id]);

        try {
            app(CreateMovements::class)->handle($compra);
            $this->fail('A Action deveria ter recusado.');
        } catch (ActionException $e) {
            $this->assertSame($e->getMessage(), $this->validator->createMovements($compra)->errors()[0]->message);
        }
    }

    // ── os limites do config são os mesmos que as Actions usam ─────────────────

    public function test_os_padroes_do_config_batem_com_as_constantes_das_actions(): void
    {
        $regras = (require config_path('financeiro.php'))['rules'];

        $this->assertSame(NewMovements::WARN_QUANTITY, $regras['warn_installments']);
        $this->assertSame(NewMovements::MAX_QUANTITY, $regras['max_installments']);
        $this->assertSame('0.01', $regras['min_value']);
    }
}
