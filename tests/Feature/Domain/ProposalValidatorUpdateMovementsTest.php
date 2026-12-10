<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\UpdateMovements;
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
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\Feature\Domain\Concerns\FixesProposalRules;
use Tests\TestCase;

/**
 * Erros e alertas de alteração e exclusão de lançamentos (F2-04). Roda no banco financeiro_test.
 * "Hoje" é 10/12/2026 (fixo). Só nomes fictícios.
 */
class ProposalValidatorUpdateMovementsTest extends TestCase
{
    use FixesProposalRules;
    use MakesMovementGroups;
    use RefreshDatabase;

    private ProposalValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixarHojeELimites();

        $this->validator = app(ProposalValidator::class);
    }

    /** Um grupo com a data da compra fixa (10/12/2026) e o primeiro período dado. */
    private function grupo(int $parcelas, string $primeiroPeriodo = '2027-01'): array
    {
        return $this->makeGroup($parcelas, $primeiroPeriodo, attributes: ['date_buy' => '2026-12-10']);
    }

    // ── erros ──────────────────────────────────────────────────────────────────

    public function test_alteracao_sem_nenhum_campo_e_erro(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none());

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::NothingToDo, $resultado, 'Não há nada para alterar.');
    }

    public function test_valor_abaixo_de_um_centavo_e_erro(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->value(Money::of('0')));

        $this->assertTem(IssueCode::ValueTooSmall, $resultado, 'O valor precisa ser de pelo menos R$ 0,01.');
    }

    public function test_escopo_que_nao_acha_lancamentos_e_erro_com_a_mensagem_do_seletor(): void
    {
        $this->grupo(2);

        $porId = $this->validator->updateMovements(MovementScope::only(999_999), MovementPatch::none()->description('x'));
        $porGrupo = $this->validator->updateMovements(MovementScope::group('0f8fad5b-d9cb-469f-a165-70867728950e'), MovementPatch::none()->description('x'));

        $this->assertTem(IssueCode::ScopeUnavailable, $porId, 'Lançamento #999999 não existe ou já foi apagado.');
        $this->assertTem(IssueCode::ScopeUnavailable, $porGrupo, 'Esse grupo não tem lançamentos ativos.');
    }

    public function test_escopo_com_um_id_que_sumiu_recusa_todos(): void
    {
        $grupo = $this->grupo(2);

        $resultado = $this->validator->updateMovements(MovementScope::ids([$grupo[0]->id, 999_999]), MovementPatch::none()->description('x'));

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::ScopeUnavailable, $resultado, '#999999');
    }

    public function test_valor_ruim_e_escopo_ruim_aparecem_juntos(): void
    {
        $resultado = $this->validator->updateMovements(MovementScope::only(999_999), MovementPatch::none()->value(Money::of('0')));

        $this->assertSame(['value_too_small', 'scope_unavailable'], $this->codigos($resultado));
    }

    public function test_periodo_exato_em_varias_linhas_e_erro_e_em_uma_so_nao(): void
    {
        $grupo = $this->grupo(3);
        $patch = MovementPatch::none()->period(Period::of(2027, 5));

        $emVarias = $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), $patch);
        $emUma = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), $patch);

        $this->assertTem(IssueCode::PeriodOnManyRows, $emVarias, 'informe o deslocamento em meses');
        $this->assertTrue($emUma->isValid());
    }

    public function test_deslocamento_que_sai_dos_anos_permitidos_e_erro(): void
    {
        $grupo = $this->makeGroup(2, '9999-11', attributes: ['date_buy' => '9999-10-01']);

        $resultado = $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(1));

        $this->assertFalse($resultado->isValid());
        $this->assertTem(IssueCode::PeriodOutOfRange, $resultado, "do lançamento #{$grupo[1]->id} (9999-12)");
    }

    public function test_devedor_novo_inexistente_ou_arquivado_e_erro(): void
    {
        $grupo = $this->grupo(1);
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);
        $escopo = MovementScope::only($grupo[0]->id);

        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateMovements($escopo, MovementPatch::none()->member(999_999)), 'Devedor #999999 não existe.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateMovements($escopo, MovementPatch::none()->member($arquivado->id)), 'Devedor «Ana» está arquivado.');
    }

    public function test_origem_e_categoria_novas_sao_conferidas(): void
    {
        $grupo = $this->grupo(1);
        $origem = Origin::factory()->archived()->create(['name' => 'Itaú']);
        $escopo = MovementScope::only($grupo[0]->id);

        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateMovements($escopo, MovementPatch::none()->origin($origem->id)), 'Origem «Itaú» está arquivada.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateMovements($escopo, MovementPatch::none()->category(999_999)), 'Categoria #999999 não existe.');
    }

    public function test_tirar_a_origem_ou_a_categoria_nao_e_conferido_e_e_valido(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->origin(null)->category(null));

        $this->assertSemProblemas($resultado);
    }

    public function test_entidade_que_o_patch_nao_toca_nao_e_conferida(): void
    {
        // O lançamento aponta para uma origem que depois foi arquivada: mudar a descrição não deve reclamar.
        $origem = Origin::factory()->create();
        $grupo = $this->grupo(1);
        $grupo[0]->forceFill(['origin_id' => $origem->id])->save();
        $origem->forceFill(['archived_at' => now()])->save();

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->description('nova'));

        $this->assertSemProblemas($resultado);
    }

    public function test_com_erro_nao_ha_alertas(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(
            MovementScope::only($grupo[0]->id),
            MovementPatch::none()->member(999_999)->dateBuy(CarbonImmutable::parse('2027-12-10')),
        );

        $this->assertSame(['entity_unavailable'], $this->codigos($resultado));
    }

    // ── alertas ────────────────────────────────────────────────────────────────

    public function test_alteracao_simples_nao_tem_problema(): void
    {
        $grupo = $this->grupo(3);

        $resultado = $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->value(Money::of('120'))->description('nova'));

        $this->assertSemProblemas($resultado);
    }

    public function test_valor_novo_acima_de_50_mil_e_alerta(): void
    {
        $grupo = $this->grupo(1);
        $escopo = MovementScope::only($grupo[0]->id);

        $this->assertNaoTem(IssueCode::HighValue, $this->validator->updateMovements($escopo, MovementPatch::none()->value(Money::of('50000'))));
        $this->assertTem(
            IssueCode::HighValue,
            $this->validator->updateMovements($escopo, MovementPatch::none()->value(Money::of('50000.01'))),
            'O valor informado (R$ 50.000,01) passa de R$ 50.000,00.',
        );
    }

    public function test_data_nova_a_mais_de_7_dias_de_hoje_e_alerta(): void
    {
        $grupo = $this->grupo(1);
        $escopo = MovementScope::only($grupo[0]->id);

        $this->assertNaoTem(IssueCode::DateTooFarAhead, $this->validator->updateMovements($escopo, MovementPatch::none()->dateBuy(CarbonImmutable::parse('2026-12-17'))));
        $this->assertTem(
            IssueCode::DateTooFarAhead,
            $this->validator->updateMovements($escopo, MovementPatch::none()->dateBuy(CarbonImmutable::parse('2026-12-18'))),
            'A nova data da compra (18/12/2026) está a mais de 7 dias à frente de hoje.',
        );
    }

    public function test_periodo_novo_a_mais_de_60_meses_e_alerta_no_singular(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->period(Period::of(2032, 1)));

        $this->assertTem(
            IssueCode::PeriodTooFarAhead,
            $resultado,
            "O período do lançamento #{$grupo[0]->id} (01/2032) ficaria a mais de 60 meses à frente.",
        );
    }

    public function test_deslocamento_que_leva_varias_parcelas_para_longe_e_um_alerta_so_no_plural(): void
    {
        $grupo = $this->grupo(3, '2031-11'); // 11/2031, 12/2031, 01/2032

        $resultado = $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(1));

        $this->assertSame(['period_too_far_ahead'], $this->codigos($resultado));
        $this->assertSame(
            "O período de 2 lançamentos ficaria a mais de 60 meses à frente (o primeiro: #{$grupo[1]->id}, 01/2032).",
            $resultado->warnings()[0]->message,
        );
    }

    public function test_periodo_novo_anterior_ao_mes_da_compra_e_alerta_no_singular(): void
    {
        $grupo = $this->grupo(1);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->period(Period::of(2026, 11)));

        $this->assertTem(
            IssueCode::PeriodBeforePurchase,
            $resultado,
            "O período do lançamento #{$grupo[0]->id} (11/2026) ficaria anterior ao mês da compra (12/2026).",
        );
    }

    public function test_deslocamento_para_antes_da_compra_e_um_alerta_so_no_plural(): void
    {
        $grupo = $this->grupo(3, '2027-01'); // 01, 02 e 03/2027; compra em 12/2026

        $resultado = $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->shiftPeriod(-3));

        // 10/2026, 11/2026 e 12/2026: só as duas primeiras ficam antes do mês da compra.
        $this->assertSame(['period_before_purchase'], $this->codigos($resultado));
        $this->assertSame(
            "O período de 2 lançamentos ficaria anterior ao mês da compra (o primeiro: #{$grupo[0]->id}, 10/2026 antes de 12/2026).",
            $resultado->warnings()[0]->message,
        );
    }

    public function test_data_nova_que_deixa_o_periodo_antes_do_mes_da_compra_e_alerta(): void
    {
        $grupo = $this->makeGroup(1, '2026-11', attributes: ['date_buy' => '2026-10-05']);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->dateBuy(CarbonImmutable::parse('2026-12-12')));

        $this->assertSame(['period_before_purchase'], $this->codigos($resultado));
    }

    public function test_so_olha_o_que_o_pedido_toca(): void
    {
        // Este lançamento já tinha o período antes do mês da compra: mudar a descrição ou o valor não reacende o alerta.
        $grupo = $this->makeGroup(1, '2026-10', attributes: ['date_buy' => '2026-12-10']);
        $escopo = MovementScope::only($grupo[0]->id);

        $this->assertSemProblemas($this->validator->updateMovements($escopo, MovementPatch::none()->description('nova')));
        $this->assertSemProblemas($this->validator->updateMovements($escopo, MovementPatch::none()->value(Money::of('99'))));
    }

    public function test_lancamento_antigo_sem_data_de_compra_nao_quebra(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', attributes: ['date_buy' => null]);

        $resultado = $this->validator->updateMovements(MovementScope::only($grupo[0]->id), MovementPatch::none()->shiftPeriod(-6));

        $this->assertSemProblemas($resultado);
    }

    public function test_so_le_nunca_grava(): void
    {
        $grupo = $this->grupo(2);
        $antes = $this->estadoDosLancamentos();

        $this->validator->updateMovements(MovementScope::group($grupo[0]->group_id), MovementPatch::none()->value(Money::of('999999')));
        $this->validator->deleteMovements(MovementScope::group($grupo[0]->group_id));

        $this->assertSame($antes, $this->estadoDosLancamentos());
        $this->assertSame(2, Movement::query()->count());
    }

    // ── exclusão ───────────────────────────────────────────────────────────────

    public function test_apagar_um_escopo_que_existe_nao_tem_problema(): void
    {
        $grupo = $this->grupo(4);

        $this->assertSemProblemas($this->validator->deleteMovements(MovementScope::group($grupo[0]->group_id)));
        $this->assertSemProblemas($this->validator->deleteMovements(MovementScope::installments($grupo[0]->group_id, 2, 3)));
        $this->assertSemProblemas($this->validator->deleteMovements(MovementScope::only($grupo[0]->id)));
    }

    public function test_apagar_o_que_nao_existe_e_erro(): void
    {
        $grupo = $this->grupo(2);

        $porId = $this->validator->deleteMovements(MovementScope::ids([$grupo[0]->id, 999_999]));
        $faixa = $this->validator->deleteMovements(MovementScope::installments($grupo[0]->group_id, 5, 6));

        $this->assertFalse($porId->isValid());
        $this->assertTem(IssueCode::ScopeUnavailable, $porId, 'Lançamento #999999 não existe ou já foi apagado.');
        $this->assertTem(IssueCode::ScopeUnavailable, $faixa, 'Nenhuma parcela ativa da 5 à 6 nesse grupo.');
    }

    public function test_apagar_o_que_ja_foi_apagado_e_erro(): void
    {
        $grupo = $this->grupo(1);
        $grupo[0]->delete();

        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->deleteMovements(MovementScope::only($grupo[0]->id)), 'já foi apagado');
    }

    // ── a mesma mensagem que a Action daria ────────────────────────────────────

    public function test_os_erros_tem_a_mesma_mensagem_que_a_action_lancaria(): void
    {
        $grupo = $this->grupo(3);
        $fim = $this->makeGroup(2, '9999-11', attributes: ['date_buy' => '9999-10-01']);

        $casos = [
            'patch vazio' => [MovementScope::only($grupo[0]->id), MovementPatch::none()],
            'valor zero' => [MovementScope::only($grupo[0]->id), MovementPatch::none()->value(Money::of('0'))],
            'escopo inexistente' => [MovementScope::only(999_999), MovementPatch::none()->description('x')],
            'grupo vazio' => [MovementScope::group('0f8fad5b-d9cb-469f-a165-70867728950e'), MovementPatch::none()->description('x')],
            'período exato em várias' => [MovementScope::group($grupo[0]->group_id), MovementPatch::none()->period(Period::of(2027, 5))],
            'deslocamento fora dos anos' => [MovementScope::group($fim[0]->group_id), MovementPatch::none()->shiftPeriod(1)],
            'devedor inexistente' => [MovementScope::only($grupo[0]->id), MovementPatch::none()->member(999_999)],
            'origem inexistente' => [MovementScope::only($grupo[0]->id), MovementPatch::none()->origin(999_999)],
            'categoria arquivada' => [MovementScope::only($grupo[0]->id), MovementPatch::none()->category(Category::factory()->archived()->create()->id)],
        ];

        foreach ($casos as $nome => [$escopo, $patch]) {
            $resultado = $this->validator->updateMovements($escopo, $patch);

            try {
                app(UpdateMovements::class)->handle($escopo, $patch);
                $this->fail("A Action deveria ter recusado: {$nome}");
            } catch (ActionException $e) {
                $this->assertCount(1, $resultado->errors(), $nome);
                $this->assertSame($e->getMessage(), $resultado->errors()[0]->message, $nome);
            }
        }
    }
}
