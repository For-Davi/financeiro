<?php

namespace Tests\Feature\Panel;

use App\Domain\Services\BalanceService;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-08: o dashboard. Filtros por competência (ano e mês, ou intervalo), devedor, origem e categoria; totais, quebras e a
 * lista dos lançamentos filtrados. O saldo tem de ser o mesmo do bot (`BalanceService`). Nomes e valores fictícios;
 * "hoje" é congelado em 2026-12-15.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    private Origin $origem;

    private Category $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
        $this->origem = Origin::factory()->create(['name' => 'Nubank']);
        $this->categoria = Category::factory()->create(['name' => 'Mercado']);
    }

    // ------------------------------------------------------------------ montagem

    private function lancamento(string $valor, string $competencia, array $atributos = []): Movement
    {
        return Movement::factory()->create([
            'member_id' => $this->devedor->id,
            'origin_id' => $this->origem->id,
            'category_id' => $this->categoria->id,
            'value' => $valor,
            'date_buy' => '2026-01-10',
            'period' => $competencia,
            'installment' => '1/1',
            'description' => null,
            ...$atributos,
        ]);
    }

    private function recebimento(string $valor, string $competencia, array $atributos = []): Receipt
    {
        return Receipt::factory()->create([
            'member_id' => $this->devedor->id,
            'value' => $valor,
            'date_receipt' => '2026-01-10',
            'period' => $competencia,
            'description' => null,
            ...$atributos,
        ]);
    }

    /** Quatro lançamentos em três anos, com somas que identificam quais entraram (1, 2, 4 e 8). */
    private function tresAnos(): void
    {
        $this->lancamento('1.00', '2025-12');
        $this->lancamento('2.00', '2026-01');
        $this->lancamento('4.00', '2026-12');
        $this->lancamento('8.00', '2027-01');
    }

    private function painel(array $filtros = [], ?User $quem = null): TestResponse
    {
        return $this->actingAs($quem ?? $this->admin)->get('/dashboard?'.Arr::query($filtros));
    }

    /** @return array<string, mixed> as props que a tela recebeu */
    private function props(array $filtros = []): array
    {
        return $this->painel($filtros)->assertOk()->viewData('page')['props'];
    }

    /** @return list<mixed> */
    private function coluna(array $grupos, string $campo): array
    {
        return array_column($grupos, $campo);
    }

    // ------------------------------------------------------------------ quem vê

    public function test_os_dois_papeis_veem_e_o_visitante_vai_para_o_login(): void
    {
        $this->lancamento('10.00', '2026-12');

        $this->get('/dashboard')->assertRedirect('/login');
        $this->painel([], User::factory()->viewer()->create())->assertOk();
        $this->painel([], $this->admin)->assertOk();
    }

    // ------------------------------------------------------------------ competência

    public function test_sem_ano_na_url_vale_o_ano_corrente(): void
    {
        $this->tresAnos();

        $props = $this->props();

        $this->assertSame('R$ 6,00', $props['totals']['launched_label']);
        $this->assertSame(2026, $props['filters']['ano']);
        $this->assertNull($props['filters']['mes']);
        $this->assertSame('01/2026 a 12/2026', $props['range_label']);
        $this->assertSame(['2026-01', '2026-12'], $this->coluna($props['by_month'], 'key'));
        $this->assertSame(['01/2026', '12/2026'], $this->coluna($props['by_month'], 'label'));
    }

    public function test_o_ano_corrente_e_o_do_fuso_do_app(): void
    {
        $this->tresAnos();
        // 31/12/2026 às 23h no Brasil já é 2027 em UTC: ainda vale 2026.
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:00:00', 'America/Sao_Paulo'));

        $this->assertSame(2026, $this->props()['filters']['ano']);
    }

    public function test_ano_todos_junta_os_anos_e_quebra_por_ano(): void
    {
        $this->tresAnos();
        $this->recebimento('4.00', '2026-03');

        $props = $this->props(['ano' => 'all']);

        $this->assertSame(['0.00', '4.00', '0.00'], $this->coluna($props['by_year'], 'received'));
        $this->assertSame(['R$ 0,00', 'R$ 4,00', 'R$ 0,00'], $this->coluna($props['by_year'], 'received_label'));
        $this->assertSame(['R$ 1,00', 'R$ 2,00', 'R$ 8,00'], $this->coluna($props['by_year'], 'balance_label'));
        $this->assertSame('R$ 15,00', $props['totals']['launched_label']);
        $this->assertSame('all', $props['filters']['ano']);
        $this->assertSame('todas as competências', $props['range_label']);
        $this->assertSame(['2025', '2026', '2027'], $this->coluna($props['by_year'], 'key'));
        $this->assertSame(['2025', '2026', '2027'], $this->coluna($props['by_year'], 'label'));
        $this->assertSame(['1.00', '6.00', '8.00'], $this->coluna($props['by_year'], 'launched'));
    }

    /** @return iterable<string, array{array<string, mixed>, string, int|string, int|null, string}> */
    public static function recortes(): iterable
    {
        yield 'ano escolhido' => [['ano' => 2027], 'R$ 8,00', 2027, null, '01/2027 a 12/2027'];
        yield 'ano e mês' => [['ano' => 2027, 'mes' => 1], 'R$ 8,00', 2027, 1, '01/2027'];
        yield 'só o mês vale no ano corrente' => [['mes' => 12], 'R$ 4,00', 2026, 12, '12/2026'];
        yield 'mês sem ano específico é ignorado' => [['ano' => 'all', 'mes' => 1], 'R$ 15,00', 'all', null, 'todas as competências'];
        yield 'mês em branco' => [['ano' => 2026, 'mes' => 'all'], 'R$ 6,00', 2026, null, '01/2026 a 12/2026'];
        yield 'ano em branco é o corrente' => [['ano' => '', 'mes' => ''], 'R$ 6,00', 2026, null, '01/2026 a 12/2026'];
        yield 'intervalo vence ano e mês' => [['ano' => 2027, 'mes' => 1, 'de' => '2025-12', 'ate' => '2026-01'], 'R$ 3,00', 'all', null, '12/2025 a 01/2026'];
        yield 'só o começo do intervalo' => [['de' => '2026-12'], 'R$ 12,00', 'all', null, 'a partir de 12/2026'];
        yield 'só o fim do intervalo' => [['ate' => '2026-01'], 'R$ 3,00', 'all', null, 'até 01/2026'];
        yield 'intervalo de um mês' => [['de' => '2026-12', 'ate' => '2026-12'], 'R$ 4,00', 'all', null, '12/2026'];
    }

    #[DataProvider('recortes')]
    public function test_cada_forma_de_escolher_a_competencia(array $filtros, string $lancado, int|string $ano, ?int $mes, string $rotulo): void
    {
        $this->tresAnos();

        $props = $this->props($filtros);

        $this->assertSame($lancado, $props['totals']['launched_label']);
        $this->assertSame($ano, $props['filters']['ano']);
        $this->assertSame($mes, $props['filters']['mes']);
        $this->assertSame($rotulo, $props['range_label']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function filtrosInvalidos(): iterable
    {
        yield 'ano que não é número' => [['ano' => 'abc'], 'ano'];
        yield 'ano zero' => [['ano' => '0000'], 'ano'];
        yield 'ano de dois dígitos' => [['ano' => '26'], 'ano'];
        yield 'ano com sobra' => [['ano' => 'all2026'], 'ano'];
        yield 'mês 13' => [['mes' => 13], 'mes'];
        yield 'mês zero' => [['mes' => 0], 'mes'];
        yield 'competência com mês 13' => [['de' => '2026-13'], 'de'];
        yield 'competência no ano zero' => [['de' => '0000-01'], 'de'];
        yield 'competência final no ano zero' => [['ate' => '0000-01'], 'ate'];
        yield 'intervalo invertido' => [['de' => '2026-02', 'ate' => '2026-01'], 'ate'];
        yield 'devedor que não é id' => [['devedor' => 'abc'], 'devedor'];
    }

    #[DataProvider('filtrosInvalidos')]
    public function test_filtro_invalido_volta_com_erro_e_nao_quebra(array $filtros, string $campo): void
    {
        $this->painel($filtros)->assertRedirect()->assertSessionHasErrors($campo);
    }

    public function test_competencia_no_ano_zero_tambem_nao_quebra_as_listas(): void
    {
        foreach (['/lancamentos', '/recebimentos'] as $tela) {
            $this->actingAs($this->admin)->get($tela.'?de=0000-01')->assertRedirect()->assertSessionHasErrors('de');
        }
    }

    public function test_os_anos_do_filtro_vem_dos_dois_lados_mais_o_corrente_e_o_escolhido(): void
    {
        $this->lancamento('1.00', '2024-05');
        $this->recebimento('1.00', '2023-05');
        $this->lancamento('1.00', '2022-05')->delete();
        $this->lancamento('1.00', 'antigo!');

        $this->assertSame([2026, 2024, 2023], $this->props()['years']);
        $this->assertSame([2030, 2026, 2024, 2023], $this->props(['ano' => 2030])['years']);
        $this->assertSame([2026, 2024, 2023], $this->props(['ano' => 'all'])['years']);
    }

    // ------------------------------------------------------------------ totais

    /** @return iterable<string, array{list<string>, list<string>, string, string}> */
    public static function saldos(): iterable
    {
        yield 'ainda deve' => [['300.00'], ['200.00'], 'R$ 100,00', 'ainda deve'];
        yield 'pagou a mais' => [['100.00'], ['150.00'], '-R$ 50,00', 'pagou a mais'];
        yield 'quitado' => [['100.00'], ['100.00'], 'R$ 0,00', 'quitado (saldo zero)'];
        yield 'nada' => [[], [], 'R$ 0,00', 'sem lançamentos nem recebimentos nesse recorte'];
        yield 'centavos exatos' => [['0.10', '0.20'], [], 'R$ 0,30', 'ainda deve'];
    }

    #[DataProvider('saldos')]
    public function test_saldo_e_situacao(array $lancamentos, array $recebimentos, string $saldo, string $situacao): void
    {
        foreach ($lancamentos as $valor) {
            $this->lancamento($valor, '2026-03');
        }
        foreach ($recebimentos as $valor) {
            $this->recebimento($valor, '2026-03');
        }

        $totais = $this->props()['totals'];

        $this->assertSame($saldo, $totais['balance_label']);
        $this->assertSame($situacao, $totais['situation']);
        $this->assertSame(count($lancamentos), $totais['movement_count']);
        $this->assertSame(count($recebimentos), $totais['receipt_count']);
    }

    public function test_apagado_nao_conta_em_lugar_nenhum(): void
    {
        $this->lancamento('10.00', '2026-03');
        $this->lancamento('99.00', '2026-04')->delete();
        $this->recebimento('5.00', '2026-03');
        $this->recebimento('77.00', '2026-05')->delete();

        $props = $this->props();

        $this->assertSame('R$ 10,00', $props['totals']['launched_label']);
        $this->assertSame('R$ 5,00', $props['totals']['received_label']);
        $this->assertSame(['2026-03'], $this->coluna($props['by_month'], 'key'));
        $this->assertSame(['10.00'], $this->coluna($props['by_member'], 'launched'));
        $this->assertSame(['5.00'], $this->coluna($props['by_member'], 'received'));
        $this->assertSame(['10.00'], $this->coluna($props['by_origin'], 'launched'));
        $this->assertSame(['10.00'], $this->coluna($props['by_category'], 'launched'));
        $this->assertSame(1, $props['movements']['total']);
    }

    // ------------------------------------------------------------------ devedor, origem, categoria

    public function test_filtro_de_devedor_vale_para_os_dois_lados(): void
    {
        $outro = Member::factory()->create(['name' => 'Fulano']);
        $meu = $this->lancamento('10.00', '2026-03');
        $this->lancamento('99.00', '2026-03', ['member_id' => $outro->id]);
        $this->recebimento('3.00', '2026-03');
        $this->recebimento('88.00', '2026-03', ['member_id' => $outro->id]);

        $props = $this->props(['devedor' => $this->devedor->id]);

        $this->assertSame('R$ 10,00', $props['totals']['launched_label']);
        $this->assertSame('R$ 3,00', $props['totals']['received_label']);
        $this->assertSame('R$ 7,00', $props['totals']['balance_label']);
        $this->assertSame([$this->devedor->id], $this->coluna($props['by_member'], 'key'));
        $this->assertSame([$meu->id], $this->coluna($props['movements']['data'], 'id'));
        $this->assertSame($this->devedor->id, $props['filters']['devedor']);
    }

    /** @return iterable<string, array{string}> */
    public static function filtrosSoDeLancamento(): iterable
    {
        yield 'origem' => ['origem'];
        yield 'categoria' => ['categoria'];
    }

    #[DataProvider('filtrosSoDeLancamento')]
    public function test_origem_ou_categoria_escondem_recebido_e_saldo(string $filtro): void
    {
        $outra = $filtro === 'origem'
            ? ['origin_id' => Origin::factory()->create()->id]
            : ['category_id' => Category::factory()->create()->id];
        $meu = $this->lancamento('10.00', '2026-03');
        $this->lancamento('99.00', '2026-04', $outra);
        // Um recebimento num mês sem lançamento e outro de quem não tem lançamento: não podem aparecer.
        $this->recebimento('5.00', '2026-06');
        $this->recebimento('6.00', '2026-03', ['member_id' => Member::factory()->create()->id]);

        $props = $this->props([$filtro => $filtro === 'origem' ? $this->origem->id : $this->categoria->id]);

        $this->assertFalse($props['with_receipts']);
        $this->assertSame('R$ 10,00', $props['totals']['launched_label']);
        $this->assertNull($props['totals']['received_label']);
        $this->assertNull($props['totals']['balance_label']);
        $this->assertNull($props['totals']['situation']);
        $this->assertNull($props['totals']['receipt_count']);
        $this->assertSame(['2026-03'], $this->coluna($props['by_month'], 'key'));
        foreach (['by_month', 'by_year', 'by_member'] as $quebra) {
            $this->assertSame([null], $this->coluna($props[$quebra], 'received'), $quebra);
            $this->assertSame([null], $this->coluna($props[$quebra], 'received_label'), $quebra);
            $this->assertSame([null], $this->coluna($props[$quebra], 'balance_label'), $quebra);
        }
        $this->assertSame([$meu->id], $this->coluna($props['movements']['data'], 'id'));
    }

    public function test_sem_origem_nem_categoria_o_recebido_aparece(): void
    {
        $this->lancamento('10.00', '2026-03');

        $this->assertTrue($this->props(['origem' => 'all', 'categoria' => 'all', 'devedor' => 'all'])['with_receipts']);
    }

    // ------------------------------------------------------------------ quebras

    public function test_por_competencia_junta_os_dois_lados_em_ordem(): void
    {
        $this->lancamento('10.00', '2026-03');
        $this->recebimento('5.00', '2026-01');
        $this->recebimento('4.00', '2026-03');

        $meses = $this->props()['by_month'];

        $this->assertSame([
            'key' => '2026-01',
            'label' => '01/2026',
            'launched' => '0.00',
            'launched_label' => 'R$ 0,00',
            'received' => '5.00',
            'received_label' => 'R$ 5,00',
            'balance_label' => '-R$ 5,00',
        ], $meses[0]);
        $this->assertSame(['10.00', '4.00', 'R$ 6,00'], [$meses[1]['launched'], $meses[1]['received'], $meses[1]['balance_label']]);
    }

    public function test_por_devedor_do_maior_saldo_ao_menor_com_empate_por_nome_e_sem_devedor_no_fim(): void
    {
        $bruno = Member::factory()->create(['name' => 'Bruno']);
        $alvaro = Member::factory()->create(['name' => 'Álvaro']);
        $soPagou = Member::factory()->archived()->create(['name' => 'Caio']);

        $this->lancamento('100.00', '2026-03');                                        // Beatriz: deve 10
        $this->recebimento('90.00', '2026-03');
        $this->lancamento('10.00', '2026-03', ['member_id' => $alvaro->id]);           // empate em 10: vale o nome, não o id
        $this->lancamento('50.00', '2026-03', ['member_id' => $bruno->id]);            // deve 50
        $this->recebimento('5.00', '2026-03', ['member_id' => $soPagou->id]);          // -5
        $this->lancamento('1000.00', '2026-03', ['member_id' => null]);                // sem devedor

        $devedores = $this->props()['by_member'];

        $this->assertSame(['Bruno', 'Álvaro', 'Beatriz', 'Caio (arquivado)', 'Sem devedor'], $this->coluna($devedores, 'label'));
        $this->assertSame([$bruno->id, $alvaro->id, $this->devedor->id, $soPagou->id, null], $this->coluna($devedores, 'key'));
        $this->assertSame(['R$ 50,00', 'R$ 10,00', 'R$ 10,00', '-R$ 5,00', 'R$ 1.000,00'], $this->coluna($devedores, 'balance_label'));
    }

    public function test_dois_devedores_de_nome_igual_e_mesmo_saldo_saem_por_id(): void
    {
        // O banco não impede nomes que normalizam igual (podem vir do legado).
        $primeiro = Member::factory()->create(['name' => 'Duda']);
        $segundo = Member::factory()->create(['name' => 'DUDA']);

        $this->lancamento('10.00', '2026-03', ['member_id' => $primeiro->id]);
        // Mais lançado, mesmo saldo: chega antes na soma, mas a ordem final é pelo id.
        $this->lancamento('20.00', '2026-03', ['member_id' => $segundo->id]);
        $this->recebimento('10.00', '2026-03', ['member_id' => $segundo->id]);

        $this->assertSame([$primeiro->id, $segundo->id], $this->coluna($this->props()['by_member'], 'key'));
    }

    public function test_por_origem_e_categoria_da_maior_soma_a_menor_com_o_sem_no_fim(): void
    {
        $antiga = Origin::factory()->archived()->create(['name' => 'Antiga']);
        $lazer = Category::factory()->create(['name' => 'Lazer']);

        $this->lancamento('10.00', '2026-03');
        $this->lancamento('15.00', '2026-04');
        $this->lancamento('90.00', '2026-03', ['origin_id' => $antiga->id, 'category_id' => $lazer->id]);
        $this->lancamento('500.00', '2026-03', ['origin_id' => null, 'category_id' => null]);
        // Origem de um par e categoria do outro: as duas quebras não podem dar os mesmos números.
        $this->lancamento('7.00', '2026-03', ['category_id' => $lazer->id]);

        $props = $this->props();

        $this->assertSame(['Antiga (arquivado)', 'Nubank', 'Sem origem'], $this->coluna($props['by_origin'], 'label'));
        $this->assertSame(['90.00', '32.00', '500.00'], $this->coluna($props['by_origin'], 'launched'));
        $this->assertSame([$antiga->id, $this->origem->id, null], $this->coluna($props['by_origin'], 'key'));
        $this->assertSame(['Lazer', 'Mercado', 'Sem categoria'], $this->coluna($props['by_category'], 'label'));
        $this->assertSame(['R$ 97,00', 'R$ 25,00', 'R$ 500,00'], $this->coluna($props['by_category'], 'launched_label'));
        $this->assertSame([$lazer->id, $this->categoria->id, null], $this->coluna($props['by_category'], 'key'));
        $this->assertSame([null, null, null], $this->coluna($props['by_origin'], 'received'));
        $this->assertSame([null, null, null], $this->coluna($props['by_category'], 'balance_label'));
    }

    // ------------------------------------------------------------------ o mesmo saldo do bot

    /** @return iterable<string, array{bool, ?string, ?string}> */
    public static function recortesDoBot(): iterable
    {
        foreach (['todos' => false, 'um devedor' => true] as $quem => $um) {
            yield "{$quem}, tudo" => [$um, null, null];
            yield "{$quem}, um ano" => [$um, '2026-01', '2026-12'];
            yield "{$quem}, um mês" => [$um, '2026-03', '2026-03'];
            yield "{$quem}, a partir de" => [$um, '2026-04', null];
            yield "{$quem}, até" => [$um, null, '2026-03'];
        }
    }

    #[DataProvider('recortesDoBot')]
    public function test_o_saldo_e_o_mesmo_do_bot(bool $umDevedor, ?string $de, ?string $ate): void
    {
        $outro = Member::factory()->create(['name' => 'Fulano']);
        $this->lancamento('100.10', '2025-11');
        $this->lancamento('200.20', '2026-03');
        $this->lancamento('33.33', '2026-04', ['member_id' => $outro->id]);
        $this->lancamento('7.07', '2026-03', ['member_id' => null]);
        $this->lancamento('400.00', '2027-02', ['origin_id' => null]);
        $this->lancamento('999.00', '2026-03')->delete();
        $this->recebimento('50.05', '2025-11');
        $this->recebimento('60.06', '2026-03', ['member_id' => $outro->id]);
        $this->recebimento('1.01', '2026-05');
        $this->recebimento('2.02', '2027-02', ['member_id' => null]);

        $id = $umDevedor ? $this->devedor->id : null;
        $bot = app(BalanceService::class)->balance($id, Period::tryParse($de), Period::tryParse($ate));
        $props = $this->props(array_filter(['ano' => 'all', 'devedor' => $id, 'de' => $de, 'ate' => $ate]));

        $this->assertSame($bot->totals->movements->format(), $props['totals']['launched_label']);
        $this->assertSame($bot->totals->receipts->format(), $props['totals']['received_label']);
        $this->assertSame($bot->totals->balance()->format(), $props['totals']['balance_label']);
        $this->assertSame($bot->totals->movementCount, $props['totals']['movement_count']);
        $this->assertSame($bot->totals->receiptCount, $props['totals']['receipt_count']);
        $this->assertSame(
            array_map(fn ($grupo): array => [(string) $grupo->key, $grupo->totals->balance()->format()], $bot->byPeriod),
            array_map(fn (array $grupo): array => [$grupo['key'], $grupo['balance_label']], $props['by_month']),
        );

        if (! $umDevedor) {
            $doBot = array_column(array_map(fn ($g): array => [(string) $g->key, $g->totals->balance()->format()], $bot->byMember), 1, 0);
            $doPainel = array_column(array_map(fn (array $g): array => [(string) $g['key'], $g['balance_label']], $props['by_member']), 1, 0);
            ksort($doBot);
            ksort($doPainel);
            $this->assertSame($doBot, $doPainel);
        }
    }

    // ------------------------------------------------------------------ a lista

    public function test_a_lista_traz_as_mesmas_linhas_da_tela_de_lancamentos(): void
    {
        $this->lancamento('10.00', '2026-03', ['description' => 'Feira', 'installment' => '1/1']);
        $this->lancamento('20.00', '2026-04');
        $this->lancamento('30.00', '2027-01');

        $daLista = $this->actingAs($this->admin)->get('/lancamentos?de=2026-01&ate=2026-12')->viewData('page')['props'];

        $this->assertSame($daLista['movements']['data'], $this->props()['movements']['data']);
        $this->assertSame(['2026-04', '2026-03'], $this->coluna($this->props()['movements']['data'], 'period'));
    }

    public function test_a_lista_tem_paginas_de_50_que_guardam_os_filtros(): void
    {
        foreach (range(1, 51) as $ignorado) {
            $this->lancamento('1.00', '2027-03');
        }

        $primeira = $this->props(['ano' => 2027, 'devedor' => $this->devedor->id])['movements'];

        $this->assertCount(50, $primeira['data']);
        $this->assertSame(51, $primeira['total']);
        $this->assertStringContainsString('ano=2027', $primeira['next_page_url']);
        $this->assertStringContainsString("devedor={$this->devedor->id}", $primeira['next_page_url']);
        $this->assertCount(1, $this->props(['ano' => 2027, 'page' => 2])['movements']['data']);
        // Os totais valem para tudo, não só para a página.
        $this->assertSame('R$ 51,00', $this->props(['ano' => 2027, 'page' => 2])['totals']['launched_label']);
    }

    public function test_os_cadastros_dos_filtros_incluem_os_arquivados_so_com_o_que_a_tela_usa(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Antigo']);

        $membros = $this->props()['members'];

        $this->assertContains(['id' => $arquivado->id, 'name' => 'Antigo', 'is_archived' => true], $membros);
        $this->assertSame(['id', 'name', 'is_archived'], array_keys($this->props()['origins'][0]));
        $this->assertSame(['id', 'name', 'is_archived'], array_keys($this->props()['categories'][0]));
    }
}
