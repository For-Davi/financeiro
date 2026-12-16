<?php

namespace Tests\Feature\Legacy;

use App\Domain\Legacy\LegacyImporter;
use App\Domain\Legacy\LegacyReconciler;
use App\Domain\Legacy\LegacyRegrouper;
use App\Domain\Legacy\LegacyRegroupResult;
use App\Models\Movement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Legacy\Concerns\FakesLegacyDatabase;
use Tests\TestCase;

/**
 * Reagrupamento das parcelas sem `group_id`. Sempre no caminho real: grava no legado de mentira,
 * importa e só então reagrupa. Só nomes e valores fictícios.
 */
class LegacyRegroupTest extends TestCase
{
    use FakesLegacyDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararLegadoFalso();

        $this->inserir('members', [['id' => 1, 'name' => 'Fulano'], ['id' => 2, 'name' => 'Beatriz']]);
        $this->inserir('categories', [['id' => 1, 'name' => 'Mercado'], ['id' => 2, 'name' => 'Casa']]);
        $this->inserir('origins', [
            ['id' => 1, 'name' => 'Nubank', 'payday' => '10', 'member_id' => null],
            ['id' => 2, 'name' => 'Itaú', 'payday' => '5', 'member_id' => null],
        ]);
    }

    protected function tearDown(): void
    {
        $this->apagarLegadoFalso();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Apoio
    // ---------------------------------------------------------------------

    /**
     * Grava no legado as parcelas pedidas de uma compra, como o sistema antigo fazia.
     *
     * @param  list<int>  $numeros  quais das parcelas existem
     * @param  array<string, mixed>  $extra
     */
    private function compra(int $primeiroId, array $numeros, int $total = 3, array $extra = [], string $mesInicial = '2026-12'): void
    {
        $linhas = [];

        foreach ($numeros as $posicao => $numero) {
            [$ano, $mes] = array_map(intval(...), explode('-', $mesInicial));
            $meses = $ano * 12 + ($mes - 1) + ($numero - 1);

            $linhas[] = $this->movimento($primeiroId + $posicao, $extra + [
                'installment' => "{$numero}/{$total}",
                'period' => sprintf('%04d-%02d', intdiv($meses, 12), $meses % 12 + 1),
                'value' => '100.00',
                'date_buy' => '2026-11-20',
                'member_id' => 1,
                'origin_id' => 1,
                'category_id' => 1,
                'description' => 'Geladeira',
            ]);
        }

        $this->inserir('movements', $linhas);
    }

    private function reagrupar(bool $dryRun = false): LegacyRegroupResult
    {
        (new LegacyImporter(DB::connection('legacy'), DB::connection()))->import();

        return (new LegacyRegrouper(DB::connection()))->regroup($dryRun);
    }

    /**
     * @return list<list<int>> os IDs de cada grupo, em ordem
     */
    private function grupos(): array
    {
        return Movement::whereNotNull('group_id')->orderBy('id')->get()
            ->groupBy('group_id')
            ->map(fn ($linhas) => $linhas->pluck('id')->all())
            ->values()
            ->all();
    }

    // ---------------------------------------------------------------------
    // O que agrupa
    // ---------------------------------------------------------------------

    public function test_junta_as_parcelas_de_uma_compra_sem_mudar_mais_nada(): void
    {
        $this->compra(1, [1, 2, 3]);
        (new LegacyImporter(DB::connection('legacy'), DB::connection()))->import();
        $antes = DB::table('movements')->orderBy('id')->get()->map(fn ($l) => array_diff_key((array) $l, ['group_id' => null]))->all();

        $resultado = (new LegacyRegrouper(DB::connection()))->regroup();

        $this->assertSame([[1, 2, 3]], $this->grupos());
        $this->assertTrue(Str::isUuid(Movement::findOrFail(1)->group_id));
        $this->assertSame([1, 3, 0], [$resultado->purchases, $resultado->installments, $resultado->incompletePurchases]);
        $this->assertSame($antes, DB::table('movements')->orderBy('id')->get()->map(fn ($l) => array_diff_key((array) $l, ['group_id' => null]))->all());
        $this->assertTrue((new LegacyReconciler(DB::connection('legacy'), DB::connection()))->reconcile()->matches());
    }

    public function test_compra_que_atravessa_o_ano_continua_uma_so(): void
    {
        $this->compra(1, [1, 2, 3, 4], total: 4, mesInicial: '2026-11');

        $this->reagrupar();

        $this->assertSame([[1, 2, 3, 4]], $this->grupos());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function diferencas(): array
    {
        return [
            'outro devedor' => [['member_id' => 2]],
            'outra origem' => [['origin_id' => 2]],
            'outra categoria' => [['category_id' => 2]],
            'outra descrição' => [['description' => 'Fogão']],
            'só o acento muda' => [['description' => 'Geladéira']],
            'sem descrição' => [['description' => null]],
            'outra data de compra' => [['date_buy' => '2026-11-21']],
            'outro valor' => [['value' => '100.01']],
        ];
    }

    #[DataProvider('diferencas')]
    public function test_nao_mistura_compras_diferentes(array $diferenca): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->compra(11, [1, 2, 3], extra: $diferenca);

        $this->reagrupar();

        $this->assertSame([[1, 2, 3], [11, 12, 13]], $this->grupos());
    }

    public function test_total_de_parcelas_e_mes_inicial_separam_compras(): void
    {
        $this->compra(1, [1, 2], total: 2);
        $this->compra(11, [1, 2], total: 3);
        $this->compra(21, [1, 2], total: 2, mesInicial: '2027-05');

        $this->reagrupar();

        $this->assertSame([[1, 2], [11, 12], [21, 22]], $this->grupos());
    }

    public function test_compras_identicas_sao_separadas_pelo_momento_da_gravacao(): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->compra(11, [1, 2, 3], extra: ['created_at' => '2025-09-01 12:31:00']);

        $resultado = $this->reagrupar();

        $this->assertSame([[1, 2, 3], [11, 12, 13]], $this->grupos());
        $this->assertSame([], $resultado->ambiguousIds);
    }

    public function test_compra_com_parcela_faltando_e_agrupada_e_contada(): void
    {
        $this->compra(1, [1, 2, 4], total: 4);

        $resultado = $this->reagrupar();

        $this->assertSame([[1, 2, 3]], $this->grupos());
        $this->assertSame(1, $resultado->incompletePurchases);
    }

    // ---------------------------------------------------------------------
    // Na dúvida, não agrupa
    // ---------------------------------------------------------------------

    public function test_compras_identicas_gravadas_no_mesmo_instante_ficam_avulsas(): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->compra(11, [1, 2, 3]);

        $resultado = $this->reagrupar();

        $this->assertSame([], $this->grupos());
        $this->assertSame([1, 2, 3, 11, 12, 13], $resultado->ambiguousIds);
    }

    public function test_compras_identicas_com_uma_delas_incompleta_ficam_avulsas(): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->compra(11, [1, 2], extra: ['created_at' => '2025-09-01 12:31:00']);

        $resultado = $this->reagrupar();

        $this->assertSame([], $this->grupos());
        $this->assertSame([1, 2, 3, 11, 12], $resultado->ambiguousIds);
    }

    public function test_parcela_com_competencia_fora_da_sequencia_fica_de_fora(): void
    {
        $this->compra(1, [1, 2]);
        $this->compra(3, [3], mesInicial: '2027-01');

        $resultado = $this->reagrupar();

        $this->assertSame([[1, 2]], $this->grupos());
        $this->assertSame([3], $resultado->aloneIds);
    }

    public function test_nao_toca_em_grupo_existente_a_vista_nem_parcela_incoerente(): void
    {
        $this->compra(1, [1, 2, 3], extra: ['group_id' => self::GRUPO]);
        $this->compra(11, [1], total: 1);
        $this->inserir('movements', [
            $this->movimento(21, ['installment' => '4/3']),
            $this->movimento(22, ['installment' => '5/3']),
            $this->movimento(23, ['installment' => 'a/b']),
        ]);

        $resultado = $this->reagrupar();

        $this->assertSame([[1, 2, 3]], $this->grupos());
        $this->assertSame(self::GRUPO, Movement::findOrFail(1)->group_id);
        $this->assertSame(0, $resultado->candidates());
    }

    // ---------------------------------------------------------------------
    // Dry-run, repetição e comando
    // ---------------------------------------------------------------------

    public function test_dry_run_conta_igual_e_nao_grava(): void
    {
        $this->compra(1, [1, 2, 3]);

        $resultado = $this->reagrupar(dryRun: true);

        $this->assertSame([1, 3], [$resultado->purchases, $resultado->installments]);
        $this->assertSame([], $this->grupos());
    }

    public function test_rodar_de_novo_nao_muda_nada(): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->reagrupar();
        $grupo = Movement::findOrFail(1)->group_id;

        $segunda = (new LegacyRegrouper(DB::connection()))->regroup();

        $this->assertSame(0, $segunda->candidates());
        $this->assertSame($grupo, Movement::findOrFail(1)->group_id);
    }

    public function test_comando_mostra_so_contagens_e_ids(): void
    {
        $this->compra(1, [1, 2, 3]);
        $this->compra(11, [1], extra: ['description' => 'Sofá']);
        (new LegacyImporter(DB::connection('legacy'), DB::connection()))->import();

        $this->assertSame(0, Artisan::call('legacy:regroup', ['--dry-run' => true]));
        $this->assertSame([], $this->grupos());
        $this->assertStringContainsString('DRY-RUN', Artisan::output());

        $this->assertSame(0, Artisan::call('legacy:regroup'));
        $saida = Artisan::output();

        $this->assertStringContainsString('Compras reagrupadas', $saida);
        $this->assertStringContainsString('movements#11', $saida);

        foreach (['Geladeira', 'Sofá', 'Fulano', 'Nubank', '100.00'] as $dado) {
            $this->assertStringNotContainsString($dado, $saida);
        }
    }
}
