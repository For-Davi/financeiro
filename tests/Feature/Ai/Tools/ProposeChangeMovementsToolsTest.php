<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\ProposeDeleteMovementsTool;
use App\Ai\Tools\ProposeUpdateMovementsTool;
use App\Domain\Enums\PendingType;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Ai\Tools\Concerns\CallsWriteTools;
use Tests\Feature\Domain\Actions\Concerns\MakesMovementGroups;
use Tests\TestCase;

/**
 * `propose_update_movements` e `propose_delete_movements` (F3-04). O escopo (ids, grupo, parcelas de N a M) vira
 * **ids** na hora de propor, e **nada** é alterado nem apagado: só nasce a pendência. Hoje = 10/12/2026.
 */
class ProposeChangeMovementsToolsTest extends TestCase
{
    use CallsWriteTools;
    use MakesMovementGroups;
    use RefreshDatabase;

    private Member $beatriz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEscrita();

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private function alterar(array $argumentos): array
    {
        return $this->chamarEscrita(ProposeUpdateMovementsTool::class, $argumentos);
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private function apagar(array $argumentos): array
    {
        return $this->chamarEscrita(ProposeDeleteMovementsTool::class, $argumentos);
    }

    /**
     * @param  list<Movement>  $linhas
     * @return list<int>
     */
    private function ids(array $linhas): array
    {
        return array_map(fn (Movement $m): int => (int) $m->getKey(), $linhas);
    }

    // ── propose_update_movements ───────────────────────────────────────────────

    public function test_muda_o_valor_de_um_lancamento_por_id_sem_tocar_no_banco(): void
    {
        $grupo = $this->makeGroup(3, '2027-01', $this->beatriz, ['value' => '100.00']);
        $antes = $this->estadoDosLancamentos();

        $r = $this->alterar(['ids' => [$grupo[0]->id], 'value' => '120']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('alterar lançamentos', $r['tipo']);
        $this->assertSame(1, $r['resumo']['linhas_atingidas']);
        $this->assertSame(['valor_por_parcela' => 'R$ 120,00'], $r['resumo']['mudancas']);
        $this->assertSame(PendingType::UpdateMovements, $pendencia->type);
        $this->assertSame(['ids' => [$grupo[0]->id], 'changes' => ['value' => '120.00']], $pendencia->payload);
        $this->assertSame($antes, $this->estadoDosLancamentos(), 'propor não muda nenhuma linha');
    }

    public function test_desloca_um_mes_todas_as_parcelas_de_um_grupo_em_ids_na_ordem_das_parcelas(): void
    {
        $grupo = $this->makeGroup(3, '2027-01', $this->beatriz);

        $r = $this->alterar(['group_id' => $grupo[0]->group_id, 'shift_months' => 1]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame(3, $r['resumo']['linhas_atingidas']);
        $this->assertSame(['deslocar_meses' => 1], $r['resumo']['mudancas']);
        $this->assertSame($this->ids($grupo), $pendencia->payload['ids']);
        $this->assertSame(['shift_months' => 1], $pendencia->payload['changes']);
    }

    public function test_so_as_parcelas_de_uma_faixa_do_grupo(): void
    {
        $grupo = $this->makeGroup(6, '2027-01', $this->beatriz);

        $faixa = $this->pendenciaDe($this->alterar(['group_id' => $grupo[0]->group_id, 'from_installment' => 4, 'to_installment' => 5, 'value' => '10']));
        $emDiante = $this->pendenciaDe($this->alterar(['group_id' => $grupo[0]->group_id, 'from_installment' => 5, 'value' => '10']));
        $ate = $this->pendenciaDe($this->alterar(['group_id' => $grupo[0]->group_id, 'to_installment' => 2, 'value' => '10']));

        $this->assertSame($this->ids([$grupo[3], $grupo[4]]), $faixa->payload['ids']);
        $this->assertSame($this->ids([$grupo[4], $grupo[5]]), $emDiante->payload['ids']);
        $this->assertSame($this->ids([$grupo[0], $grupo[1]]), $ate->payload['ids']);
    }

    public function test_troca_origem_por_nome_e_tira_categoria_com_clear(): void
    {
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => [$grupo[0]->id], 'origin' => 'nubank', 'clear' => ['category', 'description']]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertEquals(['origem' => 'Nubank', 'categoria' => '(tirar)', 'descricao' => '(tirar)'], $r['resumo']['mudancas']);
        $this->assertSame(['origin_id' => $nubank->id, 'category_id' => null, 'description' => null], $pendencia->payload['changes']);
    }

    public function test_ids_como_texto_com_cerquilha_sao_aceitos_e_repetidos_somem(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => ["#{$grupo[0]->id}", (string) $grupo[0]->id, $grupo[1]->id], 'value' => '10']);

        $this->assertSame($this->ids($grupo), $this->pendenciaDe($r)->payload['ids']);
    }

