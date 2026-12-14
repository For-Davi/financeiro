<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F6-04: a tela de usuários é SÓ do administrador, e a lista entrega ao navegador só o que a tela usa.
 * (Criar, editar, desativar e reativar: `UserManagementTest`; as regras em si: `UserActionsTest`.)
 */
class UsersScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** @return array<string, array{0: string, 1: string}> as cinco rotas da tela; `{id}` vira o id de uma conta */
    public static function rotas(): array
    {
        return [
            'lista' => ['get', '/usuarios'],
            'criar' => ['post', '/usuarios'],
            'editar' => ['put', '/usuarios/{id}'],
            'desativar' => ['post', '/usuarios/{id}/desativar'],
            'reativar' => ['post', '/usuarios/{id}/reativar'],
        ];
    }

    /** Um corpo que seria aceito se quem pede pudesse: se a barreira falhar, a conta mudaria de verdade. */
    private function corpoValido(): array
    {
        return [
            'name' => 'Mudou o nome',
            'email' => 'mudou@example.com',
            'role' => 'admin',
            'password' => 'Senha-bem-forte-123',
            'password_confirmation' => 'Senha-bem-forte-123',
        ];
    }

    #[DataProvider('rotas')]
    public function test_visitante_vai_para_o_login(string $metodo, string $uri): void
    {
        $alvo = User::factory()->viewer()->create();

        $this->call($metodo, str_replace('{id}', (string) $alvo->id, $uri), $this->corpoValido())
            ->assertRedirect('/login');

        $this->assertSame(1, User::count());
        $this->assertSame($alvo->name, $alvo->fresh()->name);
    }

    /** 🔒 Visualizador leva 403 em TODAS as rotas, e nada muda no banco. */
    #[DataProvider('rotas')]
    public function test_visualizador_leva_403_e_nada_muda(string $metodo, string $uri): void
    {
        $viewer = User::factory()->viewer()->create();
        // Para "reativar" o alvo tem de estar desativado, senão a ação seria um não-fazer-nada mesmo se passasse.
        $alvo = str_ends_with($uri, '/reativar')
            ? User::factory()->viewer()->disabled()->create(['name' => 'Alvo'])
            : User::factory()->viewer()->create(['name' => 'Alvo']);
        // Lido do banco: a data em memória tem microssegundos que o MySQL não guarda.
        $senhaAntes = $alvo->password;
        $desativadaAntes = $alvo->fresh()->disabled_at;

        $this->actingAs($viewer)
            ->call($metodo, str_replace('{id}', (string) $alvo->id, $uri), $this->corpoValido())
            ->assertForbidden();

        $alvo->refresh();

        $this->assertSame(2, User::count());
        $this->assertSame('Alvo', $alvo->name);
        $this->assertSame(Role::Viewer, $alvo->role);
        $this->assertSame($senhaAntes, $alvo->password);
        $this->assertEquals($desativadaAntes, $alvo->disabled_at);
    }

    #[DataProvider('rotas')]
    public function test_administrador_desativado_perde_a_sessao_em_vez_de_entrar(string $metodo, string $uri): void
    {
        $admin = User::factory()->admin()->disabled()->create();
        $alvo = User::factory()->viewer()->create();

        $this->actingAs($admin)
            ->call($metodo, str_replace('{id}', (string) $alvo->id, $uri), $this->corpoValido())
            ->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame('viewer', $alvo->fresh()->role->value);
    }

    /**
     * 🔒 Uma rota nova de `usuarios` sem `role:admin` seria uma tela de administração aberta ao visualizador. Isto
     * trava as cinco rotas de hoje e exige a barreira completa em qualquer uma que apareça.
     */
    public function test_toda_rota_de_usuarios_exige_login_conta_ativa_e_papel_de_administrador(): void
    {
        $rotas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => str_starts_with($rota->uri(), 'usuarios'));

        $this->assertCount(5, $rotas, 'Mudou o número de rotas de usuários: confira cada uma e atualize este teste.');

        foreach ($rotas as $rota) {
            $middlewares = $rota->gatherMiddleware();

            foreach (['auth', 'active', 'role:admin'] as $esperado) {
                $this->assertContains($esperado, $middlewares, "A rota «{$rota->uri()}» devia ter o middleware `{$esperado}`.");
            }
        }

        $this->assertSame(
            ['users.disable', 'users.enable', 'users.index', 'users.store', 'users.update'],
            $rotas->map(fn ($rota) => $rota->getName())->sort()->values()->all(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function usuariosDaTela(TestResponse $resposta): array
    {
        return $resposta->viewData('page')['props']['users'];
    }

    public function test_o_administrador_abre_a_tela(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get('/usuarios')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('users/index')->has('users', 1));
    }

    public function test_a_lista_traz_ativos_primeiro_e_cada_grupo_em_ordem_de_nome(): void
    {
        $zeca = User::factory()->viewer()->create(['name' => 'Zeca']);
        $ana = User::factory()->admin()->create(['name' => 'Ana']);
        $carla = User::factory()->admin()->disabled()->create(['name' => 'Carla']);
        $beto = User::factory()->viewer()->create(['name' => 'Beto']);
        $davi = User::factory()->viewer()->disabled()->create(['name' => 'Davi']);

        $lista = $this->usuariosDaTela($this->actingAs($ana)->get('/usuarios'));

        // Ativos (Ana, Beto, Zeca) e depois os desativados (Carla, Davi), cada grupo por nome.
        $this->assertSame(
            [$ana->id, $beto->id, $zeca->id, $carla->id, $davi->id],
            array_column($lista, 'id'),
        );
    }

    /** O MySQL costuma já devolver nomes iguais na ordem do `id` sem ninguém pedir: por isso se confere o SQL. */
    public function test_nomes_iguais_sao_desempatados_por_id(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Ana']);
        $primeiro = User::factory()->viewer()->create(['name' => 'Beto']);
        $segundo = User::factory()->viewer()->create(['name' => 'Beto']);

        $consultas = [];
        DB::listen(function ($consulta) use (&$consultas): void {
            $consultas[] = strtolower($consulta->sql);
        });

        $lista = $this->usuariosDaTela($this->actingAs($admin)->get('/usuarios'));

        $this->assertSame([$admin->id, $primeiro->id, $segundo->id], array_column($lista, 'id'));
        $this->assertNotEmpty(array_filter($consultas, fn (string $sql): bool => str_contains($sql, '`name` asc, `id` asc')));
    }

    /** 🔒 Nada de senha, `remember_token` nem campo novo por acidente: o navegador recebe exatamente estes campos. */
    public function test_a_lista_traz_so_os_campos_da_tela(): void
    {
        $admin = User::factory()->admin()->create([
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'remember_token' => 'token-que-nao-pode-vazar',
        ]);

        $resposta = $this->actingAs($admin)->get('/usuarios');
        $lista = $this->usuariosDaTela($resposta);

        $this->assertCount(1, $lista);

        $campos = array_keys($lista[0]);
        sort($campos);

        $this->assertSame(
            ['created_at', 'disabled_at', 'email', 'id', 'is_last_admin', 'is_me', 'name', 'role'],
            $campos,
        );

        $this->assertSame('Ana', $lista[0]['name']);
        $this->assertSame('ana@example.com', $lista[0]['email']);
        $this->assertSame('admin', $lista[0]['role']);
        $this->assertNull($lista[0]['disabled_at']);
        $this->assertIsString($lista[0]['created_at']);

        $json = json_encode($resposta->viewData('page'));
        $this->assertStringNotContainsString('token-que-nao-pode-vazar', $json);
        $this->assertStringNotContainsString($admin->password, $json);
        $this->assertStringNotContainsString('$2y$', $json);
    }

    public function test_a_lista_marca_a_conta_de_quem_esta_logado_e_a_data_da_desativacao(): void
    {
        $this->freezeTime();

        $ana = User::factory()->admin()->create(['name' => 'Ana']);
        $beto = User::factory()->viewer()->disabled()->create(['name' => 'Beto']);

        $lista = collect($this->usuariosDaTela($this->actingAs($ana)->get('/usuarios')))->keyBy('id');

        $this->assertTrue($lista[$ana->id]['is_me']);
        $this->assertFalse($lista[$beto->id]['is_me']);
        $this->assertNull($lista[$ana->id]['disabled_at']);
        $this->assertSame(now()->toIso8601String(), $lista[$beto->id]['disabled_at']);
    }

    /** O botão de desativar e o papel travam na tela quando a conta é a única administradora ativa. */
    public function test_so_a_unica_administradora_ativa_vem_marcada_como_ultima(): void
    {
        $ana = User::factory()->admin()->create(['name' => 'Ana']);
        $viewer = User::factory()->viewer()->create(['name' => 'Beto']);
        $carla = User::factory()->admin()->disabled()->create(['name' => 'Carla']);

        $marcas = fn () => collect($this->usuariosDaTela($this->actingAs($ana)->get('/usuarios')))
            ->mapWithKeys(fn ($u) => [$u['id'] => $u['is_last_admin']])
            ->all();

        // Uma administradora ativa (a desativada não conta) e um visualizador: só a Ana é a última.
        $this->assertEquals([$ana->id => true, $viewer->id => false, $carla->id => false], $marcas());

        // Com uma segunda administradora ativa, ninguém é "a última".
        $dora = User::factory()->admin()->create(['name' => 'Dora']);

        $this->assertEquals(
            [$ana->id => false, $viewer->id => false, $dora->id => false, $carla->id => false],
            $marcas(),
        );
    }
}
