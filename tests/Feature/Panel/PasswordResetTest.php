<?php

namespace Tests\Feature\Panel;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Panel\Concerns\LeErrosDaSessao;
use Tests\TestCase;

/**
 * F6-03: redefinição de senha por e-mail.
 *
 * O que está provado: o link vai por e-mail (em português, vale 60 minutos e só serve uma vez); a tela de "esqueci a
 * senha" dá SEMPRE a mesma resposta (e-mail com conta, sem conta, de conta desativada, ou pedido repetido cedo
 * demais), e a tela de senha nova dá sempre a mesma mensagem para link errado, vencido ou de outro e-mail; a senha
 * nova segue a política do painel; quem redefine perde as sessões abertas; cada IP tem 5 pedidos e 5 redefinições
 * por minuto; o envio do e-mail fica para depois da resposta.
 */
class PasswordResetTest extends TestCase
{
    use LeErrosDaSessao;
    use RefreshDatabase;

    private const SENHA_NOVA = 'Nova-senha-segura-42';

    protected function setUp(): void
    {
        parent::setUp();

        // Sem `npm run build` os testes não têm manifest do Vite.
        $this->withoutVite();
    }

    private function usuario(): User
    {
        return User::factory()->create(['email' => 'ana.silva@example.com']);
    }

    /** Pede o link como o navegador pede e, como o envio fica para depois da resposta, deixa esse "depois" acontecer. */
    private function pedirLink(string $email): TestResponse
    {
        $resposta = $this->from('/forgot-password')->post('/forgot-password', ['email' => $email]);

        app(DeferredCallbackCollection::class)->invoke();

        return $resposta;
    }

    private function redefinir(string $email, string $token, string $senha, ?string $confirmacao = null): TestResponse
    {
        return $this->from("/reset-password/{$token}")->post('/reset-password', [
            'token' => $token,
            'email' => $email,
            'password' => $senha,
            'password_confirmation' => $confirmacao ?? $senha,
        ]);
    }

    /** A única resposta que o "esqueci a senha" dá para um e-mail bem escrito. */
    private function assertRespostaNeutra(TestResponse $resposta): void
    {
        $resposta->assertRedirect('/forgot-password')
            ->assertSessionHas('status', __('passwords.sent'))
            ->assertSessionHasNoErrors();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Pedir o link
    // ---------------------------------------------------------------------------------------------------------------

    public function test_pedir_o_link_manda_o_e_mail_e_guarda_so_o_hash_do_token(): void
    {
        Notification::fake();
        $user = $this->usuario();

        $this->assertRespostaNeutra($this->pedirLink($user->email));

        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertCount(1);

        $token = Notification::sent($user, ResetPassword::class)->first()->token;
        $linha = DB::table('password_reset_tokens')->where('email', $user->email)->first();

        $this->assertNotNull($linha);
        $this->assertNotSame($token, $linha->token, 'O token não pode ficar em texto no banco.');
        $this->assertTrue(Hash::check($token, $linha->token));
    }

    public function test_o_e_mail_com_outra_caixa_e_com_espacos_acha_a_conta(): void
    {
        Notification::fake();
        $user = $this->usuario();

        $this->assertRespostaNeutra($this->pedirLink('  ANA.Silva@Example.com '));

        Notification::assertSentTo($user, ResetPassword::class);
    }

    /**
     * 🔒 E-mail sem conta: a mesma resposta de quem tem, nada enviado, nenhum token gravado.
     */
    public function test_e_mail_sem_conta_recebe_a_mesma_resposta_e_nada_e_enviado(): void
    {
        Notification::fake();
        $this->usuario();

        $this->assertRespostaNeutra($this->pedirLink('ninguem@example.com'));

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_resposta_de_quem_tem_conta_e_igual_a_de_quem_nao_tem(): void
    {
        Notification::fake();
        $user = $this->usuario();

        $comConta = $this->pedirLink($user->email);
        $semConta = $this->pedirLink('ninguem@example.com');

        $this->assertSame($comConta->getStatusCode(), $semConta->getStatusCode());
        $this->assertSame($comConta->headers->get('Location'), $semConta->headers->get('Location'));
    }

    /**
     * 🔒 Conta desativada não recebe link, e a tela responde como para qualquer outro e-mail.
     */
    public function test_conta_desativada_recebe_a_mesma_resposta_e_nenhum_e_mail(): void
    {
        Notification::fake();
        $user = User::factory()->disabled()->create(['email' => 'ana.silva@example.com']);

        $this->assertRespostaNeutra($this->pedirLink($user->email));

        Notification::assertNothingSent();
    }

    /**
     * 🔒 O "aguarde" do broker (pedido repetido antes de 60 segundos) só existiria para quem tem conta: a tela não o
     * mostra, responde igual, e só um e-mail sai.
     */
    public function test_pedir_de_novo_antes_de_60_segundos_responde_igual_e_so_manda_um_e_mail(): void
    {
        // Relógio congelado: a margem de 1 segundo (60 do broker x 61 da viagem) não pode depender do relógio real.
        // Este teste e o do 6º pedido falharam uma vez cada e passaram ao repetir; a causa provável (não provada) é
        // um salto do relógio do WSL2 no meio do teste.
        $this->freezeSecond();
        Notification::fake();
        $user = $this->usuario();

        $this->assertRespostaNeutra($this->pedirLink($user->email));
        $this->assertRespostaNeutra($this->pedirLink($user->email));
        Notification::assertSentToTimes($user, ResetPassword::class, 1);

        $this->travel(61)->seconds();

        $this->assertRespostaNeutra($this->pedirLink($user->email));
        Notification::assertSentToTimes($user, ResetPassword::class, 2);
    }

    public function test_e_mail_mal_escrito_e_e_mail_vazio_continuam_sendo_erro_de_validacao(): void
    {
        Notification::fake();

        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'isso-nao-e-um-e-mail'])
            ->assertRedirect('/forgot-password')
            ->assertSessionHasErrors('email');

        $this->from('/forgot-password')->post('/forgot-password', ['email' => ''])
            ->assertSessionHasErrors('email');

        Notification::assertNothingSent();
    }

