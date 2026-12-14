<?php

namespace Tests\Feature\Legacy;

use App\Domain\Legacy\LegacyImporter;
use App\Domain\Legacy\LegacyImportException;
use App\Domain\Legacy\LegacyReconciler;
use App\Domain\Legacy\LegacyReconcileResult;
use App\Domain\Legacy\ReconcileGroup;
use App\Domain\Legacy\ReconcileRows;
use App\Models\AuditLog;
use App\Models\Movement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Legacy\Concerns\FakesLegacyDatabase;
use Tests\TestCase;

/**
 * Conciliação legado × banco novo (F1-08). O legado é de mentira (ver {@see FakesLegacyDatabase})
 * e o banco novo é preenchido pelo próprio importador; depois cada teste "estraga" um dos lados
 * para ver a diferença aparecer. Só nomes e valores fictícios.
 */
class LegacyReconcileTest extends TestCase
{
    use FakesLegacyDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararLegadoFalso();
    }

    protected function tearDown(): void
    {
        $this->apagarLegadoFalso();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Apoio
    // ---------------------------------------------------------------------

    private function importar(): void
    {
        (new LegacyImporter(DB::connection('legacy'), DB::connection()))->import();
    }

    private function conciliar(): LegacyReconcileResult
    {
        return (new LegacyReconciler(DB::connection('legacy'), DB::connection()))->reconcile();
    }

    private function grupo(LegacyReconcileResult $resultado, string $tabela, ?int $membro, string $periodo): ReconcileGroup
    {
        foreach ($resultado->groups as $grupo) {
            if ($grupo->table === $tabela && $grupo->memberId === $membro && $grupo->period === $periodo) {
                return $grupo;
            }
        }

        $this->fail("Grupo {$tabela} / membro ".($membro ?? 'null')." / {$periodo} não encontrado.");
    }

    private function linhas(LegacyReconcileResult $resultado, string $tabela): ReconcileRows
    {
        foreach ($resultado->rows as $linhas) {
            if ($linhas->table === $tabela) {
                return $linhas;
            }
        }

        $this->fail("Sem comparação linha a linha para {$tabela}.");
    }

    // ---------------------------------------------------------------------
    // Quando fecha
    // ---------------------------------------------------------------------

    public function test_importacao_limpa_fecha_ao_centavo(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $resultado = $this->conciliar();

        $this->assertTrue($resultado->matches());
        $this->assertSame(0, $resultado->differenceCount());

        $esperado = [
            'members' => [3, null],
            'categories' => [2, null],
            'origins' => [2, null],
            'movements' => [5, '390.00'],
            'receipts' => [2, '105.00'],
        ];
        $this->assertSame(array_keys($esperado), array_keys($resultado->tables));

        foreach ($esperado as $tabela => [$contagem, $soma]) {
            $totais = $resultado->tables[$tabela];

            $this->assertSame($contagem, $totais->legacyCount, $tabela);
            $this->assertSame($contagem, $totais->targetCount, $tabela);
            $this->assertSame($soma, $totais->legacySum, $tabela);
            $this->assertSame($soma, $totais->targetSum, $tabela);
        }
    }

    public function test_confere_por_membro_e_periodo_em_movements_e_receipts(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $resultado = $this->conciliar();

        // 5 grupos em movements + 2 em receipts.
        $this->assertCount(7, $resultado->groups);
        $this->assertSame([], $resultado->groupsWithDifferences());

        $parcela = $this->grupo($resultado, 'movements', 1, '2027-03')->totals;
        $this->assertSame([1, 1, '100.00', '100.00'], [$parcela->legacyCount, $parcela->targetCount, $parcela->legacySum, $parcela->targetSum]);

        $recebimento = $this->grupo($resultado, 'receipts', 2, '2027-01')->totals;
        $this->assertSame([1, 1, '5.00', '5.00'], [$recebimento->legacyCount, $recebimento->targetCount, $recebimento->legacySum, $recebimento->targetSum]);
    }

    public function test_agrupa_varias_linhas_do_mesmo_membro_e_periodo_somando_com_exatidao(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['value' => '0.10', 'member_id' => 1, 'period' => '2027-01']),
            $this->movimento(2, ['value' => '0.20', 'member_id' => 1, 'period' => '2027-01']),
            $this->movimento(3, ['value' => '1234.56', 'member_id' => 1, 'period' => '2027-01']),
        ]);
        $this->importar();

        $resultado = $this->conciliar();
        $grupo = $this->grupo($resultado, 'movements', 1, '2027-01')->totals;

        $this->assertTrue($resultado->matches());
        $this->assertSame(3, $grupo->legacyCount);
        // 0,10 + 0,20 + 1234,56 em ponto flutuante daria 1234.8600000000001: aqui tem que ser exato.
        $this->assertSame('1234.86', $grupo->legacySum);
        $this->assertSame('1234.86', $grupo->targetSum);
    }

    public function test_banco_vazio_nos_dois_lados_fecha(): void
    {
        $resultado = $this->conciliar();

        $this->assertTrue($resultado->matches());
        $this->assertSame([], $resultado->groups);
        $this->assertSame('0.00', $resultado->tables['movements']->legacySum);
        $this->assertSame('0.00', $resultado->tables['receipts']->targetSum);
    }

    public function test_periodo_no_formato_antigo_conta_como_o_periodo_normalizado(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['value' => '10.00', 'member_id' => 1, 'period' => '03/2027']),
            $this->movimento(2, ['value' => '5.00', 'member_id' => 1, 'period' => '2027-03']),
        ]);
        $this->importar();

        $resultado = $this->conciliar();

        $this->assertTrue($resultado->matches());
        $grupo = $this->grupo($resultado, 'movements', 1, '2027-03')->totals;
        $this->assertSame(2, $grupo->legacyCount);
        $this->assertSame('15.00', $grupo->legacySum);
    }

    public function test_membro_inexistente_no_legado_conta_como_sem_membro_como_faz_o_importador(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['value' => '10.00', 'member_id' => 98]),
            $this->movimento(2, ['value' => '5.00', 'member_id' => null]),
        ]);
        $this->importar();

        $resultado = $this->conciliar();

        $this->assertTrue($resultado->matches());
        $semMembro = $this->grupo($resultado, 'movements', null, '2027-01')->totals;
        $this->assertSame(2, $semMembro->targetCount);
        $this->assertSame('15.00', $semMembro->targetSum);
    }

    public function test_linha_apagada_por_soft_delete_continua_contando_como_importada(): void
    {
        $this->cenarioBasico();
        $this->importar();

        Movement::findOrFail(3)->delete();

        $this->assertTrue($this->conciliar()->matches());
    }

    // ---------------------------------------------------------------------
    // Quando não fecha
    // ---------------------------------------------------------------------

    public function test_valor_alterado_no_banco_novo_aparece_na_tabela_no_grupo_e_na_linha(): void
    {
        $this->cenarioBasico();
        $this->importar();

        DB::table('movements')->where('id', 5)->update(['value' => '10.01']);

        $resultado = $this->conciliar();

        $this->assertFalse($resultado->matches());
        // Contagem igual, soma diferente: a tabela, o grupo (membro 2, 2027-01) e a linha #5.
        $this->assertSame(3, $resultado->differenceCount());

        $tabela = $resultado->tablesWithDifferences();
        $this->assertSame(['movements'], array_keys($tabela));
        $this->assertTrue($tabela['movements']->countsMatch());
        $this->assertFalse($tabela['movements']->sumsMatch());
        $this->assertSame('390.00', $tabela['movements']->legacySum);
        $this->assertSame('390.01', $tabela['movements']->targetSum);

        $grupos = $resultado->groupsWithDifferences();
        $this->assertCount(1, $grupos);
        $this->assertSame([2, '2027-01'], [$grupos[0]->memberId, $grupos[0]->period]);

        $this->assertSame([5], $this->linhas($resultado, 'movements')->changedValue);
    }

    public function test_diferenca_de_um_centavo_nao_passa(): void
    {
        $this->cenarioBasico();
        $this->importar();

        DB::table('receipts')->where('id', 8)->update(['value' => '4.99']);

        $resultado = $this->conciliar();

        $this->assertFalse($resultado->matches());
        $this->assertSame('105.00', $resultado->tables['receipts']->legacySum);
        $this->assertSame('104.99', $resultado->tables['receipts']->targetSum);
    }

    public function test_linha_que_sumiu_do_banco_novo_e_apontada_pelo_id(): void
    {
        $this->cenarioBasico();
        $this->importar();

        DB::table('movements')->where('id', 3)->delete();

        $resultado = $this->conciliar();

        $this->assertFalse($resultado->matches());
        $this->assertSame([3], $this->linhas($resultado, 'movements')->missingInTarget);
        $this->assertSame([], $this->linhas($resultado, 'movements')->extraInTarget);

        $totais = $resultado->tables['movements'];
        $this->assertSame([5, 4], [$totais->legacyCount, $totais->targetCount]);

        $grupo = $this->grupo($resultado, 'movements', 1, '2027-04')->totals;
        $this->assertSame([1, 0, '100.00', '0.00'], [$grupo->legacyCount, $grupo->targetCount, $grupo->legacySum, $grupo->targetSum]);
    }

    public function test_linha_a_mais_no_banco_novo_e_apontada_pelo_id(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $extra = Movement::factory()->withoutOrigin()->withoutCategory()->create([
            'member_id' => 1, 'value' => '1.00', 'period' => '2027-02',
        ]);

        $resultado = $this->conciliar();

        $this->assertFalse($resultado->matches());
        $this->assertSame([$extra->id], $this->linhas($resultado, 'movements')->extraInTarget);
        $this->assertSame([], $this->linhas($resultado, 'movements')->missingInTarget);

        $grupo = $this->grupo($resultado, 'movements', 1, '2027-02')->totals;
        $this->assertSame([1, 2, '100.00', '101.00'], [$grupo->legacyCount, $grupo->targetCount, $grupo->legacySum, $grupo->targetSum]);
    }

    public function test_linha_nova_no_legado_depois_da_importacao_nao_fecha(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $this->inserir('members', [['id' => 9, 'name' => 'Cicrano']]);
        $this->inserir('receipts', [['id' => 12, 'value' => '7.00', 'period' => '2027-01', 'date_receipt' => null, 'member_id' => 9]]);

        $resultado = $this->conciliar();

        $this->assertFalse($resultado->matches());
        $this->assertSame([9], $this->linhas($resultado, 'members')->missingInTarget);
        $this->assertSame([12], $this->linhas($resultado, 'receipts')->missingInTarget);
        $this->assertSame([4, 3], [$resultado->tables['members']->legacyCount, $resultado->tables['members']->targetCount]);
    }

    public function test_tabela_sem_dinheiro_compara_so_os_ids(): void
    {
        $this->cenarioBasico();
        $this->importar();

        // A FK é RESTRICT: primeiro solta os lançamentos da categoria, depois apaga a categoria.
        DB::table('movements')->update(['category_id' => null]);
        DB::table('categories')->where('id', 4)->delete();

        $resultado = $this->conciliar();

        $this->assertSame([4], $this->linhas($resultado, 'categories')->missingInTarget);
        $this->assertNull($resultado->tables['categories']->legacySum);
        $this->assertTrue($resultado->tables['categories']->sumsMatch());
        $this->assertFalse($resultado->tables['categories']->matches());
    }

    // ---------------------------------------------------------------------
    // Travas
    // ---------------------------------------------------------------------

    public function test_recusa_quando_origem_e_destino_sao_o_mesmo_banco(): void
    {
        $this->expectException(LegacyImportException::class);
        $this->expectExceptionMessage('mesmo banco');

        (new LegacyReconciler(DB::connection(), DB::connection()))->reconcile();
    }

    public function test_recusa_quando_falta_tabela_no_legado(): void
    {
        Schema::connection('legacy')->drop('receipts');

        $this->expectException(LegacyImportException::class);
        $this->expectExceptionMessage('receipts');

        $this->conciliar();
    }

    // ---------------------------------------------------------------------
    // Comando
    // ---------------------------------------------------------------------

    public function test_comando_fecha_com_codigo_zero_e_sem_mostrar_somas_nem_nomes(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $this->artisan('legacy:reconcile')
            ->expectsOutputToContain('Fecha ao centavo')
            ->expectsOutputToContain('7 grupo(s) comparado(s) (movements 5, receipts 2); 0 com diferença.')
            ->doesntExpectOutputToContain('R$')
            ->doesntExpectOutputToContain('390')
            ->doesntExpectOutputToContain('Fulano')
            ->assertExitCode(0);
    }

    public function test_comando_com_diferenca_falha_e_lista_so_ids_e_contagens(): void
    {
        $this->cenarioBasico();
        $this->importar();

        DB::table('movements')->where('id', 5)->update(['value' => '12.34']);
        DB::table('movements')->where('id', 3)->delete();

        $this->artisan('legacy:reconcile')
            ->expectsOutputToContain('movements, só no legado (faltam no banco novo): movements#3')
            ->expectsOutputToContain('movements, valor diferente: movements#5')
            ->expectsOutputToContain('DIFERE')
            ->expectsOutputToContain('diferença(s) entre o legado e o banco novo')
            ->doesntExpectOutputToContain('R$')
            ->doesntExpectOutputToContain('392')
            ->doesntExpectOutputToContain('Fulano')
            ->assertExitCode(1);
    }

    public function test_comando_com_valores_mostra_somas_e_nomes_para_conferir_no_painel(): void
    {
        $this->cenarioBasico();
        $this->importar();

        $this->artisan('legacy:reconcile --valores')
            ->expectsOutputToContain('R$ 390,00')
            ->expectsOutputToContain('R$ 105,00')
            ->expectsOutputToContain('#1 Fulano')
            ->expectsOutputToContain('#2 Beatriz')
            ->expectsOutputToContain('Fecha ao centavo')
            ->assertExitCode(0);
    }

    public function test_comando_avisa_quando_o_bot_ja_gravou_dados_novos(): void
    {
        $this->cenarioBasico();
        $this->importar();
        AuditLog::factory()->create();

        $this->artisan('legacy:reconcile')
            ->expectsOutputToContain('audit_logs já tem registros')
            ->assertExitCode(0);
    }

    public function test_comando_nao_avisa_por_causa_de_contas_do_painel(): void
    {
        $this->cenarioBasico();
        $this->importar();
        AuditLog::factory()->panel()->create(['subject_type' => 'user']);

        $this->artisan('legacy:reconcile')
            ->doesntExpectOutputToContain('audit_logs já tem registros')
            ->assertExitCode(0);
    }

    public function test_comando_falha_com_mensagem_quando_falta_tabela_no_legado(): void
    {
        Schema::connection('legacy')->drop('receipts');

        $this->artisan('legacy:reconcile')
            ->expectsOutputToContain('não tem a(s) tabela(s): receipts')
            ->assertExitCode(1);
    }
}
