<?php

namespace Tests\Feature\Panel;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use ValueError;

/**
 * F6-02: os dois middlewares do painel: `active` (conta desativada não usa o painel) e `role:` (barra por papel).
 */
class AccessMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Rotas só de teste, para provar o middleware sem depender de uma tela que ainda não existe.
        Route::middleware(['web', 'auth', 'active', 'role:admin'])->get('/_teste/so-admin', fn () => 'ok-admin');
        Route::middleware(['web', 'auth', 'active', 'role:admin,viewer'])->get('/_teste/os-dois', fn () => 'ok-os-dois');
        Route::middleware(['web', 'auth', 'role:viewer'])->get('/_teste/so-viewer', fn () => 'ok-viewer');
        Route::middleware(['web', 'auth', 'role:adimin'])->get('/_teste/papel-errado', fn () => 'nunca');
        Route::middleware(['web', 'auth', EnsureUserHasRole::class])->get('/_teste/sem-papel', fn () => 'nunca');
        Route::middleware(['web', 'role:admin'])->get('/_teste/sem-auth', fn () => 'nunca');
    }

    public function test_conta_desativada_depois_de_entrar_e_barrada_na_proxima_requisicao(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user)->get('/dashboard')->assertOk();

        // O administrador desativa a conta com ela já logada.
        $user->forceFill(['disabled_at' => now()])->save();

        $this->get('/dashboard')
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'Esta conta foi desativada. Fale com o administrador.']);

        $this->assertGuest();
    }

    public function test_conta_desativada_perde_a_sessao_e_nao_volta_so_por_tentar_de_novo(): void
    {
        $user = User::factory()->disabled()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();

        // Já deslogada: a segunda tentativa cai no login comum, sem o aviso de conta desativada.
        $this->get('/dashboard')->assertRedirect('/login');
    }

    /**
     * 🔒 A sessão é encerrada de verdade, não só o guard: nada do que estava nela sobra e o token de CSRF muda.
     */
    public function test_conta_desativada_perde_tudo_o_que_estava_na_sessao_e_o_token(): void
    {
        $user = User::factory()->disabled()->create();

        $resposta = $this->actingAs($user)
            ->withSession(['segredo' => 'abc', '_token' => 'token-antigo'])
            ->get('/dashboard');

        // Lido ANTES de qualquer asserção da resposta: `TestResponse::session()` chama `start()`, que cria um token se
        // faltar e esconderia a diferença. Tem de ser um token NOVO (o `invalidate()` sozinho deixaria a sessão sem
        // token até a próxima requisição).
        $novo = session()->token();

        $resposta->assertRedirect('/login')->assertSessionMissing('segredo');

        $this->assertIsString($novo);
        $this->assertNotSame('', $novo);
        $this->assertNotSame('token-antigo', $novo);
    }

    public function test_conta_desativada_e_barrada_tambem_nas_rotas_com_papel(): void
    {
        $user = User::factory()->admin()->disabled()->create();

        $this->actingAs($user)->get('/_teste/so-admin')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_conta_ativa_passa(): void
    {
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();
    }

    /**
     * 🔒 Nenhuma rota exige `auth` sem exigir também `active`: sem isto, uma tela nova poderia esquecer o
     * `active` e deixar uma conta desativada entrar por ela.
     */
    public function test_toda_rota_com_auth_tem_active(): void
    {
        // `auth` do projeto e `auth:web`, que é como o Fortify escreve nas rotas dele.
        $comAuth = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => collect($rota->gatherMiddleware())
                ->contains(fn ($middleware) => $middleware === 'auth' || str_starts_with((string) $middleware, 'auth:')));

        $this->assertNotEmpty($comAuth, 'Devia haver ao menos uma rota do painel com `auth`.');

        foreach ($comAuth as $rota) {
            // As rotas só deste teste (prefixo `_teste/`) provam o `role` sem o `active` de propósito.
            if (str_starts_with($rota->uri(), '_teste/')) {
                continue;
            }

            $this->assertContains(
                'active',
                $rota->gatherMiddleware(),
                "A rota «{$rota->uri()}» exige login mas não tem o middleware `active`.",
            );
        }
    }

    public function test_role_admin_deixa_o_administrador_passar(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get('/_teste/so-admin')
            ->assertOk()
            ->assertSee('ok-admin');
    }

    public function test_role_admin_barra_o_viewer_com_403(): void
    {
        $this->actingAs(User::factory()->viewer()->create())
            ->get('/_teste/so-admin')
            ->assertForbidden();
    }

    public function test_role_viewer_barra_o_administrador(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/_teste/so-viewer')->assertForbidden();
        $this->actingAs(User::factory()->viewer()->create())->get('/_teste/so-viewer')->assertOk();
    }

    public function test_varios_papeis_na_mesma_rota_aceitam_qualquer_um_deles(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/_teste/os-dois')->assertOk();
        $this->actingAs(User::factory()->viewer()->create())->get('/_teste/os-dois')->assertOk();
    }

    public function test_visitante_vai_para_o_login_e_nao_recebe_403(): void
    {
        $this->get('/_teste/so-admin')->assertRedirect('/login');
    }

    public function test_role_sem_auth_antes_manda_o_visitante_para_o_login(): void
    {
        $this->get('/_teste/sem-auth')->assertRedirect('/login');
    }

    /** 🔒 Falha fechada: papel escrito errado ou ausente nunca libera. */
    public function test_papel_escrito_errado_na_rota_estoura_em_vez_de_liberar_ou_bloquear_em_silencio(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(ValueError::class);

        $this->actingAs(User::factory()->admin()->create())->get('/_teste/papel-errado');
    }

    public function test_role_sem_nenhum_papel_barra_todo_mundo(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/_teste/sem-papel')->assertForbidden();
    }
}
