<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\DeleteReceipt;
use App\Domain\Actions\ReceiptChange;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Exclusão (soft delete) de recebimentos (F2-03; PROJETO.md, 6.1). Roda no banco financeiro_test. */
class DeleteReceiptTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private DeleteReceipt $delete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->delete = app(DeleteReceipt::class);
    }

    /** @return list<int> os IDs que continuam ativos */
    private function ativos(): array
    {
        return Receipt::query()->orderBy('id')->pluck('id')->all();
    }

    private function assertRecusado(array $ids, string $trecho): void
    {
        $antes = $this->estadoDosRecebimentos();

        try {
            $this->delete->handle($ids);
            $this->fail('A exclusão deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDosRecebimentos(), 'nada pode ter sido apagado');
    }

    public function test_apaga_so_o_recebimento_pedido(): void
    {
        [$a, $b, $c] = Receipt::factory()->count(3)->create()->all();

        $mudancas = $this->delete->handle([$b->id]);

        $this->assertCount(1, $mudancas);
        $this->assertSame($b->id, $mudancas[0]->id);
        $this->assertSame([$a->id, $c->id], $this->ativos());
    }

    public function test_apaga_varios_ids_e_devolve_na_ordem_do_id(): void
    {
        [$a, $b, $c, $d] = Receipt::factory()->count(4)->create()->all();

        $mudancas = $this->delete->handle([$d->id, $a->id, $c->id]);

        $this->assertSame([$a->id, $c->id, $d->id], array_map(fn (ReceiptChange $m) => $m->id, $mudancas));
        $this->assertSame([$b->id], $this->ativos());
    }

    public function test_e_soft_delete_a_linha_continua_no_banco(): void
    {
        $alvo = Receipt::factory()->create();

        $this->delete->handle([$alvo->id]);

        $this->assertNull(Receipt::query()->find($alvo->id));
        $this->assertNotNull(Receipt::withTrashed()->find($alvo->id)?->deleted_at);
    }

    public function test_devolve_antes_sem_deleted_at_e_depois_so_com_ele_diferente(): void
    {
        $alvo = Receipt::factory()->create(['value' => '55.50']);

        $mudanca = $this->delete->handle([$alvo->id])[0];
        $noBanco = Receipt::withTrashed()->findOrFail($alvo->id);

        $this->assertNull($mudanca->before['deleted_at']);
        $this->assertSame($noBanco->deleted_at->format('Y-m-d H:i:s'), $mudanca->after['deleted_at']);
        $this->assertSame(['deleted_at'], $this->camposAlterados($mudanca));
        $this->assertSame('55.50', $mudanca->before['value']);
    }

    public function test_ids_repetidos_contam_uma_vez(): void
    {
        $alvo = Receipt::factory()->create();

        $this->assertCount(1, $this->delete->handle([$alvo->id, $alvo->id]));
    }

    public function test_recebimento_de_devedor_arquivado_pode_ser_apagado(): void
    {
        $alvo = Receipt::factory()->for(Member::factory()->archived())->create();

        $this->delete->handle([$alvo->id]);

        $this->assertSame([], $this->ativos());
    }

    public function test_nao_mexe_nos_lancamentos(): void
    {
        $alvo = Receipt::factory()->create();
        $lancamento = Movement::factory()->create();

        $this->delete->handle([$alvo->id]);

        $this->assertNotNull(Movement::query()->find($lancamento->id));
    }

    // ── o que é recusado (e nada é apagado) ────────────────────────────────────

    public function test_id_inexistente_recusa_tudo_inclusive_os_ids_que_existem(): void
    {
        $alvo = Receipt::factory()->create();

        $this->assertRecusado([$alvo->id, 999_999], 'Recebimento #999999 não existe ou já foi apagado.');
        $this->assertSame([$alvo->id], $this->ativos());
    }

    public function test_apagar_duas_vezes_a_segunda_e_recusada(): void
    {
        $alvo = Receipt::factory()->create();

        $this->delete->handle([$alvo->id]);

        $this->assertRecusado([$alvo->id], 'já foi apagado');
    }

    public function test_o_recebimento_ja_apagado_nao_ganha_novo_deleted_at(): void
    {
        $velho = Receipt::factory()->create();
        $velho->delete();
        $primeiroApagadoEm = Receipt::withTrashed()->findOrFail($velho->id)->deleted_at->format('Y-m-d H:i:s');
        $novo = Receipt::factory()->create();

        $this->travel(1)->hours();

        $this->assertRecusado([$velho->id, $novo->id], 'já foi apagado');
        $this->assertSame($primeiroApagadoEm, Receipt::withTrashed()->findOrFail($velho->id)->deleted_at->format('Y-m-d H:i:s'));
    }

    public function test_lista_vazia_e_recusada(): void
    {
        $this->assertRecusado([], 'Informe pelo menos um recebimento.');
    }
}
