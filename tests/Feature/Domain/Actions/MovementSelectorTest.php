<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\MovementSelector;
use App\Models\Movement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/** Escopo → linhas (F2-03; PROJETO.md, 7, regra 6). Roda no banco financeiro_test. */
class MovementSelectorTest extends TestCase
{
    use MakesMovementGroups;
    use RefreshDatabase;

    private MovementSelector $selector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selector = new MovementSelector;
    }

    /**
     * @param  list<Movement>  $linhas
     * @return list<string>
     */
    private function parcelas(array $linhas): array
    {
        return array_map(fn (Movement $m) => $m->installment, $linhas);
    }

    private function assertRecusado(MovementScope $escopo, string $trecho): void
    {
        try {
            $this->selector->resolve($escopo);
            $this->fail('A seleção deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }
    }

    // ── por IDs ────────────────────────────────────────────────────────────────

    public function test_ids_devolve_as_linhas_pedidas(): void
    {
        $a = $this->makeGroup(1)[0];
        $b = $this->makeGroup(1)[0];
        $this->makeGroup(1);

        $achadas = $this->selector->resolve(MovementScope::ids([$b->id, $a->id]));

        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_map(fn (Movement $m) => $m->id, $achadas));
    }

    public function test_so_esta(): void
    {
        $grupo = $this->makeGroup(3);

        $achadas = $this->selector->resolve(MovementScope::only($grupo[1]->id));

        $this->assertSame([$grupo[1]->id], array_map(fn (Movement $m) => $m->id, $achadas));
    }

    public function test_id_inexistente_recusa_a_selecao_inteira(): void
    {
        $existente = $this->makeGroup(1)[0];

        $this->assertRecusado(MovementScope::ids([$existente->id, 999_999]), 'Lançamento #999999 não existe ou já foi apagado.');
    }

    public function test_varios_ids_inexistentes_vao_na_mesma_mensagem(): void
    {
        $this->assertRecusado(MovementScope::ids([999_998, 999_999]), 'Lançamentos #999998, #999999 não existem ou já foram apagados.');
    }

    public function test_lancamento_apagado_conta_como_inexistente(): void
    {
        $apagado = $this->makeGroup(1)[0];
        $apagado->delete();

        $this->assertRecusado(MovementScope::only($apagado->id), 'não existe ou já foi apagado');
    }

    public function test_lancamento_sem_grupo_do_legado_so_se_alcanca_por_id(): void
    {
        $avulso = Movement::factory()->withoutOrigin()->withoutCategory()->create(['group_id' => null, 'installment' => '3/5']);

        $achadas = $this->selector->resolve(MovementScope::only($avulso->id));

        $this->assertSame([$avulso->id], array_map(fn (Movement $m) => $m->id, $achadas));
    }

    // ── por grupo ──────────────────────────────────────────────────────────────

    public function test_grupo_devolve_so_as_parcelas_dele_em_ordem_numerica(): void
    {
        $grupo = $this->makeGroup(12);
        $this->makeGroup(5);

        $achadas = $this->selector->resolve(MovementScope::group($grupo[0]->group_id));

        $this->assertSame(
            ['1/12', '2/12', '3/12', '4/12', '5/12', '6/12', '7/12', '8/12', '9/12', '10/12', '11/12', '12/12'],
            $this->parcelas($achadas),
            'ordem numérica (não a do texto, que poria 10/12 antes de 2/12) e não a dos ids, que aqui estão invertidos',
        );
    }

    public function test_grupo_nao_inclui_parcelas_apagadas(): void
    {
        $grupo = $this->makeGroup(4);
        $grupo[1]->delete();

        $achadas = $this->selector->resolve(MovementScope::group($grupo[0]->group_id));

        $this->assertSame(['1/4', '3/4', '4/4'], $this->parcelas($achadas));
    }

    public function test_grupo_vazio_ou_desconhecido(): void
    {
        $this->assertRecusado(MovementScope::group('0f8fad5b-d9cb-469f-a165-70867728950e'), 'Esse grupo não tem lançamentos ativos.');

        $grupo = $this->makeGroup(2);
        array_map(fn (Movement $m) => $m->delete(), $grupo);

        $this->assertRecusado(MovementScope::group($grupo[0]->group_id), 'Esse grupo não tem lançamentos ativos.');
    }

    // ── por intervalo de parcelas ──────────────────────────────────────────────

    public function test_a_partir_da_parcela_n(): void
    {
        $grupo = $this->makeGroup(6);

        $achadas = $this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 4));

        $this->assertSame(['4/6', '5/6', '6/6'], $this->parcelas($achadas));
    }

    public function test_parcelas_4_a_6_de_um_grupo_de_8(): void
    {
        $grupo = $this->makeGroup(8);

        $achadas = $this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 4, 6));

        $this->assertSame(['4/8', '5/8', '6/8'], $this->parcelas($achadas));
    }

    public function test_intervalo_de_uma_parcela_e_comparacao_numerica(): void
    {
        $grupo = $this->makeGroup(12);

        $this->assertSame(['2/12'], $this->parcelas($this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 2, 2))));
        $this->assertSame(['10/12', '11/12', '12/12'], $this->parcelas($this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 10))));
    }

    public function test_intervalo_que_passa_do_fim_traz_so_o_que_existe(): void
    {
        $grupo = $this->makeGroup(5);

        $achadas = $this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 4, 99));

        $this->assertSame(['4/5', '5/5'], $this->parcelas($achadas));
    }

    public function test_intervalo_sem_nenhuma_parcela_ativa(): void
    {
        $grupo = $this->makeGroup(3);
        $id = $grupo[0]->group_id;

        $this->assertRecusado(MovementScope::installments($id, 7), 'Nenhuma parcela ativa da 7 em diante nesse grupo.');
        $this->assertRecusado(MovementScope::installments($id, 7, 9), 'Nenhuma parcela ativa da 7 à 9 nesse grupo.');
        $this->assertRecusado(MovementScope::installments($id, 7, 7), 'A parcela 7 não existe ou já foi apagada nesse grupo.');
    }

    public function test_intervalo_nao_pega_parcela_apagada(): void
    {
        $grupo = $this->makeGroup(6);
        $grupo[4]->delete(); // 5/6

        $achadas = $this->selector->resolve(MovementScope::installments($grupo[0]->group_id, 4, 6));

        $this->assertSame(['4/6', '6/6'], $this->parcelas($achadas));
    }

    // ── travar e numerar ───────────────────────────────────────────────────────

    public function test_aceita_travar_as_linhas_dentro_de_uma_transacao(): void
    {
        $grupo = $this->makeGroup(3);

        $achadas = DB::transaction(fn () => $this->selector->resolve(MovementScope::group($grupo[0]->group_id), lock: true));

        $this->assertSame(['1/3', '2/3', '3/3'], $this->parcelas($achadas));
    }

    /** @return array<string, array{string|null, int|null}> */
    public static function numeros(): array
    {
        return [
            'primeira' => ['1/3', 1],
            'dois dígitos' => ['10/12', 10],
            'mil' => ['1000/1000', 1000],
            'nulo' => [null, null],
            'vazio do legado' => ['', null],
            'texto' => ['abc', null],
            'sem total' => ['3', null],
            'barra sem número' => ['/3', null],
            'com espaço' => [' 3/5', null],
            'negativo' => ['-1/5', null],
        ];
    }

    #[DataProvider('numeros')]
    public function test_numero_da_parcela(?string $texto, ?int $esperado): void
    {
        $this->assertSame($esperado, MovementSelector::installmentNumber($texto));
    }
}
