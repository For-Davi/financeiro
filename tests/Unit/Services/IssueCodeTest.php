<?php

namespace Tests\Unit\Services;

use App\Domain\Enums\IssueCode;
use PHPUnit\Framework\TestCase;

/** Cada código é erro ou alerta (F2-04; PROJETO.md, tabela da seção 7.1). Puro: sem banco. */
class IssueCodeTest extends TestCase
{
    public function test_estes_bloqueiam_a_proposta(): void
    {
        $erros = [
            IssueCode::NothingToDo,
            IssueCode::ValueTooSmall,
            IssueCode::QuantityOutOfRange,
            IssueCode::PeriodOutOfRange,
            IssueCode::PeriodOnManyRows,
            IssueCode::EntityUnavailable,
            IssueCode::ScopeUnavailable,
        ];

        foreach ($erros as $codigo) {
            $this->assertTrue($codigo->isError(), $codigo->value);
            $this->assertFalse($codigo->isWarning(), $codigo->value);
        }
    }

    public function test_estes_so_avisam_e_o_usuario_decide(): void
    {
        $alertas = [
            IssueCode::ManyInstallments,
            IssueCode::DateTooFarAhead,
            IssueCode::PeriodBeforePurchase,
            IssueCode::PeriodTooFarAhead,
            IssueCode::HighValue,
            IssueCode::PossibleDuplicate,
        ];

        foreach ($alertas as $codigo) {
            $this->assertTrue($codigo->isWarning(), $codigo->value);
            $this->assertFalse($codigo->isError(), $codigo->value);
        }
    }

    public function test_nenhum_codigo_fica_de_fora(): void
    {
        // 7 erros + 6 alertas: se um código novo entrar, este teste obriga a classificá-lo.
        $this->assertCount(13, IssueCode::cases());
    }
}
