<?php

namespace Tests\Feature\Panel;

use App\Domain\Enums\Role;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * F6-02: a tabela `users` e o model `User` (quem entra no painel).
 */
class UserModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_tabela_users_tem_as_colunas_do_painel_e_nenhuma_de_verificacao_de_email(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'id', 'name', 'email', 'password', 'role', 'disabled_at', 'remember_token', 'created_at', 'updated_at',
        ]));

        // A verificação de e-mail está desligada: quem cria a conta é o administrador.
        $this->assertFalse(Schema::hasColumn('users', 'email_verified_at'));
    }

    public function test_o_email_e_unico_no_banco(): void
    {
        $unico = collect(Schema::getIndexes('users'))
            ->contains(fn (array $indice) => $indice['columns'] === ['email'] && $indice['unique'] === true);

        $this->assertTrue($unico, 'Devia haver um índice único em users.email.');
    }

    public function test_email_com_outra_caixa_e_a_mesma_conta(): void
    {
        User::factory()->create(['email' => 'Ana@Example.com']);

        $this->expectException(UniqueConstraintViolationException::class);

        User::factory()->create(['email' => 'ana@example.com']);
    }

    public function test_o_email_e_gravado_sem_espacos_e_em_minusculas(): void
    {
        $user = User::factory()->create(['email' => '  Ana.Silva@Example.COM ']);

        $this->assertSame('ana.silva@example.com', $user->email);
        $this->assertSame('ana.silva@example.com', DB::table('users')->value('email'));
    }

    public function test_sem_papel_informado_vale_o_menor_poder(): void
    {
        // Pelo model (o padrão do model) e direto no banco (o padrão da coluna).
        $this->assertSame(Role::Viewer, (new User)->role);

        DB::table('users')->insert([
            'name' => 'Sem papel',
            'email' => 'sem.papel@example.com',
            'password' => 'x',
        ]);

        $this->assertSame(Role::Viewer, User::query()->where('email', 'sem.papel@example.com')->firstOrFail()->role);
    }

    public function test_o_banco_so_aceita_os_dois_papeis(): void
    {
        $this->expectException(QueryException::class);

        DB::table('users')->insert([
            'name' => 'Papel inventado',
            'email' => 'papel@example.com',
            'password' => 'x',
            'role' => 'root',
        ]);
    }

    /**
     * 🔒 Papel e desativação não entram por preenchimento em massa: um `create($request->all())`
     * esquecido não vira escalada de privilégio.
     */
    public function test_papel_e_desativacao_nao_entram_por_preenchimento_em_massa(): void
    {
        $user = User::create([
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'password' => UserFactory::SENHA,
            'role' => 'admin',
            'disabled_at' => now(),
        ]);

        $user->refresh();

        $this->assertSame(Role::Viewer, $user->role);
        $this->assertNull($user->disabled_at);

        $user->fill(['role' => 'admin'])->save();

        $this->assertSame(Role::Viewer, $user->refresh()->role);
    }

    public function test_o_papel_vira_enum_e_a_desativacao_vira_data(): void
    {
        $admin = User::factory()->admin()->create();
        $desativado = User::factory()->viewer()->disabled()->create();

        $this->assertSame(Role::Admin, $admin->refresh()->role);
        $this->assertTrue($admin->isAdmin());
        $this->assertFalse($admin->isDisabled());

        $this->assertSame(Role::Viewer, $desativado->refresh()->role);
        $this->assertFalse($desativado->isAdmin());
        $this->assertTrue($desativado->isDisabled());
        $this->assertInstanceOf(CarbonInterface::class, $desativado->disabled_at);
    }

    public function test_o_escopo_active_traz_so_quem_nao_foi_desativado(): void
    {
        $ativo = User::factory()->create();
        User::factory()->disabled()->create();

        $this->assertSame([$ativo->id], User::query()->active()->pluck('id')->all());
    }

    public function test_a_senha_e_gravada_com_hash(): void
    {
        $user = User::factory()->create(['password' => UserFactory::SENHA]);

        $this->assertNotSame(UserFactory::SENHA, $user->password);
        $this->assertNotSame(UserFactory::SENHA, DB::table('users')->value('password'));
        $this->assertTrue(Hash::check(UserFactory::SENHA, $user->password));
    }

    public function test_senha_e_token_de_lembrar_nao_saem_na_serializacao(): void
    {
        $user = User::factory()->create(['remember_token' => 'token-secreto']);

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
        $this->assertStringNotContainsString('token-secreto', $user->toJson());
    }
}
