<?php

namespace Tests\Feature\Panel;

use App\Actions\Users\UpdateUser;
use App\Domain\Enums\Role;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use LogicException;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Panel\Concerns\LeErrosDaSessao;
use Tests\TestCase;

/**
 * F6-04: o administrador cria, edita, desativa e reativa contas pela tela de usuários (as rotas, o 403 do
 * visualizador e a lista: `UsersScreenTest`; as regras de dentro das ações, de perto: `UserActionsTest`).
 */
class UserManagementTest extends TestCase
{
    use LeErrosDaSessao;
    use RefreshDatabase;

    private const SENHA = 'Outra-senha-forte-77';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** @param array<string, mixed> $troca */
    private function dados(array $troca = []): array
    {
        return [
            'name' => 'Beto Souza',
            'email' => 'beto.souza@example.com',
            'role' => 'viewer',
            'password' => self::SENHA,
            'password_confirmation' => self::SENHA,
            ...$troca,
        ];
    }

    /** Uma linha em `sessions`, como o driver `database` grava (o payload não importa aqui). */
    private function abrirSessao(string $id, ?int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'teste',
            'payload' => 'x',
            'last_activity' => time(),
        ]);
    }

    /** @return list<string> ids das sessões que sobraram, em ordem */
    private function sessoesAbertas(): array
    {
        return DB::table('sessions')->orderBy('id')->pluck('id')->all();
    }

    private function entrarComo(string $email, string $senha): void
    {
        // Sai da conta que o `actingAs` deixou e tenta entrar pela tela de login, como a pessoa faria.
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->post('/login', ['email' => $email, 'password' => $senha]);
    }

    // -------------------------------------------------------------------- criar

    public function test_cria_a_conta_com_a_senha_em_hash_e_avisa_na_tela(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post('/usuarios', $this->dados(['name' => '  Beto Souza  ', 'email' => '  Beto.Souza@Example.COM  ']))
            ->assertRedirect('/usuarios')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Usuário criado.');

        $novo = User::query()->where('email', 'beto.souza@example.com')->firstOrFail();

        $this->assertSame('Beto Souza', $novo->name);
        $this->assertSame(Role::Viewer, $novo->role);
        $this->assertNull($novo->disabled_at);
        $this->assertNotSame(self::SENHA, $novo->password);
        $this->assertTrue(Hash::check(self::SENHA, $novo->password));
        $this->assertSame(2, User::count());
    }

    public function test_cria_um_administrador_quando_o_papel_pedido_e_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/usuarios', $this->dados(['role' => 'admin']))
            ->assertRedirect('/usuarios');

        $this->assertSame(Role::Admin, User::query()->where('email', 'beto.souza@example.com')->firstOrFail()->role);
    }

    /** 🔒 Campo a mais no corpo da requisição não vira dado: a conta nasce ativa e com id próprio. */
    public function test_campos_a_mais_no_corpo_sao_ignorados(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/usuarios', $this->dados([
                'id' => 9999,
                'disabled_at' => now()->toDateTimeString(),
                'remember_token' => 'token-forcado',
                'email_verified_at' => now()->toDateTimeString(),
            ]))
            ->assertRedirect('/usuarios');

        $novo = User::query()->where('email', 'beto.souza@example.com')->firstOrFail();

        $this->assertNotSame(9999, $novo->id);
        $this->assertNull($novo->disabled_at);
        $this->assertNotSame('token-forcado', $novo->remember_token);
    }

    /**
     * E-mail bem formado com exatamente $tamanho caracteres (mínimo 197): local de 64, domínio com três
     * rótulos. O validador conta o ponto junto com o rótulo que vem depois dele, por isso os rótulos
     * seguintes ao primeiro têm no máximo 62 caracteres.
     */
    private static function emailComTamanho(int $tamanho): string
    {
        $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 62).'.'.str_repeat('d', $tamanho - 196).'.com';

        if (strlen($email) !== $tamanho) {
            throw new LogicException("O e-mail de teste deveria ter {$tamanho} caracteres, mas tem ".strlen($email).'.');
        }

        return $email;
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function dadosInvalidosAoCriar(): array
    {
        // E-mails bem formados, mas longos demais: a regra `email` do Laravel já recusa
        // qualquer endereço acima de 254 caracteres (limite do RFC), antes do `max:255`.
        $email255 = self::emailComTamanho(255);
        $email256 = self::emailComTamanho(256);

        return [
            'nome vazio' => [['name' => ''], 'name'],
            'nome com 256 caracteres' => [['name' => str_repeat('n', 256)], 'name'],
            'nome que é uma lista' => [['name' => ['Beto']], 'name'],
            'e-mail vazio' => [['email' => ''], 'email'],
            'e-mail sem arroba' => [['email' => 'beto.souza.example.com'], 'email'],
            'e-mail com 255 caracteres' => [['email' => $email255], 'email'],
            'e-mail com 256 caracteres' => [['email' => $email256], 'email'],
            'papel vazio' => [['role' => ''], 'role'],
            'papel inventado' => [['role' => 'superadmin'], 'role'],
            'senha vazia' => [['password' => '', 'password_confirmation' => ''], 'password'],
            'senha de 11 caracteres' => [['password' => 'abcdefghij1', 'password_confirmation' => 'abcdefghij1'], 'password'],
            'senha sem número' => [['password' => 'apenas-letras-aqui', 'password_confirmation' => 'apenas-letras-aqui'], 'password'],
            'senha sem letra' => [['password' => '123456789012345', 'password_confirmation' => '123456789012345'], 'password'],
            'confirmação diferente' => [['password_confirmation' => 'Outra-senha-forte-78'], 'password'],
            'sem confirmação' => [['password_confirmation' => null], 'password'],
        ];
    }

    /**
     * @param  array<string, mixed>  $troca
     */
    #[DataProvider('dadosInvalidosAoCriar')]
    public function test_dados_invalidos_nao_criam_a_conta(array $troca, string $campo): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from('/usuarios')
            ->post('/usuarios', $this->dados($troca))
            ->assertRedirect('/usuarios')
            ->assertSessionHasErrors($campo);

        $this->assertSame(1, User::count());
    }

    /** @return array<string, array{0: string}> */
    public static function camposObrigatorios(): array
    {
        return ['nome' => ['name'], 'e-mail' => ['email'], 'papel' => ['role'], 'senha' => ['password']];
    }

    /** Campo que nem veio no corpo (não só vazio): sem o `required` ele passaria e a gravação daria erro 500. */
    #[DataProvider('camposObrigatorios')]
    public function test_campo_que_nem_veio_e_recusado_na_criacao(string $campo): void
    {
        $dados = $this->dados();
        unset($dados[$campo]);

        $this->actingAs(User::factory()->admin()->create())
            ->from('/usuarios')
            ->post('/usuarios', $dados)
            ->assertRedirect('/usuarios')
            ->assertSessionHasErrors($campo);

        $this->assertSame(1, User::count());
    }

    /** @return array<string, array{0: class-string<FormRequest>}> */
    public static function pedidosDeUsuario(): array
    {
        return ['criar' => [StoreUserRequest::class], 'editar' => [UpdateUserRequest::class]];
    }

    /**
     * Pela tela, o `TrimStrings` e o model já deixam o e-mail certo no banco. O pedido também o entrega limpo e em
     * minúsculas para quem o usar sem esse middleware; por isso ele é validado aqui direto.
     *
     * @param  class-string<FormRequest>  $classe
     */
    #[DataProvider('pedidosDeUsuario')]
    public function test_o_pedido_entrega_o_e_mail_sem_espacos_e_em_minusculas(string $classe): void
    {
        $pedido = $classe::create('/usuarios', 'POST', $this->dados(['email' => '  Beto.SOUZA@Example.com ']));
        $pedido->setContainer($this->app)->setRedirector($this->app['redirect']);

        $pedido->validateResolved();

        $this->assertSame('beto.souza@example.com', $pedido->validated('email'));
    }

    public function test_os_limites_de_tamanho_aceitam_o_maximo_exato(): void
    {
        // 254 caracteres: o máximo que a regra `email` aceita.
        $email254 = self::emailComTamanho(254);

        $this->actingAs(User::factory()->admin()->create())
            ->post('/usuarios', $this->dados([
                'name' => str_repeat('n', 255),
                'email' => $email254,
                'password' => 'abcdefghij12',
                'password_confirmation' => 'abcdefghij12',
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect('/usuarios');

        $this->assertSame(2, User::count());
    }

    public function test_e_mail_repetido_e_recusado_mesmo_com_outra_caixa_e_espacos(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);

        foreach (['ana@example.com', 'ANA@Example.com', '  ana@example.com '] as $repetido) {
            $this->actingAs($admin)
                ->from('/usuarios')
                ->post('/usuarios', $this->dados(['email' => $repetido]))
                ->assertSessionHasErrors('email');
        }

        $this->assertSame(1, User::count());
    }

    public function test_a_conta_criada_consegue_entrar_com_a_senha_dada(): void
    {
        $this->actingAs(User::factory()->admin()->create())->post('/usuarios', $this->dados());

        $this->entrarComo('beto.souza@example.com', self::SENHA);

        $this->assertAuthenticatedAs(User::query()->where('email', 'beto.souza@example.com')->firstOrFail());
    }

    // ------------------------------------------------------------------- editar

    /** @return array<string, mixed> */
    private function edicao(array $troca = []): array
    {
        return [
            'name' => 'Nome Novo',
            'email' => 'novo@example.com',
            'role' => 'viewer',
            'password' => '',
            'password_confirmation' => '',
            ...$troca,
        ];
    }

    public function test_edita_nome_email_e_papel_de_outra_conta_e_deixa_a_senha_quando_em_branco(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['name' => 'Antigo', 'email' => 'antigo@example.com']);
        $senhaAntes = $alvo->password;
        $tokenAntes = $alvo->remember_token;

        $this->actingAs($admin)
            ->put("/usuarios/{$alvo->id}", $this->edicao(['role' => 'admin', 'email' => '  Novo@Example.COM ']))
            ->assertRedirect('/usuarios')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Alterações salvas.');

        $alvo->refresh();

        $this->assertSame('Nome Novo', $alvo->name);
        $this->assertSame('novo@example.com', $alvo->email);
        $this->assertSame(Role::Admin, $alvo->role);
        $this->assertSame($senhaAntes, $alvo->password, 'Senha em branco não pode trocar a senha.');
        $this->assertSame($tokenAntes, $alvo->remember_token);
        $this->assertNull($alvo->disabled_at);
    }

    public function test_pode_rebaixar_outro_administrador_quando_ha_mais_de_um(): void
    {
        $admin = User::factory()->admin()->create();
        $outro = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->put("/usuarios/{$outro->id}", $this->edicao(['email' => $outro->email, 'role' => 'viewer']))
            ->assertSessionHasNoErrors();

        $this->assertSame(Role::Viewer, $outro->fresh()->role);
    }

    public function test_manter_o_proprio_e_mail_nao_conta_como_repetido(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        $this->actingAs($admin)
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => 'BETO@example.com', 'name' => 'Beto Novo']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Beto Novo', $alvo->fresh()->name);
    }

    public function test_e_mail_de_outra_conta_e_recusado_na_edicao(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        $this->actingAs($admin)
            ->from('/usuarios')
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => 'ANA@example.com']))
            ->assertSessionHasErrors('email');

        $this->assertSame('beto@example.com', $alvo->fresh()->email);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function dadosInvalidosAoEditar(): array
    {
        return [
            'nome vazio' => [['name' => ''], 'name'],
            'e-mail inválido' => [['email' => 'sem-arroba'], 'email'],
            'papel inventado' => [['role' => 'dono'], 'role'],
            'senha curta' => [['password' => 'Curta123', 'password_confirmation' => 'Curta123'], 'password'],
            'senha sem número' => [['password' => 'apenas-letras-aqui', 'password_confirmation' => 'apenas-letras-aqui'], 'password'],
            'confirmação diferente' => [['password' => self::SENHA, 'password_confirmation' => 'outra'], 'password'],
            'só a confirmação' => [['password' => '', 'password_confirmation' => self::SENHA], 'password'],
        ];
    }

    /**
     * @param  array<string, mixed>  $troca
     */
    #[DataProvider('dadosInvalidosAoEditar')]
    public function test_dados_invalidos_nao_mudam_nada_na_edicao(array $troca, string $campo): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['name' => 'Antigo', 'email' => 'antigo@example.com']);
        $this->abrirSessao('s-alvo', $alvo->id);
        $senhaAntes = $alvo->password;

        $this->actingAs($admin)
            ->from('/usuarios')
            ->put("/usuarios/{$alvo->id}", $this->edicao($troca))
            ->assertRedirect('/usuarios')
            ->assertSessionHasErrors($campo);

        $alvo->refresh();

        $this->assertSame('Antigo', $alvo->name);
        $this->assertSame('antigo@example.com', $alvo->email);
        $this->assertSame(Role::Viewer, $alvo->role);
        $this->assertSame($senhaAntes, $alvo->password);
        $this->assertSame(['s-alvo'], $this->sessoesAbertas());
    }

    public function test_senha_nova_vale_e_desconecta_a_conta_dos_outros_aparelhos(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com', 'remember_token' => 'lembrar-antigo']);
        $outra = User::factory()->viewer()->create();

        $this->abrirSessao('alvo-1', $alvo->id);
        $this->abrirSessao('alvo-2', $alvo->id);
        $this->abrirSessao('outra-1', $outra->id);
        $this->abrirSessao('visitante-1', null);

        $this->actingAs($admin)
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => 'beto@example.com', 'password' => self::SENHA, 'password_confirmation' => self::SENHA]))
            ->assertSessionHasNoErrors();

        $alvo->refresh();

        $this->assertTrue(Hash::check(self::SENHA, $alvo->password));
        $this->assertNotSame('lembrar-antigo', $alvo->remember_token, 'O "manter conectado" antigo tem de morrer junto com a senha.');
        $this->assertSame(['outra-1', 'visitante-1'], $this->sessoesAbertas());

        $this->entrarComo('beto@example.com', self::SENHA);
        $this->assertAuthenticated();
    }

    public function test_a_senha_antiga_para_de_valer_depois_da_troca(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        $this->actingAs($admin)
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => 'beto@example.com', 'password' => self::SENHA, 'password_confirmation' => self::SENHA]));

        $this->entrarComo('beto@example.com', 'senha-forte-de-teste-1');
        $this->assertGuest();
    }

    /** 🔒 Campo a mais no corpo não desativa nem promove ninguém por fora das regras. */
    public function test_campos_a_mais_na_edicao_sao_ignorados(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        $this->actingAs($admin)
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => $alvo->email, 'disabled_at' => now()->toDateTimeString(), 'id' => 9999]));

        $alvo->refresh();

        $this->assertNull($alvo->disabled_at);
        $this->assertNotSame(9999, $alvo->id);
    }

    public function test_editar_a_propria_conta_funciona_com_o_mesmo_papel(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Ana', 'email' => 'ana@example.com']);

        $this->actingAs($admin)
            ->put("/usuarios/{$admin->id}", $this->edicao(['name' => 'Ana Maria', 'email' => 'ana@example.com', 'role' => 'admin']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Ana Maria', $admin->fresh()->name);
        $this->assertSame(Role::Admin, $admin->fresh()->role);
    }

    /** 🔒 Ninguém tira o próprio papel de administrador, nem havendo outro administrador. */
    public function test_nao_tira_o_proprio_papel_de_administrador(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from('/usuarios')
            ->put("/usuarios/{$admin->id}", $this->edicao(['email' => 'ana@example.com', 'role' => 'viewer']))
            ->assertRedirect('/usuarios');

        $this->assertSame(['role' => ['Você não pode tirar o seu próprio papel de administrador. Peça a outro administrador.']], $this->errosDaSessao());
        $this->assertSame(Role::Admin, $admin->fresh()->role);
    }

    public function test_a_unica_administradora_ativa_nao_vira_visualizadora(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        User::factory()->admin()->disabled()->create();

        $this->actingAs($admin)
            ->from('/usuarios')
            ->put("/usuarios/{$admin->id}", $this->edicao(['email' => 'ana@example.com', 'role' => 'viewer']));

        $this->assertSame(['role' => ['Esta é a última conta de administrador ativa. Crie ou reative outro administrador antes.']], $this->errosDaSessao());
        $this->assertSame(Role::Admin, $admin->fresh()->role);
    }

    public function test_editar_conta_que_nao_existe_da_404(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put('/usuarios/99999', $this->edicao())
            ->assertNotFound();
    }

    /**
     * Quem troca a PRÓPRIA senha segue logado neste aparelho; quem tem a senha trocada por outra pessoa perde todos.
     * (O efeito sobre as linhas de `sessions` está em `UserActionsTest`; aqui, que o controller pede a coisa certa.)
     */
    public function test_o_controller_preserva_so_a_sessao_de_quem_troca_a_propria_senha(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        $outro = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        $recebido = [];
        $this->mock(UpdateUser::class, function (MockInterface $mock) use (&$recebido): void {
            $mock->shouldReceive('handle')->twice()->andReturnUsing(function ($actor, $alvo, $dados, $manter) use (&$recebido): void {
                $recebido[] = ['alvo' => $alvo->email, 'manter' => $manter];
            });
        });

        $this->actingAs($admin)->put("/usuarios/{$admin->id}", $this->edicao(['email' => 'ana@example.com', 'role' => 'admin']));
        $idDaSessao = session()->getId();
        $this->put("/usuarios/{$outro->id}", $this->edicao(['email' => 'beto@example.com']));

        $this->assertNotSame('', $idDaSessao);
        $this->assertSame([
            ['alvo' => 'ana@example.com', 'manter' => $idDaSessao],
            ['alvo' => 'beto@example.com', 'manter' => null],
        ], $recebido);
    }

    // ----------------------------------------------------------------- desativar

    public function test_desativa_outra_conta_desconecta_e_avisa(): void
    {
        // Congela no começo do segundo: o MySQL guarda a data sem microssegundos.
        $this->freezeSecond();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['remember_token' => 'lembrar-antigo']);
        $outra = User::factory()->viewer()->create();

        $this->abrirSessao('alvo-1', $alvo->id);
        $this->abrirSessao('alvo-2', $alvo->id);
        $this->abrirSessao('outra-1', $outra->id);
        $this->abrirSessao('visitante-1', null);

        $this->actingAs($admin)
            ->post("/usuarios/{$alvo->id}/desativar")
            ->assertRedirect('/usuarios')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Conta desativada. A pessoa foi desconectada.');

        $alvo->refresh();

        $this->assertTrue($alvo->isDisabled());
        $this->assertEquals(now(), $alvo->disabled_at);
        $this->assertNotSame('lembrar-antigo', $alvo->remember_token);
        $this->assertSame(['outra-1', 'visitante-1'], $this->sessoesAbertas());
        $this->assertFalse($outra->fresh()->isDisabled());
    }

    public function test_conta_desativada_nao_entra_mais(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        $this->actingAs($admin)->post("/usuarios/{$alvo->id}/desativar");

        $this->entrarComo('beto@example.com', 'senha-forte-de-teste-1');

        $this->assertGuest();
    }

    public function test_desativar_conta_ja_desativada_nao_muda_a_data(): void
    {
        $this->freezeSecond();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->disabled()->create();
        $desativadaEm = $alvo->fresh()->disabled_at;

        $this->travel(2)->hours();

        $this->actingAs($admin)->post("/usuarios/{$alvo->id}/desativar")->assertSessionHasNoErrors();

        $this->assertEquals($desativadaEm, $alvo->fresh()->disabled_at);
    }

    public function test_pode_desativar_outro_administrador_quando_ha_mais_de_um(): void
    {
        $admin = User::factory()->admin()->create();
        $outro = User::factory()->admin()->create();

        $this->actingAs($admin)->post("/usuarios/{$outro->id}/desativar")->assertSessionHasNoErrors();

        $this->assertTrue($outro->fresh()->isDisabled());
        $this->assertFalse($admin->fresh()->isDisabled());
    }

    /** 🔒 Ninguém desativa a si mesmo. */
    public function test_nao_desativa_a_propria_conta(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create();
        $this->abrirSessao('minha-sessao', $admin->id);

        $this->actingAs($admin)->from('/usuarios')->post("/usuarios/{$admin->id}/desativar")->assertRedirect('/usuarios');

        $this->assertSame(['user' => ['Você não pode desativar a sua própria conta. Peça a outro administrador.']], $this->errosDaSessao());
        $this->assertFalse($admin->fresh()->isDisabled());
        $this->assertSame(['minha-sessao'], $this->sessoesAbertas());
    }

    /** 🔒 Nem a última conta de administrador ativa (aqui é a própria, a única forma de chegar nela pelo navegador). */
    public function test_nao_desativa_a_ultima_conta_de_administrador(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->viewer()->create();
        User::factory()->admin()->disabled()->create();

        $this->actingAs($admin)->from('/usuarios')->post("/usuarios/{$admin->id}/desativar");

        $this->assertSame(['user' => ['Esta é a última conta de administrador ativa. Crie ou reative outro administrador antes.']], $this->errosDaSessao());
        $this->assertFalse($admin->fresh()->isDisabled());
    }

    public function test_desativar_conta_que_nao_existe_da_404(): void
    {
        $this->actingAs(User::factory()->admin()->create())->post('/usuarios/99999/desativar')->assertNotFound();
    }

    // ------------------------------------------------------------------ reativar

    public function test_reativa_a_conta_e_ela_volta_a_entrar_com_a_mesma_senha_e_o_mesmo_papel(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->disabled()->create(['email' => 'beto@example.com']);
        $senhaAntes = $alvo->password;

        $this->actingAs($admin)
            ->post("/usuarios/{$alvo->id}/reativar")
            ->assertRedirect('/usuarios')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Conta reativada.');

        $alvo->refresh();

        $this->assertFalse($alvo->isDisabled());
        $this->assertSame($senhaAntes, $alvo->password);
        $this->assertSame(Role::Viewer, $alvo->role);

        $this->entrarComo('beto@example.com', 'senha-forte-de-teste-1');
        $this->assertAuthenticated();
    }

    public function test_reativar_conta_ja_ativa_nao_faz_nada_e_nao_registra(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        $this->actingAs($admin)->post("/usuarios/{$alvo->id}/reativar")->assertRedirect('/usuarios');

        Log::shouldNotHaveReceived('info');
        $this->assertFalse($alvo->fresh()->isDisabled());
    }

    public function test_reativar_conta_que_nao_existe_da_404(): void
    {
        $this->actingAs(User::factory()->admin()->create())->post('/usuarios/99999/reativar')->assertNotFound();
    }

    // ------------------------------------------- link de "esqueci a senha" pendente

    private function contaComLink(): array
    {
        $alvo = User::factory()->viewer()->create(['email' => 'antigo@example.com']);

        return [$alvo, Password::createToken($alvo)];
    }

    /** O Laravel não amarra o link à senha: sem apagá-lo, ele ainda trocaria a senha que o administrador definiu. */
    public function test_senha_trocada_pelo_administrador_anula_o_link_pendente(): void
    {
        [$alvo, $link] = $this->contaComLink();
        $outro = User::factory()->viewer()->create();
        $linkDoOutro = Password::createToken($outro);

        $this->actingAs(User::factory()->admin()->create())
            ->put("/usuarios/{$alvo->id}", $this->edicao([
                'email' => 'antigo@example.com',
                'password' => self::SENHA,
                'password_confirmation' => self::SENHA,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertFalse(Password::tokenExists($alvo->fresh(), $link));
        $this->assertTrue(Password::tokenExists($outro, $linkDoOutro));
    }

    public function test_trocar_o_e_mail_anula_o_link_pedido_para_o_endereco_antigo(): void
    {
        [$alvo] = $this->contaComLink();

        $this->actingAs(User::factory()->admin()->create())
            ->put("/usuarios/{$alvo->id}", $this->edicao())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'antigo@example.com']);
    }

    public function test_editar_so_nome_e_papel_mantem_o_link(): void
    {
        [$alvo, $link] = $this->contaComLink();

        // O mesmo e-mail escrito com outra caixa não é troca de e-mail.
        $this->actingAs(User::factory()->admin()->create())
            ->put("/usuarios/{$alvo->id}", $this->edicao(['email' => 'ANTIGO@Example.com', 'role' => 'admin']))
            ->assertSessionHasNoErrors();

        $this->assertTrue(Password::tokenExists($alvo->fresh(), $link));
    }

    public function test_desativar_anula_o_link_pendente_e_reativar_nao_o_traz_de_volta(): void
    {
        [$alvo, $link] = $this->contaComLink();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post("/usuarios/{$alvo->id}/desativar");
        $this->actingAs($admin)->post("/usuarios/{$alvo->id}/reativar");

        $this->assertFalse($alvo->fresh()->isDisabled());
        $this->assertFalse(Password::tokenExists($alvo->fresh(), $link));
    }
}
