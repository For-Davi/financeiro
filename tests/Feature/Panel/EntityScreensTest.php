<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Origin;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/**
 * F6-06: as telas de devedores, origens e categorias. Os dois papéis veem a lista; gravar (criar, editar, arquivar e
 * desarquivar) é SÓ do administrador, e a lista entrega ao navegador só o que a tela usa. (Gravação: `EntityManagementTest`;
 * histórico e `/desfazer`: `EntityAuditTest` e `EntityUndoConflictTest`; as regras das ações: `UpdateEntityTest` e vizinhos.)
 * Nomes fictícios.
 */
class EntityScreensTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
    }

    private const TELAS = [
        'devedores' => [EntityKind::Member, 'members'],
        'origens' => [EntityKind::Origin, 'origins'],
        'categorias' => [EntityKind::Category, 'categories'],
    ];

    /** @return array<string, array{0: EntityKind, 1: string, 2: string}> as cinco rotas de cada tela; `{id}` vira o id de um cadastro */
    private static function montarRotas(bool $comLista): array
    {
        $rotas = [];

        foreach (self::TELAS as $uri => [$kind]) {
            if ($comLista) {
                $rotas["{$uri}: lista"] = [$kind, 'get', "/{$uri}"];
            }

            $rotas["{$uri}: criar"] = [$kind, 'post', "/{$uri}"];
            $rotas["{$uri}: editar"] = [$kind, 'put', "/{$uri}/{id}"];
            $rotas["{$uri}: arquivar"] = [$kind, 'post', "/{$uri}/{id}/arquivar"];
            $rotas["{$uri}: desarquivar"] = [$kind, 'post', "/{$uri}/{id}/desarquivar"];
        }

        return $rotas;
    }

    /** @return array<string, array{0: EntityKind, 1: string, 2: string}> */
    public static function rotas(): array
    {
        return self::montarRotas(comLista: true);
    }

    /** @return array<string, array{0: EntityKind, 1: string, 2: string}> */
    public static function rotasQueGravam(): array
    {
        return self::montarRotas(comLista: false);
    }

    /** @return array<string, array{0: EntityKind, 1: string, 2: string, 3: string, 4: list<string>}> */
    public static function telas(): array
    {
        return [
            'devedores' => [EntityKind::Member, '/devedores', 'members', 'members/index', ['aliases', 'archived_at', 'id', 'name']],
            'origens' => [EntityKind::Origin, '/origens', 'origins', 'origins/index', ['archived_at', 'holder', 'id', 'kind', 'name', 'payday']],
            'categorias' => [EntityKind::Category, '/categorias', 'categories', 'categories/index', ['archived_at', 'id', 'name']],
        ];
    }

    /** Um corpo que seria aceito se quem pede pudesse: se a barreira falhar, o cadastro mudaria de verdade. */
    private function corpoValido(EntityKind $kind): array
    {
        return match ($kind) {
            EntityKind::Member => ['name' => 'Mudou o nome', 'aliases' => 'Mudou'],
            EntityKind::Origin => ['name' => 'Mudou o nome', 'kind' => 'bank', 'payday' => 5, 'member_id' => 'none'],
            EntityKind::Category => ['name' => 'Mudou o nome'],
        };
    }

    /** O cadastro que a rota mexeria: para "desarquivar" tem de estar arquivado, senão a ação seria um não-fazer-nada. */
    private function alvo(EntityKind $kind, string $uri): Model
    {
        return $this->criarEntidade($kind, str_ends_with($uri, '/desarquivar')
            ? ['name' => 'Alvo', 'archived_at' => now()]
            : ['name' => 'Alvo']);
    }

    /** @return list<array<string, mixed>> */
    private function itens(TestResponse $resposta, string $prop): array
    {
        return $resposta->viewData('page')['props'][$prop];
    }

    // ------------------------------------------------------------------ acesso

    #[DataProvider('rotas')]
    public function test_visitante_vai_para_o_login(EntityKind $kind, string $metodo, string $uri): void
    {
        $alvo = $this->alvo($kind, $uri);
        $antes = $this->estadoDasEntidades();

        $this->call($metodo, str_replace('{id}', (string) $alvo->getKey(), $uri), $this->corpoValido($kind))
            ->assertRedirect('/login');

        $this->assertSame($antes, $this->estadoDasEntidades());
        $this->assertSame(0, AuditLog::query()->count());
    }

    /** 🔒 Visualizador leva 403 em TODA rota que grava, e nada muda no banco nem no histórico. */
    #[DataProvider('rotasQueGravam')]
    public function test_visualizador_leva_403_e_nada_muda(EntityKind $kind, string $metodo, string $uri): void
    {
        $viewer = User::factory()->viewer()->create();
        $alvo = $this->alvo($kind, $uri);
        $antes = $this->estadoDasEntidades();

        $this->actingAs($viewer)
            ->call($metodo, str_replace('{id}', (string) $alvo->getKey(), $uri), $this->corpoValido($kind))
            ->assertForbidden();

        $this->assertSame($antes, $this->estadoDasEntidades());
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[DataProvider('rotas')]
    public function test_administrador_desativado_perde_a_sessao_em_vez_de_entrar(EntityKind $kind, string $metodo, string $uri): void
    {
        $desativado = User::factory()->admin()->disabled()->create();
        $alvo = $this->alvo($kind, $uri);
        $antes = $this->estadoDasEntidades();

        $this->actingAs($desativado)
            ->call($metodo, str_replace('{id}', (string) $alvo->getKey(), $uri), $this->corpoValido($kind))
            ->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame($antes, $this->estadoDasEntidades());
    }

    /**
     * 🔒 Uma rota nova dos cadastros sem `role:admin` seria uma gravação aberta ao visualizador. Isto trava as 15 rotas de
     * hoje, exige a barreira completa em qualquer uma que apareça e garante que a lista segue aberta aos dois papéis.
     */
    public function test_toda_rota_dos_cadastros_exige_login_conta_ativa_e_as_que_gravam_exigem_administrador(): void
    {
        $rotas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => preg_match('#^(devedores|origens|categorias)(/|$)#', $rota->uri()) === 1);

        $this->assertCount(15, $rotas, 'Mudou o número de rotas dos cadastros: confira cada uma e atualize este teste.');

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

        $esperadas = [];
        foreach (self::TELAS as [, $nome]) {
            foreach (['archive', 'index', 'store', 'unarchive', 'update'] as $acao) {
                $esperadas[] = "{$nome}.{$acao}";
            }
        }
        sort($esperadas);

        $this->assertSame($esperadas, $rotas->map(fn ($rota) => $rota->getName())->sort()->values()->all());
    }

    // ------------------------------------------------------------------- lista

    #[DataProvider('telas', validateArgumentCount: false)]
    public function test_os_dois_papeis_abrem_a_tela(EntityKind $kind, string $uri, string $prop, string $componente): void
    {
        foreach ([$this->admin, User::factory()->viewer()->create()] as $quem) {
            $this->actingAs($quem)
                ->get($uri)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($componente)->has($prop, 0));
        }
    }

    #[DataProvider('telas', validateArgumentCount: false)]
    public function test_o_visualizador_recebe_a_mesma_lista_do_administrador(EntityKind $kind, string $uri, string $prop): void
    {
        $this->criarEntidade($kind, ['name' => 'Alfa']);
        $this->criarEntidade($kind, ['name' => 'Beta', 'archived_at' => now()]);

        $doAdmin = $this->itens($this->actingAs($this->admin)->get($uri), $prop);
        $doViewer = $this->itens($this->actingAs(User::factory()->viewer()->create())->get($uri), $prop);

        $this->assertCount(2, $doAdmin);
        $this->assertSame($doAdmin, $doViewer);
    }

    #[DataProvider('telas', validateArgumentCount: false)]
    public function test_a_lista_traz_ativos_primeiro_e_cada_grupo_em_ordem_de_nome(EntityKind $kind, string $uri, string $prop): void
    {
        $zeca = $this->criarEntidade($kind, ['name' => 'Zeca']);
        $ana = $this->criarEntidade($kind, ['name' => 'Ana']);
        $carla = $this->criarEntidade($kind, ['name' => 'Carla', 'archived_at' => now()]);
        $beto = $this->criarEntidade($kind, ['name' => 'Beto']);
        $davi = $this->criarEntidade($kind, ['name' => 'Davi', 'archived_at' => now()]);

        $lista = $this->itens($this->actingAs($this->admin)->get($uri), $prop);

        // Ativos (Ana, Beto, Zeca) e depois os arquivados (Carla, Davi), cada grupo por nome.
        $this->assertSame(
            [$ana->getKey(), $beto->getKey(), $zeca->getKey(), $carla->getKey(), $davi->getKey()],
            array_column($lista, 'id'),
        );
    }

    /** O MySQL costuma já devolver nomes iguais na ordem do `id` sem ninguém pedir: por isso se confere o SQL. */
    #[DataProvider('telas', validateArgumentCount: false)]
    public function test_nomes_iguais_sao_desempatados_por_id(EntityKind $kind, string $uri, string $prop): void
    {
        $primeiro = $this->criarEntidade($kind, ['name' => 'Beto']);
        $segundo = $this->criarEntidade($kind, ['name' => 'Beto']);

        $consultas = [];
        DB::listen(function ($consulta) use (&$consultas): void {
            $consultas[] = strtolower($consulta->sql);
        });

        $lista = $this->itens($this->actingAs($this->admin)->get($uri), $prop);

        $this->assertSame([$primeiro->getKey(), $segundo->getKey()], array_column($lista, 'id'));
        $this->assertNotEmpty(array_filter($consultas, fn (string $sql): bool => str_contains($sql, 'is not null, `name` asc, `id` asc')));
    }

    /** 🔒 O navegador recebe exatamente estes campos: nada de `created_at`, `updated_at` nem campo novo por acidente. */
    #[DataProvider('telas')]
    public function test_a_lista_traz_so_os_campos_da_tela(EntityKind $kind, string $uri, string $prop, string $componente, array $campos): void
    {
        $this->criarEntidade($kind, ['name' => 'Alfa']);

        $lista = $this->itens($this->actingAs($this->admin)->get($uri), $prop);

        $this->assertCount(1, $lista);

        $recebidos = array_keys($lista[0]);
        sort($recebidos);

        $this->assertSame($campos, $recebidos);
        $this->assertSame('Alfa', $lista[0]['name']);
        $this->assertNull($lista[0]['archived_at']);
    }

    #[DataProvider('telas', validateArgumentCount: false)]
    public function test_a_lista_marca_a_data_do_arquivamento(EntityKind $kind, string $uri, string $prop): void
    {
        $this->freezeTime();

        $ativo = $this->criarEntidade($kind, ['name' => 'Alfa']);
        $arquivado = $this->criarEntidade($kind, ['name' => 'Beta', 'archived_at' => now()]);

        $lista = collect($this->itens($this->actingAs($this->admin)->get($uri), $prop))->keyBy('id');

        $this->assertNull($lista[$ativo->getKey()]['archived_at']);
        $this->assertSame(now()->toIso8601String(), $lista[$arquivado->getKey()]['archived_at']);
    }

    public function test_os_apelidos_vem_como_lista_e_sem_apelidos_vem_lista_vazia(): void
    {
        $comApelidos = Member::factory()->withAliases('Bia', 'Bibi')->create(['name' => 'Beatriz']);
        $semApelidos = Member::factory()->create(['name' => 'Fulano']);

        $lista = collect($this->itens($this->actingAs($this->admin)->get('/devedores'), 'members'))->keyBy('id');

        $this->assertSame(['Bia', 'Bibi'], $lista[$comApelidos->id]['aliases']);
        $this->assertSame([], $lista[$semApelidos->id]['aliases']);
    }

    public function test_a_origem_traz_tipo_vencimento_e_titular(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);
        $cartao = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        $lote = Origin::factory()->batch()->create(['name' => 'Lote 7']);

        $lista = collect($this->itens($this->actingAs($this->admin)->get('/origens'), 'origins'))->keyBy('id');

        $this->assertSame('card', $lista[$cartao->id]['kind']);
        $this->assertSame(10, $lista[$cartao->id]['payday']);
        $this->assertSame(['id' => $titular->id, 'name' => 'Fulano', 'is_archived' => false], $lista[$cartao->id]['holder']);

        $this->assertSame('batch', $lista[$lote->id]['kind']);
        $this->assertNull($lista[$lote->id]['payday']);
        $this->assertNull($lista[$lote->id]['holder']);
    }

    /** O titular arquivado segue na própria origem (marcado como arquivado), mas não pode ser escolhido de novo. */
    public function test_so_devedores_ativos_podem_ser_escolhidos_como_titular(): void
    {
        $zeca = Member::factory()->create(['name' => 'Zeca']);
        $ana = Member::factory()->create(['name' => 'Ana']);
        $arquivado = Member::factory()->archived()->create(['name' => 'Beto']);
        $origem = Origin::factory()->for($arquivado)->create(['name' => 'Nubank']);

        $resposta = $this->actingAs($this->admin)->get('/origens');

        $this->assertSame(
            [['id' => $ana->id, 'name' => 'Ana', 'is_archived' => false], ['id' => $zeca->id, 'name' => 'Zeca', 'is_archived' => false]],
            $this->itens($resposta, 'holders'),
        );
        $this->assertSame(
            ['id' => $arquivado->id, 'name' => 'Beto', 'is_archived' => true],
            collect($this->itens($resposta, 'origins'))->firstWhere('id', $origem->id)['holder'],
        );
    }

    /** Os titulares vêm de uma consulta só, não uma por origem. */
    public function test_a_lista_de_origens_nao_consulta_o_titular_origem_por_origem(): void
    {
        foreach (range(1, 2) as $n) {
            Origin::factory()->for(Member::factory())->create(['name' => "Origem {$n}"]);
        }

        $consultas = 0;
        DB::listen(function () use (&$consultas): void {
            $consultas++;
        });

        $this->actingAs($this->admin)->get('/origens')->assertOk();
        $poucas = $consultas;

        foreach (range(3, 8) as $n) {
            Origin::factory()->for(Member::factory())->create(['name' => "Origem {$n}"]);
        }

        $consultas = 0;
        $this->get('/origens')->assertOk();

        $this->assertSame($poucas, $consultas);
    }
}
