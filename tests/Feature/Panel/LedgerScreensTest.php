<?php

namespace Tests\Feature\Panel;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-07: as telas de lançamentos e de recebimentos. Os dois papéis veem a lista (com filtros e página); gravar (lançar,
 * editar, apagar) é SÓ do administrador, e a lista entrega ao navegador só o que a tela usa. (Gravação:
 * `MovementManagementTest` e `ReceiptManagementTest`.) Nomes e valores fictícios; "hoje" é congelado em 2026-12-15.
 */
class LedgerScreensTest extends TestCase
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

    private function lancamento(array $atributos = []): Movement
    {
        return Movement::factory()->create([
            'member_id' => $this->devedor->id,
            'origin_id' => $this->origem->id,
            'category_id' => $this->categoria->id,
            'value' => '10.00',
            'date_buy' => '2026-12-10',
            'period' => '2027-01',
            'installment' => '1/1',
            'description' => null,
            ...$atributos,
        ]);
    }

    private function recebimento(array $atributos = []): Receipt
    {
        return Receipt::factory()->create([
            'member_id' => $this->devedor->id,
            'value' => '10.00',
            'date_receipt' => '2026-12-10',
            'period' => '2026-12',
            'description' => null,
            ...$atributos,
        ]);
    }

    /** @return array<string, mixed> as props que a tela recebeu */
    private function props(TestResponse $resposta): array
    {
        return $resposta->viewData('page')['props'];
    }

    /** @return list<int> os ids na ordem em que a tela os mostra */
    private function ids(TestResponse $resposta, string $prop): array
    {
        return array_column($this->props($resposta)[$prop]['data'], 'id');
    }

    // ------------------------------------------------------------------ acesso

    /** @return array<string, array{0: string, 1: string}> as 8 rotas das duas telas; `{id}` vira o id de um registro */
    public static function rotas(): array
    {
        $rotas = [];

        foreach (['lancamentos' => 'lançamentos', 'recebimentos' => 'recebimentos'] as $uri => $nome) {
            $rotas["{$nome}: lista"] = ['get', "/{$uri}"];
            $rotas["{$nome}: criar"] = ['post', "/{$uri}"];
            $rotas["{$nome}: editar"] = ['put', "/{$uri}/{id}"];
            $rotas["{$nome}: apagar"] = ['delete', "/{$uri}/{id}"];
        }

        return $rotas;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function rotasQueGravam(): array
    {
        return array_filter(self::rotas(), fn (array $rota): bool => $rota[0] !== 'get');
    }

    /** Um corpo que seria aceito se quem pede pudesse: se a barreira falhar, o registro mudaria de verdade. */
    private function corpoValido(string $metodo, string $uri, Movement $lancamento, Receipt $recebimento): array
    {
        if ($metodo === 'delete') {
            return ['scope' => 'so_esta'];
        }

        if (str_starts_with($uri, '/lancamentos')) {
            return [
                'value' => '999,00', 'mode' => 'per_installment', 'quantity' => 1, 'date_buy' => '2026-12-10', 'period' => '2027-01',
                'member_id' => $lancamento->member_id, 'origin_id' => 'none', 'category_id' => 'none', 'description' => 'Mudou', 'scope' => 'so_esta',
            ];
        }

        return ['value' => '999,00', 'period' => '2026-12', 'date_receipt' => '2026-12-10', 'member_id' => $recebimento->member_id, 'description' => 'Mudou'];
    }

    private function uriDe(string $uri, Movement $lancamento, Receipt $recebimento): string
    {
        return str_replace('{id}', (string) (str_starts_with($uri, '/lancamentos') ? $lancamento->id : $recebimento->id), $uri);
    }

    /** @return array<string, mixed> */
    private function estado(): array
    {
        return [
            Movement::withTrashed()->orderBy('id')->get(['id', 'value', 'description', 'deleted_at'])->toArray(),
            Receipt::withTrashed()->orderBy('id')->get(['id', 'value', 'description', 'deleted_at'])->toArray(),
            AuditLog::query()->count(),
        ];
    }

    #[DataProvider('rotas')]
    public function test_visitante_vai_para_o_login(string $metodo, string $uri): void
    {
        [$lancamento, $recebimento] = [$this->lancamento(), $this->recebimento()];
        $antes = $this->estado();

        $this->call($metodo, $this->uriDe($uri, $lancamento, $recebimento), $this->corpoValido($metodo, $uri, $lancamento, $recebimento))
            ->assertRedirect('/login');

        $this->assertSame($antes, $this->estado());
    }

    /** 🔒 Visualizador leva 403 em TODA rota que grava, e nada muda no banco nem no histórico. */
    #[DataProvider('rotasQueGravam')]
    public function test_visualizador_leva_403_e_nada_muda(string $metodo, string $uri): void
    {
        [$lancamento, $recebimento] = [$this->lancamento(), $this->recebimento()];
        $antes = $this->estado();

        $this->actingAs(User::factory()->viewer()->create())
            ->call($metodo, $this->uriDe($uri, $lancamento, $recebimento), $this->corpoValido($metodo, $uri, $lancamento, $recebimento))
            ->assertForbidden();

        $this->assertSame($antes, $this->estado());
    }

    #[DataProvider('rotas')]
    public function test_administrador_desativado_perde_a_sessao_em_vez_de_entrar(string $metodo, string $uri): void
    {
        $desativado = User::factory()->admin()->disabled()->create();
        [$lancamento, $recebimento] = [$this->lancamento(), $this->recebimento()];
        $antes = $this->estado();

        $this->actingAs($desativado)
            ->call($metodo, $this->uriDe($uri, $lancamento, $recebimento), $this->corpoValido($metodo, $uri, $lancamento, $recebimento))
            ->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame($antes, $this->estado());
    }

    /**
     * 🔒 Uma rota nova de lançamentos ou recebimentos sem `role:admin` seria uma gravação aberta ao visualizador. Isto
     * trava as 8 rotas de hoje, exige a barreira completa em qualquer uma que apareça e garante que a lista segue aberta
     * aos dois papéis.
     */
    public function test_toda_rota_exige_login_conta_ativa_e_as_que_gravam_exigem_administrador(): void
    {
        $rotas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => preg_match('#^(lancamentos|recebimentos)(/|$)#', $rota->uri()) === 1);

        $this->assertCount(8, $rotas, 'Mudou o número de rotas de lançamentos e recebimentos: confira cada uma e atualize este teste.');

        foreach ($rotas as $rota) {
            $middlewares = $rota->gatherMiddleware();

            foreach (['auth', 'active'] as $esperado) {
                $this->assertContains($esperado, $middlewares, "A rota «{$rota->uri()}» devia ter o middleware `{$esperado}`.");
            }

            if (in_array('GET', $rota->methods(), true)) {
                $this->assertNotContains('role:admin', $middlewares, "A lista «{$rota->uri()}» é dos dois papéis.");
            } else {
                $this->assertContains('role:admin', $middlewares, "A rota «{$rota->uri()}» grava e devia ser só do administrador.");
            }
        }

        $this->assertSame(
            ['movements.destroy', 'movements.index', 'movements.store', 'movements.update', 'receipts.destroy', 'receipts.index', 'receipts.store', 'receipts.update'],
            $rotas->map(fn ($rota) => $rota->getName())->sort()->values()->all(),
        );
    }

    public function test_os_dois_papeis_abrem_as_telas(): void
    {
        foreach ([$this->admin, User::factory()->viewer()->create()] as $quem) {
            $this->actingAs($quem)->get('/lancamentos')->assertOk()->assertInertia(fn (Assert $page) => $page->component('movements/index')->has('movements.data', 0));
            $this->actingAs($quem)->get('/recebimentos')->assertOk()->assertInertia(fn (Assert $page) => $page->component('receipts/index')->has('receipts.data', 0));
        }
    }

    public function test_o_visualizador_recebe_as_mesmas_listas_do_administrador(): void
    {
        $this->lancamento();
        $this->recebimento();

        $viewer = User::factory()->viewer()->create();

        foreach (['/lancamentos', '/recebimentos'] as $uri) {
            // Tudo o que é da lista; `auth` (quem está logado) e `errors` são da sessão, não da tela.
            $semSessao = fn (TestResponse $resposta): array => Arr::except($this->props($resposta), ['auth', 'errors']);

            $this->assertSame($semSessao($this->actingAs($this->admin)->get($uri)), $semSessao($this->actingAs($viewer)->get($uri)));
        }
    }

    // ------------------------------------------------------------------ lista de lançamentos

    public function test_a_lista_de_lancamentos_vem_da_competencia_mais_nova_para_a_mais_antiga(): void
    {
        $a = $this->lancamento(['period' => '2027-02', 'date_buy' => '2026-12-01']);
        $b = $this->lancamento(['period' => '2027-03', 'date_buy' => '2026-11-01']);
        $c = $this->lancamento(['period' => '2027-03', 'date_buy' => '2026-12-01']);
        $d = $this->lancamento(['period' => '2027-03', 'date_buy' => '2026-12-01']);

        $this->assertSame([$d->id, $c->id, $b->id, $a->id], $this->ids($this->actingAs($this->admin)->get('/lancamentos'), 'movements'));
    }

    public function test_a_linha_traz_so_os_campos_da_tela(): void
    {
        $this->lancamento(['description' => 'Geladeira', 'installment' => '2/3', 'value' => '1250.50', 'group_id' => '0b12cde6-7638-420c-978e-535df2e21cde']);
        $this->lancamento(['installment' => '1/3', 'group_id' => '0b12cde6-7638-420c-978e-535df2e21cde']);

        $linha = $this->props($this->actingAs($this->admin)->get('/lancamentos?busca=Geladeira'))['movements']['data'][0];

        $this->assertEqualsCanonicalizing(
            ['id', 'installment', 'installment_no', 'group_size', 'value', 'value_label', 'date_buy', 'period', 'member', 'origin', 'category', 'description'],
            array_keys($linha),
        );
        $this->assertSame('2/3', $linha['installment']);
        $this->assertSame(2, $linha['installment_no']);
        $this->assertSame(2, $linha['group_size']);
        $this->assertSame('1250.50', $linha['value']);
        $this->assertSame('R$ 1.250,50', $linha['value_label']);
        $this->assertSame('2026-12-10', $linha['date_buy']);
        $this->assertSame('2027-01', $linha['period']);
        $this->assertSame('Geladeira', $linha['description']);
        $this->assertSame(['id' => $this->devedor->id, 'name' => 'Beatriz', 'is_archived' => false], $linha['member']);
        $this->assertSame(['id' => $this->origem->id, 'name' => 'Nubank', 'is_archived' => false], $linha['origin']);
        $this->assertSame(['id' => $this->categoria->id, 'name' => 'Mercado', 'is_archived' => false], $linha['category']);
    }

    public function test_lancamento_sem_origem_categoria_grupo_ou_parcela_vem_com_vazios(): void
    {
        $this->lancamento(['origin_id' => null, 'category_id' => null, 'group_id' => null, 'installment' => null, 'date_buy' => null]);

        $linha = $this->props($this->actingAs($this->admin)->get('/lancamentos'))['movements']['data'][0];

        $this->assertNull($linha['origin']);
        $this->assertNull($linha['category']);
        $this->assertNull($linha['installment']);
        $this->assertNull($linha['installment_no']);
        $this->assertNull($linha['date_buy']);
        $this->assertSame(1, $linha['group_size']);
    }

    public function test_o_tamanho_da_compra_conta_so_as_parcelas_ativas(): void
    {
        $grupo = '0b12cde6-7638-420c-978e-535df2e21cde';
        $this->lancamento(['group_id' => $grupo, 'installment' => '1/3']);
        $this->lancamento(['group_id' => $grupo, 'installment' => '2/3']);
        $this->lancamento(['group_id' => $grupo, 'installment' => '3/3', 'deleted_at' => now()]);

        $linhas = $this->props($this->actingAs($this->admin)->get('/lancamentos'))['movements']['data'];

        $this->assertSame([2, 2], array_column($linhas, 'group_size'));
    }

    public function test_apagados_nao_aparecem_e_arquivados_vem_marcados(): void
    {
        $this->lancamento(['deleted_at' => now()]);
        $this->devedor->forceFill(['archived_at' => now()])->save();
        $this->lancamento();

        $props = $this->props($this->actingAs($this->admin)->get('/lancamentos'));

        $this->assertCount(1, $props['movements']['data']);
        $this->assertTrue($props['movements']['data'][0]['member']['is_archived']);
        $this->assertSame(1, $props['movements']['total']);
    }

    public function test_as_listas_de_cadastros_trazem_ativos_primeiro_e_so_id_nome_e_arquivado(): void
    {
        Member::factory()->create(['name' => 'Antiga', 'archived_at' => now(), 'aliases' => ['Secreto']]);
        Member::factory()->create(['name' => 'Alice']);

        $props = $this->props($this->actingAs($this->admin)->get('/lancamentos'));

        $this->assertSame(['Alice', 'Beatriz', 'Antiga'], array_column($props['members'], 'name'));
        $this->assertSame(['id', 'is_archived', 'name'], collect($props['members'][0])->keys()->sort()->values()->all());
        $this->assertSame([false, false, true], array_column($props['members'], 'is_archived'));
        $this->assertSame(['Nubank'], array_column($props['origins'], 'name'));
        $this->assertSame(['Mercado'], array_column($props['categories'], 'name'));
        $this->assertStringNotContainsString('Secreto', json_encode($props));
    }

    public function test_o_total_e_de_tudo_o_que_o_filtro_pega_e_nao_so_da_pagina(): void
    {
        foreach (range(1, 51) as $n) {
            $this->lancamento(['value' => '10.00']);
        }

        $props = $this->props($this->actingAs($this->admin)->get('/lancamentos'));

        $this->assertCount(50, $props['movements']['data']);
        $this->assertSame(51, $props['movements']['total']);
        $this->assertSame('R$ 510,00', $props['total']);
    }

    public function test_sem_nenhum_lancamento_o_total_e_zero(): void
    {
        $this->assertSame('R$ 0,00', $this->props($this->actingAs($this->admin)->get('/lancamentos'))['total']);
    }

    public function test_a_lista_e_dividida_em_paginas_de_50_e_guarda_os_filtros_no_link(): void
    {
        foreach (range(1, 51) as $n) {
            $this->lancamento();
        }

        $primeira = $this->props($this->actingAs($this->admin)->get("/lancamentos?devedor={$this->devedor->id}"))['movements'];

        $this->assertSame(1, $primeira['current_page']);
        $this->assertSame(2, $primeira['last_page']);
        $this->assertStringContainsString("devedor={$this->devedor->id}", $primeira['next_page_url']);
        $this->assertStringContainsString('page=2', $primeira['next_page_url']);

        $segunda = $this->props($this->actingAs($this->admin)->get("/lancamentos?devedor={$this->devedor->id}&page=2"))['movements'];

        $this->assertCount(1, $segunda['data']);
        $this->assertNull($segunda['next_page_url']);
    }

    public function test_os_valores_sugeridos_seguem_o_fuso_do_app(): void
    {
        $this->assertSame(
            ['date' => '2026-12-15', 'period' => '2027-01'],
            $this->props($this->actingAs($this->admin)->get('/lancamentos'))['defaults'],
        );
    }

    // ------------------------------------------------------------------ filtros dos lançamentos

    public function test_filtra_por_devedor_origem_e_categoria(): void
    {
        $outroDevedor = Member::factory()->create(['name' => 'Carlos']);
        $outraOrigem = Origin::factory()->create(['name' => 'Inter']);
        $outraCategoria = Category::factory()->create(['name' => 'Lazer']);

        $dele = $this->lancamento(['member_id' => $outroDevedor->id]);
        $naOutraOrigem = $this->lancamento(['origin_id' => $outraOrigem->id]);
        $naOutraCategoria = $this->lancamento(['category_id' => $outraCategoria->id]);
        $semOrigem = $this->lancamento(['origin_id' => null]);
        $this->lancamento(['period' => '2027-05']);

        $ids = fn (string $consulta): array => collect($this->ids($this->actingAs($this->admin)->get("/lancamentos?{$consulta}"), 'movements'))->sort()->values()->all();

        $this->assertSame([$dele->id], $ids("devedor={$outroDevedor->id}"));
        $this->assertSame([$naOutraOrigem->id], $ids("origem={$outraOrigem->id}"));
        $this->assertSame([$naOutraCategoria->id], $ids("categoria={$outraCategoria->id}"));
        $this->assertContains($semOrigem->id, $ids("devedor={$this->devedor->id}"));
        $this->assertNotContains($semOrigem->id, $ids("origem={$this->origem->id}"));
    }

    public function test_filtra_por_competencia_inicial_e_final(): void
    {
        $janeiro = $this->lancamento(['period' => '2027-01']);
        $fevereiro = $this->lancamento(['period' => '2027-02']);
        $marco = $this->lancamento(['period' => '2027-03']);

        $ids = fn (string $consulta): array => collect($this->ids($this->actingAs($this->admin)->get("/lancamentos?{$consulta}"), 'movements'))->sort()->values()->all();

        $this->assertSame([$fevereiro->id, $marco->id], $ids('de=2027-02'));
        $this->assertSame([$janeiro->id, $fevereiro->id], $ids('ate=2027-02'));
        $this->assertSame([$fevereiro->id], $ids('de=2027-02&ate=2027-02'));
    }

    public function test_busca_na_descricao_ignora_acento_e_caixa_e_trata_porcentagem_como_letra(): void
    {
        $cafe = $this->lancamento(['description' => 'Café da manhã']);
        $porcento = $this->lancamento(['description' => 'Desconto de 100% hoje']);
        $this->lancamento(['description' => 'Outra coisa']);

        $ids = fn (string $busca): array => $this->ids($this->actingAs($this->admin)->get('/lancamentos?'.http_build_query(['busca' => $busca])), 'movements');

        $this->assertSame([$cafe->id], $ids('CAFE'));
        $this->assertSame([$porcento->id], $ids('%'));
    }

    public function test_todos_nos_selects_vale_como_sem_filtro_e_os_filtros_voltam_para_a_tela(): void
    {
        $this->lancamento();

        $resposta = $this->actingAs($this->admin)->get('/lancamentos?devedor=all&origem=all&categoria=&de=&ate=&busca=&parcelas=all');

        $resposta->assertOk();
        $this->assertCount(1, $this->props($resposta)['movements']['data']);
        // Sem filtro tudo é `null`; só a ordem volta sempre, com a padrão (o seletor precisa de um item marcado).
        $this->assertSame(
            [
                'devedor' => null, 'origem' => null, 'categoria' => null, 'de' => null, 'ate' => null, 'busca' => null,
                'compra_de' => null, 'compra_ate' => null, 'valor_de' => null, 'valor_ate' => null, 'parcelas' => null, 'ordem' => 'period_desc',
            ],
            $this->props($resposta)['filters'],
        );

        $filtrado = $this->actingAs($this->admin)->get("/lancamentos?devedor={$this->devedor->id}&de=2027-01&ate=2027-02&busca=%20casa%20");

        $this->assertSame(
            [
                'devedor' => $this->devedor->id, 'origem' => null, 'categoria' => null, 'de' => '2027-01', 'ate' => '2027-02', 'busca' => 'casa',
                'compra_de' => null, 'compra_ate' => null, 'valor_de' => null, 'valor_ate' => null, 'parcelas' => null, 'ordem' => 'period_desc',
            ],
            $this->props($filtrado)['filters'],
        );
    }

    /** @return array<string, array{0: string, 1: string}> a consulta e o campo que reclama */
    public static function filtrosInvalidos(): array
    {
        return [
            'devedor que não é número' => ['devedor=abc', 'devedor'],
            'devedor zero' => ['devedor=0', 'devedor'],
            'origem que não é número' => ['origem=x', 'origem'],
            'competência com mês 13' => ['de=2027-13', 'de'],
            'competência com mês de um dígito' => ['ate=2027-1', 'ate'],
            'competência no formato do bot' => ['de=01/2027', 'de'],
            'competência final antes da inicial' => ['de=2027-03&ate=2027-01', 'ate'],
            'busca enorme' => ['busca='.'x'.'', 'busca'],
        ];
    }

    #[DataProvider('filtrosInvalidos')]
    public function test_filtro_invalido_volta_com_o_erro_no_campo(string $consulta, string $campo): void
    {
        if ($campo === 'busca') {
            $consulta = 'busca='.str_repeat('x', 101);
        }

        $this->actingAs($this->admin)->from('/lancamentos')->get("/lancamentos?{$consulta}")
            ->assertRedirect('/lancamentos')
            ->assertSessionHasErrors($campo);
    }

    // ------------------------------------------------------------------ lista de recebimentos

    public function test_a_lista_de_recebimentos_vem_da_competencia_mais_nova_para_a_mais_antiga(): void
    {
        $a = $this->recebimento(['period' => '2026-11', 'date_receipt' => '2026-12-01']);
        $c = $this->recebimento(['period' => '2026-12', 'date_receipt' => '2026-12-01']);
        $d = $this->recebimento(['period' => '2026-12', 'date_receipt' => '2026-12-01']);
        // Criado por último e com a data mais antiga: a ordem é pela data, não pelo id.
        $b = $this->recebimento(['period' => '2026-12', 'date_receipt' => '2026-11-01']);

        $this->assertSame([$d->id, $c->id, $b->id, $a->id], $this->ids($this->actingAs($this->admin)->get('/recebimentos'), 'receipts'));
    }

    public function test_a_linha_do_recebimento_traz_so_os_campos_da_tela(): void
    {
        $this->recebimento(['value' => '1250.50', 'description' => 'Pix']);

        $linha = $this->props($this->actingAs($this->admin)->get('/recebimentos'))['receipts']['data'][0];

        $this->assertEqualsCanonicalizing(['id', 'value', 'value_label', 'date_receipt', 'period', 'member', 'description'], array_keys($linha));
        $this->assertSame('1250.50', $linha['value']);
        $this->assertSame('R$ 1.250,50', $linha['value_label']);
        $this->assertSame('2026-12-10', $linha['date_receipt']);
        $this->assertSame('2026-12', $linha['period']);
        $this->assertSame('Pix', $linha['description']);
        $this->assertSame(['id' => $this->devedor->id, 'name' => 'Beatriz', 'is_archived' => false], $linha['member']);
    }

    public function test_recebimentos_apagados_nao_aparecem_e_o_total_e_de_todas_as_paginas(): void
    {
        $this->recebimento(['deleted_at' => now()]);

        foreach (range(1, 51) as $n) {
            $this->recebimento(['value' => '10.00']);
        }

        $props = $this->props($this->actingAs($this->admin)->get('/recebimentos'));

        $this->assertCount(50, $props['receipts']['data']);
        $this->assertSame(51, $props['receipts']['total']);
        $this->assertSame('R$ 510,00', $props['total']);
        $this->assertSame(['date' => '2026-12-15', 'period' => '2026-12'], $props['defaults']);
        $this->assertSame(['Beatriz'], array_column($props['members'], 'name'));
    }

    public function test_filtra_os_recebimentos_por_devedor_competencia_e_busca(): void
    {
        $outro = Member::factory()->create(['name' => 'Carlos']);

        $dele = $this->recebimento(['member_id' => $outro->id, 'period' => '2026-10']);
        $pix = $this->recebimento(['description' => 'Pix da Tia', 'period' => '2026-12']);
        $antigo = $this->recebimento(['period' => '2026-06']);

        $ids = fn (string $consulta): array => collect($this->ids($this->actingAs($this->admin)->get("/recebimentos?{$consulta}"), 'receipts'))->sort()->values()->all();

        $this->assertSame([$dele->id], $ids("devedor={$outro->id}"));
        $this->assertSame([$pix->id], $ids('busca=tia'));
        $this->assertSame([$dele->id, $pix->id], $ids('de=2026-10&ate=2026-12'));
        $this->assertSame([$dele->id, $antigo->id], $ids('ate=2026-10'));
        $this->assertCount(3, $ids('devedor=all'));
    }

    public function test_o_total_das_duas_telas_soma_so_o_que_o_filtro_pega(): void
    {
        $outro = Member::factory()->create(['name' => 'Carlos']);
        $this->lancamento(['value' => '10.00']);
        $this->lancamento(['value' => '25.00', 'member_id' => $outro->id]);
        $this->recebimento(['value' => '10.00']);
        $this->recebimento(['value' => '40.00', 'member_id' => $outro->id]);

        $total = fn (string $uri): string => $this->props($this->actingAs($this->admin)->get("{$uri}?devedor={$outro->id}"))['total'];

        $this->assertSame('R$ 25,00', $total('/lancamentos'));
        $this->assertSame('R$ 40,00', $total('/recebimentos'));
    }

    public function test_a_lista_de_recebimentos_guarda_os_filtros_no_link(): void
    {
        foreach (range(1, 51) as $n) {
            $this->recebimento();
        }

        $pagina = $this->props($this->actingAs($this->admin)->get("/recebimentos?devedor={$this->devedor->id}"))['receipts'];

        $this->assertStringContainsString("devedor={$this->devedor->id}", $pagina['next_page_url']);
        $this->assertStringContainsString('page=2', $pagina['next_page_url']);
    }

    public function test_filtro_invalido_dos_recebimentos_volta_com_o_erro(): void
    {
        $this->actingAs($this->admin)->from('/recebimentos')->get('/recebimentos?de=2027-03&ate=2027-01')
            ->assertRedirect('/recebimentos')
            ->assertSessionHasErrors('ate');
    }

    // ------------------------------------------------------------------ consultas

    /** Devedor, origem, categoria e tamanho da compra vêm de consultas fixas, não de uma por linha. */
    public function test_a_lista_de_lancamentos_nao_faz_uma_consulta_por_linha(): void
    {
        foreach (range(1, 2) as $n) {
            $this->lancamento(['member_id' => Member::factory(), 'origin_id' => Origin::factory(), 'category_id' => Category::factory()]);
        }

        $consultas = 0;
        DB::listen(function () use (&$consultas): void {
            $consultas++;
        });

        $this->actingAs($this->admin)->get('/lancamentos')->assertOk();
        $poucas = $consultas;

        foreach (range(3, 10) as $n) {
            $this->lancamento([
                'member_id' => Member::factory(), 'origin_id' => Origin::factory(), 'category_id' => Category::factory(),
                'group_id' => '0b12cde6-7638-420c-978e-535df2e21cde',
            ]);
        }

        $consultas = 0;
        $this->get('/lancamentos')->assertOk();

        $this->assertSame($poucas, $consultas);
    }

    public function test_a_lista_de_recebimentos_nao_faz_uma_consulta_por_linha(): void
    {
        foreach (range(1, 2) as $n) {
            $this->recebimento(['member_id' => Member::factory()]);
        }

        $consultas = 0;
        DB::listen(function () use (&$consultas): void {
            $consultas++;
        });

        $this->actingAs($this->admin)->get('/recebimentos')->assertOk();
        $poucas = $consultas;

        foreach (range(3, 10) as $n) {
            $this->recebimento(['member_id' => Member::factory()]);
        }

        $consultas = 0;
        $this->get('/recebimentos')->assertOk();

        $this->assertSame($poucas, $consultas);
    }
}
