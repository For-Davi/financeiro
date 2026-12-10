<?php

namespace Tests\Feature\Database;

use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Seeder de demonstração (F1-03): conteúdo fictício determinístico e a trava que o impede de
 * misturar dados de demonstração com dados reais. Roda no banco financeiro_test.
 */
class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private function membro(string $nome): int
    {
        return Member::query()->where('name', $nome)->value('id');
    }

    /**
     * Soma (string decimal) de um membro em um período, ignorando o que foi apagado.
     *
     * @param  class-string<Model>  $modelo
     */
    private function total(string $modelo, string $nome, string $periodo): string
    {
        return (string) $modelo::query()
            ->where('member_id', $this->membro($nome))
            ->where('period', $periodo)
            ->selectRaw('COALESCE(SUM(value), 0) as total')
            ->value('total');
    }

    private function saldo(string $nome, string $periodo): string
    {
        return bcsub(
            $this->total(Movement::class, $nome, $periodo),
            $this->total(Receipt::class, $nome, $periodo),
            2,
        );
    }

    // ---------------------------------------------------------------------
    // Conteúdo
    // ---------------------------------------------------------------------

    public function test_cria_o_conjunto_ficticio_esperado(): void
    {
        $this->seed(DemoSeeder::class);

        $this->assertSame(7, Member::count());
        $this->assertSame(6, Category::count());
        $this->assertSame(4, Origin::count());
        $this->assertSame(15, Movement::withTrashed()->count());
        $this->assertSame(14, Movement::count());
        $this->assertSame(4, Receipt::withTrashed()->count());
        $this->assertSame(3, Receipt::count());
    }

    public function test_saldos_conhecidos_fecham_ao_centavo(): void
    {
        $this->seed(DemoSeeder::class);

        // Beatriz em jan/2027: R$ 10 à vista + 1ª parcela de 150 = 160; recebeu 5.
        $this->assertSame('160.00', $this->total(Movement::class, 'Beatriz', '2027-01'));
        $this->assertSame('155.00', $this->saldo('Beatriz', '2027-01'));

        // Fulano em dez/2026: 250 de passagem − 100 de Pix parcial.
        $this->assertSame('150.00', $this->saldo('Fulano', '2026-12'));

        // Fulano em fev/2027: devia 100 e adiantou 400 → saldo NEGATIVO (pagou a mais).
        $this->assertSame('-300.00', $this->saldo('Fulano', '2027-02'));
    }

    public function test_apagados_nao_entram_nas_somas_mas_continuam_no_banco(): void
    {
        $this->seed(DemoSeeder::class);

        // Ana Costa só tem um lançamento, e ele está apagado.
        $this->assertSame('0.00', bcadd($this->total(Movement::class, 'Ana Costa', '2026-12'), '0', 2));
        $this->assertSame(1, Movement::onlyTrashed()->where('member_id', $this->membro('Ana Costa'))->count());

        // Maria: só o recebimento apagado.
        $this->assertSame('0.00', bcadd($this->total(Receipt::class, 'Maria', '2026-12'), '0', 2));
        $this->assertSame(1, Receipt::onlyTrashed()->where('member_id', $this->membro('Maria'))->count());
    }

    public function test_parcelas_do_mesmo_grupo_sao_consistentes_e_a_ultima_absorve_o_arredondamento(): void
    {
        $this->seed(DemoSeeder::class);

        Movement::withTrashed()->orderBy('id')->get()->groupBy('group_id')->each(function ($parcelas): void {
            $total = $parcelas->count();
            $esperado = array_map(fn (int $i): string => "{$i}/{$total}", range(1, $total));

            $this->assertSame($esperado, $parcelas->pluck('installment')->all());
        });

        $maria = Movement::query()->where('member_id', $this->membro('Maria'))->orderBy('id')->get();
        $this->assertSame(['33.33', '33.33', '33.34'], $maria->pluck('value')->all());
        $this->assertSame(['2026-12', '2027-01', '2027-02'], $maria->pluck('period')->all());
        // As 3 parcelas somam exatamente os 100,00 originais.
        $soma = $maria->reduce(fn (string $acumulado, Movement $m): string => bcadd($acumulado, $m->value, 2), '0');
        $this->assertSame('100.00', $soma);
    }

    public function test_cobre_os_casos_dificeis_do_legado(): void
    {
        $this->seed(DemoSeeder::class);

        // Lançamento sem origem e sem categoria.
        $this->assertSame(1, Movement::query()->whereNull('origin_id')->whereNull('category_id')->count());

        // Entidades arquivadas (uma de cada) e uma origem arquivada ainda em uso.
        $this->assertSame(1, Member::query()->whereNotNull('archived_at')->count());
        $this->assertSame(1, Category::query()->whereNotNull('archived_at')->count());
        $roxo = Origin::query()->whereNotNull('archived_at')->sole();
        $this->assertSame(1, $roxo->movements()->count());

        // Nome ambíguo: duas "Ana".
        $this->assertSame(2, Member::query()->where('name', 'like', 'Ana %')->count());

        // Vencimentos 5 e 10 (a ordem numérica coloca 5 antes de 10) e um lote sem vencimento.
        $paydays = Origin::query()->whereNotNull('payday')->orderBy('payday')->pluck('payday')->all();
        $this->assertSame([5, 10, 28], $paydays);
        $this->assertSame(1, Origin::query()->whereNull('payday')->count());
    }

    // ---------------------------------------------------------------------
    // Trava de segurança
    // ---------------------------------------------------------------------

    public function test_recusa_rodar_duas_vezes_e_nao_duplica_nada(): void
    {
        $this->seed(DemoSeeder::class);

        $this->assertThrows(fn () => app(DemoSeeder::class)->run(), RuntimeException::class);

        $this->assertSame(7, Member::count());
        $this->assertSame(15, Movement::withTrashed()->count());
    }

    public function test_recusa_rodar_se_so_existir_lancamento_apagado(): void
    {
        // Única linha de domínio: um lançamento apagado, sem membro/origem/categoria.
        Movement::factory()->deleted()->create(['member_id' => null, 'origin_id' => null, 'category_id' => null]);

        $this->assertThrows(fn () => app(DemoSeeder::class)->run(), RuntimeException::class);

        $this->assertSame(0, Member::count());
    }

    public function test_recusa_rodar_fora_de_local_e_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertThrows(fn () => app(DemoSeeder::class)->run(), RuntimeException::class);

        $this->assertSame(0, Member::count());
        $this->assertSame(0, Movement::withTrashed()->count());
    }

    public function test_banco_de_dados_seeder_padrao_nao_semeia_nada(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Member::count());
        $this->assertSame(0, Movement::withTrashed()->count());
    }
}
