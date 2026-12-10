<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateReceipt;
use App\Domain\Actions\DeleteReceipt;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Actions\UpdateReceipt;
use App\Domain\Enums\IssueCode;
use App\Domain\Services\ProposalValidator;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\Feature\Domain\Concerns\FixesProposalRules;
use Tests\TestCase;

/**
 * Erros e alertas de recebimentos (F2-04; PROJETO.md, seção 7.1). Roda no banco financeiro_test.
 * "Hoje" é 10/12/2026 (fixo). Só nomes fictícios.
 */
class ProposalValidatorReceiptsTest extends TestCase
{
    use FixesProposalRules;
    use RefreshDatabase;
    use SnapshotsDomainState;

    private ProposalValidator $validator;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixarHojeELimites();

        $this->validator = app(ProposalValidator::class);
        $this->member = Member::factory()->create(['name' => 'Fulano']);
    }

    /** "Fulano me pagou 300 em 10/12/2026, referente a dezembro". */
    private function recebimento(array $mudancas = []): NewReceipt
    {
        return new NewReceipt(...array_merge([
            'value' => Money::of('300'),
            'period' => Period::of(2026, 12),
            'dateReceipt' => CarbonImmutable::parse('2026-12-10'),
            'memberId' => $this->member->id,
            'description' => null,
        ], $mudancas));
    }

    /** Um recebimento já gravado, igual ao do exemplo. */
    private function recebimentoExistente(array $atributos = []): Receipt
    {
        return Receipt::factory()->for($this->member)->create(array_merge([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-10',
            'description' => 'antigo',
        ], $atributos));
    }

    // ── recebimento novo: erros ────────────────────────────────────────────────

    public function test_o_recebimento_do_exemplo_nao_tem_problema(): void
    {
        $resultado = $this->validator->createReceipts($this->recebimento());

        $this->assertTrue($resultado->isValid());
        $this->assertSemProblemas($resultado);
    }

    public function test_nada_para_registrar_e_erro(): void
    {
        $this->assertTem(IssueCode::NothingToDo, $this->validator->createReceipts(), 'Não há nenhum recebimento para registrar.');
    }

    public function test_valor_zero_e_erro_e_um_centavo_e_valido(): void
    {
        $this->assertTem(IssueCode::ValueTooSmall, $this->validator->createReceipts($this->recebimento(['value' => Money::of('0')])), 'O valor precisa ser de pelo menos R$ 0,01.');
        $this->assertTrue($this->validator->createReceipts($this->recebimento(['value' => Money::of('0.01')]))->isValid());
    }

    public function test_devedor_inexistente_ou_arquivado_e_erro(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);

        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->createReceipts($this->recebimento(['memberId' => 999_999])), 'Devedor #999999 não existe.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->createReceipts($this->recebimento(['memberId' => $arquivado->id])), 'Devedor «Ana» está arquivado.');
    }

    public function test_item_com_erro_nao_recebe_alertas(): void
    {
        $resultado = $this->validator->createReceipts($this->recebimento(['value' => Money::of('0'), 'dateReceipt' => CarbonImmutable::parse('2027-12-10')]));

        $this->assertSame(['value_too_small'], $this->codigos($resultado));
    }

    // ── recebimento novo: alertas ──────────────────────────────────────────────

    public function test_data_do_recebimento_a_mais_de_7_dias_de_hoje_e_alerta(): void
    {
        $nolimite = $this->validator->createReceipts($this->recebimento(['dateReceipt' => CarbonImmutable::parse('2026-12-17')]));
        $passou = $this->validator->createReceipts($this->recebimento(['dateReceipt' => CarbonImmutable::parse('2026-12-18')]));

        $this->assertNaoTem(IssueCode::DateTooFarAhead, $nolimite);
        $this->assertTem(IssueCode::DateTooFarAhead, $passou, 'A data do recebimento (18/12/2026) está a mais de 7 dias à frente de hoje.');
        $this->assertTrue($passou->isValid());
    }

    public function test_periodo_a_mais_de_60_meses_e_alerta(): void
    {
        $no60 = $this->validator->createReceipts($this->recebimento(['period' => Period::of(2031, 12)]));
        $no61 = $this->validator->createReceipts($this->recebimento(['period' => Period::of(2032, 1)]));

        $this->assertNaoTem(IssueCode::PeriodTooFarAhead, $no60);
        $this->assertTem(IssueCode::PeriodTooFarAhead, $no61, 'O período (01/2032) está a mais de 60 meses à frente.');
    }

    public function test_pagar_uma_competencia_anterior_a_data_e_normal_e_nao_alerta(): void
    {
        // Ao contrário da compra, o recebimento de 10/12 quitando 09/2026 é o caso comum.
        $resultado = $this->validator->createReceipts($this->recebimento(['period' => Period::of(2026, 9)]));

        $this->assertSemProblemas($resultado);
        $this->assertNaoTem(IssueCode::PeriodBeforePurchase, $resultado);
    }

    public function test_valor_acima_de_50_mil_e_alerta_e_exatamente_50_mil_nao(): void
    {
        $this->assertNaoTem(IssueCode::HighValue, $this->validator->createReceipts($this->recebimento(['value' => Money::of('50000')])));
        $this->assertTem(
            IssueCode::HighValue,
            $this->validator->createReceipts($this->recebimento(['value' => Money::of('50000.01')])),
            'O valor informado (R$ 50.000,01) passa de R$ 50.000,00.',
        );
    }

    public function test_recebimento_igual_criado_agora_e_possivel_duplicata(): void
    {
        $this->recebimentoExistente();

        $resultado = $this->validator->createReceipts($this->recebimento());

        $this->assertTem(
            IssueCode::PossibleDuplicate,
            $resultado,
            'Parece repetido: já existe um recebimento com o mesmo devedor, valor, competência e data criado há menos de 10 minutos.',
        );
        $this->assertTrue($resultado->isValid());
    }

    public function test_a_janela_da_duplicata_e_de_10_minutos_contando_o_limite(): void
    {
        $this->recebimentoExistente(['created_at' => now()->subMinutes(10)]);
        $this->assertTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento()));

        Receipt::query()->delete();
        $this->recebimentoExistente(['created_at' => now()->subMinutes(10)->subSecond()]);
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento()));
    }

    public function test_qualquer_diferenca_desfaz_a_suspeita_de_duplicata(): void
    {
        $outro = Member::factory()->create();
        $this->recebimentoExistente();

        // valor, competência, data e devedor
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento(['value' => Money::of('300.01')])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento(['period' => Period::of(2027, 1)])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento(['dateReceipt' => CarbonImmutable::parse('2026-12-09')])));
        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento(['memberId' => $outro->id])));
    }

    public function test_recebimento_apagado_nao_conta_como_duplicata(): void
    {
        $this->recebimentoExistente()->delete();

        $this->assertNaoTem(IssueCode::PossibleDuplicate, $this->validator->createReceipts($this->recebimento()));
    }

    public function test_com_varios_itens_cada_problema_leva_o_numero_do_item(): void
    {
        $resultado = $this->validator->createReceipts(
            $this->recebimento(),
            $this->recebimento(['dateReceipt' => CarbonImmutable::parse('2026-12-18')]),
            $this->recebimento(['value' => Money::of('0')]),
        );

        $this->assertSame(2, $this->assertTem(IssueCode::DateTooFarAhead, $resultado)->item);
        $this->assertSame(3, $this->assertTem(IssueCode::ValueTooSmall, $resultado)->item);
        $this->assertSame(['Item 3: O valor precisa ser de pelo menos R$ 0,01.'], $resultado->errorMessages());
        $this->assertFalse($resultado->isValid());
    }

    public function test_com_um_item_so_o_problema_nao_leva_numero(): void
    {
        $resultado = $this->validator->createReceipts($this->recebimento(['value' => Money::of('0')]));

        $this->assertNull($resultado->issues[0]->item);
    }

    // ── alteração ──────────────────────────────────────────────────────────────

    public function test_alteracao_sem_campo_e_erro(): void
    {
        $alvo = $this->recebimentoExistente();

        $this->assertTem(IssueCode::NothingToDo, $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()), 'Não há nada para alterar.');
    }

    public function test_alteracao_com_valor_zero_e_erro(): void
    {
        $alvo = $this->recebimentoExistente();

        $this->assertTem(IssueCode::ValueTooSmall, $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->value(Money::of('0'))));
    }

    public function test_alteracao_de_id_que_nao_existe_ou_foi_apagado_e_erro(): void
    {
        $alvo = $this->recebimentoExistente();
        $apagado = $this->recebimentoExistente();
        $apagado->delete();
        $patch = ReceiptPatch::none()->description('x');

        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->updateReceipts([$alvo->id, 999_999], $patch), 'Recebimento #999999 não existe ou já foi apagado.');
        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->updateReceipts([$apagado->id], $patch), 'já foi apagado');
        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->updateReceipts([], $patch), 'Informe pelo menos um recebimento.');
    }

    public function test_valor_ruim_e_id_ruim_aparecem_juntos(): void
    {
        $resultado = $this->validator->updateReceipts([999_999], ReceiptPatch::none()->value(Money::of('0')));

        $this->assertSame(['value_too_small', 'scope_unavailable'], $this->codigos($resultado));
    }

    public function test_devedor_novo_inexistente_ou_arquivado_e_erro_e_o_atual_arquivado_nao(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);
        $alvo = $this->recebimentoExistente();
        $doArquivado = Receipt::factory()->for($arquivado)->create(['value' => '10.00', 'period' => '2026-11', 'date_receipt' => '2026-11-05']);

        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->member(999_999)), 'Devedor #999999 não existe.');
        $this->assertTem(IssueCode::EntityUnavailable, $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->member($arquivado->id)), 'Devedor «Ana» está arquivado.');
        $this->assertSemProblemas($this->validator->updateReceipts([$doArquivado->id], ReceiptPatch::none()->description('nota')));
    }

    public function test_com_erro_nao_ha_alertas_na_alteracao(): void
    {
        $alvo = $this->recebimentoExistente();

        $resultado = $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->member(999_999)->dateReceipt(CarbonImmutable::parse('2027-12-10')));

        $this->assertSame(['entity_unavailable'], $this->codigos($resultado));
    }

    public function test_alteracao_simples_nao_tem_problema(): void
    {
        $alvo = $this->recebimentoExistente();

        $resultado = $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->value(Money::of('250'))->description('corrigido'));

        $this->assertSemProblemas($resultado);
    }

    public function test_alertas_da_alteracao_valor_alto_data_e_periodo(): void
    {
        $alvo = $this->recebimentoExistente();
        $ids = [$alvo->id];

        $this->assertTem(
            IssueCode::HighValue,
            $this->validator->updateReceipts($ids, ReceiptPatch::none()->value(Money::of('50000.01'))),
            'O valor informado (R$ 50.000,01) passa de R$ 50.000,00.',
        );
        $this->assertNaoTem(IssueCode::DateTooFarAhead, $this->validator->updateReceipts($ids, ReceiptPatch::none()->dateReceipt(CarbonImmutable::parse('2026-12-17'))));
        $this->assertTem(
            IssueCode::DateTooFarAhead,
            $this->validator->updateReceipts($ids, ReceiptPatch::none()->dateReceipt(CarbonImmutable::parse('2026-12-18'))),
            'A nova data do recebimento (18/12/2026) está a mais de 7 dias à frente de hoje.',
        );
        $this->assertTem(
            IssueCode::PeriodTooFarAhead,
            $this->validator->updateReceipts($ids, ReceiptPatch::none()->period(Period::of(2032, 1))),
            'O novo período (01/2032) está a mais de 60 meses à frente.',
        );
    }

    public function test_so_olha_o_que_o_pedido_toca(): void
    {
        // Recebimento antigo com a competência muito à frente: mudar a descrição não reacende o alerta.
        $alvo = $this->recebimentoExistente(['period' => '2035-01']);

        $this->assertSemProblemas($this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->description('nova')));
    }

    public function test_so_le_nunca_grava(): void
    {
        $alvo = $this->recebimentoExistente();
        $antes = $this->estadoDosRecebimentos();

        $this->validator->updateReceipts([$alvo->id], ReceiptPatch::none()->value(Money::of('999999')));
        $this->validator->deleteReceipts([$alvo->id]);
        $this->validator->createReceipts($this->recebimento());

        $this->assertSame($antes, $this->estadoDosRecebimentos());
    }

    // ── exclusão ───────────────────────────────────────────────────────────────

    public function test_apagar_ids_que_existem_nao_tem_problema(): void
    {
        $a = $this->recebimentoExistente();
        $b = $this->recebimentoExistente();

        $this->assertSemProblemas($this->validator->deleteReceipts([$a->id, $b->id]));
    }

    public function test_apagar_o_que_nao_existe_ou_ja_foi_apagado_e_erro(): void
    {
        $alvo = $this->recebimentoExistente();
        $apagado = $this->recebimentoExistente();
        $apagado->delete();

        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->deleteReceipts([$alvo->id, 999_999]), 'Recebimento #999999 não existe ou já foi apagado.');
        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->deleteReceipts([$apagado->id]), 'já foi apagado');
        $this->assertTem(IssueCode::ScopeUnavailable, $this->validator->deleteReceipts([]), 'Informe pelo menos um recebimento.');
    }

    // ── a mesma mensagem que a Action daria ────────────────────────────────────

    /** @return array<string, array{array<string, mixed>}> */
    public static function recebimentosQueAActionRecusa(): array
    {
        return [
            'valor zero' => [['value' => Money::of('0')]],
            'devedor inexistente' => [['memberId' => 999_999]],
        ];
    }

    #[DataProvider('recebimentosQueAActionRecusa')]
    public function test_o_erro_de_criacao_tem_a_mesma_mensagem_que_a_action_lancaria(array $mudancas): void
    {
        $novo = $this->recebimento($mudancas);
        $resultado = $this->validator->createReceipts($novo);

        try {
            app(CreateReceipt::class)->handle($novo);
            $this->fail('A Action deveria ter recusado.');
        } catch (ActionException $e) {
            $this->assertCount(1, $resultado->errors());
            $this->assertSame($e->getMessage(), $resultado->errors()[0]->message);
        }
    }

    public function test_o_mesmo_vale_para_nada_a_registrar_e_devedor_arquivado(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);

        foreach ([[], [$this->recebimento(['memberId' => $arquivado->id])]] as $recebimentos) {
            try {
                app(CreateReceipt::class)->handle(...$recebimentos);
                $this->fail('A Action deveria ter recusado.');
            } catch (ActionException $e) {
                $this->assertSame($e->getMessage(), $this->validator->createReceipts(...$recebimentos)->errors()[0]->message);
            }
        }
    }

    public function test_os_erros_de_alteracao_e_exclusao_tem_a_mesma_mensagem_que_a_action_lancaria(): void
    {
        $alvo = $this->recebimentoExistente();

        $alteracoes = [
            'patch vazio' => [[$alvo->id], ReceiptPatch::none()],
            'valor zero' => [[$alvo->id], ReceiptPatch::none()->value(Money::of('0'))],
            'id inexistente' => [[999_999], ReceiptPatch::none()->description('x')],
            'sem ids' => [[], ReceiptPatch::none()->description('x')],
            'devedor inexistente' => [[$alvo->id], ReceiptPatch::none()->member(999_999)],
        ];

        foreach ($alteracoes as $nome => [$ids, $patch]) {
            $resultado = $this->validator->updateReceipts($ids, $patch);

            try {
                app(UpdateReceipt::class)->handle($ids, $patch);
                $this->fail("A Action deveria ter recusado: {$nome}");
            } catch (ActionException $e) {
                $this->assertCount(1, $resultado->errors(), $nome);
                $this->assertSame($e->getMessage(), $resultado->errors()[0]->message, $nome);
            }
        }

        foreach ([[999_999], []] as $ids) {
            try {
                app(DeleteReceipt::class)->handle($ids);
                $this->fail('A Action deveria ter recusado.');
            } catch (ActionException $e) {
                $this->assertSame($e->getMessage(), $this->validator->deleteReceipts($ids)->errors()[0]->message);
            }
        }
    }
}
