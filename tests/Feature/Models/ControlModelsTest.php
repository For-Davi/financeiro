<?php

namespace Tests\Feature\Models;

use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\Role;
use App\Models\AuditLog;
use App\Models\LlmUsage;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Schema e models de controle (F1-02): telegram_users, pending_actions, audit_logs e llm_usage.
 * Roda no banco financeiro_test (ver a trava em Tests\TestCase). IDs e nomes fictícios.
 */
class ControlModelsTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(int $telegramId = 111): TelegramUser
    {
        return TelegramUser::create([
            'telegram_id' => $telegramId,
            'name' => 'Admin Teste',
            'role' => Role::Admin,
        ]);
    }

    private function pendencia(TelegramUser $usuario): PendingAction
    {
        return PendingAction::create([
            'telegram_user_id' => $usuario->id,
            'chat_id' => $usuario->telegram_id,
            'type' => 'create_movements',
            'payload' => ['itens' => [['valor' => '10.00', 'descricao' => 'Maçã']]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    // ---------------------------------------------------------------------
    // telegram_users
    // ---------------------------------------------------------------------

    public function test_usuario_do_telegram_tem_casts_e_aceita_ids_acima_de_32_bits(): void
    {
        $usuario = TelegramUser::create([
            'telegram_id' => 5_000_000_000,
            'role' => Role::Viewer,
            'last_seen_at' => '2026-12-10 10:00:00',
        ])->fresh();

        $this->assertSame(5_000_000_000, $usuario->telegram_id);
        $this->assertSame(Role::Viewer, $usuario->role);
        $this->assertInstanceOf(CarbonInterface::class, $usuario->last_seen_at);
        $this->assertNull($usuario->phone_verified_at);
        $this->assertNull($usuario->name);
    }

    public function test_telegram_id_e_unico(): void
    {
        $this->usuario(111);

        $this->assertThrows(fn () => $this->usuario(111), QueryException::class);
        $this->assertSame(1, TelegramUser::count());
    }

    public function test_papel_fora_de_admin_e_viewer_e_recusado_pelo_banco(): void
    {
        $this->assertThrows(fn () => DB::table('telegram_users')->insert([
            'telegram_id' => 111,
            'role' => 'superuser',
        ]), QueryException::class);
    }

    // ---------------------------------------------------------------------
    // pending_actions
    // ---------------------------------------------------------------------

    public function test_pendencia_nasce_com_uuid_status_pendente_e_json_preservado(): void
    {
        $usuario = $this->usuario();

        $pendencia = $this->pendencia($usuario)->fresh();

        $this->assertTrue(Str::isUuid($pendencia->id));
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame(
            ['itens' => [['valor' => '10.00', 'descricao' => 'Maçã']]],
            $pendencia->payload,
        );
        $this->assertSame($usuario->telegram_id, $pendencia->chat_id);
        $this->assertNull($pendencia->message_id);
        $this->assertNull($pendencia->executed_at);
        $this->assertNull($pendencia->result);
        $this->assertInstanceOf(CarbonInterface::class, $pendencia->expires_at);
        $this->assertSame($usuario->id, $pendencia->user->id);
    }

    public function test_status_da_pendencia_vira_enum_e_estado_invalido_e_recusado_pelo_banco(): void
    {
        $pendencia = $this->pendencia($this->usuario());

        $pendencia->forceFill([
            'status' => PendingStatus::Confirmed,
            'executed_at' => now(),
            'result' => ['movements' => [1, 2, 3]],
        ])->save();

        $pendencia = $pendencia->fresh();
        $this->assertSame(PendingStatus::Confirmed, $pendencia->status);
        $this->assertSame(['movements' => [1, 2, 3]], $pendencia->result);

        $this->assertThrows(fn () => DB::table('pending_actions')->where('id', $pendencia->id)
            ->update(['status' => 'qualquer_coisa']), QueryException::class);
    }

    // ---------------------------------------------------------------------
    // audit_logs
    // ---------------------------------------------------------------------

    public function test_auditoria_guarda_antes_e_depois_e_so_tem_created_at(): void
    {
        $usuario = $this->usuario();
        $pendencia = $this->pendencia($usuario);

        $log = AuditLog::create([
            'telegram_user_id' => $usuario->id,
            'pending_action_id' => $pendencia->id,
            'action' => 'create',
            'subject_type' => 'movement',
            'subject_id' => 42,
            'group_id' => (string) Str::uuid(),
            'before' => null,
            'after' => ['value' => '10.00', 'period' => '2027-01'],
        ])->fresh();

        $this->assertNull($log->before);
        $this->assertSame(['value' => '10.00', 'period' => '2027-01'], $log->after);
        $this->assertSame(42, $log->subject_id);
        $this->assertInstanceOf(CarbonInterface::class, $log->created_at);
        $this->assertFalse(Schema::hasColumn('audit_logs', 'updated_at'));
        $this->assertSame($usuario->id, $log->telegramUser->id);
        $this->assertSame($pendencia->id, $log->pendingAction->id);
        $this->assertCount(1, $pendencia->auditLogs);
    }

    public function test_auditoria_pode_existir_sem_pendencia(): void
    {
        $usuario = $this->usuario();

        $log = AuditLog::create([
            'telegram_user_id' => $usuario->id,
            'action' => 'undo',
            'subject_type' => 'movement',
            'subject_id' => 1,
        ])->fresh();

        $this->assertNull($log->pending_action_id);
        $this->assertNull($log->group_id);
    }

    // ---------------------------------------------------------------------
    // llm_usage
    // ---------------------------------------------------------------------

    public function test_uso_da_ia_guarda_custo_decimal_sem_float(): void
    {
        $usuario = $this->usuario();

        foreach (['0.000123', '0.000123', '0.000123'] as $custo) {
            LlmUsage::create([
                'telegram_user_id' => $usuario->id,
                'model' => 'claude-haiku-5-5',
                'input_tokens' => 3000,
                'output_tokens' => 300,
                'cost_usd' => $custo,
            ]);
        }

        $total = '0';
        foreach (LlmUsage::all() as $uso) {
            $this->assertSame('0.000123', $uso->cost_usd);
            $total = bcadd($total, $uso->cost_usd, 6);
        }

        $this->assertSame('0.000369', $total);
        $this->assertSame('llm_usage', (new LlmUsage)->getTable());
        $this->assertFalse(Schema::hasColumn('llm_usage', 'updated_at'));
        $this->assertSame(3000, LlmUsage::first()->input_tokens);
        $this->assertCount(3, $usuario->llmUsages);
    }

    public function test_uso_da_ia_guarda_o_cache_em_colunas_proprias_que_comecam_em_zero(): void
    {
        $usuario = $this->usuario();

        $semCache = LlmUsage::create(['telegram_user_id' => $usuario->id, 'model' => 'claude-haiku-5-5', 'input_tokens' => 800, 'output_tokens' => 60])->fresh();
        $this->assertSame(0, $semCache->cache_read_tokens);
        $this->assertSame(0, $semCache->cache_write_tokens);
        $this->assertSame(800, $semCache->inputTokensTotal());

        $comCache = LlmUsage::create([
            'telegram_user_id' => $usuario->id, 'model' => 'claude-haiku-5-5',
            'input_tokens' => 740, 'cache_read_tokens' => 15_000, 'cache_write_tokens' => 200, 'output_tokens' => 150,
        ])->fresh();

        $this->assertSame(15_000, $comCache->cache_read_tokens);
        $this->assertSame(200, $comCache->cache_write_tokens);
        $this->assertSame(15_940, $comCache->inputTokensTotal(), 'a entrada total soma as três faixas, que não se sobrepõem');
    }

    // ---------------------------------------------------------------------
    // Integridade e índices
    // ---------------------------------------------------------------------

    public function test_registros_de_controle_travam_a_exclusao_de_quem_os_referencia(): void
    {
        $usuario = $this->usuario();
        $pendencia = $this->pendencia($usuario);
        AuditLog::create([
            'telegram_user_id' => $usuario->id,
            'pending_action_id' => $pendencia->id,
            'action' => 'create',
            'subject_type' => 'movement',
            'subject_id' => 1,
        ]);

        // RESTRICT: a pendência não some enquanto houver auditoria dela, e o usuário não
        // some enquanto tiver pendência. O rastro nunca fica órfão.
        $this->assertThrows(fn () => $pendencia->delete(), QueryException::class);
        $this->assertThrows(fn () => $usuario->delete(), QueryException::class);

        $this->assertSame(1, PendingAction::count());
        $this->assertSame(1, TelegramUser::count());
    }

    public function test_uso_da_ia_trava_a_exclusao_do_usuario(): void
    {
        $usuario = $this->usuario();
        LlmUsage::create(['telegram_user_id' => $usuario->id, 'model' => 'claude-haiku-5-5']);

        $this->assertThrows(fn () => $usuario->delete(), QueryException::class);
    }

    public function test_indices_previstos_na_secao_6_4_existem(): void
    {
        $this->assertTrue(Schema::hasIndex('telegram_users', ['telegram_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('pending_actions', ['status', 'expires_at']));
        $this->assertTrue(Schema::hasIndex('pending_actions', ['telegram_user_id', 'status']));
        $this->assertTrue(Schema::hasIndex('audit_logs', ['subject_type', 'subject_id']));
        $this->assertTrue(Schema::hasIndex('audit_logs', ['telegram_user_id', 'created_at']));
        $this->assertTrue(Schema::hasIndex('audit_logs', ['group_id']));
        $this->assertTrue(Schema::hasIndex('llm_usage', ['telegram_user_id', 'created_at']));
        $this->assertTrue(Schema::hasIndex('llm_usage', ['created_at']), 'a soma do dia (teto) e do mês (/custo) não filtra por usuário');
    }
}
