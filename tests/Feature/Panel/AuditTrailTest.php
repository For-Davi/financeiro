<?php

namespace Tests\Feature\Panel;

use App\Actions\Users\CreateUser;
use App\Actions\Users\DisableUser;
use App\Actions\Users\EnableUser;
use App\Actions\Users\UpdateUser;
use App\Domain\Enums\Role;
use App\Models\AuditLog;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * F6-05: o que o administrador faz nas contas do painel fica em `audit_logs`, com autor do painel, na mesma
 * transação da gravação e sem senha nem hash. Nomes fictícios.
 */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'Outra-senha-forte-77';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
    }

    /** @param  array<string, mixed>  $troca */
    private function edicao(User $alvo, array $troca = []): array
    {
        return [
            'name' => $alvo->name,
            'email' => $alvo->email,
            'role' => $alvo->role->value,
            ...$troca,
        ];
    }

    private function unicaLinha(): AuditLog
    {
        return AuditLog::query()->sole();
    }

    /** O que nunca pode estar numa linha de auditoria: a senha, o hash e o token de lembrar. */
    private function assertSemSegredo(AuditLog $log, User $alvo): void
    {
        $gravado = (string) json_encode([$log->before, $log->after]);
        $conta = DB::table('users')->where('id', $alvo->id)->first();

        $this->assertStringNotContainsString(self::SENHA, $gravado);
        $this->assertStringNotContainsString(trim((string) json_encode($conta->password), '"'), $gravado);
        $this->assertStringNotContainsString('remember_token', $gravado);
        $this->assertArrayNotHasKey('password', $log->after ?? []);
    }

    private function assertAutorDoPainel(AuditLog $log, User $alvo, string $acao): void
    {
        $this->assertSame($this->admin->id, (int) $log->user_id);
        $this->assertNull($log->telegram_user_id);
        $this->assertNull($log->pending_action_id);
        $this->assertNull($log->group_id);
        $this->assertSame($acao, $log->action);
        $this->assertSame('user', $log->subject_type);
        $this->assertSame($alvo->id, $log->subject_id);
        $this->assertSame($this->admin->id, $log->panelUser->id);
    }

    public function test_criar_registra_a_conta_nova_sem_a_senha(): void
    {
        $alvo = app(CreateUser::class)->handle($this->admin, [
            'name' => 'Beto', 'email' => 'beto@example.com', 'password' => self::SENHA, 'role' => 'viewer',
        ]);

        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, $alvo, 'create');
        $this->assertNull($log->before);
        $this->assertEquals(['name' => 'Beto', 'email' => 'beto@example.com', 'role' => 'viewer', 'disabled_at' => null], $log->after);
        $this->assertSemSegredo($log, $alvo);
    }

    public function test_editar_registra_o_antes_e_o_depois(): void
    {
        $alvo = User::factory()->viewer()->create(['name' => 'Beto', 'email' => 'beto@example.com']);

        app(UpdateUser::class)->handle($this->admin, $alvo, [
            'name' => 'Beto Souza', 'email' => 'beto.souza@example.com', 'role' => 'admin',
        ]);

        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, $alvo, 'update');
        $this->assertEquals(['name' => 'Beto', 'email' => 'beto@example.com', 'role' => 'viewer', 'disabled_at' => null], $log->before);
        $this->assertEquals(['name' => 'Beto Souza', 'email' => 'beto.souza@example.com', 'role' => 'admin', 'disabled_at' => null], $log->after);
    }

    public function test_trocar_so_a_senha_registra_a_marca_e_nada_da_senha(): void
    {
        $alvo = User::factory()->viewer()->create();

        app(UpdateUser::class)->handle($this->admin, $alvo, $this->edicao($alvo, ['password' => self::SENHA]));

        $log = $this->unicaLinha();

        $this->assertAutorDoPainel($log, $alvo, 'update');
        $this->assertTrue($log->after['password_changed']);
        $this->assertArrayNotHasKey('password_changed', $log->before);
        $this->assertSemSegredo($log, $alvo);
    }

    public function test_salvar_sem_mudar_nada_nao_entra_no_historico(): void
    {
        $alvo = User::factory()->viewer()->create(['email' => 'beto@example.com']);

        // O mesmo e-mail com outra caixa também não é mudança.
        app(UpdateUser::class)->handle($this->admin, $alvo, $this->edicao($alvo, ['email' => 'BETO@Example.com', 'password' => '']));

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_desativar_e_reativar_registram_a_situacao(): void
    {
        $alvo = User::factory()->viewer()->create();

        $this->travelTo('2026-12-14 10:30:00');
        app(DisableUser::class)->handle($this->admin, $alvo);

        $desativou = $this->unicaLinha();
        $this->assertAutorDoPainel($desativou, $alvo, 'disable');
        $this->assertNull($desativou->before['disabled_at']);
        $this->assertSame('2026-12-14 10:30:00', $desativou->after['disabled_at']);
        $this->assertSemSegredo($desativou, $alvo);

        app(EnableUser::class)->handle($this->admin, $alvo->fresh());

        $reativou = AuditLog::query()->orderByDesc('id')->first();
        $this->assertAutorDoPainel($reativou, $alvo, 'enable');
        $this->assertSame('2026-12-14 10:30:00', $reativou->before['disabled_at']);
        $this->assertNull($reativou->after['disabled_at']);
    }

    public function test_repetir_desativar_ou_reativar_nao_registra_de_novo(): void
    {
        $desativada = User::factory()->viewer()->disabled()->create();
        $ativa = User::factory()->viewer()->create();

        app(DisableUser::class)->handle($this->admin, $desativada);
        app(EnableUser::class)->handle($this->admin, $ativa);

        $this->assertSame(0, AuditLog::query()->count());
    }

    /** O model que o controller recebeu pode estar velho: vale o estado do banco, relido com trava. */
    public function test_reativar_usa_o_estado_do_banco_e_trava_a_linha(): void
    {
        $alvo = User::factory()->viewer()->create();
        User::query()->whereKey($alvo->id)->update(['disabled_at' => now()]);

        $travas = [];
        DB::listen(function ($consulta) use (&$travas): void {
            if (str_contains(strtolower($consulta->sql), 'for update')) {
                $travas[] = DB::transactionLevel();
            }
        });
        $base = DB::transactionLevel();

        app(EnableUser::class)->handle($this->admin, $alvo);

        $this->assertSame([$base + 1], $travas);
        $this->assertNull($alvo->fresh()->disabled_at);
        $this->assertSame('enable', $this->unicaLinha()->action);
    }

    public function test_acao_recusada_nao_registra_nada(): void
    {
        $outro = User::factory()->admin()->create();

        $this->assertThrows(fn () => app(DisableUser::class)->handle($this->admin, $this->admin), ValidationException::class);
        $this->assertThrows(
            fn () => app(UpdateUser::class)->handle($this->admin, $this->admin, $this->edicao($this->admin, ['role' => 'viewer'])),
            ValidationException::class,
        );

        $this->assertSame(0, AuditLog::query()->count());
        $this->assertFalse($outro->fresh()->isDisabled());
    }

    /** @return array<string, array{0: string}> */
    public static function acoes(): array
    {
        return ['criar' => ['criar'], 'editar' => ['editar'], 'desativar' => ['desativar'], 'reativar' => ['reativar']];
    }

    /** Ou a mudança e o registro ficam os dois, ou nenhum: nada muda sem deixar rastro. */
    #[DataProvider('acoes')]
    public function test_se_o_registro_falhar_a_mudanca_nao_fica(string $acao): void
    {
        $alvo = User::factory()->viewer()->create(['name' => 'Beto']);

        if ($acao === 'reativar') {
            $alvo->forceFill(['disabled_at' => now()])->save();
        }

        $antes = DB::table('users')->orderBy('id')->get()->toJson();

        DB::listen(function ($consulta): void {
            if (str_starts_with($consulta->sql, 'insert into `audit_logs`')) {
                throw new RuntimeException('o histórico falhou');
            }
        });

        $this->assertThrows(fn () => match ($acao) {
            'criar' => app(CreateUser::class)->handle($this->admin, ['name' => 'Carla', 'email' => 'carla@example.com', 'password' => self::SENHA, 'role' => 'viewer']),
            'editar' => app(UpdateUser::class)->handle($this->admin, $alvo, $this->edicao($alvo, ['name' => 'Outro'])),
            'desativar' => app(DisableUser::class)->handle($this->admin, $alvo),
            'reativar' => app(EnableUser::class)->handle($this->admin, $alvo),
        }, RuntimeException::class);

        $this->assertSame($antes, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertSame(0, AuditLog::query()->count());
    }

    /** @return array<string, array{0: bool, 1: bool}> */
    public static function autoresInvalidos(): array
    {
        return ['os dois autores' => [true, true], 'nenhum autor' => [false, false]];
    }

    #[DataProvider('autoresInvalidos')]
    public function test_o_banco_exige_um_autor_e_so_um(bool $telegram, bool $painel): void
    {
        $linha = AuditLog::factory()->make()->getAttributes();

        $this->assertThrows(fn () => AuditLog::factory()->create([
            ...$linha,
            'after' => ['value' => '1.00'],
            'telegram_user_id' => $telegram ? TelegramUser::factory() : null,
            'user_id' => $painel ? $this->admin->id : null,
        ]), QueryException::class);
    }

    public function test_o_banco_nao_deixa_apagar_quem_tem_historico(): void
    {
        AuditLog::factory()->panel($this->admin)->create();

        $this->assertThrows(fn () => $this->admin->delete(), QueryException::class);
        $this->assertSame(Role::Admin, $this->admin->fresh()->role);
    }
}
