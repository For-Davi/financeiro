<?php

namespace Tests\Feature\Panel;

use App\Actions\Users\ActiveAdmins;
use App\Actions\Users\CreateUser;
use App\Actions\Users\DisableUser;
use App\Actions\Users\EnableUser;
use App\Actions\Users\RevokeSessions;
use App\Actions\Users\UpdateUser;
use App\Domain\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * F6-04: as ações de `App\Actions\Users`, chamadas direto (sem passar pela tela). É aqui que se provam as regras que
 * o navegador quase nunca alcança: o administrador "velho" (desativado por outro um instante antes), as travas no
 * banco, o que cada ação grava no log e a limpeza das sessões.
 */
class UserActionsTest extends TestCase
{
    use RefreshDatabase;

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

    /** @return list<string> */
    private function sessoesAbertas(): array
    {
        return DB::table('sessions')->orderBy('id')->pluck('id')->all();
    }

    /** O administrador que o PHP ainda acha ativo, mas o banco já não: outro administrador o desativou há um instante. */
    private function administradorVelho(): User
    {
        $velho = User::factory()->admin()->create();

        User::query()->whereKey($velho->getKey())->update(['disabled_at' => now()]);

        return $velho;
    }

    private function assertDa403(callable $acao): void
    {
        try {
            $acao();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());

            return;
        }

