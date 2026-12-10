<?php

namespace Tests\Unit\Services;

use App\Domain\Actions\MovementChange;
use App\Domain\Enums\DecisionStatus;
use App\Domain\Enums\IssueCode;
use App\Domain\Services\DecisionResult;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\ProposalResult;
use App\Domain\Services\ValidationResult;
use App\Models\PendingAction;
use Tests\TestCase;

/** Os resultados de propor e de decidir (F2-05). Sem banco: só objetos. */
class DecisionResultTest extends TestCase
{
    public function test_confirmado_carrega_a_pendencia_e_as_mudancas(): void
    {
        $pendencia = new PendingAction;
        $mudancas = [new MovementChange(1, null, ['value' => '10.00'])];

        $resultado = DecisionResult::confirmed($pendencia, $mudancas);

        $this->assertSame(DecisionStatus::Confirmed, $resultado->status);
        $this->assertSame($pendencia, $resultado->pending);
        $this->assertSame($mudancas, $resultado->changes);
        $this->assertNull($resultado->message);
        $this->assertTrue($resultado->changedSomething());
    }

    public function test_cancelado_mudou_algo_mas_nao_tem_mudancas_de_dominio(): void
    {
        $resultado = DecisionResult::cancelled(new PendingAction);

        $this->assertSame(DecisionStatus::Cancelled, $resultado->status);
        $this->assertSame([], $resultado->changes);
        $this->assertTrue($resultado->changedSomething());
    }

    public function test_recusado_traz_o_motivo_e_nao_mudou_nada(): void
    {
        $resultado = DecisionResult::refused(new PendingAction, 'O devedor está arquivado.');

        $this->assertSame(DecisionStatus::Refused, $resultado->status);
        $this->assertSame('O devedor está arquivado.', $resultado->message);
        $this->assertFalse($resultado->changedSomething());
    }

    public function test_ja_resolvido_e_expirado_nao_mudam_nada(): void
    {
        $this->assertSame(DecisionStatus::AlreadyHandled, DecisionResult::alreadyHandled(new PendingAction)->status);
        $this->assertSame(DecisionStatus::Expired, DecisionResult::expired(new PendingAction)->status);
        $this->assertFalse(DecisionResult::alreadyHandled(new PendingAction)->changedSomething());
        $this->assertFalse(DecisionResult::expired(new PendingAction)->changedSomething());
    }

    public function test_sem_permissao_e_inexistente_nao_revelam_a_pendencia(): void
    {
        foreach ([DecisionResult::forbidden(), DecisionResult::notFound()] as $resultado) {
            $this->assertNull($resultado->pending);
            $this->assertNull($resultado->message);
            $this->assertSame([], $resultado->changes);
            $this->assertFalse($resultado->changedSomething());
        }

        $this->assertSame(DecisionStatus::Forbidden, DecisionResult::forbidden()->status);
        $this->assertSame(DecisionStatus::NotFound, DecisionResult::notFound()->status);
    }

    public function test_proposta_aceita_tem_pendencia_e_recusada_nao(): void
    {
        $aceita = new ProposalResult(new PendingAction, ValidationResult::of([]));
        $recusada = new ProposalResult(null, ValidationResult::of([new ProposalIssue(IssueCode::ValueTooSmall, 'Valor pequeno demais.')]));

        $this->assertTrue($aceita->accepted());
        $this->assertFalse($recusada->accepted());
        $this->assertNull($recusada->pending);
        $this->assertTrue($recusada->validation->has(IssueCode::ValueTooSmall));
    }
}
