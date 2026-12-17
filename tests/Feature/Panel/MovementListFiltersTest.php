<?php

namespace Tests\Feature\Panel;

use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F8-01: a lista de lançamentos do painel ordena por competência, data da compra ou valor, filtra por data da compra,
 * valor e tipo de compra (parcelada ou à vista) e mostra soma, quantidade e média do que o filtro pega. (Os filtros que
 * já existiam: `LedgerScreensTest`.) Nomes e valores fictícios; "hoje" é congelado em 2026-12-15.
 */
class MovementListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
    }

    // ------------------------------------------------------------------ montagem

    private function lancamento(array $atributos = []): Movement
    {
        return Movement::factory()->create([
            'member_id' => $this->devedor->id,
            'origin_id' => Origin::factory()->create()->id,
            'category_id' => Category::factory()->create()->id,
            'value' => '10.00',
            'date_buy' => '2026-12-10',
            'period' => '2027-01',
            'installment' => '1/1',
            'description' => null,
            ...$atributos,
        ]);
    }

    /** @return array<string, mixed> as props que a tela recebeu */
    private function props(string $consulta = ''): array
    {
        return $this->abrir($consulta)->viewData('page')['props'];
    }

    private function abrir(string $consulta = ''): TestResponse
    {
        return $this->actingAs($this->admin)->get('/lancamentos'.($consulta === '' ? '' : "?{$consulta}"));
    }

    /** @return list<int> os ids na ordem em que a tela os mostra */
    private function ids(string $consulta = ''): array
    {
        return array_column($this->props($consulta)['movements']['data'], 'id');
    }

    /** @return list<int> os ids, em ordem crescente (para quando a ordem não importa) */
    private function idsOrdenados(string $consulta): array
    {
        $ids = $this->ids($consulta);
        sort($ids);

        return $ids;
    }

    // ------------------------------------------------------------------ ordem

    /** @return array<string, array{0: string, 1: list<string>}> a ordem pedida e a sequência esperada de A, B e C */
    public static function ordens(): array
    {
        return [
            'competência mais nova' => ['period_desc', ['B', 'C', 'A']],
            'competência mais antiga' => ['period_asc', ['A', 'C', 'B']],
            'compra mais recente' => ['date_buy_desc', ['C', 'A', 'B']],
            'compra mais antiga' => ['date_buy_asc', ['B', 'A', 'C']],
            'maior valor' => ['value_desc', ['A', 'B', 'C']],
            'menor valor' => ['value_asc', ['C', 'B', 'A']],
        ];
    }

    /** @param  list<string>  $esperado */
    #[DataProvider('ordens')]
    public function test_a_ordem_pedida_vale(string $ordem, array $esperado): void
    {
        $linhas = [
            'A' => $this->lancamento(['period' => '2027-01', 'date_buy' => '2026-12-05', 'value' => '300.00']),
            'B' => $this->lancamento(['period' => '2027-03', 'date_buy' => '2026-11-20', 'value' => '50.00']),
            'C' => $this->lancamento(['period' => '2027-02', 'date_buy' => '2026-12-28', 'value' => '10.00']),
        ];

        $resposta = $this->abrir("ordem={$ordem}");

        $this->assertSame(array_map(fn (string $letra): int => $linhas[$letra]->id, $esperado), array_column($resposta->viewData('page')['props']['movements']['data'], 'id'));
        $this->assertSame($ordem, $resposta->viewData('page')['props']['filters']['ordem']);
    }

    public function test_sem_ordem_na_url_vale_a_competencia_mais_nova_primeiro(): void
    {
        $antiga = $this->lancamento(['period' => '2027-01']);
        $nova = $this->lancamento(['period' => '2027-05']);

        $this->assertSame([$nova->id, $antiga->id], $this->ids());
        $this->assertSame('period_desc', $this->props()['filters']['ordem']);
    }

    public function test_valores_iguais_desempatam_pelo_id_e_sempre_na_mesma_ordem(): void
    {
        $primeiro = $this->lancamento(['value' => '25.00']);
        $segundo = $this->lancamento(['value' => '25.00']);

        $this->assertSame([$primeiro->id, $segundo->id], $this->ids('ordem=value_desc'));
        $this->assertSame([$primeiro->id, $segundo->id], $this->ids('ordem=value_asc'));
    }

    public function test_o_valor_ordena_como_numero_e_nao_como_texto(): void
    {
        $nove = $this->lancamento(['value' => '9.50']);
        $cem = $this->lancamento(['value' => '100.00']);
        $mil = $this->lancamento(['value' => '1000.00']);

        $this->assertSame([$mil->id, $cem->id, $nove->id], $this->ids('ordem=value_desc'));
    }

    public function test_a_ordem_vai_no_link_das_paginas(): void
    {
        foreach (range(1, 51) as $n) {
            $this->lancamento();
        }

        $this->assertStringContainsString('ordem=value_asc', $this->props('ordem=value_asc')['movements']['next_page_url']);
    }

    // ------------------------------------------------------------------ data da compra

    public function test_filtra_pela_data_da_compra_com_as_duas_pontas_incluidas(): void
    {
        $this->lancamento(['date_buy' => '2026-11-30']);
        $primeiro = $this->lancamento(['date_buy' => '2026-12-01']);
        $meio = $this->lancamento(['date_buy' => '2026-12-15']);
        $ultimo = $this->lancamento(['date_buy' => '2026-12-31']);
        $depois = $this->lancamento(['date_buy' => '2027-01-01']);
        $semData = $this->lancamento(['date_buy' => null]);

        $this->assertSame([$primeiro->id, $meio->id, $ultimo->id], $this->idsOrdenados('compra_de=2026-12-01&compra_ate=2026-12-31'));
        $this->assertSame([$ultimo->id, $depois->id], $this->idsOrdenados('compra_de=2026-12-31'));
        $this->assertNotContains($semData->id, $this->ids('compra_de=1900-01-01'));
        $this->assertNotContains($semData->id, $this->ids('compra_ate=2999-12-31'));
        $this->assertContains($semData->id, $this->ids());
    }

    public function test_os_filtros_novos_voltam_para_a_tela_do_jeito_que_vieram(): void
    {
        $this->lancamento();

        $consulta = http_build_query([
            'compra_de' => '2026-12-01', 'compra_ate' => '2026-12-31', 'valor_de' => '1.250,50', 'valor_ate' => ' 2000 ',
            'parcelas' => 'parceladas', 'ordem' => 'value_asc',
        ]);

        $filtros = $this->props($consulta)['filters'];

        $this->assertSame('2026-12-01', $filtros['compra_de']);
        $this->assertSame('2026-12-31', $filtros['compra_ate']);
        $this->assertSame('1.250,50', $filtros['valor_de']);
        $this->assertSame('2000', $filtros['valor_ate']);
        $this->assertSame('parceladas', $filtros['parcelas']);
        $this->assertSame('value_asc', $filtros['ordem']);
    }

    // ------------------------------------------------------------------ valor

    public function test_filtra_pelo_valor_com_as_duas_pontas_incluidas_e_aceita_o_jeito_brasileiro(): void
    {
        $abaixo = $this->lancamento(['value' => '9.99']);
        $minimo = $this->lancamento(['value' => '10.00']);
        $maximo = $this->lancamento(['value' => '1250.50']);
        $acima = $this->lancamento(['value' => '1250.51']);

        $consulta = fn (array $filtros): string => http_build_query($filtros);

        $this->assertSame([$minimo->id, $maximo->id], $this->idsOrdenados($consulta(['valor_de' => '10', 'valor_ate' => '1.250,50'])));
        $this->assertSame([$maximo->id, $acima->id], $this->idsOrdenados($consulta(['valor_de' => 'R$ 1.250,50'])));
        $this->assertSame([$abaixo->id, $minimo->id], $this->idsOrdenados($consulta(['valor_ate' => '10,00'])));
        $this->assertSame([$minimo->id], $this->idsOrdenados($consulta(['valor_de' => '10', 'valor_ate' => '10'])));
    }

    // ------------------------------------------------------------------ parceladas e à vista

    public function test_separa_compra_parcelada_de_compra_a_vista(): void
    {
        $avista = $this->lancamento(['installment' => '1/1']);
        $antigo = $this->lancamento(['installment' => null]);
        $segunda = $this->lancamento(['installment' => '2/5']);
        $deOnze = $this->lancamento(['installment' => '3/11']);
        $deDez = $this->lancamento(['installment' => '1/10']);
        $ultima = $this->lancamento(['installment' => '12/12']);

        $this->assertSame([$segunda->id, $deOnze->id, $deDez->id, $ultima->id], $this->idsOrdenados('parcelas=parceladas'));
        $this->assertSame([$avista->id, $antigo->id], $this->idsOrdenados('parcelas=avista'));
        $this->assertCount(6, $this->ids('parcelas=all'));
        $this->assertCount(6, $this->ids());
    }

    // ------------------------------------------------------------------ juntos

    public function test_os_filtros_se_combinam_com_e(): void
    {
        $alvo = $this->lancamento(['value' => '200.00', 'date_buy' => '2026-12-10', 'installment' => '2/3']);
        $this->lancamento(['value' => '200.00', 'date_buy' => '2026-12-10', 'installment' => '1/1']);
        $this->lancamento(['value' => '20.00', 'date_buy' => '2026-12-10', 'installment' => '2/3']);
        $this->lancamento(['value' => '200.00', 'date_buy' => '2026-10-10', 'installment' => '2/3']);

        $consulta = 'compra_de=2026-12-01&valor_de=100&parcelas=parceladas';

        $this->assertSame([$alvo->id], $this->ids($consulta));
    }

    // ------------------------------------------------------------------ totais

    public function test_traz_soma_quantidade_e_media_de_tudo_o_que_o_filtro_pega(): void
    {
        $this->lancamento(['value' => '10.00']);
        $this->lancamento(['value' => '20.00']);
        $this->lancamento(['value' => '40.00']);
        $this->lancamento(['value' => '999.00', 'installment' => '2/3']);

        $todos = $this->props();
        $this->assertSame('R$ 1.069,00', $todos['total']);
        $this->assertSame(4, $todos['count']);
        $this->assertSame('R$ 267,25', $todos['average']);

        // 70 / 3 = 23,333…: a média é arredondada a centavos pelo banco, sem passar por float.
        $avista = $this->props('parcelas=avista');
        $this->assertSame('R$ 70,00', $avista['total']);
        $this->assertSame(3, $avista['count']);
        $this->assertSame('R$ 23,33', $avista['average']);
    }

    public function test_a_contagem_nao_e_so_a_da_pagina(): void
    {
        foreach (range(1, 51) as $n) {
            $this->lancamento(['value' => '10.00']);
        }

        $props = $this->props();

        $this->assertCount(50, $props['movements']['data']);
        $this->assertSame(51, $props['count']);
        $this->assertSame('R$ 10,00', $props['average']);
    }

    public function test_sem_nenhum_lancamento_a_quantidade_e_a_media_sao_zero(): void
    {
        $props = $this->props();

        $this->assertSame(0, $props['count']);
        $this->assertSame('R$ 0,00', $props['total']);
        $this->assertSame('R$ 0,00', $props['average']);
    }

    // ------------------------------------------------------------------ atalhos de período

    public function test_os_atalhos_de_periodo_seguem_o_dia_do_app(): void
    {
        $this->assertSame(
            [
                ['label' => 'Este mês', 'from' => '2026-12-01', 'to' => '2026-12-31'],
                ['label' => 'Mês passado', 'from' => '2026-11-01', 'to' => '2026-11-30'],
                ['label' => 'Últimos 30 dias', 'from' => '2026-11-16', 'to' => '2026-12-15'],
                ['label' => 'Este ano', 'from' => '2026-01-01', 'to' => '2026-12-31'],
            ],
            $this->props()['shortcuts'],
        );
    }

    // ------------------------------------------------------------------ filtro inválido

    /** @return array<string, array{0: string, 1: string}> a consulta e o campo que reclama */
    public static function filtrosInvalidos(): array
    {
        return [
            'data da compra no jeito brasileiro' => ['compra_de=14/12/2026', 'compra_de'],
            'data da compra que não existe' => ['compra_de=2026-02-30', 'compra_de'],
            'data da compra em texto' => ['compra_ate=abc', 'compra_ate'],
            'data da compra antes de 1900' => ['compra_de=1899-12-31', 'compra_de'],
            'data final antes da inicial' => ['compra_de=2026-12-31&compra_ate=2026-12-01', 'compra_ate'],
            'valor em texto' => ['valor_de=abc', 'valor_de'],
            'valor negativo' => ['valor_ate=-5', 'valor_ate'],
            'valor com três casas' => ['valor_de=10,555', 'valor_de'],
            'valor máximo menor que o mínimo' => ['valor_de=100&valor_ate=50', 'valor_ate'],
            'tipo de compra que não existe' => ['parcelas=quinzenal', 'parcelas'],
            'ordem que não existe' => ['ordem=aleatoria', 'ordem'],
        ];
    }

    #[DataProvider('filtrosInvalidos')]
    public function test_filtro_invalido_volta_com_o_erro_no_campo(string $consulta, string $campo): void
    {
        $this->actingAs($this->admin)->from('/lancamentos')->get("/lancamentos?{$consulta}")
            ->assertRedirect('/lancamentos')
            ->assertSessionHasErrors($campo);
    }

    public function test_o_visualizador_tambem_ordena_e_filtra(): void
    {
        $maior = $this->lancamento(['value' => '90.00']);
        $menor = $this->lancamento(['value' => '10.00']);

        $resposta = $this->actingAs(User::factory()->viewer()->create())->get('/lancamentos?ordem=value_asc&valor_de=5');

        $resposta->assertOk();
        $this->assertSame([$menor->id, $maior->id], array_column($resposta->viewData('page')['props']['movements']['data'], 'id'));
    }
}
