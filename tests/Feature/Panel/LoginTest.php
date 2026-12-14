<?php

namespace Tests\Feature\Panel;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

/**
 * F6-02: o login de verdade, agora com usuários.
 *
 * O que está provado: e-mail e senha certos entram; qualquer falha (e-mail que não existe, senha errada, conta
 * desativada) dá a MESMA resposta; o limite de 5 tentativas por minuto barra até quem acerta a senha; a página
 * compartilha só os quatro campos do usuário; as mensagens saem em português.
 */
class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const FALHA = 'E-mail ou senha incorretos.';

    protected function setUp(): void
    {
        parent::setUp();

        // Sem `npm run build` os testes não têm manifest do Vite.
        $this->withoutVite();
    }

    /** Faz o login como o navegador faz: partindo da tela de login (é para lá que o erro volta). */
    private function entrar(string $email, string $senha): TestResponse
    {
        return $this->from('/login')->post('/login', ['email' => $email, 'password' => $senha]);
    }

    /**
     * Os erros que a tela de login receberia, lidos como o `assertSessionHasErrors` do framework lê: `start()` recarrega a
     * sessão (logo depois da requisição o valor ainda está como array, não como ViewErrorBag).
     *
     * @return array<string, list<string>>
     */
    private function errosDaSessao(): array
    {
        $sessao = $this->app['session.store'];
        $sessao->start();

        return $sessao->get('errors')->getBag('default')->toArray();
    }

    public function test_e_mail_e_senha_certos_entram_e_vao_para_o_painel(): void
    {
        $user = User::factory()->admin()->create();

        $this->entrar($user->email, UserFactory::SENHA)->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_o_e_mail_entra_com_outra_caixa_e_com_espacos(): void
    {
        $user = User::factory()->create(['email' => 'ana.silva@example.com']);

        $this->entrar('  ANA.Silva@Example.com ', UserFactory::SENHA)->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    /**
     * O callback de login limpa o e-mail por conta própria, sem depender do `TrimStrings` (middleware) nem da collation
     * do banco: chamado direto, com espaços em volta e outra caixa, ainda acha a conta.
     */
    public function test_o_callback_de_login_limpa_o_e_mail_sem_depender_do_middleware(): void
    {
        $user = User::factory()->create(['email' => 'ana.silva@example.com']);
        $requisicao = Request::create('/login', 'POST', [
            'email' => '  ANA.Silva@Example.com ',
            'password' => UserFactory::SENHA,
        ]);

        $achado = call_user_func(Fortify::$authenticateUsingCallback, $requisicao);

        $this->assertTrue($user->is($achado));
    }

    public function test_o_viewer_tambem_entra(): void
    {
        $user = User::factory()->viewer()->create();

        $this->entrar($user->email, UserFactory::SENHA)->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_senha_errada_nao_entra(): void
    {
        $user = User::factory()->create();

        $this->entrar($user->email, 'senha-errada-123')
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => self::FALHA]);

        $this->assertGuest();
    }

    public function test_e_mail_que_nao_existe_recebe_a_mesma_resposta_da_senha_errada(): void
    {
        $user = User::factory()->create();

        $senhaErrada = $this->entrar($user->email, 'senha-errada-123');
        $erroDaSenha = $this->errosDaSessao();

        $semConta = $this->entrar('ninguem@example.com', 'senha-errada-123');
        $erroSemConta = $this->errosDaSessao();

        $this->assertSame($senhaErrada->getStatusCode(), $semConta->getStatusCode());
        $this->assertSame($senhaErrada->headers->get('Location'), $semConta->headers->get('Location'));
        // Só o campo do e-mail, com o texto genérico: nada que diga qual dos dois (e-mail ou senha) estava errado.
        $this->assertSame(['email' => [self::FALHA]], $erroDaSenha);
        $this->assertSame($erroDaSenha, $erroSemConta);
        $this->assertGuest();
    }

    /**
     * 🔒 Conta desativada não entra, nem com a senha certa, e a tela não diz que ela existe: a resposta é a mesma
     * do e-mail que não existe. O aviso fica no log, só com o id (nunca e-mail nem senha).
     */
    public function test_conta_desativada_nao_entra_nem_com_a_senha_certa_e_a_resposta_e_igual(): void
    {
        $user = User::factory()->admin()->disabled()->create();
        Log::spy();

        $this->entrar($user->email, UserFactory::SENHA)
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => self::FALHA]);

        $this->assertGuest();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.login_recusado'
                && $contexto === ['user_id' => $user->id, 'motivo' => 'desativado'])
            ->once();
    }

    public function test_conta_desativada_com_senha_errada_nao_gera_aviso_de_desativada(): void
    {
        $user = User::factory()->disabled()->create();
        Log::spy();

        $this->entrar($user->email, 'senha-errada-123');

        // Só quem acerta a senha dispara o aviso: errar a senha de uma conta desativada é uma falha comum.
        Log::shouldNotHaveReceived('warning');
    }

    public function test_reativar_a_conta_devolve_o_acesso(): void
    {
        $user = User::factory()->disabled()->create();

        $this->entrar($user->email, UserFactory::SENHA)->assertSessionHasErrors('email');
        $this->assertGuest();

        $user->forceFill(['disabled_at' => null])->save();

        $this->entrar($user->email, UserFactory::SENHA)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * 🔒 O e-mail que não existe também paga uma conta de hash, para o tempo de resposta não denunciar
     * quais e-mails têm conta.
     *
     * (Um teste por caso: uma segunda `Hash::spy()` no mesmo teste não zera o espião da primeira.)
     */
    public function test_e_mail_inexistente_gasta_um_hash_e_nenhuma_conferencia(): void
    {
        Hash::spy();

        $this->entrar('ninguem@example.com', 'senha-errada-123');

        Hash::shouldHaveReceived('make')->once();
        Hash::shouldNotHaveReceived('check');
    }

    /** Quem tem conta, errando a senha, paga só a conferência: sem hash novo (que seria o tempo "a mais"). */
    public function test_e_mail_existente_gasta_so_a_conferencia(): void
    {
        $user = User::factory()->create();

        Hash::spy();

        $this->entrar($user->email, 'senha-errada-123');

        Hash::shouldHaveReceived('check')->once();
        Hash::shouldNotHaveReceived('make');
    }

    /**
     * 🔒 O limite vale para quem acerta também: depois de 5 tentativas no minuto, a 6ª é barrada mesmo com a
     * senha certa. O aviso volta à tela de login, no campo do e-mail (não a página crua de erro 429).
     */
    public function test_a_sexta_tentativa_e_barrada_mesmo_com_a_senha_certa(): void
    {
        $user = User::factory()->create();

        for ($i = 1; $i <= 5; $i++) {
            $this->entrar($user->email, 'senha-errada-123')->assertSessionHasErrors(['email' => self::FALHA]);
        }

        $this->entrar($user->email, UserFactory::SENHA)
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertMatchesRegularExpression(
            '/^Muitas tentativas de entrar\. Tente de novo em \d+ segundos\.$/',
            $this->errosDaSessao()['email'][0],
        );
    }

    public function test_o_limite_e_por_e_mail_e_outra_conta_nao_e_barrada(): void
    {
        $alvo = User::factory()->create();
        $outro = User::factory()->create();

        for ($i = 1; $i <= 5; $i++) {
            $this->entrar($alvo->email, 'senha-errada-123');
        }

        $this->entrar($alvo->email, UserFactory::SENHA)->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->entrar($outro->email, UserFactory::SENHA)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($outro);
    }

    /** O aviso amigável é só do login: o limite de qualquer outra rota continua sendo o 429 de sempre. */
    public function test_o_limite_de_outra_rota_continua_sendo_429(): void
    {
        Route::middleware(['web', 'throttle:1,1'])->get('/_teste/limite', fn () => 'ok');

        $this->get('/_teste/limite')->assertOk();
        $this->get('/_teste/limite')->assertStatus(429);
    }

    public function test_a_tela_de_login_nao_conta_para_o_limite(): void
    {
        $user = User::factory()->create();

        for ($i = 1; $i <= 8; $i++) {
            $this->get('/login')->assertOk();
        }

        $this->entrar($user->email, UserFactory::SENHA)->assertRedirect('/dashboard');
    }

    public function test_o_painel_abre_logado_e_so_leva_os_quatro_campos_do_usuario(): void
    {
        $user = User::factory()->admin()->create(['remember_token' => 'token-secreto']);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('auth.user.id', $user->id)
                ->where('auth.user.name', $user->name)
                ->where('auth.user.email', $user->email)
                ->where('auth.user.role', 'admin')
                ->has('auth.user', 4));
    }

    public function test_quem_ja_entrou_nao_ve_a_tela_de_login(): void
    {
        $this->actingAs(User::factory()->create())->get('/login')->assertRedirect('/dashboard');
    }

    public function test_sair_encerra_a_sessao(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_os_campos_vazios_pedem_e_mail_e_senha_em_portugues(): void
    {
        $this->from('/login')->post('/login', [])
            ->assertRedirect('/login')
            ->assertSessionHasErrors([
                'email' => 'O campo e-mail é obrigatório.',
                'password' => 'O campo senha é obrigatório.',
            ]);
    }

    public function test_o_idioma_do_painel_e_portugues_do_brasil(): void
    {
        $this->assertSame('pt_BR', app()->getLocale());
        $this->assertSame(self::FALHA, __('auth.failed'));
        $this->assertSame('O campo nome é obrigatório.', __('validation.required', ['attribute' => __('validation.attributes.name')]));
    }
}
