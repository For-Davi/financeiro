<?php

namespace Tests\Feature\Legacy;

use App\Domain\Enums\OriginKind;
use App\Domain\Legacy\LegacyImporter;
use App\Domain\Legacy\LegacyImportException;
use App\Domain\Legacy\LegacyImportResult;
use App\Domain\Legacy\LegacySuspect;
use App\Domain\Legacy\LegacySuspectReport;
use App\Domain\Legacy\SuspectType;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Legacy\Concerns\FakesLegacyDatabase;
use Tests\TestCase;

/**
 * Importador do legado (F1-06) e relatório de suspeitos (F1-07). O "legado" é de mentira (ver
 * {@see FakesLegacyDatabase}): nenhum teste lê ou escreve o staging real (dalle_cost_legacy).
 * Só nomes e valores fictícios.
 */
class LegacyImportTest extends TestCase
{
    use FakesLegacyDatabase;
    use RefreshDatabase;

    /** Pasta temporária dos relatórios: nenhum teste pode escrever na storage/backups real. */
    private string $pastaDeRelatorios = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararLegadoFalso();

        $this->pastaDeRelatorios = storage_path('framework/testing/relatorios-'.bin2hex(random_bytes(6)));
        config(['financeiro.legacy.report_dir' => $this->pastaDeRelatorios]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->pastaDeRelatorios);
        $this->apagarLegadoFalso();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Apoio
    // ---------------------------------------------------------------------

    private function importar(bool $dryRun = false, bool $fresh = false): LegacyImportResult
    {
        return (new LegacyImporter(DB::connection('legacy'), DB::connection()))->import($dryRun, $fresh);
    }

    /**
     * @return list<string> `tabela#id:tipo`, ordenado
     */
    private function suspeitos(LegacyImportResult $resultado): array
    {
        $lista = array_map(
            fn ($s): string => "{$s->table}#{$s->id}:{$s->type->value}",
            $resultado->suspects,
        );
        sort($lista);

        return $lista;
    }

    private function assertNadaImportado(): void
    {
        foreach ([Member::class, Category::class, Origin::class] as $modelo) {
            $this->assertSame(0, $modelo::count());
        }
        $this->assertSame(0, Movement::withTrashed()->count());
        $this->assertSame(0, Receipt::withTrashed()->count());
    }

    // ---------------------------------------------------------------------
    // Importação feliz
    // ---------------------------------------------------------------------

    public function test_importa_preservando_ids_valores_e_timestamps(): void
    {
        $this->cenarioBasico();

        $resultado = $this->importar();

        $this->assertSame([], $resultado->suspects);
        $this->assertFalse($resultado->dryRun);
        $this->assertSame([
            'members' => ['read' => 3, 'imported' => 3],
            'categories' => ['read' => 2, 'imported' => 2],
            'origins' => ['read' => 2, 'imported' => 2],
            'movements' => ['read' => 5, 'imported' => 5],
            'receipts' => ['read' => 2, 'imported' => 2],
        ], $resultado->tables);

        // IDs com buracos preservados.
        $this->assertSame([1, 2, 7], Member::orderBy('id')->pluck('id')->all());
        $this->assertSame([1, 2, 3, 5, 9], Movement::orderBy('id')->pluck('id')->all());
        $this->assertSame([1, 8], Receipt::orderBy('id')->pluck('id')->all());

        $parcela = Movement::findOrFail(2);
        $this->assertSame('100.00', $parcela->value);
        $this->assertSame(self::GRUPO, $parcela->group_id);
        $this->assertSame('2027-03', $parcela->period);
        $this->assertSame('2/3', $parcela->installment);
        $this->assertSame('2026-12-08', $parcela->date_buy->toDateString());
        $this->assertSame(self::TS, $parcela->created_at->toDateTimeString());
        $this->assertSame(self::TS, $parcela->updated_at->toDateTimeString());

        $semOrigem = Movement::findOrFail(9);
        $this->assertNull($semOrigem->origin_id);
        $this->assertNull($semOrigem->category_id);
        $this->assertNull($semOrigem->installment);
        $this->assertSame(7, $semOrigem->member_id);

        $this->assertSame('5.00', Receipt::findOrFail(8)->value);
        $this->assertNull(Receipt::findOrFail(8)->description);
        $this->assertSame(2, Origin::findOrFail(1)->member_id);
    }

