<?php

namespace Tests\Unit\Services;

use App\Domain\Enums\IssueCode;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\ValidationResult;
use PHPUnit\Framework\TestCase;

/** O que o `ProposalValidator` devolve (F2-04). Puro: sem banco. */
class ValidationResultTest extends TestCase
{
    public function test_sem_problema_nenhum_e_valido(): void
    {
        $resultado = ValidationResult::of([]);

        $this->assertTrue($resultado->isValid());
        $this->assertFalse($resultado->hasWarnings());
        $this->assertSame([], $resultado->errors());
        $this->assertSame([], $resultado->warnings());
    }

    public function test_so_alertas_continua_valido(): void
    {
        $resultado = ValidationResult::of([new ProposalIssue(IssueCode::HighValue, 'valor alto')]);

        $this->assertTrue($resultado->isValid());
        $this->assertTrue($resultado->hasWarnings());
        $this->assertSame([], $resultado->errors());
    }

    public function test_um_erro_invalida_mesmo_com_alertas(): void
    {
        $resultado = ValidationResult::of([
            new ProposalIssue(IssueCode::HighValue, 'valor alto'),
            new ProposalIssue(IssueCode::ValueTooSmall, 'valor pequeno'),
        ]);

        $this->assertFalse($resultado->isValid());
        $this->assertTrue($resultado->hasWarnings());
        $this->assertSame(['valor pequeno'], $resultado->errorMessages());
        $this->assertSame(['valor alto'], $resultado->warningMessages());
    }

    public function test_separa_erros_e_alertas_mantendo_a_ordem(): void
    {
        $resultado = ValidationResult::of([
            new ProposalIssue(IssueCode::EntityUnavailable, 'e1'),
            new ProposalIssue(IssueCode::DateTooFarAhead, 'a1'),
            new ProposalIssue(IssueCode::ScopeUnavailable, 'e2'),
            new ProposalIssue(IssueCode::PossibleDuplicate, 'a2'),
        ]);

        $this->assertSame(['e1', 'e2'], $resultado->errorMessages());
        $this->assertSame(['a1', 'a2'], $resultado->warningMessages());
        $this->assertCount(4, $resultado->issues);
    }

    public function test_has_procura_pelo_codigo_entre_erros_e_alertas(): void
    {
        $resultado = ValidationResult::of([
            new ProposalIssue(IssueCode::QuantityOutOfRange, 'x'),
            new ProposalIssue(IssueCode::ManyInstallments, 'y'),
        ]);

        $this->assertTrue($resultado->has(IssueCode::QuantityOutOfRange));
        $this->assertTrue($resultado->has(IssueCode::ManyInstallments));
        $this->assertFalse($resultado->has(IssueCode::HighValue));
    }

    public function test_o_texto_leva_o_numero_do_item_so_quando_ha_item(): void
    {
        $this->assertSame('valor pequeno', (new ProposalIssue(IssueCode::ValueTooSmall, 'valor pequeno'))->text());
        $this->assertSame('Item 3: valor pequeno', (new ProposalIssue(IssueCode::ValueTooSmall, 'valor pequeno', 3))->text());
    }

    public function test_as_mensagens_ja_vem_com_o_numero_do_item(): void
    {
        $resultado = ValidationResult::of([
            new ProposalIssue(IssueCode::ValueTooSmall, 'pequeno', 2),
            new ProposalIssue(IssueCode::HighValue, 'alto', 1),
        ]);

        $this->assertSame(['Item 2: pequeno'], $resultado->errorMessages());
        $this->assertSame(['Item 1: alto'], $resultado->warningMessages());
    }
}
