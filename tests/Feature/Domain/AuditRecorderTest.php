<?php

namespace Tests\Feature\Domain;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\MovementChange;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Enums\AuditAction;
use App\Domain\Enums\EntityKind;
use App\Domain\Services\AuditRecorder;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A gravação do `audit_logs` a partir do que as Actions devolvem (F2-05). Banco `financeiro_test`; dados fictícios. */
class AuditRecorderTest extends TestCase
{
    use RefreshDatabase;

    private AuditRecorder $gravador;

    private TelegramUser $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gravador = new AuditRecorder;
        $this->usuario = TelegramUser::factory()->admin()->create();
    }

    public function test_grava_uma_linha_por_mudanca_com_os_campos_da_auditoria(): void
    {
        $pendencia = PendingAction::factory()->create(['telegram_user_id' => $this->usuario->id]);
        $grupo = (string) Str::uuid();

        $this->gravador->record($this->usuario->id, $pendencia->id, AuditAction::Create, [
            new MovementChange(11, null, ['group_id' => $grupo, 'value' => '33.33', 'description' => 'maçã']),
            new MovementChange(12, null, ['group_id' => $grupo, 'value' => '33.34', 'description' => null]),
        ]);

        $logs = AuditLog::query()->orderBy('subject_id')->get();

        $this->assertCount(2, $logs);
        $this->assertSame([11, 12], $logs->pluck('subject_id')->all());

        $primeiro = $logs[0];
        $this->assertSame((int) $this->usuario->id, (int) $primeiro->telegram_user_id);
        $this->assertSame($pendencia->id, $primeiro->pending_action_id);
        $this->assertSame('create', $primeiro->action);
        $this->assertSame('movement', $primeiro->subject_type);
        $this->assertSame($grupo, $primeiro->group_id);
        $this->assertNull($primeiro->before);
        // O MySQL reordena as chaves de uma coluna JSON: o que importa é o conteúdo, não a ordem.
        $this->assertEquals(['group_id' => $grupo, 'value' => '33.33', 'description' => 'maçã'], $primeiro->after);
        $this->assertNotNull($primeiro->created_at);
    }

    public function test_guarda_o_antes_e_o_depois_de_uma_alteracao(): void
    {
        $this->gravador->record($this->usuario->id, null, AuditAction::Update, [
            new ReceiptChange(5, ['value' => '300.00', 'description' => null], ['value' => '250.00', 'description' => 'pix']),
        ]);

        $log = AuditLog::query()->firstOrFail();

        $this->assertNull($log->pending_action_id);
        $this->assertSame('update', $log->action);
        $this->assertSame('receipt', $log->subject_type);
        $this->assertSame(['value' => '300.00', 'description' => null], $log->before);
        $this->assertSame(['value' => '250.00', 'description' => 'pix'], $log->after);
    }

    public function test_o_assunto_de_cada_mudanca_vem_do_tipo_dela(): void
    {
        $this->gravador->record($this->usuario->id, null, AuditAction::Create, [
            new MovementChange(1, null, ['group_id' => null]),
            new ReceiptChange(2, null, ['value' => '1.00']),
            new EntityChange(EntityKind::Member, 3, null, ['name' => 'Beatriz']),
            new EntityChange(EntityKind::Origin, 4, null, ['name' => 'Nubank']),
            new EntityChange(EntityKind::Category, 5, null, ['name' => 'Mercado']),
        ]);

        $this->assertEquals(
            ['movement' => 1, 'receipt' => 2, 'member' => 3, 'origin' => 4, 'category' => 5],
            AuditLog::query()->pluck('subject_id', 'subject_type')->all(),
        );
    }

    public function test_so_lancamento_leva_group_id(): void
    {
        $grupo = (string) Str::uuid();

        $this->gravador->record($this->usuario->id, null, AuditAction::Delete, [
            new MovementChange(1, ['group_id' => $grupo], ['group_id' => $grupo]),
            new MovementChange(2, ['group_id' => null], ['group_id' => null]),
            new ReceiptChange(3, ['value' => '1.00'], ['value' => '1.00']),
            new EntityChange(EntityKind::Category, 4, ['name' => 'A'], ['name' => 'A']),
        ]);

        $this->assertSame(
            [1 => $grupo, 2 => null, 3 => null, 4 => null],
            AuditLog::query()->orderBy('subject_id')->pluck('group_id', 'subject_id')->all(),
        );
    }

    public function test_a_acao_vale_para_todas_as_linhas_do_lote(): void
    {
        $this->gravador->record($this->usuario->id, null, AuditAction::Archive, [
            new EntityChange(EntityKind::Member, 1, ['archived_at' => null], ['archived_at' => '2026-12-10 12:00:00']),
        ]);

        $this->assertSame('archive', AuditLog::query()->firstOrFail()->action);
    }

    public function test_sem_mudancas_nao_grava_nada(): void
    {
        $this->gravador->record($this->usuario->id, null, AuditAction::Update, []);

        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_um_lote_grande_vira_uma_linha_por_mudanca(): void
    {
        $mudancas = [];

        foreach (range(1, 450) as $id) {
            $mudancas[] = new MovementChange($id, null, ['group_id' => null, 'installment' => "$id/450"]);
        }

        $this->gravador->record($this->usuario->id, null, AuditAction::Create, $mudancas);

        $this->assertSame(450, AuditLog::query()->count());
        $this->assertSame(range(1, 450), AuditLog::query()->orderBy('subject_id')->pluck('subject_id')->all());
        $this->assertSame('450/450', AuditLog::query()->where('subject_id', 450)->firstOrFail()->after['installment']);
    }

    public function test_created_at_usa_o_relogio_e_o_fuso_do_app(): void
    {
        $this->travelTo('2026-12-10 15:30:00');

        $this->gravador->record($this->usuario->id, null, AuditAction::Create, [new ReceiptChange(1, null, ['value' => '1.00'])]);

        $this->assertSame('2026-12-10 15:30:00', AuditLog::query()->firstOrFail()->created_at->toDateTimeString());
    }

    public function test_aceita_as_mudancas_reais_das_actions(): void
    {
        $devedor = Member::factory()->create();
        $lancamento = Movement::factory()->for($devedor)->withoutOrigin()->withoutCategory()->create();
        $recebimento = Receipt::factory()->for($devedor)->create();
        $categoria = Category::factory()->create();

        $this->gravador->record($this->usuario->id, null, AuditAction::Create, [
            MovementChange::created($lancamento),
            ReceiptChange::created($recebimento),
            EntityChange::created($categoria),
        ]);

        $logs = AuditLog::query()->orderBy('id')->get();

        $this->assertSame(['movement', 'receipt', 'category'], $logs->pluck('subject_type')->all());
        $this->assertSame([(int) $lancamento->id, (int) $recebimento->id, (int) $categoria->id], $logs->pluck('subject_id')->all());
        $this->assertSame($lancamento->group_id, $logs[0]->group_id);
        $this->assertSame((string) $recebimento->value, $logs[1]->after['value']);
        $this->assertSame($categoria->name, $logs[2]->after['name']);
    }

    public function test_do_painel_grava_o_autor_sem_telegram_nem_pendencia(): void
    {
        $admin = User::factory()->admin()->create();

        $this->gravador->recordPanel($admin->id, AuditAction::Create, [new ReceiptChange(5, null, ['value' => '1.00'])]);

        $log = AuditLog::query()->sole();
        $this->assertSame($admin->id, (int) $log->user_id);
        $this->assertNull($log->telegram_user_id);
        $this->assertNull($log->pending_action_id);
        $this->assertSame(['receipt', 5, 'create'], [$log->subject_type, $log->subject_id, $log->action]);
    }

    /** O bot roda o código novo antes de o banco ser migrado: a gravação dele não pode citar a coluna do painel. */
    public function test_a_gravacao_do_bot_nao_cita_a_coluna_do_painel(): void
    {
        $insercoes = [];
        DB::listen(function ($consulta) use (&$insercoes): void {
            if (str_starts_with($consulta->sql, 'insert into `audit_logs`')) {
                $insercoes[] = $consulta->sql;
            }
        });

        $this->gravador->record($this->usuario->id, null, AuditAction::Create, [new ReceiptChange(1, null, ['value' => '1.00'])]);

        $this->assertCount(1, $insercoes);
        $this->assertStringContainsString('`telegram_user_id`', $insercoes[0]);
        $this->assertStringNotContainsString('`user_id`', $insercoes[0]);
    }
}
