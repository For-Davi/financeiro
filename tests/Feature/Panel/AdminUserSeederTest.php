<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

/**
 * F6-02: `AdminUserSeeder`, o primeiro administrador do painel.
 *
 * 🔒 Os dados vêm só da config (que vem do .env): o e-mail e a senha usados aqui são fictícios, definidos pelo teste.
 */
class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->definir('Ana Admin', 'Ana.Admin@Example.com', UserFactory::SENHA);
    }

    private function definir(string $nome, string $email, string $senha): void
    {
        config()->set('financeiro.panel.admin', ['name' => $nome, 'email' => $email, 'password' => $senha]);
    }

    private function semear(): void
    {
        $this->seed(AdminUserSeeder::class);
    }

    public function test_cria_o_administrador_ativo_com_a_senha_em_hash(): void
    {
        $this->semear();

        $this->assertSame(1, User::query()->count());

        $admin = User::query()->firstOrFail();

        $this->assertSame('Ana Admin', $admin->name);
        $this->assertSame('ana.admin@example.com', $admin->email);
        $this->assertSame(Role::Admin, $admin->role);
        $this->assertFalse($admin->isDisabled());
        $this->assertNotSame(UserFactory::SENHA, $admin->password);
        $this->assertTrue(Hash::check(UserFactory::SENHA, $admin->password));
    }

    public function test_quem_o_seeder_criou_consegue_entrar_pelo_login(): void
    {
        $this->semear();

        $this->from('/login')
            ->post('/login', ['email' => 'ana.admin@example.com', 'password' => UserFactory::SENHA])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs(User::query()->firstOrFail());
    }

    public function test_rodar_duas_vezes_nao_duplica_e_nao_muda_a_senha(): void
    {
        $this->semear();

        $outraSenha = 'outra-senha-bem-forte-9';
        User::query()->firstOrFail()->forceFill(['password' => $outraSenha])->save();

        // O .env mudou de senha, e o e-mail veio com outra caixa: ainda é a mesma conta.
        $this->definir('Outro Nome', 'ANA.ADMIN@example.com', 'terceira-senha-forte-7');
        $this->semear();

        $this->assertSame(1, User::query()->count());

        $admin = User::query()->firstOrFail();

        $this->assertSame('Ana Admin', $admin->name);
        $this->assertTrue(Hash::check($outraSenha, $admin->password));
        $this->assertFalse(Hash::check('terceira-senha-forte-7', $admin->password));
    }

    /**
     * Depois da primeira vez o dono apaga a senha do .env (o aviso pede): rodar o seeder de novo não pode falhar.
     */
    public function test_conta_que_ja_existe_nao_exige_a_senha_no_env(): void
    {
        $this->semear();

        $this->definir('Ana Admin', 'ana.admin@example.com', '');
        $this->semear();

        $this->assertSame(1, User::query()->count());
    }

    public function test_nao_muda_o_papel_nem_reativa_uma_conta_existente_e_avisa(): void
    {
        User::factory()->viewer()->disabled()->create(['email' => 'ana.admin@example.com']);

        $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
            ->expectsOutputToContain('nada foi alterado')
            ->expectsOutputToContain('desativada')
            ->assertSuccessful();

        $user = User::query()->firstOrFail();

        $this->assertSame(Role::Viewer, $user->role);
        $this->assertTrue($user->isDisabled());
        $this->assertSame(1, User::query()->count());
    }

    public function test_avisa_quando_a_conta_existente_nao_e_de_administrador(): void
    {
        User::factory()->viewer()->create(['email' => 'ana.admin@example.com']);

        $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
            ->expectsOutputToContain('não é de administrador')
            ->assertSuccessful();

        $this->assertSame(Role::Viewer, User::query()->firstOrFail()->role);
    }

    public function test_conta_admin_ativa_que_ja_existe_nao_gera_aviso(): void
    {
        User::factory()->admin()->create(['email' => 'ana.admin@example.com']);

        $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
            ->expectsOutputToContain('nada foi alterado')
            ->doesntExpectOutputToContain('Atenção')
            ->assertSuccessful();
    }

    public function test_a_saida_confirma_a_criacao_sem_mostrar_a_senha(): void
    {
        $this->artisan('db:seed', ['--class' => AdminUserSeeder::class])
            ->expectsOutputToContain('Administrador criado')
            ->doesntExpectOutputToContain(UserFactory::SENHA)
            ->assertSuccessful();
    }

    public function test_sem_e_mail_nao_cria_ninguem_e_diz_qual_campo_faltou(): void
    {
        $this->definir('Ana Admin', '', UserFactory::SENHA);

        $mensagem = $this->erroAoSemear();

        $this->assertStringContainsString('FINANCEIRO_ADMIN_EMAIL', $mensagem);
        $this->assertSame(0, User::query()->count());
    }

    public function test_sem_senha_nao_cria_ninguem_e_diz_qual_campo_faltou(): void
    {
        $this->definir('Ana Admin', 'ana.admin@example.com', '');

        $mensagem = $this->erroAoSemear();

        $this->assertStringContainsString('FINANCEIRO_ADMIN_PASSWORD', $mensagem);
        $this->assertSame(0, User::query()->count());
    }

    public function test_e_mail_invalido_nao_cria_ninguem(): void
    {
        $this->definir('Ana Admin', 'isto-nao-e-um-email', UserFactory::SENHA);

        $this->assertStringContainsString('FINANCEIRO_ADMIN_EMAIL', $this->erroAoSemear());
        $this->assertSame(0, User::query()->count());
    }

    public function test_nome_vazio_nao_cria_ninguem(): void
    {
        $this->definir('   ', 'ana.admin@example.com', UserFactory::SENHA);

        $this->assertStringContainsString('FINANCEIRO_ADMIN_NAME', $this->erroAoSemear());
        $this->assertSame(0, User::query()->count());
    }

    /** A coluna cabe 255 caracteres: acima disso o erro tem de ser nosso, claro, e não o do banco. */
    public function test_nome_com_mais_de_255_caracteres_e_recusado(): void
    {
        $this->definir(str_repeat('a', 256), 'ana.admin@example.com', UserFactory::SENHA);

        $this->assertStringContainsString('FINANCEIRO_ADMIN_NAME', $this->erroAoSemear());
        $this->assertSame(0, User::query()->count());
    }

    /**
     * 🔒 Senha fraca não vira conta de administrador, e o erro nunca repete a senha (nem em parte):
     * ele vai para a tela e, às vezes, para o log.
     */
    public function test_senha_fraca_nao_cria_ninguem_e_o_erro_nao_mostra_a_senha(): void
    {
        foreach (['abc123' => 'curta', 'somente-letras-no-total' => 'sem número'] as $senha => $motivo) {
            $this->definir('Ana Admin', 'ana.admin@example.com', $senha);

            $mensagem = $this->erroAoSemear();

            $this->assertStringContainsString('FINANCEIRO_ADMIN_PASSWORD', $mensagem, "Senha {$motivo}");
            $this->assertStringNotContainsString($senha, $mensagem, 'O erro não pode repetir a senha.');
            $this->assertSame(0, User::query()->count(), "Senha {$motivo}");
        }
    }

    public function test_senha_so_com_numeros_e_recusada(): void
    {
        $this->definir('Ana Admin', 'ana.admin@example.com', '123456789012345');

        $this->assertStringContainsString('FINANCEIRO_ADMIN_PASSWORD', $this->erroAoSemear());
        $this->assertSame(0, User::query()->count());
    }

    public function test_senha_de_doze_caracteres_com_letra_e_numero_e_aceita(): void
    {
        $this->definir('Ana Admin', 'ana.admin@example.com', 'abcdefghij12');

        $this->semear();

        $this->assertSame(1, User::query()->count());
    }

    public function test_senha_de_onze_caracteres_e_recusada(): void
    {
        $this->definir('Ana Admin', 'ana.admin@example.com', 'abcdefghi12');

        $this->assertStringContainsString('FINANCEIRO_ADMIN_PASSWORD', $this->erroAoSemear());
        $this->assertSame(0, User::query()->count());
    }

    /** O administrador do painel só nasce se alguém pedir: o `db:seed` comum não cria conta nenhuma. */
    public function test_o_seeder_geral_nao_cria_o_administrador(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, User::query()->count());
    }

    public function test_o_env_example_traz_as_chaves_do_administrador_vazias(): void
    {
        $exemplo = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^FINANCEIRO_ADMIN_EMAIL=$/m', $exemplo);
        $this->assertMatchesRegularExpression('/^FINANCEIRO_ADMIN_PASSWORD=$/m', $exemplo);
    }

    /** Roda o seeder esperando o erro e devolve a mensagem. */
    private function erroAoSemear(): string
    {
        try {
            (new AdminUserSeeder)->run();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('O seeder devia ter recusado os dados.');
    }
}