    /** Quem pede em JSON (sem tela) recebe a mesma frase, com e sem conta: o ramo JSON não é um caminho de vazamento. */
    public function test_a_resposta_em_json_tambem_e_neutra(): void
    {
        Notification::fake();
        $user = $this->usuario();

        $this->postJson('/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => __('passwords.sent')]);

        $this->postJson('/forgot-password', ['email' => 'ninguem@example.com'])
            ->assertOk()
            ->assertExactJson(['message' => __('passwords.sent')]);
    }

    public function test_a_tabela_de_tokens_tem_uma_linha_por_e_mail(): void
    {
        $this->assertSame(['email', 'token', 'created_at'], Schema::getColumnListing('password_reset_tokens'));

        $primaria = collect(Schema::getIndexes('password_reset_tokens'))->firstWhere('primary', true);

        $this->assertSame(['email'], $primaria['columns'] ?? null);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // O envio
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * 🔒 O e-mail só sai DEPOIS de a resposta ir embora: um SMTP lento (ou com erro) não pode aparecer só para quem tem
     * conta.
     */
    public function test_o_envio_fica_para_depois_da_resposta(): void
    {
        Notification::fake();
        $user = $this->usuario();

        $user->sendPasswordResetNotification('token-de-teste');

        Notification::assertNothingSent();

        app(DeferredCallbackCollection::class)->invoke();

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_erro_no_envio_nao_aparece_na_tela_e_vai_para_o_relatorio_de_erros(): void
    {
        Exceptions::fake();
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('smtp fora do ar'));
        $user = $this->usuario();

        $this->assertRespostaNeutra($this->pedirLink($user->email));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'smtp fora do ar');
    }

    public function test_o_e_mail_sai_em_portugues_e_leva_o_link_da_senha_nova(): void
    {
        $user = $this->usuario();

        $email = (new ResetPassword('token-de-teste'))->toMail($user);
        // O conversor de CSS do e-mail pode devolver letras acentuadas como entidades (`&aacute;`).
        $html = html_entity_decode((string) $email->render(), ENT_QUOTES | ENT_HTML5);

        $this->assertSame('Redefina a sua senha', $email->subject);

        foreach ([
            'Olá!',
            'Redefinir senha',
            'vale por 60 minutos',
            'ignore este e-mail',
            'Atenciosamente,',
            'copie o endereço abaixo',
            'Todos os direitos reservados.',
        ] as $trecho) {
            $this->assertStringContainsString($trecho, $html);
        }

        $this->assertStringContainsString('/reset-password/token-de-teste?email='.rawurlencode($user->email), $html);
    }

    /**
     * Compara o e-mail em português com o mesmo e-mail em inglês: toda linha visível que não mudou (fora o nome do app e
     * o endereço do link) é frase sem tradução. Pega também o texto novo que uma versão futura do Laravel trouxer.
     */
    public function test_nenhuma_frase_do_e_mail_ficou_em_ingles(): void
    {
        $user = $this->usuario();

        $iguais = array_intersect($this->linhasDoEmail('pt_BR', $user), $this->linhasDoEmail('en', $user));
        $iguais = array_filter($iguais, fn (string $linha) => ! str_contains($linha, config('app.name'))
            && ! str_contains($linha, 'reset-password'));

        $this->assertSame([], array_values($iguais), 'Frases do e-mail sem tradução em lang/pt_BR.json.');
    }

    /** @return list<string> assunto e linhas de texto do e-mail, sem o CSS */
    private function linhasDoEmail(string $idioma, User $user): array
    {
        app()->setLocale($idioma);

        $email = (new ResetPassword('token-de-teste'))->toMail($user);
        $html = preg_replace('#<(style|head)\b.*?</\1>#si', '', (string) $email->render());
        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        $linhas = array_map('trim', preg_split('/\R/', $texto));

        return array_values(array_unique(array_filter([$email->subject, ...$linhas])));
    }

    public function test_o_link_vale_60_minutos_e_o_reenvio_espera_60_segundos(): void
    {
        $this->assertSame(60, config('auth.passwords.users.expire'));
        $this->assertSame(60, config('auth.passwords.users.throttle'));
        $this->assertSame('password_reset_tokens', config('auth.passwords.users.table'));
        $this->assertSame('users', config('fortify.passwords'));
    }

    public function test_o_env_exemplo_usa_o_mailer_log_e_nao_traz_credenciais_de_e_mail(): void
    {
        $exemplo = file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^MAIL_MAILER=log$/m', $exemplo);

        foreach (['MAIL_USERNAME', 'MAIL_PASSWORD'] as $chave) {
            $this->assertDoesNotMatchRegularExpression("/^{$chave}=.+/m", $exemplo);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Redefinir a senha
    // ---------------------------------------------------------------------------------------------------------------

    public function test_redefinir_com_o_link_certo_troca_a_senha_e_gasta_o_token(): void
    {
        Event::fake([PasswordReset::class]);
        $user = $this->usuario();
        $user->forceFill(['remember_token' => 'token-de-lembrar-antigo'])->save();
        $token = Password::createToken($user);

        $this->redefinir($user->email, $token, self::SENHA_NOVA)
            ->assertRedirect('/login')
            ->assertSessionHas('status', __('passwords.reset'))
            ->assertSessionHasNoErrors();

        $user->refresh();

        $this->assertTrue(Hash::check(self::SENHA_NOVA, $user->password));
        $this->assertFalse(Hash::check(UserFactory::SENHA, $user->password));
        $this->assertNotSame('token-de-lembrar-antigo', $user->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        Event::assertDispatched(PasswordReset::class, fn (PasswordReset $evento) => $evento->user->getAuthIdentifier() === $user->id);
        $this->assertGuest();
    }

    public function test_depois_de_redefinir_entra_com_a_senha_nova_e_nao_com_a_antiga(): void
    {
        $user = $this->usuario();

        $this->redefinir($user->email, Password::createToken($user), self::SENHA_NOVA)->assertRedirect('/login');

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => UserFactory::SENHA])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => $user->email, 'password' => self::SENHA_NOVA])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_o_link_so_serve_uma_vez(): void
    {
        $user = $this->usuario();
        $token = Password::createToken($user);

        $this->redefinir($user->email, $token, self::SENHA_NOVA)->assertRedirect('/login');

        $this->redefinir($user->email, $token, 'Outra-senha-forte-77')
            ->assertSessionHasErrors(['email' => __('passwords.token')]);

        $this->assertTrue(Hash::check(self::SENHA_NOVA, $user->fresh()->password));
    }

    public function test_o_link_ainda_vale_aos_59_minutos(): void
    {
        $user = $this->usuario();
        $token = Password::createToken($user);

        $this->travel(59)->minutes();

        $this->redefinir($user->email, $token, self::SENHA_NOVA)->assertRedirect('/login');
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function senhasForaDaPolitica(): array
    {
        return [
            'curta (11 caracteres)' => ['Abcdefghi12', null],
            'sem número' => ['SomenteLetrasAqui', null],
            'sem letra' => ['123456789012', null],
            'vazia' => ['', null],
            'confirmação diferente' => [self::SENHA_NOVA, 'Nova-senha-segura-43'],
        ];
    }

    /**
     * 🔒 Senha fora da política (12+, com letra e número, confirmada) é recusada; o link continua valendo, a senha antiga
     * continua a mesma e as sessões abertas não são derrubadas.
     */
    #[DataProvider('senhasForaDaPolitica')]
    public function test_senha_fora_da_politica_e_recusada_e_o_link_continua_valendo(string $senha, ?string $confirmacao): void
    {
        $user = $this->usuario();
        $token = Password::createToken($user);
        DB::table('sessions')->insert(['id' => 'a1', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->redefinir($user->email, $token, $senha, $confirmacao)->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check(UserFactory::SENHA, $user->fresh()->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('sessions', ['id' => 'a1']);

        // O mesmo link serve para uma senha boa.
        $this->redefinir($user->email, $token, self::SENHA_NOVA)->assertRedirect('/login');
    }

    /** @return array<string, array{0: string}> */
    public static function linksInvalidos(): array
    {
        return [
            'token errado' => ['errado'],
            'e-mail sem conta' => ['sem-conta'],
            'token de outra conta' => ['outra-conta'],
            'token vencido' => ['vencido'],
        ];
    }

    /**
     * 🔒 Link errado, vencido, de outra conta ou de e-mail sem conta: a MESMA mensagem, no mesmo lugar. Nada diz se o
     * e-mail tem conta, e nenhuma senha muda.
     */
    #[DataProvider('linksInvalidos')]
    public function test_link_invalido_da_sempre_a_mesma_resposta_e_nao_troca_a_senha(string $caso): void
    {
        $user = $this->usuario();
        $outra = User::factory()->create(['email' => 'beto@example.com']);
        $token = Password::createToken($user);

        [$email, $usado] = match ($caso) {
            'errado' => [$user->email, 'token-que-nunca-existiu'],
            'sem-conta' => ['ninguem@example.com', $token],
            'outra-conta' => [$outra->email, $token],
            'vencido' => [$user->email, $token],
        };

        if ($caso === 'vencido') {
            $this->travel(61)->minutes();
        }

        $this->redefinir($email, $usado, self::SENHA_NOVA)->assertRedirect("/reset-password/{$usado}");

        $this->assertSame(['email' => [__('passwords.token')]], $this->errosDaSessao());
        $this->assertTrue(Hash::check(UserFactory::SENHA, $user->fresh()->password));
        $this->assertTrue(Hash::check(UserFactory::SENHA, $outra->fresh()->password));
    }

    public function test_as_frases_que_nao_podem_denunciar_quem_tem_conta_sao_iguais(): void
    {
        $this->assertSame(trans('passwords.sent', [], 'pt_BR'), trans('passwords.throttled', [], 'pt_BR'));
        $this->assertSame(trans('passwords.token', [], 'pt_BR'), trans('passwords.user', [], 'pt_BR'));
    }

    /**
     * 🔒 Quem foi desativado entre pedir o link e usá-lo não redefine, com a mensagem de link inválido.
     */
    public function test_conta_desativada_depois_de_pedir_o_link_nao_redefine(): void
    {
        $user = $this->usuario();
        $token = Password::createToken($user);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->redefinir($user->email, $token, self::SENHA_NOVA)
            ->assertSessionHasErrors(['email' => __('passwords.token')]);

        $this->assertTrue(Hash::check(UserFactory::SENHA, $user->fresh()->password));
    }

    /**
     * 🔒 Quem redefine perde as sessões abertas (de qualquer aparelho); as dos outros e as de visitante ficam.
     */
    public function test_redefinir_desconecta_a_pessoa_de_todos_os_aparelhos(): void
    {
        $user = $this->usuario();
        $outra = User::factory()->create();

        foreach ([['a1', $user->id], ['a2', $user->id], ['b1', $outra->id], ['v1', null]] as [$id, $dono]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $dono, 'payload' => '', 'last_activity' => time()]);
        }

        $this->redefinir($user->email, Password::createToken($user), self::SENHA_NOVA)->assertRedirect('/login');

        $this->assertEqualsCanonicalizing(['b1', 'v1'], DB::table('sessions')->pluck('id')->all());
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Limites e telas
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * 🔒 5 pedidos de link por minuto para cada IP; o 6º volta à própria tela com o aviso (não a página crua de 429).
     */
    public function test_o_sexto_pedido_de_link_no_minuto_e_barrado_na_propria_tela(): void
    {
        // Relógio congelado pelo mesmo motivo do teste de "60 segundos" acima (margem de 1 segundo na viagem de 61).
        $this->freezeSecond();
        Notification::fake();
        $user = $this->usuario();

        for ($i = 1; $i <= 5; $i++) {
            $this->assertRespostaNeutra($this->pedirLink($user->email));
        }

        $this->pedirLink($user->email)->assertRedirect('/forgot-password')->assertSessionHasErrors('email');

        $this->assertMatchesRegularExpression(
            '/^Muitos pedidos seguidos\. Tente de novo em \d+ segundos\.$/',
            $this->errosDaSessao()['email'][0],
        );

        $this->travel(61)->seconds();

        $this->assertRespostaNeutra($this->pedirLink($user->email));
    }

    /**
     * 🔒 A chave do limite é o IP, não o e-mail: trocar de e-mail a cada pedido não escapa dele, e o limite não diz
     * nada sobre quem tem conta.
     */
    public function test_o_limite_e_por_ip_e_trocar_de_e_mail_nao_escapa(): void
    {
        Notification::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->assertRespostaNeutra($this->pedirLink("pessoa{$i}@example.com"));
        }

        $this->pedirLink('outra@example.com')->assertSessionHasErrors('email');

        // Outro IP não é afetado.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);
        $this->assertRespostaNeutra($this->pedirLink('outra@example.com'));
    }

    public function test_a_sexta_gravacao_de_senha_nova_no_minuto_e_barrada_mesmo_com_o_link_certo(): void
    {
        $user = $this->usuario();

        for ($i = 1; $i <= 5; $i++) {
            $this->redefinir($user->email, 'token-errado', self::SENHA_NOVA)
                ->assertSessionHasErrors(['email' => __('passwords.token')]);
        }

        $this->redefinir($user->email, Password::createToken($user), self::SENHA_NOVA)
            ->assertSessionHasErrors('email');

        $this->assertMatchesRegularExpression(
            '/^Muitos pedidos seguidos\. Tente de novo em \d+ segundos\.$/',
            $this->errosDaSessao()['email'][0],
        );
        $this->assertTrue(Hash::check(UserFactory::SENHA, $user->fresh()->password));
    }

    public function test_o_limitador_so_vale_para_as_duas_rotas_de_senha(): void
    {
        $limitador = RateLimiter::limiter('password-reset');
        $this->assertNotNull($limitador);

        $pedido = function (?string $rota, string $ip = '10.0.0.1') {
            $request = Request::create('/qualquer', 'POST', server: ['REMOTE_ADDR' => $ip]);

            if ($rota !== null) {
                $request->setRouteResolver(fn () => Route::getRoutes()->getByName($rota));
            }

            return $request;
        };

        foreach (['password.email', 'password.update'] as $rota) {
            $limite = $limitador($pedido($rota));

            $this->assertInstanceOf(Limit::class, $limite);
            $this->assertSame(5, $limite->maxAttempts);
            $this->assertSame(60, $limite->decaySeconds);
            $this->assertNotSame($limite->key, $limitador($pedido($rota, '10.0.0.2'))->key, 'A chave tem de depender do IP.');
        }

        $this->assertNotSame(
            $limitador($pedido('password.email'))->key,
            $limitador($pedido('password.update'))->key,
            'Pedir o link e gravar a senha nova têm contagens separadas.',
        );

        foreach (['login', 'login.store', 'logout', 'password.request', 'password.reset', null] as $outra) {
            $this->assertInstanceOf(Unlimited::class, $limitador($pedido($outra)), 'Só as duas rotas de senha são limitadas.');
        }
    }

    public function test_abrir_as_telas_de_senha_nao_conta_para_o_limite(): void
    {
        Notification::fake();
        $user = $this->usuario();

        for ($i = 1; $i <= 8; $i++) {
            $this->get('/forgot-password')->assertOk();
            $this->get('/reset-password/token-de-teste')->assertOk();
        }

        $this->assertRespostaNeutra($this->pedirLink($user->email));
    }

    public function test_quem_ja_entrou_nao_ve_nem_usa_as_telas_de_senha(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/forgot-password')->assertRedirect('/dashboard');
        $this->get('/reset-password/token-de-teste')->assertRedirect('/dashboard');
        $this->post('/forgot-password', ['email' => 'ana.silva@example.com'])->assertRedirect('/dashboard');
    }
}
