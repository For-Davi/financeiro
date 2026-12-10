<?php

namespace Tests\Feature\Domain;

use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\PendingStatus;
use App\Domain\Services\DecisionResult;
use App\Models\Member;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * `PendingActionService::openFor()` (F2-07): a pendência para quem só olha (✏️ e 🔎), com a mesma
 * checagem de autor, papel e prazo de confirmar e cancelar, e sem mudar nada. Banco `financeiro_test`.
 */
class PendingActionServiceOpenForTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create();
    }

    private function abrir(PendingAction $pendencia, ?int $quem = null): PendingAction|DecisionResult
    {
        return $this->servico->openFor($pendencia->id, $quem ?? $this->autor->telegram_id);
    }

    public function test_pendencia_aberta_do_autor_e_devolvida(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $aberta = $this->abrir($pendencia);

        $this->assertInstanceOf(PendingAction::class, $aberta);
        $this->assertSame($pendencia->id, $aberta->id);
        $this->assertSame(PendingStatus::Pending, $aberta->status);
    }

    public function test_olhar_nao_muda_nada(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $antes = $pendencia->fresh();

        $this->abrir($pendencia);
        $this->abrir($pendencia);

        $depois = $pendencia->fresh();
        $this->assertSame(PendingStatus::Pending, $depois->status);
        $this->assertEquals($antes->expires_at, $depois->expires_at, 'o prazo não se renova só de olhar');
        $this->assertEquals($antes->payload, $depois->payload);
        $this->assertSame(0, $this->totalDeLancamentos());
    }

    public function test_outro_administrador_nao_e_o_autor(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        $resultado = $this->abrir($pendencia, $outro->telegram_id);

        $this->assertInstanceOf(DecisionResult::class, $resultado);
        $this->assertSame(DecisionStatus::Forbidden, $resultado->status);
        $this->assertNull($resultado->pending, 'não entrega a pendência a quem não pode');
    }

    public function test_autor_que_deixou_de_ser_administrador_nao_pode(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->removerAdmins();

        $resultado = $this->abrir($pendencia);

        $this->assertInstanceOf(DecisionResult::class, $resultado);
        $this->assertSame(DecisionStatus::Forbidden, $resultado->status);
    }

    public function test_pendencia_que_nao_existe(): void
    {
        $resultado = $this->servico->openFor('00000000-0000-0000-0000-000000000000', $this->autor->telegram_id);

        $this->assertInstanceOf(DecisionResult::class, $resultado);
        $this->assertSame(DecisionStatus::NotFound, $resultado->status);
    }

    public function test_confirmada_cancelada_ou_recusada_ja_foram_resolvidas(): void
    {
        foreach ([PendingStatus::Confirmed, PendingStatus::Cancelled, PendingStatus::Failed] as $status) {
            $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
            $pendencia->forceFill(['status' => $status])->save();

            $resultado = $this->abrir($pendencia);

            $this->assertInstanceOf(DecisionResult::class, $resultado, $status->value);
            $this->assertSame(DecisionStatus::AlreadyHandled, $resultado->status, $status->value);
            $this->assertSame($status, $resultado->pending->status);
        }
    }

    public function test_vencida_que_a_varredura_ainda_nao_pegou_e_encerrada_como_expirada(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $this->travelTo(now()->addMinutes(31));

        $resultado = $this->abrir($pendencia);

        $this->assertInstanceOf(DecisionResult::class, $resultado);
        $this->assertSame(DecisionStatus::Expired, $resultado->status);
        $this->assertSame(PendingStatus::Expired, $pendencia->fresh()->status, 'ficou gravado como expirada');
    }

    public function test_ja_expirada_continua_expirada(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $pendencia->forceFill(['status' => PendingStatus::Expired])->save();

        $resultado = $this->abrir($pendencia);

        $this->assertInstanceOf(DecisionResult::class, $resultado);
        $this->assertSame(DecisionStatus::Expired, $resultado->status);
    }
}