    public function test_ids_e_grupo_juntos_ou_nenhum_dos_dois_sao_erro(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);

        $juntos = $this->alterar(['ids' => [$grupo[0]->id], 'group_id' => $grupo[0]->group_id, 'value' => '10']);
        $nenhum = $this->alterar(['value' => '10']);
        $faixaSemGrupo = $this->alterar(['ids' => [$grupo[0]->id], 'from_installment' => 2, 'value' => '10']);

        $this->assertStringContainsString('ids OU group_id', $juntos['erro']);
        $this->assertStringContainsString('Diga quais lançamentos', $nenhum['erro']);
        $this->assertStringContainsString('ids OU group_id', $faixaSemGrupo['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_grupo_que_nao_existe_ou_id_que_nao_e_uuid_e_erro_claro(): void
    {
        $semLinhas = $this->alterar(['group_id' => (string) Str::uuid(), 'value' => '10']);
        $invalido = $this->alterar(['group_id' => 'qualquer-coisa', 'value' => '10']);
        $semParcela = $this->alterar(['group_id' => $this->makeGroup(2, '2027-01', $this->beatriz)[0]->group_id, 'from_installment' => 9, 'value' => '10']);

        $this->assertSame('Esse grupo não tem lançamentos ativos.', $semLinhas['erro']);
        $this->assertSame('Identificador de grupo inválido.', $invalido['erro']);
        $this->assertSame('Nenhuma parcela ativa da 9 em diante nesse grupo.', $semParcela['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_id_que_nao_e_numero_de_verdade_e_erro(): void
    {
        foreach ([[0], ['abc'], [-3], [1.5]] as $ids) {
            $r = $this->alterar(['ids' => $ids, 'value' => '10']);

            $this->assertStringContainsString('ids deve ter só ids de verdade', $r['erro'], json_encode($ids));
        }
    }

    public function test_lancamento_que_nao_existe_e_recusado_pelo_validador(): void
    {
        $r = $this->alterar(['ids' => [999999], 'value' => '10']);

        $this->assertFalse($r['criada']);
        $this->assertStringContainsString('não existe ou já foi apagado', implode(' ', $r['erros']));
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_competencia_exata_em_varias_linhas_e_recusada_e_manda_usar_o_deslocamento(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => $this->ids($grupo), 'period' => '2027-06']);

        $this->assertFalse($r['criada']);
        $this->assertStringContainsString('deslocamento', implode(' ', $r['erros']));
    }

    public function test_competencia_e_deslocamento_juntos_sao_recusados(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => [$grupo[0]->id], 'period' => '2027-06', 'shift_months' => 1]);

        $this->assertSame('Informe o novo período ou o deslocamento em meses, não os dois.', $r['erro']);
    }

    public function test_pedido_sem_nenhuma_mudanca_e_erro(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => [$grupo[0]->id]]);

        $this->assertStringContainsString('Diga o que mudar', $r['erro']);
    }

    public function test_trocar_e_tirar_o_mesmo_campo_e_erro_e_clear_so_aceita_campos_conhecidos(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);
        Origin::factory()->create(['name' => 'Nubank']);

