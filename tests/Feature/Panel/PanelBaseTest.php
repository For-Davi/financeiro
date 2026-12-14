<?php

namespace Tests\Feature\Panel;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * F6-01: base do painel web (Inertia + React + Fortify).
 *
 * O que está provado aqui: só entrar, sair e redefinir a senha existem; cadastro,
 * verificação de e-mail, duas etapas e passkeys não; o visitante não passa do login;
 * a sessão mora no banco. O login de verdade (usuário, papel, conta desativada e o
 * limite de tentativas na prática) é da F6-02: `LoginTest` e `AccessMiddlewareTest`.
 */
class PanelBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Sem `npm run build` os testes não têm manifest do Vite.
        $this->withoutVite();
    }

    public function test_a_raiz_leva_ao_painel(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_depois_do_login_o_destino_e_o_painel_e_o_painel_existe(): void
    {
        $this->assertSame('/dashboard', config('fortify.home'));
        $this->assertTrue(Route::has('dashboard'));
        $this->assertSame('/dashboard', parse_url(route('dashboard'), PHP_URL_PATH));
    }

    public function test_visitante_no_painel_vai_para_o_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_a_tela_de_login_abre_com_a_opcao_de_redefinir_a_senha(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/login')
                ->where('canResetPassword', true)
                ->where('status', null));
    }

    public function test_a_tela_de_esqueci_a_senha_abre(): void
    {
        $this->get('/forgot-password')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('auth/forgot-password'));
    }

    public function test_a_tela_de_redefinicao_traz_o_token_o_email_e_as_regras_de_senha(): void
    {
        $this->get('/reset-password/token-de-teste?email=ana@exemplo.com')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/reset-password')
                ->where('token', 'token-de-teste')
                ->where('email', 'ana@exemplo.com')
                ->has('passwordRules'));
    }

    public function test_so_o_login_a_redefinicao_de_senha_e_o_logout_estao_ligados(): void
    {
        $this->assertTrue(Features::enabled(Features::resetPasswords()));

        $this->assertFalse(Features::enabled(Features::registration()));
        $this->assertFalse(Features::enabled(Features::emailVerification()));
        $this->assertFalse(Features::enabled(Features::twoFactorAuthentication()));
        $this->assertFalse(Features::enabled(Features::passkeys()));

        foreach (['login', 'logout', 'password.request', 'password.reset', 'password.email', 'password.update'] as $nome) {
            $this->assertTrue(Route::has($nome), "A rota «{$nome}» devia existir.");
        }
    }

    /**
     * 🔒 Cadastro aberto não existe: nem a tela, nem o endpoint.
     */
    public function test_nao_ha_cadastro_aberto(): void
    {
        $this->assertFalse(Route::has('register'));

        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Intruso',
            'email' => 'intruso@exemplo.com',
            'password' => 'senha-bem-longa-123',
            'password_confirmation' => 'senha-bem-longa-123',
        ])->assertNotFound();
    }

    public function test_nao_ha_verificacao_de_email_duas_etapas_nem_passkeys(): void
    {
        $this->get('/email/verify')->assertNotFound();
        $this->get('/two-factor-challenge')->assertNotFound();
        $this->get('/user/two-factor-qr-code')->assertNotFound();
        $this->get('/passkeys/login-options')->assertNotFound();
    }

    /**
     * 🔒 Limite de tentativas de login: 5 por minuto para cada par e-mail + IP,
     * sem diferenciar maiúsculas do e-mail.
     */
    public function test_o_limite_de_login_e_de_cinco_por_minuto_por_email_e_ip(): void
    {
        $limitador = RateLimiter::limiter('login');
        $this->assertNotNull($limitador);

        $pedido = fn (string $email, string $ip) => Request::create('/login', 'POST', ['email' => $email], server: ['REMOTE_ADDR' => $ip]);

        $limite = $limitador($pedido('Ana@Exemplo.com', '10.0.0.1'));

        $this->assertInstanceOf(Limit::class, $limite);
        $this->assertSame(5, $limite->maxAttempts);
        $this->assertSame(60, $limite->decaySeconds);

        // A chave não depende de maiúsculas, mas depende do IP e do e-mail.
        $this->assertSame($limite->key, $limitador($pedido('ana@exemplo.com', '10.0.0.1'))->key);
        $this->assertNotSame($limite->key, $limitador($pedido('ana@exemplo.com', '10.0.0.2'))->key);
        $this->assertNotSame($limite->key, $limitador($pedido('beto@exemplo.com', '10.0.0.1'))->key);
    }

    public function test_o_login_passa_pelo_limitador(): void
    {
        $middlewares = Route::getRoutes()->getByName('login.store')->gatherMiddleware();

        $this->assertContains('throttle:login', $middlewares);
    }

    public function test_as_props_compartilhadas_trazem_o_nome_do_app_e_nenhum_usuario_para_o_visitante(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->where('name', config('app.name'))
            ->where('auth.user', null)
            ->where('sidebarOpen', true));
    }

    public function test_o_cookie_da_barra_lateral_chega_sem_criptografia(): void
    {
        $this->withUnencryptedCookie('sidebar_state', 'false')
            ->get('/login')
            ->assertInertia(fn (Assert $page) => $page->where('sidebarOpen', false));
    }

    public function test_a_tabela_de_sessoes_existe_e_nao_prende_o_usuario_por_chave_estrangeira(): void
    {
        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasColumns('sessions', ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity']));

        // Como no Laravel padrão, a sessão guarda o `user_id` sem chave estrangeira: usuário nunca é apagado
        // (só desativado) e uma sessão de visitante (user_id nulo) também mora ali.
        $this->assertSame([], Schema::getForeignKeys('sessions'));
    }
}