    public function test_origens_viram_other_com_vencimento_numerico(): void
    {
        $this->cenarioBasico();

        $this->importar();

        $nubank = Origin::findOrFail(1);
        $this->assertSame(OriginKind::Other, $nubank->kind);
        $this->assertSame(10, $nubank->payday);
        $this->assertSame(5, Origin::findOrFail(3)->payday);
        // Ordem numérica: 5 antes de 10 (no legado, como texto, "10" vinha antes de "5").
        $this->assertSame([5, 10], Origin::orderBy('payday')->pluck('payday')->all());
        $this->assertNull(Member::findOrFail(1)->aliases);
    }

    public function test_dry_run_relata_o_que_faria_mas_nao_grava_nada(): void
    {
        $this->cenarioBasico();

        $resultado = $this->importar(dryRun: true);

        $this->assertTrue($resultado->dryRun);
        $this->assertSame(5, $resultado->tables['movements']['imported']);
        $this->assertNadaImportado();
    }

    public function test_importa_em_lotes_sem_perder_linhas(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        // Mais de um lote (o importador lê de 200 em 200).
        $linhas = array_map(fn (int $i): array => $this->movimento($i, ['member_id' => 1]), range(1, 450));
        foreach (array_chunk($linhas, 100) as $parte) {
            $this->inserir('movements', $parte);
        }

        $resultado = $this->importar();

        $this->assertSame(450, $resultado->tables['movements']['imported']);
        $this->assertSame(450, Movement::count());
        $this->assertSame(450, (int) Movement::max('id'));
    }

    // ---------------------------------------------------------------------
    // Normalização dos formatos antigos
    // ---------------------------------------------------------------------