        $conflito = $this->alterar(['ids' => [$grupo[0]->id], 'origin' => 'Nubank', 'clear' => ['origin']]);
        $desconhecido = $this->alterar(['ids' => [$grupo[0]->id], 'clear' => ['value']]);

        $this->assertSame('origin: não dá para trocar e tirar ao mesmo tempo.', $conflito['erro']);
        $this->assertSame('clear só aceita: origin, category, description.', $desconhecido['erro']);
    }

    public function test_shift_months_que_nao_e_numero_e_erro(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);

        $r = $this->alterar(['ids' => [$grupo[0]->id], 'shift_months' => 'um']);

        $this->assertStringContainsString('shift_months deve ser um número inteiro', $r['erro']);
    }

    // ── propose_delete_movements ───────────────────────────────────────────────

    public function test_apagar_da_parcela_4_a_6_resolve_ids_soma_e_nao_apaga_nada(): void
    {
        // "apaga as parcelas 4 a 6 desse grupo"
        $grupo = $this->makeGroup(6, '2027-01', $this->beatriz, ['value' => '10.00']);
        $antes = $this->estadoDosLancamentos();

        $r = $this->apagar(['group_id' => $grupo[0]->group_id, 'from_installment' => 4, 'to_installment' => 6]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('apagar lançamentos', $r['tipo']);
        $this->assertSame(3, $r['resumo']['linhas_atingidas']);
        $this->assertSame('R$ 30,00', $r['resumo']['soma_das_linhas']);
        $this->assertSame(PendingType::DeleteMovements, $pendencia->type);
        $this->assertSame(['ids' => $this->ids([$grupo[3], $grupo[4], $grupo[5]])], $pendencia->payload);
        $this->assertSame($antes, $this->estadoDosLancamentos());
        $this->assertSame(0, Movement::onlyTrashed()->count());
    }

    public function test_apagar_o_grupo_inteiro_e_so_alguns_ids(): void
    {
        $grupo = $this->makeGroup(3, '2027-01', $this->beatriz);

        $inteiro = $this->pendenciaDe($this->apagar(['group_id' => $grupo[0]->group_id]));
        $alguns = $this->pendenciaDe($this->apagar(['ids' => [$grupo[2]->id, $grupo[0]->id]]));

        $this->assertSame($this->ids($grupo), $inteiro->payload['ids']);
        $this->assertSame([$grupo[2]->id, $grupo[0]->id], $alguns->payload['ids']);
    }

    public function test_lista_de_ids_no_resumo_e_cortada_mas_a_contagem_e_a_soma_valem_para_todos(): void
    {
        $grupo = $this->makeGroup(40, '2027-01', $this->beatriz, ['value' => '1.00']);

        $r = $this->apagar(['group_id' => $grupo[0]->group_id]);

        $this->pendenciaDe($r);

        $this->assertSame(40, $r['resumo']['linhas_atingidas']);
        $this->assertSame('R$ 40,00', $r['resumo']['soma_das_linhas']);
        $this->assertCount(30, $r['resumo']['ids']);
    }

    public function test_apagar_o_que_ja_foi_apagado_ou_nao_existe_e_recusado(): void
    {
        $grupo = $this->makeGroup(2, '2027-01', $this->beatriz);
        $grupo[0]->delete();

        $r = $this->apagar(['ids' => [$grupo[0]->id]]);

        $this->assertFalse($r['criada']);
        $this->assertStringContainsString('não existe ou já foi apagado', implode(' ', $r['erros']));
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_quem_nao_e_admin_nao_propoe_apagar(): void
    {
        $grupo = $this->makeGroup(1, '2027-01', $this->beatriz);
        $this->removerAdmins();

        $r = $this->apagar(['ids' => [$grupo[0]->id]]);

        $this->assertSame(['erro' => 'Só quem administra o bot pode pedir alterações.'], $r);
        $this->assertSame(0, $this->totalDePendencias());
    }
}
