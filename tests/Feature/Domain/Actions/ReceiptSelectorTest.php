<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ReceiptSelector;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** IDs → recebimentos (F2-03): só os não apagados, na ordem do ID, nunca pela metade. Roda no banco financeiro_test. */
class ReceiptSelectorTest extends TestCase
{
    use RefreshDatabase;

    private ReceiptSelector $selector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selector = app(ReceiptSelector::class);
    }

    /** @param  list<Receipt>  $linhas */
    private function ids(array $linhas): array
    {
        return array_map(fn (Receipt $r) => $r->id, $linhas);
    }

    private function assertRecusado(array $ids, string $trecho): void
    {
        try {
            $this->selector->resolve($ids);
            $this->fail('A seleção deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }

    public function test_devolve_na_ordem_do_id_e_nao_na_ordem_pedida(): void
    {
        [$a, $b, $c] = Receipt::factory()->count(3)->create()->all();

        $this->assertSame([$a->id, $b->id, $c->id], $this->ids($this->selector->resolve([$c->id, $a->id, $b->id])));
    }

    public function test_ids_repetidos_contam_uma_vez(): void
    {
        $a = Receipt::factory()->create();

        $this->assertSame([$a->id], $this->ids($this->selector->resolve([$a->id, $a->id])));
    }

    public function test_so_devolve_o_que_foi_pedido(): void
    {
        [$a, , $c] = Receipt::factory()->count(3)->create()->all();

        $this->assertSame([$a->id, $c->id], $this->ids($this->selector->resolve([$a->id, $c->id])));
    }

    public function test_com_trava_dentro_de_uma_transacao_devolve_as_mesmas_linhas(): void
    {
        [$a, $b] = Receipt::factory()->count(2)->create()->all();

        $achados = DB::transaction(fn () => $this->selector->resolve([$a->id, $b->id], lock: true));

        $this->assertSame([$a->id, $b->id], $this->ids($achados));
    }

    public function test_id_que_nao_existe_recusa_tudo_no_singular(): void
    {
        $a = Receipt::factory()->create();

        $this->assertRecusado([$a->id, 999_999], 'Recebimento #999999 não existe ou já foi apagado.');
    }

    public function test_varios_ids_que_nao_existem_recusam_no_plural(): void
    {
        $this->assertRecusado([999_998, 999_999], 'Recebimentos #999998, #999999 não existem ou já foram apagados.');
    }

    public function test_recebimento_apagado_nao_e_visto(): void
    {
        $apagado = Receipt::factory()->deleted()->create();

        $this->assertRecusado([$apagado->id], "Recebimento #{$apagado->id} não existe ou já foi apagado.");
    }

    public function test_lista_vazia_e_recusada(): void
    {
        $this->assertRecusado([], 'Informe pelo menos um recebimento.');
    }

    public function test_id_invalido_e_recusado(): void
    {
        $this->assertRecusado([0], 'Identificador de recebimento inválido.');
        $this->assertRecusado([-3], 'Identificador de recebimento inválido.');
    }
}