    public function test_aceita_os_formatos_antigos_de_periodo_e_data(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['period' => '12/2026', 'date_buy' => '10/12/2026', 'member_id' => 1]),
            $this->movimento(2, ['period' => '2027-3', 'date_buy' => '2026-12-10 08:30:00', 'member_id' => 1]),
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '5.00', 'period' => '01/2027', 'date_receipt' => '9/12/2026', 'member_id' => 1],
        ]);

        $resultado = $this->importar();

        $this->assertSame([], $resultado->suspects);
        $this->assertSame('2026-12', Movement::findOrFail(1)->period);
        $this->assertSame('2026-12-10', Movement::findOrFail(1)->date_buy->toDateString());
        $this->assertSame('2027-03', Movement::findOrFail(2)->period);
        $this->assertSame('2026-12-10', Movement::findOrFail(2)->date_buy->toDateString());
        $this->assertSame('2027-01', Receipt::findOrFail(1)->period);
        $this->assertSame('2026-12-09', Receipt::findOrFail(1)->date_receipt->toDateString());
    }

    public function test_data_ilegivel_vira_null_e_suspeito(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['date_buy' => '0000-00-00', 'member_id' => 1]),
            $this->movimento(2, ['date_buy' => 'ontem', 'member_id' => 1]),
            $this->movimento(3, ['date_buy' => null, 'member_id' => 1]),
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '5.00', 'period' => '2027-01', 'date_receipt' => '31/02/2026', 'member_id' => 1],
        ]);

        $resultado = $this->importar();

        $this->assertSame([
            'movements#1:data_ilegivel',
            'movements#2:data_ilegivel',
            'receipts#1:data_ilegivel',
        ], $this->suspeitos($resultado));
        $this->assertNull(Movement::findOrFail(1)->date_buy);
        $this->assertNull(Movement::findOrFail(2)->date_buy);
        $this->assertNull(Movement::findOrFail(3)->date_buy);
        $this->assertNull(Receipt::findOrFail(1)->date_receipt);
    }

    public function test_vencimento_valido_e_convertido_e_invalido_vira_null_e_suspeito(): void
    {
        $this->inserir('origins', [
            ['id' => 1, 'name' => 'A', 'payday' => '10', 'member_id' => null],
            ['id' => 2, 'name' => 'B', 'payday' => '05', 'member_id' => null],
            ['id' => 3, 'name' => 'C', 'payday' => '', 'member_id' => null],
            ['id' => 4, 'name' => 'D', 'payday' => '32', 'member_id' => null],
            ['id' => 5, 'name' => 'E', 'payday' => 'dia 10', 'member_id' => null],
        ]);

        $resultado = $this->importar();

        $this->assertSame([10, 5, null, null, null], Origin::orderBy('id')->pluck('payday')->all());
        $this->assertSame([
            'origins#3:payday_invalido', 'origins#4:payday_invalido', 'origins#5:payday_invalido',
        ], $this->suspeitos($resultado));
    }

    public function test_parcelas_em_branco_viram_null_e_parcelas_sem_grupo_sao_listadas_sem_inventar_grupo(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['installment' => '', 'member_id' => 1]),          // em branco
            $this->movimento(2, ['installment' => null, 'member_id' => 1]),        // não é suspeito
            $this->movimento(3, ['installment' => '1/1', 'member_id' => 1]),       // à vista: não é suspeito
            $this->movimento(4, ['installment' => ' 2/3 ', 'member_id' => 1]),     // parcelado e SEM grupo
            $this->movimento(5, ['installment' => ' 2/3 ', 'group_id' => self::GRUPO, 'member_id' => 1]), // com grupo: ok
            $this->movimento(6, ['installment' => '3/2', 'group_id' => self::GRUPO, 'member_id' => 1]),   // i > N
            $this->movimento(7, ['installment' => 'abc', 'group_id' => self::GRUPO, 'member_id' => 1]),   // fora do formato
        ]);

        $resultado = $this->importar();

        $this->assertSame([
            'movements#1:parcela_vazia',
            'movements#4:parcela_sem_grupo',
            'movements#6:parcela_invalida',
            'movements#7:parcela_invalida',
        ], $this->suspeitos($resultado));

        $this->assertNull(Movement::findOrFail(1)->installment);
        $this->assertNull(Movement::findOrFail(2)->installment);
        $this->assertSame('1/1', Movement::findOrFail(3)->installment);
        $this->assertSame('2/3', Movement::findOrFail(4)->installment);
        $this->assertNull(Movement::findOrFail(4)->group_id, 'não adivinha agrupamento');
        $this->assertSame(self::GRUPO, Movement::findOrFail(5)->group_id);
        $this->assertSame('3/2', Movement::findOrFail(6)->installment, 'importa como está');
    }

    public function test_group_id_que_nao_e_uuid_vira_null_e_suspeito(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['group_id' => 'nao-e-um-uuid', 'member_id' => 1]),
            $this->movimento(2, ['group_id' => self::GRUPO, 'member_id' => 1]),
        ]);

        $resultado = $this->importar();

        $this->assertSame(['movements#1:group_id_invalido'], $this->suspeitos($resultado));
        $this->assertNull(Movement::findOrFail(1)->group_id);
        $this->assertSame(self::GRUPO, Movement::findOrFail(2)->group_id);
    }

    // ---------------------------------------------------------------------
    // Suspeitos importados como estão
    // ---------------------------------------------------------------------

    public function test_periodo_com_ano_impossivel_e_importado_como_esta_e_listado(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['period' => '0269-02', 'date_buy' => '2025-08-10', 'member_id' => 1]),
            $this->movimento(2, ['period' => '2025-09', 'date_buy' => '2025-09-21', 'member_id' => 1]), // limpo
            $this->movimento(3, ['period' => '2025-08', 'date_buy' => '2025-09-21', 'member_id' => 1]), // antes da compra
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '5.00', 'period' => '3026-01', 'date_receipt' => '2026-01-01', 'member_id' => 1],
        ]);

        $resultado = $this->importar();

        $this->assertSame([
            'movements#1:periodo_antes_da_compra',
            'movements#1:periodo_implausivel',
            'movements#3:periodo_antes_da_compra',
            'receipts#1:periodo_implausivel',
        ], $this->suspeitos($resultado));
        // Sem corrigir: preserva a conciliação ao centavo.
        $this->assertSame('0269-02', Movement::findOrFail(1)->period);
        $this->assertSame('3026-01', Receipt::findOrFail(1)->period);
    }

    public function test_referencia_orfa_vira_null_e_suspeito(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('origins', [['id' => 1, 'name' => 'Cartão', 'payday' => '10', 'member_id' => 99]]);
        $this->inserir('movements', [
            $this->movimento(1, ['member_id' => 1, 'origin_id' => 98, 'category_id' => 97]),
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '5.00', 'period' => '2027-01', 'date_receipt' => '2026-12-09', 'member_id' => 96],
        ]);

        $resultado = $this->importar();

        $this->assertSame([
            'movements#1:referencia_orfa',
            'movements#1:referencia_orfa',
            'origins#1:referencia_orfa',
            'receipts#1:referencia_orfa',
        ], $this->suspeitos($resultado));
        $this->assertNull(Origin::findOrFail(1)->member_id);
        $this->assertSame(1, Movement::findOrFail(1)->member_id);
        $this->assertNull(Movement::findOrFail(1)->origin_id);
        $this->assertNull(Movement::findOrFail(1)->category_id);
        $this->assertNull(Receipt::findOrFail(1)->member_id);
    }

    public function test_valor_zero_ou_negativo_e_importado_como_esta_e_listado(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(1, ['value' => '0.00', 'member_id' => 1]),
            $this->movimento(2, ['value' => '-5.00', 'member_id' => 1]),
            $this->movimento(3, ['value' => '0.01', 'member_id' => 1]),
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '0.00', 'period' => '2027-01', 'date_receipt' => null, 'member_id' => 1],
        ]);

        $resultado = $this->importar();

        $this->assertSame([
            'movements#1:valor_nao_positivo', 'movements#2:valor_nao_positivo', 'receipts#1:valor_nao_positivo',
        ], $this->suspeitos($resultado));
        $this->assertSame('-5.00', Movement::findOrFail(2)->value);
    }

    public function test_o_relatorio_de_suspeitos_nunca_carrega_nome_nem_descricao(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Nome Secreto Da Silva']]);
        $this->inserir('origins', [['id' => 1, 'name' => 'Origem Secreta', 'payday' => 'xx', 'member_id' => 1]]);
        $this->inserir('movements', [
            $this->movimento(1, ['description' => 'descricao-secreta', 'installment' => '2/3', 'period' => '0269-02', 'member_id' => 1]),
        ]);

        $resultado = $this->importar();

        $this->assertNotSame([], $resultado->suspects);
        $texto = json_encode(array_map(fn ($s) => [$s->table, $s->id, $s->type->value, $s->detail], $resultado->suspects));
        foreach (['Secreto', 'Secreta', 'secreta'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $texto);
        }
    }

    // ---------------------------------------------------------------------
    // O que bloqueia a importação inteira
    // ---------------------------------------------------------------------

    public function test_linhas_que_nao_cabem_no_schema_novo_abortam_tudo_e_listam_todos_os_problemas(): void
    {
        $this->inserir('members', [
            ['id' => 1, 'name' => 'Fulano'],
            ['id' => 2, 'name' => str_repeat('a', 121)],
        ]);
        $this->inserir('movements', [
            $this->movimento(1, ['period' => 'janeiro', 'member_id' => 1]),
            $this->movimento(2, ['installment' => 'abcdefghijk', 'member_id' => 1]),
            $this->movimento(3, ['period' => '2027-13', 'member_id' => 1]),
        ]);
        $this->inserir('receipts', [['id' => 1, 'value' => '5.00', 'period' => '??', 'date_receipt' => null, 'member_id' => 1]]);

        try {
            $this->importar();
            $this->fail('Esperava LegacyImportException.');
        } catch (LegacyImportException $e) {
            $this->assertCount(5, $e->problems);
            $this->assertStringContainsString('members #2', $e->problems[0]);
            $this->assertStringContainsString('movements #1', implode("\n", $e->problems));
            $this->assertStringContainsString('movements #2', implode("\n", $e->problems));
            $this->assertStringContainsString('movements #3', implode("\n", $e->problems));
            $this->assertStringContainsString('receipts #1', implode("\n", $e->problems));
        }

        $this->assertNadaImportado();
    }

    // ---------------------------------------------------------------------
    // Travas de segurança
    // ---------------------------------------------------------------------

    public function test_recusa_importar_sobre_tabelas_com_dados(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->assertThrows(fn () => $this->importar(), LegacyImportException::class);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());
        $this->assertSame(0, Movement::withTrashed()->count());
    }

    public function test_recusa_se_so_existir_lancamento_apagado_no_banco_novo(): void
    {
        $this->cenarioBasico();
        Movement::factory()->deleted()->create(['member_id' => null, 'origin_id' => null, 'category_id' => null]);

        $this->assertThrows(fn () => $this->importar(), LegacyImportException::class);

        $this->assertSame(0, Member::count());
    }

    public function test_fresh_apaga_o_que_existia_e_importa_so_o_legado(): void
    {
        $this->cenarioBasico();
        Movement::factory()->count(2)->create();
        Receipt::factory()->deleted()->create();

        $resultado = $this->importar(fresh: true);

        $this->assertSame(3, Member::count());
        $this->assertSame(2, Category::count());
        $this->assertSame(2, Origin::count());
        $this->assertSame(5, Movement::withTrashed()->count());
        $this->assertSame(2, Receipt::withTrashed()->count());
        $this->assertSame([], $resultado->suspects);
    }

    public function test_fresh_com_dry_run_nao_apaga_nada(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->importar(dryRun: true, fresh: true);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());
    }

    public function test_fresh_e_recusado_quando_o_bot_ja_gravou_auditoria(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Criado pelo bot']);
        AuditLog::factory()->create();

        $this->assertThrows(fn () => $this->importar(fresh: true), LegacyImportException::class);

        $this->assertSame(['Criado pelo bot'], Member::pluck('name')->all());
    }

    public function test_fresh_nao_e_barrado_por_historico_de_contas_do_painel(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Apagado pelo fresh']);
        AuditLog::factory()->panel()->create(['subject_type' => 'user']);

        $this->importar(fresh: true);

        $this->assertNotContains('Apagado pelo fresh', Member::pluck('name')->all());
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_fresh_com_erro_no_meio_desfaz_a_limpeza(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [$this->movimento(1, ['period' => 'lixo', 'member_id' => 1])]);
        Member::factory()->create(['name' => 'Já existia']);

        $this->assertThrows(fn () => $this->importar(fresh: true), LegacyImportException::class);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());
    }

    public function test_recusa_quando_origem_e_destino_sao_o_mesmo_banco(): void
    {
        $this->cenarioBasico();

        $this->assertThrows(
            fn () => (new LegacyImporter(DB::connection(), DB::connection()))->import(),
            LegacyImportException::class,
        );

        $this->assertNadaImportado();
    }

    public function test_recusa_quando_falta_tabela_no_legado(): void
    {
        $this->cenarioBasico();
        Schema::connection('legacy')->drop('receipts');

        try {
            $this->importar();
            $this->fail('Esperava LegacyImportException.');
        } catch (LegacyImportException $e) {
            $this->assertStringContainsString('receipts', $e->getMessage());
        }

        $this->assertNadaImportado();
    }

    // ---------------------------------------------------------------------
    // Comando artisan
    // ---------------------------------------------------------------------

    private function perguntaFresh(): string
    {
        return '--fresh vai APAGAR members, categories, origins, movements e receipts do banco "financeiro_test" antes de importar. Continuar?';
    }

    public function test_comando_importa_e_mostra_o_resumo(): void
    {
        $this->cenarioBasico();

        $this->artisan('legacy:import')
            ->expectsOutputToContain('Importação concluída.')
            ->expectsOutputToContain('Nenhum dado suspeito.')
            ->assertExitCode(0);

        $this->assertSame(5, Movement::count());
    }

    public function test_comando_dry_run_nao_grava(): void
    {
        $this->cenarioBasico();

        $this->artisan('legacy:import', ['--dry-run' => true])
            ->expectsOutputToContain('DRY-RUN: nada foi gravado')
            ->assertExitCode(0);

        $this->assertNadaImportado();
    }

    public function test_comando_lista_os_suspeitos_por_tipo(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [$this->movimento(4, ['installment' => '2/3', 'member_id' => 1])]);

        $this->artisan('legacy:import')
            ->expectsOutputToContain('1 dado(s) suspeito(s)')
            ->expectsOutputToContain('movements#4')
            ->assertExitCode(0);
    }

    public function test_comando_com_problema_bloqueante_falha_e_lista_as_linhas(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [$this->movimento(3, ['period' => 'lixo', 'member_id' => 1])]);

        $this->artisan('legacy:import')
            ->expectsOutputToContain('nada foi gravado')
            ->expectsOutputToContain('movements #3')
            ->assertExitCode(1);

        $this->assertNadaImportado();
    }

    public function test_comando_fresh_pergunta_e_cancelando_nao_apaga_nada(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->artisan('legacy:import', ['--fresh' => true])
            ->expectsConfirmation($this->perguntaFresh(), 'no')
            ->expectsOutputToContain('Cancelado')
            ->assertExitCode(1);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());
    }

    public function test_comando_fresh_confirmado_apaga_e_importa(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->artisan('legacy:import', ['--fresh' => true])
            ->expectsConfirmation($this->perguntaFresh(), 'yes')
            ->expectsOutputToContain('Importação concluída.')
            ->assertExitCode(0);

        $this->assertSame(3, Member::count());
        $this->assertFalse(Member::where('name', 'Já existia')->exists());
    }

    public function test_comando_fresh_sem_interacao_exige_force(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->artisan('legacy:import', ['--fresh' => true, '--no-interaction' => true])
            ->expectsOutputToContain('exige --force')
            ->assertExitCode(1);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());

        $this->artisan('legacy:import', ['--fresh' => true, '--no-interaction' => true, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame(3, Member::count());
    }

    public function test_comando_fresh_dry_run_nao_pergunta_nada(): void
    {
        $this->cenarioBasico();
        Member::factory()->create(['name' => 'Já existia']);

        $this->artisan('legacy:import', ['--fresh' => true, '--dry-run' => true])
            ->expectsOutputToContain('DRY-RUN')
            ->assertExitCode(0);

        $this->assertSame(['Já existia'], Member::pluck('name')->all());
    }

    // ---------------------------------------------------------------------
    // Relatório de suspeitos (F1-07)
    // ---------------------------------------------------------------------

    /** Suspeitos de vários tipos, com dados (fictícios) que o relatório deve mostrar. */
    private function cenarioComSuspeitos(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano Teste']]);
        $this->inserir('origins', [['id' => 1, 'name' => 'Itaú Teste', 'payday' => 'xx', 'member_id' => 1]]);
        $this->inserir('movements', [
            $this->movimento(3, ['installment' => '', 'member_id' => 1]),
            $this->movimento(39, ['value' => '1250.50', 'period' => '0269-02', 'date_buy' => '2025-08-10',
                'member_id' => 1, 'origin_id' => 1, 'description' => "linha um\nlinha   dois | com pipe"]),
            $this->movimento(40, ['installment' => '2/3', 'member_id' => 1, 'origin_id' => 1, 'description' => 'Tênis']),
        ]);
    }

    private function relatorio(LegacyImportResult $resultado): string
    {
        return (new LegacySuspectReport(DB::connection('legacy')))->render($resultado, now());
    }

    /** @return list<string> */
    private function relatoriosGravados(): array
    {
        return glob($this->pastaDeRelatorios.'/legacy-suspeitos-*.md') ?: [];
    }

    private function permissao(string $caminho): string
    {
        return substr(sprintf('%o', fileperms($caminho)), -4);
    }

    public function test_relatorio_traz_contexto_original_e_orientacao_por_tipo(): void
    {
        $this->cenarioComSuspeitos();

        $texto = $this->relatorio($this->importar(dryRun: true));

        $this->assertStringContainsString('# Relatório de suspeitos da importação do legado', $texto);
        $this->assertStringContainsString('ENSAIO (--dry-run)', $texto);
        $this->assertStringContainsString('Banco de origem: `financeiro_test`', $texto);
        $this->assertStringContainsString('**Este arquivo contém dados reais**', $texto);

        // Parcela 39: período e data ORIGINAIS, nomes resolvidos, valor em reais e descrição em uma linha só.
        $this->assertStringContainsString('**movements#39**', $texto);
        $this->assertStringContainsString('membro “Fulano Teste”', $texto);
        $this->assertStringContainsString('origem “Itaú Teste”', $texto);
        $this->assertStringContainsString('categoria —', $texto);
        $this->assertStringContainsString('valor R$ 1.250,50', $texto);
        $this->assertStringContainsString('compra `2025-08-10`', $texto);
        $this->assertStringContainsString('período `0269-02`', $texto);
        $this->assertStringContainsString('descrição “linha um linha dois | com pipe”', $texto);

        // Parcela em branco e parcela sem grupo.
        $this->assertStringContainsString('parcela `(vazio)`', $texto);
        $this->assertStringContainsString('grupo sem grupo', $texto);

        // Origem com vencimento inválido: mostra o bruto e o titular.
        $this->assertStringContainsString('**origins#1**', $texto);
        $this->assertStringContainsString('vencimento (payday) `xx`', $texto);
        $this->assertStringContainsString('titular “Fulano Teste”', $texto);

        // Uma seção por tipo que apareceu, cada uma com o que fazer; os que não apareceram ficam de fora.
        foreach ([SuspectType::PaydayInvalid, SuspectType::PeriodImplausible, SuspectType::PeriodBeforePurchase,
            SuspectType::InstallmentEmpty, SuspectType::InstallmentWithoutGroup] as $tipo) {
            $this->assertStringContainsString('## '.$tipo->label(), $texto);
            $this->assertStringContainsString('**O que fazer:** '.$tipo->advice(), $texto);
        }
        $this->assertStringNotContainsString(SuspectType::OrphanReference->label(), $texto);
        $this->assertStringContainsString('legacy:import --dry-run --fresh', $texto);
    }

    public function test_relatorio_de_importacao_real_diz_que_os_dados_ja_estao_no_banco(): void
    {
        $this->cenarioComSuspeitos();

        $texto = $this->relatorio($this->importar());

        $this->assertStringContainsString('IMPORTAÇÃO REAL', $texto);
        $this->assertStringNotContainsString('ENSAIO', $texto);
    }

    public function test_relatorio_avisa_de_referencia_inexistente_e_de_linha_que_sumiu_do_legado(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [$this->movimento(1, ['member_id' => 1, 'origin_id' => 98])]);
        $resultado = $this->importar(dryRun: true);

        // Um suspeito cuja linha não existe mais no legado (o banco de origem mudou depois da importação).
        $resultado = new LegacyImportResult(
            $resultado->tables,
            [...$resultado->suspects, new LegacySuspect('movements', 500, SuspectType::ValueNotPositive, 'valor 0.00')],
            true,
        );

        $texto = $this->relatorio($resultado);

        $this->assertStringContainsString('origem (#98 inexistente)', $texto);
        $this->assertStringContainsString('**movements#500**', $texto);
        $this->assertStringContainsString('linha não encontrada no legado', $texto);
    }

    public function test_relatorio_sem_suspeitos_diz_isso_e_nao_tem_secoes(): void
    {
        $this->cenarioBasico();

        $texto = $this->relatorio($this->importar(dryRun: true));

        $this->assertStringContainsString('Nenhum dado suspeito.', $texto);
        $this->assertStringNotContainsString('O que fazer', $texto);
    }

    public function test_relatorio_e_gravado_so_para_o_dono_e_cria_a_pasta(): void
    {
        $this->cenarioComSuspeitos();
        $resultado = $this->importar(dryRun: true);
        $caminho = $this->pastaDeRelatorios.'/sub/pasta/relatorio.md';

        (new LegacySuspectReport(DB::connection('legacy')))->write($resultado, $caminho, now());

        $this->assertFileExists($caminho);
        $this->assertSame('0600', $this->permissao($caminho));
        $this->assertSame('0700', $this->permissao(dirname($caminho)));
        $this->assertStringContainsString('movements#39', file_get_contents($caminho));
    }

    public function test_comando_grava_o_relatorio_e_nao_imprime_dados_reais_no_console(): void
    {
        $this->cenarioComSuspeitos();

        $this->artisan('legacy:import')
            ->expectsOutputToContain('Relatório de suspeitos gravado em:')
            ->expectsOutputToContain('Importação concluída.')
            ->doesntExpectOutputToContain('Fulano Teste')
            ->doesntExpectOutputToContain('Itaú Teste')
            ->doesntExpectOutputToContain('linha um')
            ->doesntExpectOutputToContain('1.250,50')
            ->assertExitCode(0);

        $arquivos = $this->relatoriosGravados();
        $this->assertCount(1, $arquivos);
        $conteudo = file_get_contents($arquivos[0]);
        $this->assertStringContainsString('IMPORTAÇÃO REAL', $conteudo);
        $this->assertStringContainsString('Fulano Teste', $conteudo);
        $this->assertSame('0600', $this->permissao($arquivos[0]));
    }

    public function test_comando_dry_run_tambem_grava_o_relatorio_marcado_como_ensaio(): void
    {
        $this->cenarioComSuspeitos();

        $this->artisan('legacy:import', ['--dry-run' => true])
            ->expectsOutputToContain('Relatório de suspeitos gravado em:')
            ->assertExitCode(0);

        $this->assertCount(1, $this->relatoriosGravados());
        $this->assertStringContainsString('ENSAIO', file_get_contents($this->relatoriosGravados()[0]));
        $this->assertNadaImportado();
    }

    public function test_comando_nao_grava_relatorio_quando_nao_ha_suspeitos(): void
    {
        $this->cenarioBasico();

        $this->artisan('legacy:import')
            ->doesntExpectOutputToContain('Relatório de suspeitos')
            ->assertExitCode(0);

        $this->assertSame([], $this->relatoriosGravados());
    }

    public function test_comando_aceita_caminho_do_relatorio_e_recusa_sobrescrever_antes_de_importar(): void
    {
        $this->cenarioComSuspeitos();
        $caminho = $this->pastaDeRelatorios.'/meu-relatorio.md';

        $this->artisan('legacy:import', ['--dry-run' => true, '--report' => $caminho])->assertExitCode(0);
        $this->assertFileExists($caminho);

        // O arquivo já existe: recusa ANTES de importar (nada é gravado no banco).
        $this->artisan('legacy:import', ['--report' => $caminho])
            ->expectsOutputToContain('já existe')
            ->assertExitCode(1);

        $this->assertNadaImportado();
    }

    public function test_comando_nao_grava_relatorio_quando_a_importacao_e_abortada(): void
    {
        $this->inserir('members', [['id' => 1, 'name' => 'Fulano']]);
        $this->inserir('movements', [
            $this->movimento(3, ['period' => 'lixo', 'member_id' => 1]),
            $this->movimento(4, ['installment' => '2/3', 'member_id' => 1]),
        ]);

        $this->artisan('legacy:import')->assertExitCode(1);

        $this->assertSame([], $this->relatoriosGravados());
        $this->assertNadaImportado();
    }

    public function test_falha_ao_gravar_o_relatorio_avisa_mas_nao_desfaz_a_importacao(): void
    {
        $this->cenarioComSuspeitos();
        // O "diretório" do relatório é na verdade um arquivo: não dá para gravar lá dentro.
        mkdir($this->pastaDeRelatorios, 0700, true);
        file_put_contents($this->pastaDeRelatorios.'/bloqueio', 'x');

        $this->artisan('legacy:import', ['--report' => $this->pastaDeRelatorios.'/bloqueio/relatorio.md'])
            ->expectsOutputToContain('Não consegui gravar o relatório de suspeitos')
            ->expectsOutputToContain('Importação concluída.')
            ->assertExitCode(0);

        $this->assertSame(3, Movement::count());
    }
}
