<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Actions\UpdateReceipt;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Alteração de recebimentos (F2-03). Roda no banco financeiro_test. Só nomes fictícios. */
class UpdateReceiptTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private UpdateReceipt $update;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->update = app(UpdateReceipt::class);
        $this->member = Member::factory()->create(['name' => 'Fulano']);
    }

    /** Um recebimento com tudo fixo (os valores sorteados da factory poderiam coincidir com os do teste). */
    private function recebimento(array $atributos = [], ?Member $devedor = null): Receipt
    {
        return Receipt::factory()->for($devedor ?? $this->member)->create(array_merge([
            'value' => '100.00',
            'period' => '2026-11',
            'date_receipt' => '2026-11-05',
            'description' => 'antiga',
        ], $atributos));
    }

    private function assertRecusado(array $ids, ReceiptPatch $patch, string $trecho): void
    {
        $antes = $this->estadoDosRecebimentos();

        try {
            $this->update->handle($ids, $patch);
            $this->fail('A alteração deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDosRecebimentos(), 'nada pode ter mudado');
    }

    // ── o que muda ─────────────────────────────────────────────────────────────

    public function test_muda_o_valor_de_um_recebimento_e_so_dele(): void
    {
        $alvo = $this->recebimento();
        $outro = $this->recebimento();

        $mudancas = $this->update->handle([$alvo->id], ReceiptPatch::none()->value(Money::of('250.50')));

        $this->assertCount(1, $mudancas);
        $this->assertSame($alvo->id, $mudancas[0]->id);
        $this->assertSame('100.00', $mudancas[0]->before['value']);
        $this->assertSame('250.50', $mudancas[0]->after['value']);
        $this->assertSame(['value'], $this->camposAlterados($mudancas[0]));
        $this->assertSame('250.50', Receipt::query()->findOrFail($alvo->id)->value);
        $this->assertSame('100.00', Receipt::query()->findOrFail($outro->id)->value);
    }

    public function test_muda_varios_campos_de_uma_vez(): void
    {
        $outro = Member::factory()->create(['name' => 'Beatriz']);
        $alvo = $this->recebimento();

        $patch = ReceiptPatch::none()
            ->value(Money::of('80'))
            ->dateReceipt(CarbonImmutable::parse('2026-12-01'))
            ->period(Period::of(2027, 2))
            ->member($outro->id)
            ->description('  corrigido  ');

        $mudanca = $this->update->handle([$alvo->id], $patch)[0];
        $linha = Receipt::query()->findOrFail($alvo->id);

        $this->assertSame('80.00', $linha->value);
        $this->assertSame('2026-12-01', $linha->date_receipt->toDateString());
        $this->assertSame('2027-02', $linha->period);
        $this->assertSame($outro->id, $linha->member_id);
        $this->assertSame('corrigido', $linha->description);
        $this->assertSame(['date_receipt', 'description', 'member_id', 'period', 'value'], $this->camposAlterados($mudanca));
    }

    public function test_descricao_nula_ou_em_branco_limpa(): void
    {
        $a = $this->recebimento();
        $b = $this->recebimento();

        $this->update->handle([$a->id], ReceiptPatch::none()->description(null));
        $this->update->handle([$b->id], ReceiptPatch::none()->description('   '));

        $this->assertNull(Receipt::query()->findOrFail($a->id)->description);
        $this->assertNull(Receipt::query()->findOrFail($b->id)->description);
    }

    public function test_o_mesmo_patch_vale_para_varios_ids_na_ordem_do_id(): void
    {
        $a = $this->recebimento();
        $b = $this->recebimento(['period' => '2026-12']);
        $c = $this->recebimento();

        $mudancas = $this->update->handle([$c->id, $a->id, $b->id], ReceiptPatch::none()->period(Period::of(2027, 3)));

        $this->assertSame([$a->id, $b->id, $c->id], array_map(fn (ReceiptChange $m) => $m->id, $mudancas));
        $this->assertSame(['2027-03', '2027-03', '2027-03'], array_map(fn (Receipt $r) => Receipt::query()->findOrFail($r->id)->period, [$a, $b, $c]));
    }

    public function test_so_devolve_as_linhas_que_de_fato_mudaram(): void
    {
        $igual = $this->recebimento(['value' => '250.00']);
        $diferente = $this->recebimento(['value' => '100.00']);

        $mudancas = $this->update->handle([$igual->id, $diferente->id], ReceiptPatch::none()->value(Money::of('250')));

        $this->assertSame([$diferente->id], array_map(fn (ReceiptChange $m) => $m->id, $mudancas));
    }

    public function test_pedido_que_nao_muda_nada_devolve_lista_vazia_e_nao_regrava(): void
    {
        $alvo = $this->recebimento(['value' => '250.00', 'description' => 'antiga']);
        $atualizadoEm = Receipt::query()->findOrFail($alvo->id)->updated_at;

        $this->travel(1)->hours();

        $mudancas = $this->update->handle([$alvo->id], ReceiptPatch::none()->value(Money::of('250'))->description('antiga'));

        $this->assertSame([], $mudancas);
        $this->assertEquals($atualizadoEm, Receipt::query()->findOrFail($alvo->id)->updated_at, 'não mexeu na linha');
    }

    public function test_ids_repetidos_contam_uma_vez(): void
    {
        $alvo = $this->recebimento();

        $mudancas = $this->update->handle([$alvo->id, $alvo->id], ReceiptPatch::none()->value(Money::of('1')));

        $this->assertCount(1, $mudancas);
    }

    public function test_troca_de_devedor_para_um_ativo(): void
    {
        $outro = Member::factory()->create();
        $alvo = $this->recebimento();

        $this->update->handle([$alvo->id], ReceiptPatch::none()->member($outro->id));

        $this->assertSame($outro->id, Receipt::query()->findOrFail($alvo->id)->member_id);
    }

    public function test_recebimento_de_devedor_arquivado_continua_editavel(): void
    {
        $arquivado = Member::factory()->archived()->create();
        $alvo = $this->recebimento([], $arquivado);

        $mudancas = $this->update->handle([$alvo->id], ReceiptPatch::none()->description('nota'));

        $this->assertCount(1, $mudancas);
        $this->assertSame('nota', Receipt::query()->findOrFail($alvo->id)->description);
    }

    public function test_devolve_antes_e_depois_com_os_mesmos_campos(): void
    {
        $alvo = $this->recebimento();

        $mudanca = $this->update->handle([$alvo->id], ReceiptPatch::none()->value(Money::of('7')))[0];

        $this->assertSame(array_keys($mudanca->before), array_keys($mudanca->after));
        $this->assertSame(ReceiptChange::snapshot(Receipt::query()->findOrFail($alvo->id)), $mudanca->after);
    }

    // ── o que é recusado (e nada muda) ─────────────────────────────────────────

    public function test_patch_vazio_e_recusado(): void
    {
        $alvo = $this->recebimento();

        $this->assertRecusado([$alvo->id], ReceiptPatch::none(), 'Não há nada para alterar.');
    }

    public function test_valor_abaixo_de_um_centavo_e_recusado(): void
    {
        $alvo = $this->recebimento();

        $this->assertRecusado([$alvo->id], ReceiptPatch::none()->value(Money::of('0')), 'O valor precisa ser de pelo menos R$ 0,01.');
    }

    public function test_id_inexistente_recusa_tudo_inclusive_os_ids_que_existem(): void
    {
        $alvo = $this->recebimento();

        $this->assertRecusado([$alvo->id, 999_999], ReceiptPatch::none()->value(Money::of('1')), 'Recebimento #999999 não existe ou já foi apagado.');
    }

    public function test_recebimento_apagado_nao_pode_ser_alterado(): void
    {
        $apagado = $this->recebimento();
        $apagado->delete();

        $this->assertRecusado([$apagado->id], ReceiptPatch::none()->value(Money::of('1')), 'já foi apagado');
    }

    public function test_lista_de_ids_vazia_e_recusada(): void
    {
        $this->assertRecusado([], ReceiptPatch::none()->value(Money::of('1')), 'Informe pelo menos um recebimento.');
    }

    public function test_devedor_novo_inexistente_ou_arquivado_e_recusado(): void
    {
        $alvo = $this->recebimento();
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);

        $this->assertRecusado([$alvo->id], ReceiptPatch::none()->member(999_999), 'Devedor #999999 não existe.');
        $this->assertRecusado([$alvo->id], ReceiptPatch::none()->member($arquivado->id), 'Devedor «Ana» está arquivado.');
    }

    public function test_um_devedor_ruim_desfaz_inclusive_os_outros_campos_do_mesmo_pedido(): void
    {
        $alvo = $this->recebimento();

        $this->assertRecusado([$alvo->id], ReceiptPatch::none()->value(Money::of('999'))->member(999_999), 'não existe');
    }
}
