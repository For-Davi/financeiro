<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateReceipt;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Member;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Registro de recebimentos (F2-03; PROJETO.md, 6.3 e 7, regra 1). Roda no banco financeiro_test. Só nomes fictícios. */
class CreateReceiptTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private CreateReceipt $create;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->create = app(CreateReceipt::class);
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

    /** @return list<Receipt> */
    private function linhas(): array
    {
        return Receipt::query()->orderBy('id')->get()->all();
    }

    /** @param  list<NewReceipt>  $recebimentos */
    private function assertRecusado(array $recebimentos, string $trecho): void
    {
        try {
            $this->create->handle(...$recebimentos);
            $this->fail('A gravação deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame(0, Receipt::query()->withTrashed()->count(), 'nada pode ter sido gravado');
    }

    // ── o que grava ────────────────────────────────────────────────────────────

    public function test_grava_o_recebimento_com_todos_os_campos(): void
    {
        $mudancas = $this->create->handle($this->recebimento(['description' => 'pix']));

        $this->assertCount(1, $mudancas);

        $linha = Receipt::query()->findOrFail($mudancas[0]->id);

        $this->assertSame('300.00', $linha->value);
        $this->assertSame('2026-12', $linha->period);
        $this->assertSame('2026-12-10', $linha->date_receipt->toDateString());
        $this->assertSame($this->member->id, $linha->member_id);
        $this->assertSame('pix', $linha->description);
        $this->assertNull($linha->deleted_at);
    }

    public function test_a_competencia_nao_depende_da_data_do_recebimento(): void
    {
        $this->create->handle($this->recebimento(['period' => Period::of(2027, 2)]));

        $linha = $this->linhas()[0];

        $this->assertSame('2027-02', $linha->period);
        $this->assertSame('2026-12-10', $linha->date_receipt->toDateString());
    }

    public function test_descricao_e_aparada_e_em_branco_fica_nula(): void
    {
        $this->create->handle($this->recebimento(['description' => '  pix do Fulano  ']));
        $this->create->handle($this->recebimento(['description' => '   ']));

        [$com, $sem] = $this->linhas();

        $this->assertSame('pix do Fulano', $com->description);
        $this->assertNull($sem->description);
    }

    public function test_centavos_e_o_maior_valor_que_cabe(): void
    {
        $this->create->handle(
            $this->recebimento(['value' => Money::of('1234.56')]),
            $this->recebimento(['value' => Money::of('0.01')]),
            $this->recebimento(['value' => Money::of('9999999999999.99')]),
        );

        $this->assertSame(['1234.56', '0.01', '9999999999999.99'], array_map(fn (Receipt $r) => $r->value, $this->linhas()));
    }

    public function test_varios_de_uma_vez_cada_um_com_o_seu_devedor_e_na_ordem(): void
    {
        $outro = Member::factory()->create(['name' => 'Beatriz']);

        $mudancas = $this->create->handle(
            $this->recebimento(['value' => Money::of('100')]),
            $this->recebimento(['value' => Money::of('200'), 'memberId' => $outro->id]),
            $this->recebimento(['value' => Money::of('300'), 'period' => Period::of(2027, 1)]),
        );

        $linhas = $this->linhas();

        $this->assertSame(array_map(fn (Receipt $r) => $r->id, $linhas), array_map(fn (ReceiptChange $c) => $c->id, $mudancas));
        $this->assertSame(['100.00', '200.00', '300.00'], array_map(fn (Receipt $r) => $r->value, $linhas));
        $this->assertSame([$this->member->id, $outro->id, $this->member->id], array_map(fn (Receipt $r) => $r->member_id, $linhas));
        $this->assertSame(['2026-12', '2026-12', '2027-01'], array_map(fn (Receipt $r) => $r->period, $linhas));
    }

    public function test_o_mesmo_recebimento_duas_vezes_grava_duas_linhas_alerta_de_duplicata_e_do_validador(): void
    {
        $this->create->handle($this->recebimento(), $this->recebimento());

        $this->assertCount(2, $this->linhas());
    }

    // ── o que a Action devolve ─────────────────────────────────────────────────

    public function test_devolve_uma_mudanca_por_linha_sem_antes_e_com_o_depois(): void
    {
        $mudancas = $this->create->handle($this->recebimento(['description' => 'pix']));
        $linha = $this->linhas()[0];

        $this->assertNull($mudancas[0]->before);
        $this->assertSame(ReceiptChange::snapshot($linha), $mudancas[0]->after);
        $this->assertSame([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-10',
            'member_id' => $this->member->id,
            'description' => 'pix',
            'deleted_at' => null,
        ], $mudancas[0]->after);
    }

    // ── o que é recusado (e nada é gravado) ────────────────────────────────────

    public function test_nada_para_registrar_e_recusado(): void
    {
        $this->assertRecusado([], 'Não há nenhum recebimento para registrar.');
    }

    public function test_valor_zero_e_recusado(): void
    {
        $this->assertRecusado([$this->recebimento(['value' => Money::of('0')])], 'O valor precisa ser de pelo menos R$ 0,01.');
    }

    public function test_devedor_inexistente_e_recusado(): void
    {
        $this->assertRecusado([$this->recebimento(['memberId' => 999_999])], 'Devedor #999999 não existe.');
    }

    public function test_devedor_arquivado_e_recusado(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);

        $this->assertRecusado([$this->recebimento(['memberId' => $arquivado->id])], 'Devedor «Ana» está arquivado.');
    }

    public function test_um_invalido_na_lista_impede_os_outros(): void
    {
        $arquivado = Member::factory()->archived()->create();

        $this->assertRecusado([$this->recebimento(), $this->recebimento(['memberId' => $arquivado->id])], 'está arquivado');
        $this->assertRecusado([$this->recebimento(), $this->recebimento(['value' => Money::of('0')])], 'pelo menos R$ 0,01');
    }

    public function test_erro_do_banco_no_meio_desfaz_o_recebimento_anterior(): void
    {
        $this->expectException(QueryException::class);

        try {
            // A segunda descrição passa de 255 caracteres (o tamanho da coluna): o banco recusa
            // depois de o primeiro já ter sido gravado dentro da transação.
            $this->create->handle(
                $this->recebimento(),
                $this->recebimento(['description' => str_repeat('x', 300)]),
            );
        } finally {
            $this->assertSame(0, Receipt::query()->withTrashed()->count(), 'a transação desfez tudo');
        }
    }

    public function test_recusa_nao_mexe_em_recebimentos_que_ja_existiam(): void
    {
        Receipt::factory()->for($this->member)->create(['value' => '50.00', 'period' => '2026-11', 'date_receipt' => '2026-11-05']);
        $antes = $this->estadoDosRecebimentos();

        try {
            $this->create->handle($this->recebimento(['memberId' => 999_999]));
            $this->fail('A gravação deveria ter sido recusada.');
        } catch (ActionException) {
            // esperado
        }

        $this->assertSame($antes, $this->estadoDosRecebimentos());
    }
}