        $this->fail('Devia ter dado 403.');
    }

    /** @return array<string, list<string>> */
    private function errosDe(callable $acao): array
    {
        try {
            $acao();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('Devia ter recusado com erro de validação.');
    }

    // ------------------------------------------------------------ RevokeSessions

    public function test_revogar_apaga_so_as_sessoes_da_conta(): void
    {
        $alvo = User::factory()->create();
        $outra = User::factory()->create();

        $this->abrirSessao('a-1', $alvo->id);
        $this->abrirSessao('a-2', $alvo->id);
        $this->abrirSessao('b-1', $outra->id);
        $this->abrirSessao('v-1', null);

        app(RevokeSessions::class)->handle($alvo);

        $this->assertSame(['b-1', 'v-1'], $this->sessoesAbertas());
    }

    public function test_revogar_poupa_a_sessao_indicada(): void
    {
        $alvo = User::factory()->create();
        $outra = User::factory()->create();

        $this->abrirSessao('a-1', $alvo->id);
        $this->abrirSessao('a-2', $alvo->id);
        $this->abrirSessao('b-1', $outra->id);

        app(RevokeSessions::class)->handle($alvo, 'a-2');

        $this->assertSame(['a-2', 'b-1'], $this->sessoesAbertas());
    }

    // -------------------------------------------------------------- ActiveAdmins

    public function test_a_trava_devolve_so_administradores_ativos_em_ordem_de_id(): void
    {
        $a = User::factory()->admin()->create();
        User::factory()->viewer()->create();
        User::factory()->admin()->disabled()->create();
        $b = User::factory()->admin()->create();

        $travas = [];
        DB::listen(function ($consulta) use (&$travas): void {
            if (str_contains(strtolower($consulta->sql), 'for update')) {
                $travas[] = strtolower($consulta->sql);
            }
        });

        $admins = app(ActiveAdmins::class)->lock();

        $this->assertSame([$a->id, $b->id], $admins->pluck('id')->all());
        $this->assertCount(1, $travas);
        $this->assertStringContainsString('order by `id`', $travas[0]);
    }

    public function test_so_e_a_ultima_quando_e_a_unica_ativa(): void
    {
        $regras = app(ActiveAdmins::class);
        $a = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();
        User::factory()->admin()->disabled()->create();

        $this->assertTrue($regras->isLast($a, $regras->lock()));
        $this->assertFalse($regras->isLast($viewer, $regras->lock()));

        $b = User::factory()->admin()->create();

        $this->assertFalse($regras->isLast($a, $regras->lock()));
        $this->assertFalse($regras->isLast($b, $regras->lock()));

        // Sem nenhuma administradora ativa, ninguém é "a última".
        User::query()->where('role', Role::Admin)->update(['disabled_at' => now()]);

        $this->assertFalse($regras->isLast($a, $regras->lock()));
    }

    public function test_o_ator_tem_de_estar_na_lista_de_administradores_ativos(): void
    {
        $regras = app(ActiveAdmins::class);
        $ativo = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();

        $regras->assertActor($ativo, $regras->lock());

        $this->assertDa403(fn () => $regras->assertActor($viewer, $regras->lock()));
        $this->assertDa403(fn () => $regras->assertActor($this->administradorVelho(), $regras->lock()));
    }

    // --------------------------------------------------------------- DisableUser

    public function test_a_ultima_administradora_tem_mensagem_propria_antes_da_de_a_si_mesma(): void
    {
        $unica = User::factory()->admin()->create();

        $erros = $this->errosDe(fn () => app(DisableUser::class)->handle($unica, $unica));

        $this->assertSame(['user' => [__('users.last_admin')]], $erros);
        $this->assertFalse($unica->fresh()->isDisabled());
    }

    public function test_com_outra_administradora_a_mensagem_e_a_de_a_si_mesma(): void
    {
        $ana = User::factory()->admin()->create();
        User::factory()->admin()->create();

        $erros = $this->errosDe(fn () => app(DisableUser::class)->handle($ana, $ana));

        $this->assertSame(['user' => [__('users.cannot_disable_self')]], $erros);
        $this->assertFalse($ana->fresh()->isDisabled());
    }

    /** 🔒 O administrador "velho" não desativa ninguém: dois administradores que se desativam juntos não passam. */
    public function test_desativar_com_administrador_velho_da_403_e_nada_muda(): void
    {
        $velho = $this->administradorVelho();
        $unicoAtivo = User::factory()->admin()->create();
        $this->abrirSessao('s-1', $unicoAtivo->id);

        $this->assertDa403(fn () => app(DisableUser::class)->handle($velho, $unicoAtivo));

        $this->assertFalse($unicoAtivo->fresh()->isDisabled());
        $this->assertSame(['s-1'], $this->sessoesAbertas());
    }

    public function test_desativar_com_ator_que_ja_nao_e_administrador_da_403(): void
    {
        $viewer = User::factory()->viewer()->create();
        $alvo = User::factory()->viewer()->create();
        User::factory()->admin()->create();

        $this->assertDa403(fn () => app(DisableUser::class)->handle($viewer, $alvo));

        $this->assertFalse($alvo->fresh()->isDisabled());
    }

    public function test_desativar_usa_o_estado_do_banco_e_nao_o_do_model_recebido(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();
        $alvoVelho = User::query()->find($alvo->id);

        // Outra requisição já desativou o alvo: o model em mãos ainda diz "ativo".
        User::query()->whereKey($alvo->id)->update(['disabled_at' => '2020-01-01 00:00:00']);

        app(DisableUser::class)->handle($admin, $alvoVelho);

        $this->assertSame('2020-01-01 00:00:00', $alvo->fresh()->disabled_at->format('Y-m-d H:i:s'), 'Já estava desativada: a data não pode mudar.');
    }

    /**
     * 🔒 A trava vale mais que a conferência: sem `FOR UPDATE` dentro de uma transação, duas desativações simultâneas
     * leriam a mesma lista de administradores e passariam as duas.
     */
    public function test_desativar_trava_as_linhas_dentro_de_uma_transacao(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        $travas = [];
        DB::listen(function ($consulta) use (&$travas): void {
            if (str_contains(strtolower($consulta->sql), 'for update')) {
                $travas[] = ['sql' => strtolower($consulta->sql), 'nivel' => DB::transactionLevel()];
            }
        });

        $base = DB::transactionLevel();

        app(DisableUser::class)->handle($admin, $alvo);

        // Uma trava para a lista de administradores e outra para o alvo, as duas na transação PRÓPRIA da ação.
        $this->assertCount(2, $travas);
        $this->assertSame([$base + 1, $base + 1], array_column($travas, 'nivel'));
        $this->assertStringContainsString('from `users`', $travas[0]['sql']);
        $this->assertStringContainsString('from `users`', $travas[1]['sql']);
    }

    public function test_desativar_registra_so_ids_no_log(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create(['email' => 'ana@example.com']);
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        app(DisableUser::class)->handle($admin, $alvo);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.usuario_desativado'
                && $contexto === ['id' => $alvo->id, 'por' => $admin->id])
            ->once();
    }

    public function test_desativar_conta_ja_desativada_nao_registra_nada(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->disabled()->create();

        app(DisableUser::class)->handle($admin, $alvo);

        Log::shouldNotHaveReceived('info');
    }

    // ---------------------------------------------------------------- UpdateUser

    /** @return array{name: string, email: string, role: string, password?: string|null} */
    private function dadosDeEdicao(array $troca = []): array
    {
        return [
            'name' => 'Nome Novo',
            'email' => 'novo@example.com',
            'role' => 'viewer',
            ...$troca,
        ];
    }

    public function test_editar_com_administrador_velho_da_403_e_nada_muda(): void
    {
        $velho = $this->administradorVelho();
        $alvo = User::factory()->viewer()->create(['name' => 'Antigo']);

        $this->assertDa403(fn () => app(UpdateUser::class)->handle($velho, $alvo, $this->dadosDeEdicao(['role' => 'admin'])));

        $alvo->refresh();
        $this->assertSame('Antigo', $alvo->name);
        $this->assertSame(Role::Viewer, $alvo->role);
    }

    public function test_a_ultima_administradora_tem_mensagem_propria_ao_ser_rebaixada(): void
    {
        $unica = User::factory()->admin()->create(['email' => 'novo@example.com']);

        $erros = $this->errosDe(fn () => app(UpdateUser::class)->handle($unica, $unica, $this->dadosDeEdicao()));

        $this->assertSame(['role' => [__('users.last_admin')]], $erros);
        $this->assertSame(Role::Admin, $unica->fresh()->role);
    }

    public function test_com_outra_administradora_rebaixar_a_si_mesma_da_a_outra_mensagem(): void
    {
        $ana = User::factory()->admin()->create(['email' => 'novo@example.com']);
        User::factory()->admin()->create();

        $erros = $this->errosDe(fn () => app(UpdateUser::class)->handle($ana, $ana, $this->dadosDeEdicao()));

        $this->assertSame(['role' => [__('users.cannot_demote_self')]], $erros);
        $this->assertSame(Role::Admin, $ana->fresh()->role);
    }

    public function test_rebaixar_recusado_nao_grava_nem_o_nome(): void
    {
        $unica = User::factory()->admin()->create(['name' => 'Ana', 'email' => 'ana@example.com']);

        $this->errosDe(fn () => app(UpdateUser::class)->handle($unica, $unica, $this->dadosDeEdicao(['name' => 'Outro nome', 'email' => 'ana@example.com'])));

        $this->assertSame('Ana', $unica->fresh()->name);
    }

    public function test_promover_e_manter_papel_nao_passam_pela_regra_de_rebaixar(): void
    {
        $admin = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();

        app(UpdateUser::class)->handle($admin, $viewer, $this->dadosDeEdicao(['role' => 'admin']));
        $this->assertSame(Role::Admin, $viewer->fresh()->role);

        app(UpdateUser::class)->handle($admin, $admin, $this->dadosDeEdicao(['role' => 'admin', 'email' => $admin->email]));
        $this->assertSame(Role::Admin, $admin->fresh()->role);
    }

    public function test_rebaixar_administradora_desativada_e_permitido(): void
    {
        $admin = User::factory()->admin()->create();
        $desativada = User::factory()->admin()->disabled()->create();

        app(UpdateUser::class)->handle($admin, $desativada, $this->dadosDeEdicao(['email' => $desativada->email]));

        $this->assertSame(Role::Viewer, $desativada->fresh()->role);
    }

    public function test_editar_usa_o_estado_do_banco_para_decidir_se_e_rebaixar(): void
    {
        $unica = User::factory()->admin()->create(['email' => 'novo@example.com']);
        // Um model "velho": o papel em memória é viewer, mas no banco ela é a única administradora.
        $velho = User::query()->find($unica->id)->forceFill(['role' => Role::Viewer]);

        $erros = $this->errosDe(fn () => app(UpdateUser::class)->handle($unica, $velho, $this->dadosDeEdicao()));

        $this->assertSame(['role' => [__('users.last_admin')]], $erros);
    }

    public function test_editar_trava_as_linhas_dentro_de_uma_transacao(): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        $travas = [];
        DB::listen(function ($consulta) use (&$travas): void {
            if (str_contains(strtolower($consulta->sql), 'for update')) {
                $travas[] = DB::transactionLevel();
            }
        });

        $base = DB::transactionLevel();

        app(UpdateUser::class)->handle($admin, $alvo, $this->dadosDeEdicao());

        $this->assertSame([$base + 1, $base + 1], $travas);
    }

    public function test_senha_nova_poupa_so_a_sessao_indicada(): void
    {
        $admin = User::factory()->admin()->create();
        $outra = User::factory()->viewer()->create();

        $this->abrirSessao('a-1', $admin->id);
        $this->abrirSessao('a-2', $admin->id);
        $this->abrirSessao('b-1', $outra->id);

        app(UpdateUser::class)->handle($admin, $admin, $this->dadosDeEdicao([
            'role' => 'admin',
            'email' => $admin->email,
            'password' => 'Senha-nova-forte-99',
        ]), 'a-2');

        $this->assertSame(['a-2', 'b-1'], $this->sessoesAbertas());
        $this->assertTrue(Hash::check('Senha-nova-forte-99', $admin->fresh()->password));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function semSenhaNova(): array
    {
        return [
            'sem a chave' => [[]],
            'nula' => [['password' => null]],
            'vazia' => [['password' => '']],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('semSenhaNova')]
    public function test_sem_senha_nova_nada_da_senha_ou_das_sessoes_muda(array $extra): void
    {
        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create(['remember_token' => 'lembrar']);
        $this->abrirSessao('a-1', $alvo->id);
        $senhaAntes = $alvo->password;

        app(UpdateUser::class)->handle($admin, $alvo, $this->dadosDeEdicao($extra));

        $alvo->refresh();
        $this->assertSame($senhaAntes, $alvo->password);
        $this->assertSame('lembrar', $alvo->remember_token);
        $this->assertSame(['a-1'], $this->sessoesAbertas());
        $this->assertSame('Nome Novo', $alvo->name);
    }

    public function test_editar_registra_so_ids_papeis_e_um_sim_ou_nao_no_log(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        app(UpdateUser::class)->handle($admin, $alvo, $this->dadosDeEdicao([
            'role' => 'admin',
            'email' => 'segredo@example.com',
            'password' => 'Senha-nova-forte-99',
        ]));

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.usuario_alterado'
                && $contexto === [
                    'id' => $alvo->id,
                    'por' => $admin->id,
                    'papel_antes' => 'viewer',
                    'papel_depois' => 'admin',
                    'senha_trocada' => true,
                ])
            ->once();
    }

    public function test_editar_sem_senha_registra_que_a_senha_nao_foi_trocada(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->create();

        app(UpdateUser::class)->handle($admin, $alvo, $this->dadosDeEdicao());

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.usuario_alterado'
                && $contexto['senha_trocada'] === false
                && $contexto['papel_antes'] === 'viewer'
                && $contexto['papel_depois'] === 'viewer')
            ->once();
    }

    // ---------------------------------------------------------------- CreateUser

    public function test_criar_registra_so_ids_e_papel_no_log(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();

        $novo = app(CreateUser::class)->handle($admin, [
            'name' => 'Beto Souza',
            'email' => 'beto@example.com',
            'password' => 'Senha-nova-forte-99',
            'role' => 'admin',
        ]);

        $this->assertSame(Role::Admin, $novo->fresh()->role);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.usuario_criado'
                && $contexto === ['id' => $novo->id, 'por' => $admin->id, 'papel' => 'admin'])
            ->once();
    }

    // ---------------------------------------------------------------- EnableUser

    public function test_reativar_registra_so_ids_no_log(): void
    {
        Log::spy();

        $admin = User::factory()->admin()->create();
        $alvo = User::factory()->viewer()->disabled()->create();

        app(EnableUser::class)->handle($admin, $alvo);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto) => $mensagem === 'painel.usuario_reativado'
                && $contexto === ['id' => $alvo->id, 'por' => $admin->id])
            ->once();
    }
}
